<?php

namespace App\Console\Commands;

use App\Services\Serdimpre\SerdimpreService;
use Illuminate\Console\Command;
use App\Helpers\BncHelper;
use App\Models\PaymentWispro;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class TestSerdimpreClient extends Command
{
    protected $signature = 'serdimpre:test-client 
                            {code=000001 : Código del cliente en Lesys} 
                            {--invoice : Envía una factura de prueba}
                            {--status= : Consulta el estatus indicando el IdPersonalizado (ej. --status=JARG003)}
                            {--custom-id= : IdPersonalizado para crear la factura}
                            {--payment-id= : ID local de payments_wispro para probar un pago real}';

    protected $description = 'Prueba la consulta de clientes, emisión y estatus de facturas en Serdimpre';

    public function handle(SerdimpreService $serdimpre): int
    {
        $clientCode = $this->argument('code');

        // MODO 1: Consultar estatus fiscal (--status=ID_PERSONALIZADO)
        if ($statusId = $this->option('status')) {
            $response = $serdimpre->getInvoiceStatus($statusId);

            return $this->printResponse($response);
        }

        if ($this->option('payment-id') !== null) {
            try {
                return $this->testWisproPayment($serdimpre);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $this->error(
                    'Falló la conexión. Si solicitaste el envío, consulta el estado con '
                    . 'el wispro_id del pago antes de volver a intentarlo.'
                );

                return self::FAILURE;
            } catch (\DomainException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        // MODO 2: Enviar factura de prueba (--invoice)
        if ($this->option('invoice')) {
            $customId = $this->option('custom-id') ?? 'TEST-CHNET-' . now()->format('YmdHis');

            $response = $serdimpre->createInvoice(
                customId: $customId,
                clientCode: $clientCode,
                items: [
                    [
                        'CodigoArticulo' => '0001',
                        'Cantidad'       => 1,
                        'Precio'         => 19655.50,
                        'TasaImpuesto'   => 16,
                        'EsExento'       => false,
                    ],
                ],
                paymentMethod: 'P05',
                paymentReference: '34145',
                observations: 'Pago #34145 - Mensualidad Nov 2026'
            );

            return $this->printResponse($response);
        }

        // MODO 3 (Por defecto): Consultar cliente
        $response = $serdimpre->getClientByCode($clientCode);

        return $this->printResponse($response);
    }

    private function printResponse(array $response): int
    {
        $this->line(json_encode(
            $response,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
        ));

        return ($response['success'] ?? false) ? self::SUCCESS : self::FAILURE;
    }

    private function testWisproPayment(SerdimpreService $serdimpre): int
    {
        $payment = PaymentWispro::query()
            ->with('invoiceLinks.invoice.items')
            ->find($this->option('payment-id'));

        if (!$payment) {
            throw new \DomainException('No se encontró el pago local indicado.');
        }

        $customId = (string) $payment->wispro_id;
        $clientId = trim((string) $payment->custom_client_id);

        if (!Str::isUuid($customId) || !preg_match('/^\d{1,6}$/D', $clientId)) {
            throw new \DomainException('Revisa el wispro_id del pago y el código del cliente.');
        }

        if ($payment->state !== 'success' || $payment->transaction_kind !== 'Pago Online') {
            throw new \DomainException('Esta prueba con P09 requiere un Pago Online exitoso.');
        }

        if (!is_numeric($payment->credit_amount) || (float) $payment->credit_amount !== 0.0
            || $payment->invoiceLinks->count() !== 1) {
            throw new \DomainException('Esta prueba requiere una sola factura y crédito igual a cero.');
        }

        $link = $payment->invoiceLinks->first();
        $invoice = $link->invoice;

        if (!$invoice || $invoice->items->isEmpty()) {
            throw new \DomainException('El vínculo no tiene una factura con artículos.');
        }

        if (!is_numeric($payment->amount) || !is_numeric($link->amount)) {
            throw new \DomainException('Falta el monto del pago o el monto aplicado.');
        }

        $paymentCents = (int) round($payment->amount * 100);
        $appliedCents = (int) round($link->amount * 100);

        if ($paymentCents <= 0 || $appliedCents !== $paymentCents) {
            throw new \DomainException('El monto aplicado debe coincidir con el pago completo.');
        }

        $reference = trim((string) $payment->transaction_code);

        if ($reference === '') {
            if (!preg_match('/^Referencia\s+(\d+)$/iD', trim((string) $payment->comment), $match)) {
                throw new \DomainException('No se pudo identificar la referencia bancaria del pago.');
            }

            $reference = $match[1]; // Conserva ceros iniciales.
        }

        if (empty($payment->payment_date)) {
            throw new \DomainException('El pago no tiene fecha.');
        }

        $bcvData = BncHelper::getBcvRatesCached();
        $rate = $bcvData['Rate'] ?? null;

        if (!is_numeric($rate) || !is_finite((float) $rate) || (float) $rate <= 0) {
            throw new \DomainException('El helper BCV no devolvió una tasa válida.');
        }

        $rate = (float) $rate;
        $items = [];
        $invoiceCents = 0;

        foreach ($invoice->items as $item) {
            $code = trim((string) $item->product_code);

            if ($code === '' || (float) $item->quantity !== 1.0) {
                throw new \DomainException('Esta prueba requiere código y cantidad 1 en cada artículo.');
            }

            foreach (['net_amount', 'tax_amount', 'gross_amount'] as $field) {
                if (!is_numeric($item->{$field})) {
                    throw new \DomainException("El artículo {$code} tiene {$field} vacío o inválido.");
                }
            }

            $netCents = (int) round($item->net_amount * 100);
            $taxCents = (int) round($item->tax_amount * 100);
            $grossCents = (int) round($item->gross_amount * 100);

            if ($netCents <= 0 || $netCents + $taxCents !== $grossCents
                || (int) round($netCents * 0.16) !== $taxCents) {
                throw new \DomainException("Los importes del artículo {$code} no cuadran con IVA del 16 %.");
            }

            // Wispro ya redondeó el neto en USD. Partimos del bruto cobrado
            // y calculamos el precio antes del IVA en la moneda de destino.
            $grossBs = ($grossCents / 100) * $rate;

            $items[] = [
                'CodigoArticulo' => $code,
                'Cantidad'       => 1,
                'Precio'         => round($grossBs / 1.16, 2),
                'TasaImpuesto'   => 16,
                'EsExento'       => false,
            ];

            $invoiceCents += $grossCents;
        }

        if ($invoiceCents !== $appliedCents) {
            throw new \DomainException('La suma de los artículos no coincide con lo aplicado a la factura.');
        }

        $expectedTotalCents = (int) round($paymentCents * $rate);
        $preview = !$this->option('invoice');

        $this->line(sprintf(
            '%s | Pago %s | Factura %s | USD %.2f | BCV %s | Esperado Bs %.2f',
            $preview ? 'VISTA PREVIA' : 'ENVÍO',
            $payment->public_id,
            $link->invoice_number,
            $paymentCents / 100,
            $rate,
            $expectedTotalCents / 100
        ));

        $response = $serdimpre->createInvoice(
            customId: $customId,
            clientCode: str_pad($clientId, 6, '0', STR_PAD_LEFT),
            items: $items,
            paymentMethod: 'P09',
            paymentReference: $reference,
            observations: "Pago Wispro #{$payment->public_id} - Factura {$link->invoice_number}",
            paymentDate: Carbon::parse($payment->payment_date)->format('Y-m-d\TH:i:s'),
            expectedTotalCents: $expectedTotalCents,
            preview: $preview
        );

        return $this->printResponse($response);
    }
}


/*
use App\Jobs\RegisterSerdimpreJob;
use App\Models\Payment;

// Seleccionar solamente pagos pendientes.
Payment::query()
    ->where('wispro_registered', true)
    ->where('registered_serdimpre', false)
    ->where('serdimpre_status', 'pending')
    ->whereNotNull('wispro_id')
    ->chunkById(100, function ($payments) {
        foreach ($payments as $payment) {
            // Enviar cada pago a la cola.
            RegisterSerdimpreJob::dispatch($payment->id);
        }
    });

    */