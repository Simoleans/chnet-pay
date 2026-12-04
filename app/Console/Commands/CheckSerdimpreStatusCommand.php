<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Serdimpre\SerdimpreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckSerdimpreStatusCommand extends Command
{
    protected $signature = 'serdimpre:check-pending';

    protected $description =
        'Verifica las facturas enviadas a Serdimpre';

    public function handle(SerdimpreService $serdimpre): int
    {
        $this->info('Consultando facturas pendientes...');

        $registered = 0;
        $pending = 0;
        $failed = 0;

        // Consultar facturas enviadas y aquellas
        // cuyo resultado necesita revisión.
        //
        // No incluye pending para evitar consultar
        // pagos que todavía no se enviaron.
        Payment::query()
            ->where('registered_serdimpre', false)
            ->whereIn('serdimpre_status', [
                'submitted',
                'review',
            ])
            ->whereNotNull('wispro_id')
            ->chunkById(100, function ($payments) use (
                $serdimpre,
                &$registered,
                &$pending,
                &$failed
            ) {
                foreach ($payments as $payment) {
                    try {
                        // Consultar Serdimpre usando el mismo
                        // IdPersonalizado del registro original.
                        $response = $serdimpre->getInvoiceStatus(
                            (string) $payment->wispro_id
                        );

                        // Si la consulta falla, no cambiamos
                        // el estado ni reenviamos la factura.
                        if (!($response['success'] ?? false)) {
                            $failed++;
                            continue;
                        }

                        $stage = data_get(
                            $response,
                            'value.Etapa'
                        );

                        switch ((int) $stage) {
                            case 4:
                                // Serdimpre confirmó la emisión.
                                // Solo aquí marcamos registrado y limpiamos cualquier error previo.
                                $payment->forceFill([
                                    'registered_serdimpre'    => true,
                                    'serdimpre_status'        => 'invoiced',
                                    'serdimpre_registered_at' => now(),
                                    'error_print_invoice'     => null,
                                ])->save();

                                $registered++;

                                Log::channel('serdimpre')->info(
                                    'Factura fiscal confirmada',
                                    [
                                        'payment_id' => $payment->id,
                                        'wispro_id' => $payment->wispro_id,
                                        'numero_control' => data_get(
                                            $response,
                                            'value.NumeroControl'
                                        ),
                                    ]
                                );
                                break;

                            case 1:
                            case 2:
                                // La factura sigue pendiente
                                // o en cola de procesamiento.
                                $payment->forceFill([
                                    'serdimpre_status' => 'submitted',
                                ])->save();

                                $pending++;
                                break;

                            case 3:
                                // Serdimpre informó un fallo en la cola fiscal.
                                // No reenviar automáticamente; guardamos el motivo para el admin.
                                $queueError = trim((string) data_get($response, 'value.MensajeCola', ''));

                                $payment->forceFill([
                                    'serdimpre_status'    => 'review',
                                    'error_print_invoice' => $queueError !== ''
                                        ? $queueError
                                        : 'Error reportado por la cola fiscal de Serdimpre.',
                                ])->save();

                                $failed++;

                                Log::channel('serdimpre')->warning(
                                    'Factura fiscal fallida',
                                    [
                                        'payment_id' => $payment->id,
                                        'wispro_id' => $payment->wispro_id,
                                        'message' => data_get(
                                            $response,
                                            'value.MensajeCola'
                                        ),
                                    ]
                                );
                                break;

                            default:
                                // Estado desconocido.
                                // Conservar el estado actual.
                                $failed++;
                                break;
                        }
                    } catch (Throwable $exception) {
                        // Una factura no debe detener
                        // la verificación del resto.
                        $failed++;

                        Log::channel('serdimpre')->error(
                            'Error consultando estado fiscal',
                            [
                                'payment_id' => $payment->id,
                                'message' => $exception->getMessage(),
                            ]
                        );
                    }
                }
            });

        $this->info("Facturas confirmadas: {$registered}");
        $this->line("Siguen pendientes: {$pending}");
        $this->line("Fallidas o sin confirmar: {$failed}");

        return self::SUCCESS;
    }
}
