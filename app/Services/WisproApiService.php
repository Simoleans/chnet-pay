<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;

/**
 * Servicio para consumir la API de Wispro
 *
 * Este servicio maneja la comunicación con la API de Wispro incluyendo:
 * - Autenticación automática con API key
 * - Paginación con parámetros ?page=x&per_page=y
 * - Manejo de errores y logging
 * - Métodos genéricos para CRUD
 *
 */
class WisproApiService
{
    private $baseUrl;
    private $apiKey;

    public function __construct()
    {
        $this->baseUrl = 'https://www.cloud.wispro.co/api/v1';
        $this->apiKey = '6ac95e82-de47-4e52-8121-b264d909d8fa';
    }

    /**
     * Configurar headers básicos para las peticiones
     */
    private function getHeaders()
    {
        return [
            'Accept' => 'application/json',
            'Authorization' => $this->apiKey,
        ];
    }

    /**
     * Construir parámetros de paginación validados
     *
     * @param int $page Número de página (mínimo 1)
     * @param int $perPage Registros por página (mínimo 1, máximo 100)
     * @return array Parámetros validados
     */
    private function buildPaginationParams($page = 1, $perPage = 20): array
    {
        return [
            'page' => max(1, (int)$page),
            'per_page' => max(1, min(100, (int)$perPage)),
        ];
    }

    /**
     * Obtener lista de clientes con paginación
     *
     * @param int $page Número de página (por defecto: 1)
     * @param int $perPage Registros por página (por defecto: 20)
     *
     * Ejemplo de uso:
     * - Página 1 con 20 registros: ?page=1&per_page=20
     * - Página 3 con 50 registros: ?page=3&per_page=50
     */
    public function getClients($page = 1, $perPage = 20)
    {
        try {
            // Construir parámetros de paginación validados
            $paginationParams = $this->buildPaginationParams($page, $perPage);

            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . '/clients', $paginationParams);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getClients: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener un cliente específico por ID
     */
    public function getClient($clientId)
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->connectTimeout(15)
                ->timeout(90)
                ->retry(3, 2000, function ($exception) {
                    return $exception instanceof ConnectionException;
                })
                ->get($this->baseUrl . '/clients/' . $clientId);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getClient: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener lista de planes con paginación
     *
     * @param int $page Número de página (por defecto: 1)
     * @param int $perPage Registros por página (por defecto: 20)
     *
     * Retorna la estructura completa de la API incluyendo meta y data
     */
    public function getPlans($page = 1, $perPage = 20)
    {
        try {
            // Construir parámetros de paginación validados
            $paginationParams = $this->buildPaginationParams($page, $perPage);

            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . '/plans', $paginationParams);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getPlans: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener clientes con filtros adicionales y paginación
     *
     * @param array $filters Filtros adicionales (custom_id_eq, search, zone, etc.)
     * @param int $page Número de página
     * @param int $perPage Registros por página
     *
     * Ejemplos de uso:
     * - Buscar por abonado: getClientsWithFilters(['custom_id_eq' => '12345'])
     * - Buscar por zona: getClientsWithFilters(['zone' => 'Centro'])
     * - Múltiples filtros: getClientsWithFilters(['custom_id_eq' => '12345', 'zone' => 'Centro'])
     */
    public function getClientsWithFilters($filters = [], $page = 1, $perPage = 20)
    {
        try {
            // Construir parámetros de paginación validados
            $paginationParams = $this->buildPaginationParams($page, $perPage);

            // Combinar filtros con paginación
            $params = array_merge($filters, $paginationParams);


            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . '/clients', $params);


            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getClientsWithFilters: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Método genérico para hacer peticiones GET con soporte de paginación automática
     *
     * @param string $endpoint Endpoint a consultar
     * @param array $params Parámetros adicionales
     *
     * Nota: Los parámetros de paginación se deben incluir en $params:
     * - page: número de página
     * - per_page: registros por página
     */
    public function get($endpoint, $params = [])
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . $endpoint, $params);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::get: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Método genérico para hacer peticiones POST
     */
    public function post($endpoint, $data = [])
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->post($this->baseUrl . $endpoint, $data);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::post: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Actualizar cliente en Wispro
     *
     * @param string $clientId ID del cliente en Wispro
     * @param array $data Datos a actualizar (name, email, street, phone, etc.)
     *
     * Endpoint: PUT /clients/{client_id}?name=valor&email=valor&street=valor
     */
    public function updateClient($clientId, $data = [])
    {
        try {
            // Construir URL con query parameters
            $endpoint = '/clients/' . $clientId;

            $response = Http::withHeaders($this->getHeaders())
                ->put($this->baseUrl . $endpoint, $data);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::updateClient: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Método genérico para hacer peticiones PUT
     */
    public function put($endpoint, $data = [])
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->put($this->baseUrl . $endpoint, $data);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::put: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Método genérico para hacer peticiones DELETE
     */
    public function delete($endpoint)
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->delete($this->baseUrl . $endpoint);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => $response->json()['message'] ?? 'Error desconocido'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::delete: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener contratos de un cliente
     *
     * @param string $clientId ID del cliente en Wispro
     * @return array
     */
    public function getClientContracts($clientId)
    {
        try {
            $endpoint = '/contracts';
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . $endpoint, [
                    'client_id_eq' => $clientId
                ]);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status()
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getClientContracts: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener un plan específico por su ID
     *
     * @param string $planId ID del plan en Wispro
     * @return array
     */
    public function getPlanById($planId)
    {
        try {
            $endpoint = '/plans/' . $planId;
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . $endpoint);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status()
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getPlanById: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener contratos filtrados por estado
     *
     * @param string $state Estado del contrato (enabled, disabled, degraded, alerted)
     * @param int $page Número de página
     * @param int $perPage Registros por página
     * @return array
     */
    public function getContractsByState($state, $page = 1, $perPage = 20)
    {
        try {
            $params = $this->buildPaginationParams($page, $perPage);
            $params['state_eq'] = $state;

            $endpoint = '/contracts';
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . $endpoint, $params);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status()
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getContractsByState: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener facturas de un cliente por su código personalizado (custom_id)
     *
     * @param string $customId Código del cliente (custom_id)
     * @param int $page Número de página
     * @param int $perPage Registros por página
     * @return array
     */
    public function getInvoicesByCustomId($customId, $page = 1, $perPage = 20)
    {
        try {
            $params = $this->buildPaginationParams($page, $perPage);
            $params['client_custom_id_eq'] = $customId;
            $params['state_eq'] = 'pending';

            $endpoint = '/invoicing/invoices';
            $response = Http::withHeaders($this->getHeaders())
                ->get($this->baseUrl . $endpoint, $params);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status()
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::getInvoicesByCustomId: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Registrar un pago en Wispro
     *
     * @param array $invoiceIds Array de IDs de facturas (UUIDs) a las que se aplica el pago
     * @param string $clientId ID del cliente en Wispro (UUID)
     * @param string $paymentDate Fecha del pago en formato ISO8601 (ej: 2025-01-15T10:30:00+00:00)
     * @param float $amountInUSD Monto del pago en USD
     * @param string $comment Comentario del pago
     * @return array
     */
    public function registerPayment(array $invoiceIds, string $clientId, string $paymentDate, float $amountInUSD, string $comment = '') : array
    {
        try {
            $endpoint = '/invoicing/payments';

            $data = [
                'invoice_ids' => $invoiceIds,
                'client_id' => $clientId,
                'payment_date' => $paymentDate,
                'amount' => $amountInUSD,
                'comment' => $comment,
                'transaction_kind_id' => '7b320226-e70b-4ec9-93ed-c736224df3bc',
            ];

            $response = Http::withHeaders($this->getHeaders())
                ->connectTimeout(5)
                ->timeout(20)
                ->retry(2, 1500)
                ->post($this->baseUrl . $endpoint, $data);

            $body = $response->json();

            Log::info('REGISTER PAYMENT wispro: Respuesta recibida', ['response' => $body]);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $body
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'message' => data_get($body, 'message') ?? data_get($body, 'error') ?? 'Error desconocido (cuerpo vacío)'
            ];

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::registerPayment: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    public function registerPaymentSafe(array $invoiceIds, string $clientId, float $amountInUSD, string $reference, Payment $payment): bool
    {
        try {
            $response = $this->registerPayment($invoiceIds, $clientId, now()->format('c'), $amountInUSD, $reference);

            if($response['success']) {
                $payment->update(['wispro_registered' => true]);
                return true;
            }

            $payment->update(['wispro_registered' => false]);

            return false;

        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::registerPaymentSafe: ' . $e->getMessage());
            $payment->update(['wispro_registered' => false]);
            return false;
        }
    }

    /**
     * Activar un contrato en Wispro
     * https://www.cloud.wispro.co/api/v1/contracts/{contract_id}?state=enabled
     * @param string $contractId ID del contrato en Wispro
     * @return array
     */
    public function activateContract($contractId)
    {
        try {
            $endpoint = '/contracts/' . $contractId . '?state=enabled';
            $response = Http::withHeaders($this->getHeaders())
                ->put($this->baseUrl . $endpoint);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => 'Contrato activado exitosamente'
                ];
            }

            return [
                'success' => false,
                'message' => 'Error al activar el contrato'
            ];

        }catch (\Exception $e) {
            Log::error('Error en WisproApiService::activateContract: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    
    /**
     * Obtiene un pago desde Wispro utilizando su UUID.
     *
     * No depende de PaymentWispro ni de la sincronización local.
     */
    public function getPaymentById(string $paymentId): array
    {
        try {
            $endpoint = '/invoicing/payments/' . $paymentId;

            $response = Http::withHeaders($this->getHeaders())
                ->connectTimeout(15)
                ->timeout(90)
                ->retry(3, 2000, function ($exception) {
                    return $exception instanceof ConnectionException;
                })
                ->get($this->baseUrl . $endpoint);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json(),
                ];
            }

            Log::warning('Wispro: error al consultar pago', [
                'payment_id' => $paymentId,
                'status' => $response->status(),
            ]);

            return [
                'success' => false,
                'error' => 'Error HTTP ' . $response->status(),
                'data' => null,
            ];
        } catch (\Exception $exception) {
            Log::error('Wispro: error de conexión al consultar pago', [
                'payment_id' => $paymentId,
                'message' => $exception->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $exception->getMessage(),
                'data' => null,
            ];
        }
    }


    public function getPayments(
        $from = null,
        $page = 1,
        $perPage = 10,
        $to = null
    ) {
        try {
            $params = $this->buildPaginationParams($page, $perPage);

            $from = $from
                ? Carbon::parse($from)->startOfDay()
                : Carbon::create(now()->year, 7, 1)->startOfDay();

                
            $params['created_at_after'] = $from->toIso8601String();

            if ($to) {
                $params['created_at_before'] = Carbon::parse($to)->endOfDay()->toIso8601String();
            }

            $endpoint = '/invoicing/payments';

            $response = Http::withHeaders($this->getHeaders())
                ->connectTimeout(15)
                ->timeout(90)
                ->retry(3, 2000, function ($exception) {
                    return $exception instanceof ConnectionException;
                })
                ->get($this->baseUrl . $endpoint, $params);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status()
            ];

        } catch (\Exception $e) {

            Log::error(
                'Error en WisproApiService::getPayments: ' . $e->getMessage()
            );

            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage()
            ];
        }
    }

    public function getInvoiceById($invoiceId)
    {
        try {

            $endpoint = '/invoicing/invoices/' . $invoiceId;

            $response = Http::withHeaders($this->getHeaders())
                ->connectTimeout(15)
                ->timeout(90)
                ->retry(3, 2000, function ($exception) {
                    return $exception instanceof ConnectionException;
                })
                ->get($this->baseUrl . $endpoint);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json()
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
                'data' => null
            ];

        } catch (\Exception $e) {

            Log::error(
                'Error en WisproApiService::getInvoiceById: ' . $e->getMessage()
            );

            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage(),
                'data' => null
            ];
        }
    }

    public function downloadInvoicePdf($invoiceId)
    {
        try {
            $endpoint = '/invoicing/invoices/' . $invoiceId . '/download_pdf';

            $response = Http::withHeaders([
                'Accept' => 'application/pdf',
                'Authorization' => $this->apiKey,
            ])
                ->timeout(30)
                ->get($this->baseUrl . $endpoint);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'body' => $response->body(),
                    'content_type' => $response->header('Content-Type') ?: 'application/pdf',
                ];
            }

            return [
                'success' => false,
                'error' => 'Error en la respuesta de la API: ' . $response->status(),
            ];
        } catch (\Exception $e) {
            Log::error('Error en WisproApiService::downloadInvoicePdf: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => 'Error de conexión con la API',
                'message' => $e->getMessage(),
            ];
        }
    }

    public function getPaymentsWithInvoices($from)
    {
        $payments = $this->getPayments($from);
        $invoiceData = [];
        foreach ($payments['data']['data'] as $payment) {
            $invoice = $this->getInvoiceById($payment['payment_transactions'][0]['invoice_id']);
            $invoiceData[] = $invoice['data']['data'];
        }
        return $invoiceData;
    }

}
