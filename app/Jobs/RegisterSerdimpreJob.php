<?php

namespace App\Jobs;

use App\Helpers\RegisterSerdimpre;
use App\Models\Payment;
use App\Services\Serdimpre\SerdimpreService;
use App\Services\WisproApiService;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class RegisterSerdimpreJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // No reintentar automáticamente un envío fiscal.
    public int $tries = 1;

    // Tiempo máximo de ejecución del Job.
    public int $timeout = 240;

    /**
     * Recibe el ID del pago en la tabla payments.
     */
    public function __construct(
        public readonly int $paymentId
    ) {
        $this->onQueue('serdimpre');
    }

    /**
     * Valida el cliente por identificación en Serdimpre, consulta el pago y factura
     * en la API de Wispro (en memoria) y envía el documento a Serdimpre.
     *
     * Importante:
     * Este Job solo registra la solicitud en Serdimpre.
     * La confirmación fiscal se realiza posteriormente mediante serdimpre:check-pending.
     */
    public function handle(
        RegisterSerdimpre $registerSerdimpre,
        WisproApiService $wisproApi,
        SerdimpreService $serdimpre
    ): void {
        // 1. Buscar el pago P2P junto con su usuario en la base de datos.
        $payment = Payment::query()
            ->with('user')
            ->find($this->paymentId);

        if (!$payment) {
            Log::channel('serdimpre')->warning(
                'No se encontró el pago para registrar en Serdimpre',
                ['payment_id' => $this->paymentId]
            );

            return;
        }

        // 2. Evitar enviar nuevamente una factura ya registrada fiscalmente.
        if ($payment->registered_serdimpre) {
            return;
        }

        // 3. Reservar el pago atómicamente para evitar envíos simultáneos.
        $claimed = Payment::query()
            ->whereKey($payment->id)
            ->where('registered_serdimpre', false)
            ->where('serdimpre_status', 'pending')
            ->where('wispro_registered', true)
            ->whereNotNull('wispro_id')
            ->update([
                'serdimpre_status' => 'processing',
            ]);

        if ($claimed === 0) {
            return;
        }

        try {
            Log::channel('serdimpre')->info(
                'Iniciando envío de factura a Serdimpre',
                [
                    'payment_id' => $payment->id,
                    'wispro_id'  => $payment->wispro_id,
                ]
            );

            // 4. Buscar primero el cliente en Serdimpre por su identificación (solo números)
            // para obtener el CodigoCliente oficial de Lesys antes de facturar.
            $serdimpreClientCode = $this->resolveSerdimpreClientCode($serdimpre, $payment);

            // 5. Consultar pago y factura en la API de Wispro (en memoria, sin escribir en BD).
            $wisproData = $this->fetchWisproData($wisproApi, $payment);

            if (isset($wisproData['wispro_error'])) {
                // Falló la consulta a Wispro antes de enviar la factura a Serdimpre:
                // devolvemos a pending para poder reintentar luego de forma segura.
                $payment->forceFill([
                    'serdimpre_status'    => 'pending',
                    'error_print_invoice' => $wisproData['wispro_error'],
                ])->save();

                return;
            }

            // 6. Validar reglas fiscales y enviar la factura usando el CodigoCliente de Serdimpre.
            $response = $registerSerdimpre->registerFromWisproApi(
                paymentData: $wisproData['payment'],
                invoiceData: $wisproData['invoice'],
                serdimpreClientCode: $serdimpreClientCode,
                preview: false
            );

            // 7. Comprobar si Serdimpre aceptó la solicitud.
            if (!($response['success'] ?? false)) {
                $errorMessage = $this->extractSerdimpreError($response);

                $payment->forceFill([
                    'serdimpre_status'    => 'review',
                    'error_print_invoice' => $errorMessage,
                ])->save();

                Log::channel('serdimpre')->error(
                    'Serdimpre rechazó la solicitud de factura',
                    [
                        'payment_id' => $payment->id,
                        'wispro_id'  => $payment->wispro_id,
                        'response'   => $response,
                    ]
                );

                return;
            }

            // 8. Aceptada en la cola de Serdimpre (aún no es Etapa 4); limpiamos errores previos.
            $payment->forceFill([
                'serdimpre_status'    => 'submitted',
                'error_print_invoice' => null,
            ])->save();

            Log::channel('serdimpre')->info(
                'Factura enviada y aceptada por Serdimpre',
                [
                    'payment_id' => $payment->id,
                    'wispro_id'  => $payment->wispro_id,
                    'response'   => $response,
                ]
            );
        } catch (Throwable $exception) {
            // Por seguridad, ante cualquier error en reglas, cliente inexistente
            // o comunicación al emitir en Serdimpre, se marca en review.
            $payment->forceFill([
                'serdimpre_status'    => 'review',
                'error_print_invoice' => $exception->getMessage(),
            ])->save();

            Log::channel('serdimpre')->error(
                'Error procesando factura de Serdimpre',
                [
                    'payment_id' => $payment->id,
                    'wispro_id'  => $payment->wispro_id,
                    'message'    => $exception->getMessage(),
                ]
            );
        }
    }

    /**
     * Consulta el cliente en Serdimpre usando el id_number del usuario (solo dígitos)
     * y retorna el CodigoCliente asignado por Lesys.
     */
    private function resolveSerdimpreClientCode(
        SerdimpreService $serdimpre,
        Payment $payment
    ): string {
        $identification = $payment->user?->getNumericIdentification() ?? '';

        if ($identification === '') {
            throw new DomainException(
                'El usuario asociado al pago no tiene una identificación válida.'
            );
        }

        $clientResponse = $serdimpre->getClientByIdentification($identification);

        if (!($clientResponse['success'] ?? false)) {
            $errorDetail = implode(' | ', $clientResponse['errors'] ?? []);

            throw new DomainException(
                $errorDetail !== ''
                    ? "Cliente no encontrado en Serdimpre ({$identification}): {$errorDetail}"
                    : "Cliente no encontrado en Serdimpre ({$identification})."
            );
        }

        $clientCode = trim((string) data_get($clientResponse, 'value.CodigoCliente', ''));

        if ($clientCode === '') {
            throw new DomainException(
                "Serdimpre respondió sin CodigoCliente para la identificación {$identification}."
            );
        }

        return $clientCode;
    }

    /**
     * Obtiene pago y factura desde la API de Wispro en memoria.
     *
     * Retorna ['wispro_error' => ...] cuando falla la comunicación HTTP con Wispro
     * (antes de enviar la factura a Serdimpre), permitiendo reintentar luego.
     */
    private function fetchWisproData(
        WisproApiService $wisproApi,
        Payment $payment
    ): array {
        $paymentResponse = $wisproApi->getPaymentById((string) $payment->wispro_id);
        $paymentData = data_get($paymentResponse, 'data.data');

        if (!($paymentResponse['success'] ?? false) || !is_array($paymentData)) {
            $error = $paymentResponse['error'] ?? 'Respuesta vacía';

            Log::channel('serdimpre')->warning(
                'No se pudo consultar el pago en la API de Wispro',
                [
                    'payment_id' => $payment->id,
                    'wispro_id'  => $payment->wispro_id,
                    'error'      => $error,
                ]
            );

            return ['wispro_error' => "No se pudo consultar el pago en Wispro: {$error}"];
        }

        $transactions = $paymentData['payment_transactions'] ?? [];

        if (!is_array($transactions) || count($transactions) !== 1) {
            throw new DomainException(
                'El pago en Wispro tiene varias facturas o ninguna asociada.'
            );
        }

        $invoiceId = $transactions[0]['invoice_id'] ?? null;

        if (empty($invoiceId)) {
            throw new DomainException(
                'El pago en Wispro no tiene factura asociada.'
            );
        }

        $invoiceResponse = $wisproApi->getInvoiceById((string) $invoiceId);
        $invoiceData = data_get($invoiceResponse, 'data.data');

        if (!($invoiceResponse['success'] ?? false) || !is_array($invoiceData)) {
            $error = $invoiceResponse['error'] ?? 'Respuesta vacía';

            Log::channel('serdimpre')->warning(
                'No se pudo consultar la factura en la API de Wispro',
                [
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoiceId,
                    'error'      => $error,
                ]
            );

            return ['wispro_error' => "No se pudo consultar la factura en Wispro: {$error}"];
        }

        return [
            'payment' => $paymentData,
            'invoice' => $invoiceData,
        ];
    }

    /**
     * Extrae un mensaje legible de los errores devueltos por Serdimpre.
     */
    private function extractSerdimpreError(array $response): string
    {
        $errors = $response['errors'] ?? [];

        if (is_array($errors) && !empty($errors)) {
            return implode(' | ', array_map('strval', $errors));
        }

        $fallback = trim((string) ($response['response'] ?? ''));

        return $fallback !== ''
            ? $fallback
            : 'Serdimpre rechazó la solicitud de factura.';
    }
}
