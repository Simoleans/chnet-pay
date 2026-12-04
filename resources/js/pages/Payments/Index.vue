<template>
    <AppLayout>
        <Head title="Pagos" />
        <div class="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
            <div class="flex justify-between flex-col md:lg:flex-row">
                <h1 class="text-2xl font-semibold">Pagos</h1>
            </div>

            <div class="flex flex-col gap-4 mb-2 md:flex-row md:justify-between md:items-end">
                <div class="flex flex-col sm:flex-row flex-wrap gap-3 items-stretch sm:items-end">
                    <div class="flex flex-col">
                        <label class="text-xs text-muted-foreground mb-1">Buscar</label>
                        <input
                            v-model="search"
                            @input="submit"
                            type="text"
                            placeholder="Referencia o código..."
                            class="p-2 border rounded-md dark:text-black text-sm w-full sm:w-64"
                        />
                    </div>
                    <div class="flex flex-col">
                        <label class="text-xs text-muted-foreground mb-1">Desde</label>
                        <input
                            v-model="dateFrom"
                            @change="submit"
                            type="date"
                            class="p-2 border rounded-md dark:text-black text-sm"
                        />
                    </div>
                    <div class="flex flex-col">
                        <label class="text-xs text-muted-foreground mb-1">Hasta</label>
                        <input
                            v-model="dateTo"
                            @change="submit"
                            type="date"
                            class="p-2 border rounded-md dark:text-black text-sm"
                        />
                    </div>
                    <div class="flex flex-col">
                        <label class="text-xs text-muted-foreground mb-1">Wispro</label>
                        <select
                            v-model="wisproRegistered"
                            @change="submit"
                            class="p-2 border rounded-md dark:text-black text-sm"
                        >
                            <option value="">Todos</option>
                            <option value="1">Verificado</option>
                            <option value="0">Sin verificar</option>
                        </select>
                    </div>
                    <Button variant="outline" @click="restoreFilters">
                        Restaurar Filtros
                    </Button>
                    <Button @click="exportExcel">
                        Exportar Excel
                    </Button>
                </div>
            </div>

            <!-- Tabla responsive -->
            <div class="w-full overflow-auto rounded-xl border bg-background shadow-sm">
                <table class="min-w-max w-full text-sm text-left border-collapse">
                    <thead class="border-b bg-muted">
                        <tr>
                            <th
                                v-for="column in columns"
                                :key="column.key"
                                class="px-4 py-2 text-muted-foreground text-sm font-medium whitespace-nowrap"
                            >
                                {{ column.label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(item, i) in data"
                            :key="i"
                            class="border-b transition-colors hover:bg-muted/50"
                        >
                            <td v-for="column in columns" :key="column.key" class="px-4 py-3 whitespace-nowrap">
                                <template v-if="column.key === 'actions'">
                                    <div class="flex gap-2">
                                        <button
                                            v-if="item.image_path"
                                            @click="viewReceipt(item)"
                                            class="px-3 py-1 bg-green-600 text-white rounded-md hover:bg-green-700 transition text-sm"
                                        >
                                            Ver Comprobante
                                        </button>
                                        <button
                                            v-if="canSendToSerdimpre(item)"
                                            @click="sendToSerdimpre(item)"
                                            :disabled="sendingSerdimpreId === item.id || queuedSerdimpreIds.includes(item.id)"
                                            class="px-3 py-1 bg-amber-600 text-white rounded-md hover:bg-amber-700 transition text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            {{
                                                sendingSerdimpreId === item.id
                                                    ? 'Enviando...'
                                                    : queuedSerdimpreIds.includes(item.id)
                                                        ? 'En proceso'
                                                        : item.serdimpre_status === 'review'
                                                            ? 'Reenviar a Serdimpre'
                                                            : 'Enviar a Serdimpre'
                                            }}
                                        </button>
                                        <button
                                            @click="viewPayment(item)"
                                            class="px-3 py-1 bg-blue-600 text-white rounded-md hover:bg-blue-700 transition text-sm"
                                        >
                                            Ver Detalles
                                        </button>
                                    </div>
                                </template>
                                <template v-else-if="column.key === 'amount'">
                                    <div class="flex flex-col">
                                        <span class="font-medium">${{ Number(item.amount).toFixed(2) }}</span>
                                        <span class="text-xs text-muted-foreground">
                                            Bs. {{ Number(item.amount_bs).toLocaleString('es-VE', { minimumFractionDigits: 2 }) }}
                                        </span>
                                    </div>
                                </template>
                                <template v-else-if="column.key === 'user_info'">
                                    <div class="flex flex-col">
                                        <span class="font-medium">{{ item.user_name }}</span>
                                        <span class="text-xs text-muted-foreground">{{ item.user_code }}</span>
                                    </div>
                                </template>
                                <template v-else-if="column.key === 'contact_info'">
                                    <div class="flex flex-col">
                                        <span class="text-sm">{{ item.id_number }}</span>
                                        <span class="text-xs text-muted-foreground">{{ item.phone }}</span>
                                    </div>
                                </template>
                                <template v-else-if="column.key === 'verification_status'">
                                    <div class="flex items-center gap-2">
                                        <div
                                            :class="[
                                                'w-2 h-2 rounded-full',
                                                item.verify_payments ? 'bg-green-500' : 'bg-red-500'
                                            ]"
                                        ></div>
                                        <span
                                            :class="[
                                                'text-xs font-medium',
                                                item.verify_payments ? 'text-green-600' : 'text-red-600'
                                            ]"
                                        >
                                            {{ item.verify_payments ? 'Verificado' : 'Sin verificar' }}
                                        </span>
                                    </div>
                                </template>
                                <template v-else-if="column.key === 'wispro_registered'">
                                    <div class="flex items-center gap-2">
                                        <div
                                            :class="[
                                                'w-2 h-2 rounded-full',
                                                item.wispro_registered ? 'bg-green-500' : 'bg-red-500'
                                            ]"
                                        ></div>
                                        <span
                                            :class="[
                                                'text-xs font-medium',
                                                item.wispro_registered ? 'text-green-600' : 'text-red-600'
                                            ]"
                                        >
                                            {{ item.wispro_registered ? 'Verificado' : 'Sin verificar' }}
                                        </span>
                                    </div>
                                </template>
                                <template v-else-if="column.key === 'serdimpre_status'">
                                    <div class="flex items-center gap-2">
                                        <div
                                            :class="[
                                                'w-2 h-2 rounded-full',
                                                getSerdimpreStatusMeta(item).dot
                                            ]"
                                        ></div>
                                        <span
                                            :class="[
                                                'text-xs font-medium',
                                                getSerdimpreStatusMeta(item).text
                                            ]"
                                        >
                                            {{ getSerdimpreStatusMeta(item).label }}
                                        </span>
                                    </div>
                                </template>
                                <template v-else>
                                    {{ getValue(item, column.key) }}
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Mensaje si no hay datos -->
            <div v-if="data && data.length === 0" class="text-center py-8 text-gray-500">
                No se encontraron pagos.
            </div>

            <!-- Paginación -->
            <div class="flex items-center justify-between px-4 py-3 bg-white border-t border-gray-200 sm:px-6">
                <div class="flex items-center justify-between flex-1 sm:justify-end">
                    <div class="flex items-center gap-2">
                        <span class="text-sm text-gray-700">
                            Mostrando
                            <span class="font-medium">{{ pagination.from }}</span>
                            a
                            <span class="font-medium">{{ pagination.to }}</span>
                            de
                            <span class="font-medium">{{ pagination.total }}</span>
                            resultados
                        </span>
                        <div class="flex gap-1">
                            <button
                                @click="previousPage"
                                :disabled="pagination.current_page === 1"
                                class="relative inline-flex items-center px-2 py-2 text-sm font-medium text-gray-500 bg-white border border-gray-300 rounded-md hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Anterior
                            </button>
                            <button
                                @click="nextPage"
                                :disabled="pagination.current_page === pagination.last_page"
                                class="relative inline-flex items-center px-2 py-2 text-sm font-medium text-gray-500 bg-white border border-gray-300 rounded-md hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Siguiente
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

                <!-- Modales -->
        <PaymentDetailsModal
            v-model:open="showPaymentDetailsModal"
            :payment="selectedPayment"
            @payment-updated="handlePaymentUpdate"
        />

        <PaymentReceiptModal
            v-model:open="showReceiptModal"
            :payment="selectedPayment"
        />
    </AppLayout>
</template>

<script setup lang="js">
import AppLayout from '@/layouts/AppLayout.vue'
import { Head, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import { Button } from '@/components/ui/button'
import PaymentDetailsModal from '@/components/PaymentDetailsModal.vue'
import PaymentReceiptModal from '@/components/PaymentReceiptModal.vue'

const props = defineProps({
    data: Array,
    filters: Object,
    pagination: Object,
})

const columns = [
    { key: 'reference', label: 'Referencia' },
    { key: 'user_info', label: 'Abonado' },
    { key: 'amount', label: 'Monto' },
    { key: 'payment_date', label: 'Fecha Pago' },
    { key: 'bank', label: 'Banco Emisor' },
    { key: 'contact_info', label: 'Contacto' },
    { key: 'verification_status', label: 'Verificación' },
    { key: 'wispro_registered', label: 'Verificado en Wispro' },
    { key: 'serdimpre_status', label: 'Serdimpre' },
    { key: 'created_at', label: 'Registrado' },
    { key: 'actions', label: 'Acciones' },
]

const search = ref(props.filters?.search || '')
const dateFrom = ref(props.filters?.date_from || '')
const dateTo = ref(props.filters?.date_to || '')
const wisproRegistered = ref(props.filters?.wispro_registered ?? '')

// Estados para los modales
const showPaymentDetailsModal = ref(false)
const showReceiptModal = ref(false)
const selectedPayment = ref(null)
const sendingSerdimpreId = ref(null)
const queuedSerdimpreIds = ref([])

const restoreFilters = () => {
    search.value = ''
    dateFrom.value = ''
    dateTo.value = ''
    wisproRegistered.value = ''
    submit()
}

function debounce(fn, wait) {
    let timeout
    return (...args) => {
        if (timeout) clearTimeout(timeout)
        timeout = setTimeout(() => fn(...args), wait)
    }
}

const submit = debounce(() => {
    router.get(route('payments.index'), {
        search: search.value,
        date_from: dateFrom.value,
        date_to: dateTo.value,
        wispro_registered: wisproRegistered.value,
        page: 1, // Resetear a la primera página al filtrar
    }, {
        preserveState: true,
        replace: true,
    })
}, 700)

const previousPage = () => {
    if (props.pagination.current_page > 1) {
        router.get(route('payments.index'), {
            search: search.value,
            date_from: dateFrom.value,
            date_to: dateTo.value,
            wispro_registered: wisproRegistered.value,
            page: props.pagination.current_page - 1,
        }, {
            preserveState: true,
            replace: true,
        })
    }
}

const nextPage = () => {
    if (props.pagination.current_page < props.pagination.last_page) {
        router.get(route('payments.index'), {
            search: search.value,
            date_from: dateFrom.value,
            date_to: dateTo.value,
            wispro_registered: wisproRegistered.value,
            page: props.pagination.current_page + 1,
        }, {
            preserveState: true,
            replace: true,
        })
    }
}

const viewPayment = (payment) => {
    selectedPayment.value = payment
    showPaymentDetailsModal.value = true
}

const viewReceipt = (payment) => {
    if (payment.image_path) {
        selectedPayment.value = payment
        showReceiptModal.value = true
    }
}

const handlePaymentUpdate = () => {
    // Recargar la lista de pagos para mostrar el estado actualizado
    submit()
}

const canSendToSerdimpre = (payment) => {
    return (
        Boolean(payment.wispro_registered) &&
        Boolean(payment.wispro_id) &&
        !payment.registered_serdimpre &&
        ['pending', 'review'].includes(payment.serdimpre_status)
    )
}

const getSerdimpreStatusMeta = (payment) => {
    if (payment.registered_serdimpre || payment.serdimpre_status === 'invoiced') {
        return { label: 'Facturado', dot: 'bg-green-500', text: 'text-green-600' }
    }

    switch (payment.serdimpre_status) {
        case 'submitted':
            return { label: 'Enviado', dot: 'bg-blue-500', text: 'text-blue-600' }
        case 'processing':
            return { label: 'Procesando', dot: 'bg-amber-500', text: 'text-amber-600' }
        case 'review':
            return { label: 'Revisión', dot: 'bg-red-500', text: 'text-red-600' }
        default:
            return { label: 'Pendiente', dot: 'bg-gray-400', text: 'text-gray-600' }
    }
}

const sendToSerdimpre = (payment) => {
    if (
        !canSendToSerdimpre(payment) ||
        sendingSerdimpreId.value !== null ||
        queuedSerdimpreIds.value.includes(payment.id)
    ) {
        return
    }

    const referenceLabel = payment.reference ? ` (Ref. ${payment.reference})` : ''
    const confirmed = window.confirm(
        `¿Estás seguro de enviar el pago #${payment.id}${referenceLabel} a Serdimpre?\n\n` +
        'La factura se enviará en segundo plano y el proceso se completará en unos minutos. ' +
        'No es necesario esperar en esta pantalla.'
    )

    if (!confirmed) return

    sendingSerdimpreId.value = payment.id

    router.post(
        route('payments.register-serdimpre', payment.id),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                if (!queuedSerdimpreIds.value.includes(payment.id)) {
                    queuedSerdimpreIds.value.push(payment.id)
                }
            },
            onFinish: () => {
                sendingSerdimpreId.value = null
            },
        }
    )
}

const exportExcel = () => {
    const params = new URLSearchParams({
        search: search.value || '',
        date_from: dateFrom.value || '',
        date_to: dateTo.value || '',
        wispro_registered: wisproRegistered.value ?? '',
    })
    // Abrir descarga en la misma pestaña
    window.location.href = route('payments.export') + '?' + params.toString()
}

// Helper para resolver valores genéricos por clave
const getValue = (item, key) => {
    switch (key) {
        case 'reference':
            return item.reference
        case 'payment_date':
            return item.payment_date
        case 'bank':
            return item.bank || ''
        case 'invoice_period':
            return item.invoice_period
        case 'created_at':
            return item.created_at
        case 'wispro_registered':
            return item.wispro_registered ? 'Verificado' : 'Sin verificar'
        default:
            return item[key]
    }
}


</script>
