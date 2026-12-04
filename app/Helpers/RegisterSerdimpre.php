<?php

namespace App\Helpers;

use App\Models\PaymentWispro;
use App\Services\Serdimpre\SerdimpreService;
use Carbon\Carbon;
use DomainException;

class RegisterSerdimpre
{
    private const TAX_RATE = 16;
    private const PAYMENT_METHOD = 'P09';
    private const EXPECTED_STATE = 'success';
    private const EXPECTED_KIND = 'Pago Online';

    public function __construct(
        private readonly SerdimpreService $serdimpre
    ) {
    }

    /**
     * Registra un pago de Wispro en Serdimpre usando el modelo local sincronizado.
     */
    public function register(
        PaymentWispro $payment,
        bool $preview = false
    ): array {
        if ($payment->invoiceLinks->count() !== 1) {
            throw new DomainException(
                'El pago tiene varias facturas o ninguna asociada.'
            );
        }

        $link = $payment->invoiceLinks->first();
        $invoice = $link->invoice;

        if (!$invoice || $invoice->items->isEmpty()) {
            throw new DomainException(
                'La factura no tiene artículos.'
            );
        }

        $items = $invoice->items->map(static fn ($item): array => [
            'product_code' => $item->product_code,
            'quantity'     => $item->quantity,
            'net_amount'   => $item->net_amount,
            'tax_amount'   => $item->tax_amount,
            'gross_amount' => $item->gross_amount,
        ])->all();

        return $this->processInvoice([
            'wispro_id'        => (string) $payment->wispro_id,
            'public_id'        => (string) $payment->public_id,
            'state'            => (string) $payment->state,
            'transaction_kind' => (string) $payment->transaction_kind,
            'amount'           => $payment->amount,
            'credit_amount'    => $payment->credit_amount,
            'applied_amount'   => $link->amount,
            'invoice_number'   => (string) ($link->invoice_number ?? $invoice->invoice_number ?? ''),
            'client_code'      => $this->formatClientCode((string) $payment->custom_client_id),
            'transaction_code' => (string) $payment->transaction_code,
            'comment'          => (string) $payment->comment,
            'payment_date'     => $payment->payment_date,
            'items'            => $items,
        ], $preview);
    }

    /**
     * Registra un pago en Serdimpre usando los datos obtenidos directamente
     * desde la API de Wispro y el CodigoCliente confirmado por Serdimpre.
     */
    public function registerFromWisproApi(
        array $paymentData,
        array $invoiceData,
        string $serdimpreClientCode,
        bool $preview = false
    ): array {
        $transactions = $paymentData['payment_transactions'] ?? [];

        if (!is_array($transactions) || count($transactions) !== 1) {
            throw new DomainException(
                'El pago tiene varias facturas o ninguna asociada.'
            );
        }

        $transaction = $transactions[0];
        $rawItems = $invoiceData['items'] ?? [];

        if (!is_array($rawItems) || empty($rawItems)) {
            throw new DomainException(
                'La factura no tiene artículos.'
            );
        }

        $clientCode = trim($serdimpreClientCode);

        if ($clientCode === '') {
            throw new DomainException(
                'El código de cliente devuelto por Serdimpre está vacío.'
            );
        }

        return $this->processInvoice([
            'wispro_id'        => (string) ($paymentData['id'] ?? ''),
            'public_id'        => (string) ($paymentData['public_id'] ?? ''),
            'state'            => (string) ($paymentData['state'] ?? ''),
            'transaction_kind' => (string) ($paymentData['transaction_kind'] ?? ''),
            'amount'           => $paymentData['amount'] ?? null,
            'credit_amount'    => $paymentData['credit_amount'] ?? 0,
            'applied_amount'   => $transaction['amount'] ?? null,
            'invoice_number'   => (string) ($transaction['invoice_number'] ?? $invoiceData['invoice_number'] ?? ''),
            'client_code'      => $clientCode,
            'transaction_code' => (string) ($paymentData['transaction_code'] ?? ''),
            'comment'          => (string) ($paymentData['comment'] ?? ''),
            'payment_date'     => $paymentData['payment_date'] ?? null,
            'items'            => $rawItems,
        ], $preview);
    }

    /**
     * Valida las reglas fiscales, convierte los montos a Bs y envía a Serdimpre.
     */
    private function processInvoice(array $data, bool $preview): array
    {
        if (
            $data['state'] !== self::EXPECTED_STATE ||
            $data['transaction_kind'] !== self::EXPECTED_KIND
        ) {
            throw new DomainException(
                'El pago no es un Pago Online exitoso.'
            );
        }

        if ((float) $data['credit_amount'] !== 0.0) {
            throw new DomainException(
                'El pago tiene crédito asociado.'
            );
        }

        if (!is_numeric($data['amount']) || !is_numeric($data['applied_amount'])) {
            throw new DomainException(
                'Falta el monto del pago o el monto aplicado a la factura.'
            );
        }

        if (empty($data['wispro_id'])) {
            throw new DomainException(
                'El pago no tiene identificador de Wispro.'
            );
        }

        if (empty($data['payment_date'])) {
            throw new DomainException(
                'El pago no tiene fecha.'
            );
        }

        $rate = $this->getBcvRate();
        ['items' => $items, 'invoice_cents' => $invoiceCents] = $this->buildSerdimpreItems(
            $data['items'],
            $rate
        );

        // El total de artículos debe coincidir exactamente con el pago aplicado.
        $paymentCents = (int) round((float) $data['amount'] * 100);
        $appliedCents = (int) round((float) $data['applied_amount'] * 100);

        if (
            $paymentCents <= 0 ||
            $invoiceCents !== $appliedCents ||
            $appliedCents !== $paymentCents
        ) {
            throw new DomainException(
                'Los artículos no coinciden con el pago.'
            );
        }

        $clientCode = $data['client_code'];
        $reference = $this->extractReference($data['transaction_code'], $data['comment']);
        $expectedTotalCents = (int) round($paymentCents * $rate);

        $observations = sprintf(
            'Pago Wispro #%s - Factura %s',
            $data['public_id'],
            $data['invoice_number']
        );

        return $this->serdimpre->createInvoice(
            customId: $data['wispro_id'],
            clientCode: $clientCode,
            items: $items,
            paymentMethod: self::PAYMENT_METHOD,
            paymentReference: $reference,
            observations: $observations,
            paymentDate: Carbon::parse($data['payment_date'])->format('Y-m-d\TH:i:s'),
            expectedTotalCents: $expectedTotalCents,
            preview: $preview
        );
    }

    private function getBcvRate(): float
    {
        $rate = (float) (BncHelper::getBcvRatesCached()['Rate'] ?? 0);

        if ($rate <= 0) {
            throw new DomainException(
                'No se pudo obtener la tasa BCV.'
            );
        }

        return $rate;
    }

    /**
     * Valida los importes en USD de cada artículo y los convierte a Bs sin IVA.
     */
    private function buildSerdimpreItems(array $rawItems, float $rate): array
    {
        $items = [];
        $invoiceCents = 0;

        foreach ($rawItems as $item) {
            $code = trim((string) ($item['product_code'] ?? ''));

            if ($code === '') {
                throw new DomainException(
                    'La factura contiene un artículo sin código.'
                );
            }

            if ((float) ($item['quantity'] ?? 0) !== 1.0) {
                throw new DomainException(
                    "El artículo {$code} tiene cantidad distinta de 1."
                );
            }

            if (
                !is_numeric($item['net_amount'] ?? null) ||
                !is_numeric($item['tax_amount'] ?? null) ||
                !is_numeric($item['gross_amount'] ?? null)
            ) {
                throw new DomainException(
                    "El artículo {$code} tiene importes inválidos."
                );
            }

            $netCents = (int) round((float) $item['net_amount'] * 100);
            $taxCents = (int) round((float) $item['tax_amount'] * 100);
            $grossCents = (int) round((float) $item['gross_amount'] * 100);

            if (
                $netCents <= 0 ||
                $netCents + $taxCents !== $grossCents ||
                (int) round($netCents * (self::TAX_RATE / 100)) !== $taxCents
            ) {
                throw new DomainException(
                    "Los importes del artículo {$code} no cuadran."
                );
            }

            // Wispro almacena los importes en USD; convertimos el bruto a Bs
            // y retiramos el IVA para obtener la base imponible.
            $grossBs = ($grossCents / 100) * $rate;

            $items[] = [
                'CodigoArticulo' => $code,
                'Cantidad'       => 1,
                'Precio'         => round($grossBs / (1 + (self::TAX_RATE / 100)), 2),
                'TasaImpuesto'   => self::TAX_RATE,
                'EsExento'       => false,
            ];

            $invoiceCents += $grossCents;
        }

        return [
            'items'         => $items,
            'invoice_cents' => $invoiceCents,
        ];
    }

    private function formatClientCode(string $rawClientId): string
    {
        $clientCode = str_pad(trim($rawClientId), 6, '0', STR_PAD_LEFT);

        if (!preg_match('/^\d{6}$/D', $clientCode)) {
            throw new DomainException(
                'El código del cliente es inválido.'
            );
        }

        return $clientCode;
    }

    private function extractReference(string $transactionCode, string $comment): string
    {
        $reference = trim($transactionCode);

        // Si Wispro no tiene transaction_code, buscamos la referencia en el comentario.
        if ($reference === '') {
            preg_match('/^Referencia\s+(\d+)$/iD', trim($comment), $matches);
            $reference = $matches[1] ?? '';
        }

        if ($reference === '') {
            throw new DomainException(
                'El pago no tiene referencia bancaria.'
            );
        }

        return $reference;
    }
}
