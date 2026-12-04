<?php

namespace App\Services\Serdimpre;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SerdimpreService
{
    // Endpoints del gateway de Lesys
    private const CLIENT_BY_CODE           = '/api/lesys/cliente/por_codigo';
    private const CLIENT_BY_IDENTIFICATION = '/api/lesys/cliente/por_identificacion';
    private const PENDING_DOCUMENT         = '/api/lesys/documento_pendiente';
    private const DOCUMENT_STATUS          = '/api/lesys/documento_fiscal/estado_por_id_personalizado';

    /**
     * Consulta si un cliente existe en Lesys mediante su código.
     */
    public function getClientByCode(string $code): array
    {
        $response = $this->client()->get(self::CLIENT_BY_CODE, [
            'codigo' => $code,
        ]);

        $data = $response->json() ?? [];

        Log::channel('serdimpre')->info('Consulta de cliente por codigo', [
            'codigo'      => $code,
            'http_status' => $response->status(),
            'success'     => $data['success'] ?? false,
        ]);

        return $data;
    }

    /**
     * Consulta un cliente en Lesys mediante su número de identificación (solo dígitos).
     */
    public function getClientByIdentification(string $identification): array
    {
        $response = $this->client()->get(self::CLIENT_BY_IDENTIFICATION, [
            'identificacion' => $identification,
        ]);

        $data = $response->json() ?? [];

        Log::channel('serdimpre')->info('Consulta de cliente por identificacion', [
            'identificacion' => $identification,
            'http_status'    => $response->status(),
            'success'        => $data['success'] ?? false,
            'codigo_cliente' => data_get($data, 'value.CodigoCliente'),
            'errors'         => $data['errors'] ?? [],
        ]);

        return $data;
    }

    /**
     * Crea y encola una factura de contado en BS para enviarla a la imprenta fiscal.
     *
     * @param string      $customId         ID único de la factura en CHNET (evita duplicados)
     * @param string      $clientCode       Código del cliente en Lesys (ej. "000001")
     * @param array       $items            Arreglo de artículos de la factura
     * @param string      $paymentMethod    Código del método de pago en Lesys (ej. "P05", "P08")
     * @param string      $paymentReference Número de referencia del pago
     * @param string|null $observations     Texto opcional que se imprime en la factura
     */
    public function createInvoice(
        string $customId,
        string $clientCode,
        array $items,
        string $paymentMethod,
        string $paymentReference,
        ?string $observations = null,
        ?string $paymentDate = null,
        ?int $expectedTotalCents = null,
        bool $preview = false
    ): array {
        $articulos = [];
        $bases     = [];
        $totalBase = 0.0;
        $totalTax  = 0.0;

        // 1. Recorre los artículos para armar el detalle y sumar las bases imponibles
        foreach ($items as $item) {
            $qty      = (float) ($item['Cantidad'] ?? 1);
            $price    = round((float) $item['Precio'], 2);
            $isExempt = (bool) ($item['EsExento'] ?? false);
            $rate     = $isExempt ? 0 : (float) ($item['TasaImpuesto'] ?? 16);

            $lineBase = round($qty * $price, 2);
            $lineTax  = $isExempt ? 0.0 : round($lineBase * ($rate / 100), 2);

            $articulos[] = [
                'CodigoArticulo'      => (string) $item['CodigoArticulo'],
                'Cantidad'            => $qty,
                'Precio'              => $price,
                'PorcentajeDescuento' => 0,
                'PrecioDescuento'     => 0,
                'TasaImpuesto'        => $rate,
                'EsExento'            => $isExempt,
            ];

            // Agrupa los montos por tasa de impuesto (0% exento o 16% gravado)
            // El gateway exige que BasesImponibles cuadre matemáticamente con Articulos
            $bases[$rate]['Base']         = round(($bases[$rate]['Base'] ?? 0) + $lineBase, 2);
            $bases[$rate]['TasaImpuesto'] = $rate;
            $bases[$rate]['Impuesto']     = round(($bases[$rate]['Impuesto'] ?? 0) + $lineTax, 2);
            $bases[$rate]['Total']        = round(($bases[$rate]['Total'] ?? 0) + $lineBase + $lineTax, 2);

            $totalBase = round($totalBase + $lineBase, 2);
            $totalTax  = round($totalTax + $lineTax, 2);
        }

        $totalDocument = round($totalBase + $totalTax, 2);

        // 2. Arma el payload con los valores por defecto de CHNET (BS, contado, Matriz, serie 0)
        $payload = [
            'IdPersonalizado'            => $customId,
            'CodigoMoneda'               => 'BS',
            'TipoDocumento'              => 1,       // 1 = Factura
            'Serie'                      => '0',
            'Sucursal'                   => 'Matriz',
            'CodigoCliente'              => $clientCode,
            'EsCredito'                  => false,   // false = Contado (al llevar pago en BS se encola directo)
            'Observaciones'              => $observations,
            'MostrarObservacion'         => !empty($observations),
            'TotalDocumentoConImpuestos' => $totalDocument,
            'ResumenFactura'             => [
                'Articulos'           => $articulos,
                'BasesImponibles'     => array_values($bases),
                'TotalBase'           => $totalBase,
                'TotalImpuesto'       => $totalTax,
                'PorcentajeDescuento' => 0,
                'PrecioDescuento'     => 0,
                'TotalDocumento'      => $totalDocument,
            ],
            'Pagos' => [
                [
                    'Id'            => 1,
                    'MetodoPago'    => $paymentMethod,
                    'MontoEnBs'     => $totalDocument,
                    'MontoEnMoneda' => $totalDocument,
                    'Moneda'        => 'BS',
                    'Referencia'    => $paymentReference,
                    'FechaPago'   => $paymentDate ?? now()->format('Y-m-d\TH:i:s'),
                ],
            ],
            'AplicarRetencionIVA'  => false,
            'AplicarRetencionISLR' => false,
        ];

        $actualTotalCents = (int) round($totalDocument * 100);

        Log::channel('serdimpre')->info('Payload de factura Serdimpre', [
            'modo' => $preview ? 'vista_previa' : 'solicitud_de_envio',
            'id_personalizado' => $customId,
            'total_esperado_centimos' => $expectedTotalCents,
            'total_calculado_centimos' => $actualTotalCents,
            'payload' => $payload,
        ]);

        if ($expectedTotalCents !== null && $actualTotalCents !== $expectedTotalCents) {
            throw new \DomainException(sprintf(
                'El pago convertido da %.2f Bs y el detalle con IVA da %.2f Bs. Revisa el redondeo. No se envió la factura.',
                $expectedTotalCents / 100,
                $totalDocument
            ));
        }

        if ($preview) {
            return ['success' => true, 'preview' => true, 'payload' => $payload];
        }

        // 3. Envía la factura al gateway
        $response = $this->client()->post(self::PENDING_DOCUMENT, $payload);
        $data     = $response->json() ?? [];

        Log::channel('serdimpre')->info('Creacion de factura', [
            'id_personalizado' => $customId,
            'http_status'      => $response->status(),
            'success'          => $data['success'] ?? false,
            'errors'           => $data['errors'] ?? [],
        ]);

        return $data;
    }

    /**
     * Consulta en qué etapa está la factura dentro del proceso fiscal:
     * Etapa 1: Pendiente | Etapa 2: En cola | Etapa 3: Fallido | Etapa 4: Facturado (trae NumeroControl)
     */
    public function getInvoiceStatus(string $customId): array
    {
        $response = $this->client()->get(self::DOCUMENT_STATUS, [
            'id_personalizado' => $customId,
        ]);

        $data = $response->json() ?? [];

        Log::channel('serdimpre')->info('Consulta de estatus de factura', [
            'id_personalizado' => $customId,
            'http_status'      => $response->status(),
            'etapa'            => $data['value']['Etapa'] ?? null,
        ]);

        return $data;
    }

    /**
     * Configura el cliente HTTP base con la URL y el header X-Third-Party-Key.
     */
    private function client()
    {
        return Http::baseUrl(config('app.serdimpre.base_url'))
            ->withHeaders(['X-Third-Party-Key' => config('app.serdimpre.api_key')])
            ->acceptJson()
            ->timeout(30);
    }
}