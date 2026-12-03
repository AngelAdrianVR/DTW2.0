<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import Tag from 'primevue/tag';
import Button from 'primevue/button';
import Toast from 'primevue/toast';
import ConfirmDialog from 'primevue/confirmdialog';
import { useToast } from 'primevue/usetoast';
import { useConfirm } from 'primevue/useconfirm';
import ProgressBar from 'primevue/progressbar';
import Menu from 'primevue/menu';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import axios from 'axios';

// --- Componentes modulares extraídos ---
import ProductionOrderModal from '@/Components/TPSP/ProductionOrderModal.vue';
import ProductionOrderManagerModal from '@/Components/TPSP/ProductionOrderManagerModal.vue';

const orders = ref([]);
const loading = ref(true);
const toast = useToast();
const confirm = useConfirm();

// --- Estado para Modales ---
const orderModalVisible = ref(false);
const managerModalVisible = ref(false);

const selectedOrder = ref(null);
const editingOrderData = ref(null);

// Un solo menú flotante (3 puntos) reutilizado por todas las filas.
const rowMenu = ref(null);
const rowMenuItems = ref([]);

// --- Filtros de la tabla (estado, cobro y producto) ---
const searchTerm = ref('');
const statusFilter = ref(null);
const paymentFilter = ref(null);

const statusOptions = [
    { label: 'Pendiente', value: 'Pendiente' },
    { label: 'En Progreso', value: 'En Progreso' },
    { label: 'Completado', value: 'Completado' },
    { label: 'Cancelado', value: 'Cancelado' },
];

const paymentFilterOptions = [
    { label: 'Pagada', value: 'paid' },
    { label: 'Parcial', value: 'partial' },
    { label: 'Sin pago', value: 'unpaid' },
    { label: 'Sin venta', value: 'nosale' },
];

const fetchOrders = async () => {
    loading.value = true;
    try {
        const response = await axios.get('/tpsp/production-orders');
        orders.value = response.data;
    } catch (error) {
        console.error("Error fetching production orders:", error);
        toast.add({ severity: 'error', summary: 'Error', detail: 'No se pudieron cargar las órdenes.', life: 3000 });
    } finally {
        loading.value = false;
    }
};

const formatDate = (dateString) => {
    if (!dateString) return 'N/A';
    try {
        const date = new Date(dateString);
        const utcDate = new Date(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate());
        return utcDate.toLocaleDateString('es-MX', {
            day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC'
        }).replace('.', '').replace(' de ', '-');
    } catch (e) {
        return dateString;
    }
};

const formatCurrency = (value) => {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(value);
};

const getProductionProgress = (produced, requested) => {
    if (!requested || requested === 0) return 0;
    return parseFloat(((produced / requested) * 100).toFixed(2));
};

const getDeliveryProgress = (delivered, requested) => {
    if (!requested || requested === 0) return 0;
    return parseFloat((((delivered || 0) / requested) * 100).toFixed(2));
};

/**
 * Estado de la orden: gris / azul / verde / rojo.
 * Se deja el ámbar fuera a propósito para que quede reservado al cobro parcial.
 */
const getStatusSeverity = (status) => {
    switch (status) {
        case 'Pendiente': return 'secondary';
        case 'En Progreso': return 'info';
        case 'Completado': return 'success';
        case 'Cancelado': return 'danger';
        default: return 'secondary';
    }
};

/**
 * Cobro con paleta propia (morado, ámbar, rosa y "sin venta" en contorno) para
 * que no se confunda con los colores del estado.
 * Las clases se escriben completas porque Tailwind las busca como texto literal.
 */
const PAYMENT_TAG_CLASSES = {
    paid: '!bg-purple-200 !text-purple-800 !border !border-purple-300 dark:!bg-purple-500/30 dark:!text-purple-100 dark:!border-purple-400/40',
    partial: '!bg-amber-200 !text-amber-900 !border !border-amber-300 dark:!bg-amber-400/30 dark:!text-amber-100 dark:!border-amber-400/40',
    unpaid: '!bg-rose-200 !text-rose-800 !border !border-rose-300 dark:!bg-rose-500/30 dark:!text-rose-100 dark:!border-rose-400/40',
    nosale: '!bg-zinc-100 !text-zinc-500 !border !border-zinc-300 dark:!bg-zinc-800 dark:!text-zinc-400 dark:!border-zinc-600',
};

const PAYMENT_CHIP_CLASSES = {
    paid: 'bg-purple-100 text-purple-800 dark:bg-purple-500/20 dark:text-purple-200',
    partial: 'bg-amber-100 text-amber-900 dark:bg-amber-500/20 dark:text-amber-200',
    unpaid: 'bg-rose-100 text-rose-800 dark:bg-rose-500/20 dark:text-rose-200',
    nosale: 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300',
};

const getPaymentTagClass = (key) => PAYMENT_TAG_CLASSES[key] || PAYMENT_TAG_CLASSES.nosale;
const getPaymentChipClass = (key) => PAYMENT_CHIP_CLASSES[key] || PAYMENT_CHIP_CLASSES.nosale;

const getOrderTotal = (order) => Math.round((parseFloat(order.total_price_sum) || 0) * 100) / 100;
const getOrderPaid = (order) => Math.round((parseFloat(order.amount_paid_sum) || 0) * 100) / 100;
const getOrderBalance = (order) => Math.max(0, Math.round((getOrderTotal(order) - getOrderPaid(order)) * 100) / 100);

const getOrderPaymentInfo = (order) => {
    const total = getOrderTotal(order);
    const paid = getOrderPaid(order);
    if (total <= 0) return { key: 'nosale', label: 'Sin venta' };
    if (paid >= total) return { key: 'paid', label: 'Pagada' };
    if (paid > 0) return { key: 'partial', label: 'Parcial' };
    return { key: 'unpaid', label: 'Sin pago' };
};

// --- Lista filtrada (se usa en la tabla y en las tarjetas móviles) ---
const filteredOrders = computed(() => {
    const term = searchTerm.value.trim().toLowerCase();

    return orders.value.filter((order) => {
        if (statusFilter.value && order.status !== statusFilter.value) return false;
        if (paymentFilter.value && getOrderPaymentInfo(order).key !== paymentFilter.value) return false;

        if (!term) return true;

        const haystack = [
            order.order_number,
            order.product?.name,
            order.product?.sku,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return haystack.includes(term);
    });
});

const hasFilters = computed(() => Boolean(statusFilter.value || paymentFilter.value || searchTerm.value.trim()));

// La tabla pagina en cliente: al cambiar un filtro volvemos a la primera página
// para no dejar al usuario en una página vacía.
const tableFirst = ref(0);
watch([searchTerm, statusFilter, paymentFilter], () => {
    tableFirst.value = 0;
});

const clearFilters = () => {
    searchTerm.value = '';
    statusFilter.value = null;
    paymentFilter.value = null;
};

const confirmDeleteOrder = (order) => {
    confirm.require({
        message: `¿Estás seguro de que deseas eliminar la orden #${order.order_number}? Esto no se puede deshacer.`,
        header: 'Eliminar Orden de Producción',
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: 'Sí, Eliminar',
        rejectLabel: 'Cancelar',
        acceptClass: '!bg-red-600 hover:!bg-red-700 !border-0 !rounded-xl !px-4 !py-2 !text-[var(--primary-text-color)]',
        rejectClass: 'p-button-text !text-zinc-600 dark:!text-zinc-600 !rounded-xl !px-4 !py-2 hover:!bg-zinc-100',
        accept: async () => {
            try {
                await axios.delete(`/tpsp/production-orders/${order.id}`);
                orders.value = orders.value.filter(o => o.id !== order.id);
                toast.add({ severity: 'success', summary: 'Eliminada', detail: 'Orden eliminada con éxito.', life: 3000 });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Error', detail: error.response?.data?.message || 'No se puede eliminar la orden.', life: 4000 });
            }
        }
    });
};

// --- Apertura de modales ---
const openNewOrderModal = () => {
    editingOrderData.value = null;
    orderModalVisible.value = true;
};

const openEditOrderModal = (order) => {
    editingOrderData.value = { ...order };
    orderModalVisible.value = true;
};

const openManagerModal = (order) => {
    selectedOrder.value = order;
    managerModalVisible.value = true;
};

// --- Menú de 3 puntos (acciones secundarias) ---
const changeStatus = async (order, status) => {
    const oldStatus = order.status;
    order.status = status;
    try {
        await axios.patch(`/tpsp/production-orders/${order.id}/status`, { status });
        toast.add({ severity: 'success', summary: 'Actualizado', detail: `Estado cambiado a ${status}.`, life: 3000 });
        fetchOrders();
    } catch (error) {
        order.status = oldStatus;
        toast.add({ severity: 'error', summary: 'Error', detail: error.response?.data?.message || 'No se pudo actualizar el estado.', life: 4000 });
    }
};

const confirmCancelOrder = (order) => {
    confirm.require({
        message: `¿Cancelar la orden #${order.order_number}? La orden dejará de aceptar avances y entregas.`,
        header: 'Cancelar orden',
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: 'Sí, cancelar',
        rejectLabel: 'Volver',
        acceptClass: '!bg-amber-500 hover:!bg-amber-600 !border-0 !rounded-xl !px-4 !py-2 !text-white',
        rejectClass: 'p-button-text !text-zinc-600 !rounded-xl !px-4 !py-2 hover:!bg-zinc-100',
        accept: async () => {
            await changeStatus(order, 'Cancelado');
            toast.add({
                severity: 'info',
                summary: 'Revisa el inventario',
                detail: 'Si necesitas devolver los materiales, ajusta el stock del kit.',
                life: 4000,
            });
        },
    });
};

const buildRowMenu = (order) => {
    const isClosed = order.status === 'Completado' || order.status === 'Cancelado';

    const items = [
        { label: 'Editar orden', icon: 'pi pi-pencil', command: () => openEditOrderModal(order) },
        { label: 'Gestionar avance y cobros', icon: 'pi pi-sliders-h', command: () => openManagerModal(order) },
    ];

    if (order.status === 'Pendiente') {
        items.push({ label: 'Marcar en progreso', icon: 'pi pi-play', command: () => changeStatus(order, 'En Progreso') });
    }

    if (!isClosed) {
        items.push({ label: 'Cancelar orden', icon: 'pi pi-ban', command: () => confirmCancelOrder(order) });
    }

    items.push({ separator: true });
    items.push({ label: 'Eliminar orden', icon: 'pi pi-trash', command: () => confirmDeleteOrder(order) });

    return items;
};

const toggleRowMenu = (event, order) => {
    rowMenuItems.value = buildRowMenu(order);
    rowMenu.value.toggle(event);
};

// --- Handlers de eventos emitidos por los modales ---
const onOrderSaved = () => {
    fetchOrders();
};

const onManagerSaved = () => {
    fetchOrders();
};

onMounted(fetchOrders);
</script>

<template>
    <div class="pb-20 md:pb-0">
        <Toast />
        <ConfirmDialog :pt="{ root: { class: 'dark:bg-zinc-900 rounded-3xl overflow-hidden shadow-2xl border-0 mx-3 sm:mx-0' }, header: { class: 'bg-white dark:bg-zinc-900 pb-0' }, content: { class: 'bg-white dark:bg-zinc-900 text-zinc-700 dark:text-zinc-300' }, footer: { class: 'bg-white dark:bg-zinc-900 pt-0 flex gap-2 justify-end' } }" />

        <!-- Encabezado: filtros + botón Nueva Orden -->
        <div class="tpsp-order-filters mb-4 rounded-3xl border border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-900 p-3 sm:p-4 shadow-sm">
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
                <IconField class="flex-1 min-w-0">
                    <InputIcon class="pi pi-search" />
                    <InputText
                        v-model="searchTerm"
                        placeholder="Buscar por producto, SKU o folio..."
                        class="!w-full"
                        aria-label="Buscar órdenes por producto, SKU o folio"
                    />
                </IconField>

                <div class="grid grid-cols-2 gap-2 sm:flex sm:items-center sm:gap-2">
                    <Select
                        v-model="statusFilter"
                        :options="statusOptions"
                        optionLabel="label"
                        optionValue="value"
                        placeholder="Todos los estados"
                        showClear
                        class="w-full sm:w-48"
                        aria-label="Filtrar por estado"
                    />

                    <Select
                        v-model="paymentFilter"
                        :options="paymentFilterOptions"
                        optionLabel="label"
                        optionValue="value"
                        placeholder="Todos los cobros"
                        showClear
                        class="w-full sm:w-48"
                        aria-label="Filtrar por estado de cobro"
                    />
                </div>

                <div class="flex items-center gap-2 sm:justify-end">
                    <Button
                        v-if="hasFilters"
                        label="Limpiar"
                        icon="pi pi-filter-slash"
                        severity="secondary"
                        text
                        size="small"
                        class="!rounded-xl !text-xs"
                        @click="clearFilters"
                    />
                    <span class="hidden xl:inline text-xs text-zinc-400 dark:text-zinc-500 whitespace-nowrap">
                        {{ filteredOrders.length }} de {{ orders.length }}
                    </span>
                    <Button
                        label="Nueva Orden"
                        icon="pi pi-plus"
                        @click="openNewOrderModal"
                        class="!rounded-xl !text-[var(--primary-text-color)]"
                    />
                </div>
            </div>

            <!-- Chips de filtros activos -->
            <div v-if="hasFilters" class="flex flex-wrap items-center gap-2 mt-3 pt-3 border-t border-zinc-100 dark:border-zinc-800">
                <span class="text-[0.65rem] font-bold uppercase tracking-wider text-zinc-400">Filtros</span>
                <span v-if="searchTerm.trim()" class="inline-flex items-center gap-1.5 rounded-full bg-zinc-100 dark:bg-zinc-800 px-2.5 py-1 text-[0.7rem] text-zinc-600 dark:text-zinc-300">
                    <i class="pi pi-search text-[0.6rem]"></i>{{ searchTerm.trim() }}
                </span>
                <span v-if="statusFilter" class="inline-flex items-center gap-1.5 rounded-full bg-zinc-100 dark:bg-zinc-800 px-2.5 py-1 text-[0.7rem] text-zinc-600 dark:text-zinc-300">
                    <i class="pi pi-tag text-[0.6rem]"></i>{{ statusFilter }}
                </span>
                <span v-if="paymentFilter" class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.7rem] font-medium" :class="getPaymentChipClass(paymentFilter)">
                    <i class="pi pi-wallet text-[0.6rem]"></i>{{ paymentFilterOptions.find(o => o.value === paymentFilter)?.label }}
                </span>
                <span class="ml-auto text-[0.7rem] text-zinc-400">{{ filteredOrders.length }} resultado(s)</span>
            </div>
        </div>

        <!-- Vista de Tabla (Escritorio) -->
        <div class="hidden md:block bg-white dark:bg-zinc-900 mt-2 rounded-3xl shadow-sm border border-zinc-100 dark:border-zinc-800 p-2 sm:p-5 overflow-hidden">
            <DataTable
                :value="filteredOrders"
                :loading="loading"
                responsiveLayout="scroll"
                paginator
                :rows="10"
                :first="tableFirst"
                @update:first="tableFirst = $event"
                class="apple-table"
                :rowsPerPageOptions="[10, 20, 50]"
            >

                <Column field="order_number" header="Folio" :sortable="true" style="min-width: 100px;">
                     <template #body="{ data }"><span class="text-zinc-500 dark:text-zinc-400 font-medium">#{{ data.order_number }}</span></template>
                </Column>

                <Column field="product.name" header="Producto" style="min-width: 150px;">
                     <template #body="{ data }"><span class="font-semibold text-zinc-800 dark:text-zinc-200">{{ data.product?.name }}</span></template>
                </Column>

                <Column header="Creado" :sortable="true" field="created_at" style="min-width: 110px;">
                    <template #body="slotProps">
                        <span class="text-zinc-600 dark:text-zinc-400">{{ formatDate(slotProps.data.created_at) }}</span>
                    </template>
                </Column>

                <Column header="Meta (F. Entrega)" :sortable="true" field="due_date" style="min-width: 130px;">
                    <template #body="slotProps">
                        <div class="flex flex-col">
                            <span class="font-bold text-zinc-800 dark:text-zinc-200">{{ slotProps.data.quantity_requested }} unid.</span>
                            <span class="text-xs text-zinc-500">{{ formatDate(slotProps.data.due_date) }}</span>
                        </div>
                    </template>
                </Column>

                <Column header="Avance" style="min-width: 180px;">
                    <template #body="slotProps">
                        <div class="flex flex-col gap-2 w-full">
                            <div class="flex items-center gap-2">
                                <span class="text-[0.65rem] uppercase tracking-wider font-bold text-blue-600 dark:text-blue-400 w-12">Prod.</span>
                                <ProgressBar :value="getProductionProgress(slotProps.data.quantity_produced, slotProps.data.quantity_requested)" class="custom-progress flex-1 h-1.5" :showValue="false" />
                                <span class="text-xs font-medium text-zinc-600 dark:text-zinc-300 w-8 text-right">{{ slotProps.data.quantity_produced }}</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="text-[0.65rem] uppercase tracking-wider font-bold text-emerald-600 dark:text-emerald-400 w-12">Entr.</span>
                                <ProgressBar :value="getDeliveryProgress(slotProps.data.quantity_delivered, slotProps.data.quantity_requested)" class="custom-progress delivery flex-1 h-1.5" :showValue="false" />
                                <span class="text-xs font-medium text-zinc-600 dark:text-zinc-300 w-8 text-right">{{ slotProps.data.quantity_delivered || 0 }}</span>
                            </div>
                        </div>
                    </template>
                </Column>

                <Column field="status" header="Estado" style="min-width: 130px;">
                    <template #body="slotProps">
                        <Tag :value="slotProps.data.status" :severity="getStatusSeverity(slotProps.data.status)" class="!rounded-md text-xs font-bold tracking-wide" />
                    </template>
                </Column>

                <Column header="Cobro" style="min-width: 150px;">
                    <template #body="slotProps">
                        <div class="flex flex-col gap-1 items-start">
                            <Tag
                                :value="getOrderPaymentInfo(slotProps.data).label"
                                :class="['!rounded-md text-[0.65rem] font-bold tracking-wide', getPaymentTagClass(getOrderPaymentInfo(slotProps.data).key)]"
                            />
                            <span class="text-[0.7rem] text-zinc-500 dark:text-zinc-400 whitespace-nowrap">
                                {{ formatCurrency(getOrderPaid(slotProps.data)) }} de {{ formatCurrency(getOrderTotal(slotProps.data)) }}
                            </span>
                        </div>
                    </template>
                </Column>

                <!-- Acción principal + menú de 3 puntos -->
                <Column header="" bodyStyle="text-align: right; overflow: visible;" style="min-width: 130px;">
                    <template #body="slotProps">
                        <div class="flex items-center justify-end gap-1">
                            <Button
                                label="Gestionar"
                                icon="pi pi-sliders-h"
                                severity="secondary"
                                size="small"
                                class="!rounded-xl !px-3 !py-1.5 !text-xs"
                                @click="openManagerModal(slotProps.data)"
                            />
                            <Button
                                icon="pi pi-ellipsis-v"
                                text
                                rounded
                                size="small"
                                class="!w-8 !h-8 !p-0 !text-zinc-500 hover:!bg-zinc-100 dark:hover:!bg-zinc-800"
                                aria-haspopup="true"
                                aria-controls="row-menu"
                                v-tooltip.top="'Más acciones'"
                                @click="toggleRowMenu($event, slotProps.data)"
                            />
                        </div>
                    </template>
                </Column>
                <template #empty>
                    <div class="text-center p-8 text-zinc-500 flex flex-col items-center gap-2">
                        <i class="pi pi-inbox text-3xl"></i>
                        <span v-if="hasFilters">No hay órdenes que coincidan con los filtros.</span>
                        <span v-else>No hay órdenes de producción registradas.</span>
                        <Button
                            v-if="hasFilters"
                            label="Limpiar filtros"
                            icon="pi pi-filter-slash"
                            severity="secondary"
                            outlined
                            size="small"
                            class="!rounded-xl !mt-2"
                            @click="clearFilters"
                        />
                    </div>
                </template>
            </DataTable>
        </div>

        <!-- Vista de Tarjetas (Móvil) -->
        <div class="md:hidden mt-4">
            <div v-if="loading" class="text-center p-8 text-zinc-400 flex flex-col items-center gap-3">
                <i class="pi pi-spin pi-spinner text-3xl"></i>
                <p>Cargando órdenes...</p>
            </div>
            <div v-else-if="filteredOrders.length === 0" class="text-center p-8 text-zinc-400 flex flex-col items-center gap-2">
                <i class="pi pi-inbox text-3xl"></i>
                <p>{{ hasFilters ? 'No hay órdenes que coincidan con los filtros.' : 'No se encontraron órdenes.' }}</p>
                <Button
                    v-if="hasFilters"
                    label="Limpiar filtros"
                    icon="pi pi-filter-slash"
                    severity="secondary"
                    outlined
                    size="small"
                    class="!rounded-xl !mt-1"
                    @click="clearFilters"
                />
            </div>
            <div v-else class="flex flex-col gap-4">
                <div v-for="order in filteredOrders" :key="order.id" class="bg-white dark:bg-zinc-900 border border-zinc-100 dark:border-zinc-800 rounded-2xl p-4 shadow-sm">

                    <div class="flex justify-between items-start mb-3">
                        <div>
                            <span class="text-[0.65rem] font-bold tracking-wider text-zinc-400 uppercase mb-0.5 block">Folio #{{ order.order_number }}</span>
                            <div class="font-bold text-zinc-900 dark:text-zinc-100 text-lg leading-tight">{{ order.product?.name }}</div>
                        </div>
                        <Tag :value="order.status" :severity="getStatusSeverity(order.status)" class="!rounded-md text-[0.65rem] font-bold tracking-wide" />
                    </div>

                    <div class="mb-4 bg-zinc-50 dark:bg-zinc-950 p-3 rounded-xl border border-zinc-100 dark:border-zinc-800/50">
                        <div class="flex items-center justify-between text-xs mb-1">
                            <span class="font-semibold text-zinc-500">Solicitado:</span>
                            <span class="font-bold text-zinc-800 dark:text-zinc-200">{{ order.quantity_requested }} u.</span>
                        </div>
                        <div class="flex items-center gap-2 mt-2">
                            <span class="text-[0.65rem] font-bold text-blue-600 w-10">PROD</span>
                            <ProgressBar :value="getProductionProgress(order.quantity_produced, order.quantity_requested)" class="custom-progress flex-1 h-1.5" :showValue="false" />
                            <span class="text-xs font-bold w-6 text-right">{{ order.quantity_produced }}</span>
                        </div>
                        <div class="flex items-center gap-2 mt-1.5">
                            <span class="text-[0.65rem] font-bold text-emerald-600 w-10">ENTR</span>
                            <ProgressBar :value="getDeliveryProgress(order.quantity_delivered, order.quantity_requested)" class="custom-progress delivery flex-1 h-1.5" :showValue="false" />
                            <span class="text-xs font-bold w-6 text-right">{{ order.quantity_delivered || 0 }}</span>
                        </div>
                    </div>

                    <div class="flex gap-2 mb-4 text-xs">
                        <div class="flex-1 bg-zinc-50 dark:bg-zinc-950 px-3 py-2 rounded-lg border border-zinc-100 dark:border-zinc-800">
                            <span class="text-zinc-400 block mb-0.5 font-medium">F. Creado</span>
                            <span class="font-bold text-zinc-700 dark:text-zinc-300">{{ formatDate(order.created_at) }}</span>
                        </div>
                        <div class="flex-1 bg-zinc-50 dark:bg-zinc-950 px-3 py-2 rounded-lg border border-zinc-100 dark:border-zinc-800">
                            <span class="text-zinc-400 block mb-0.5 font-medium">F. Entrega</span>
                            <span class="font-bold text-zinc-700 dark:text-zinc-300">{{ formatDate(order.due_date) }}</span>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-zinc-100 dark:border-zinc-800/80">
                        <div class="flex items-center justify-between gap-2 mb-3 px-3 py-2 bg-zinc-50 dark:bg-zinc-950 rounded-xl border border-zinc-100 dark:border-zinc-800">
                            <div class="flex flex-col">
                                <span class="text-[0.6rem] uppercase tracking-wider text-zinc-400 font-bold">Cobro</span>
                                <span class="text-xs font-bold text-zinc-700 dark:text-zinc-200">
                                    {{ formatCurrency(getOrderPaid(order)) }} de {{ formatCurrency(getOrderTotal(order)) }}
                                </span>
                            </div>
                            <Tag
                                :value="getOrderPaymentInfo(order).label"
                                :class="['!rounded-md text-[0.6rem] font-bold tracking-wide', getPaymentTagClass(getOrderPaymentInfo(order).key)]"
                            />
                        </div>

                        <div class="flex gap-2">
                            <Button
                                label="Gestionar"
                                icon="pi pi-sliders-h"
                                class="!rounded-xl flex-1 !h-10 !text-[var(--primary-text-color)]"
                                @click="openManagerModal(order)"
                            />
                            <Button
                                icon="pi pi-ellipsis-v"
                                class="!rounded-xl !bg-zinc-50 dark:!bg-zinc-800 !text-zinc-600 dark:!text-zinc-300 !border-0 !w-10 !h-10 shrink-0"
                                aria-haspopup="true"
                                aria-controls="row-menu"
                                @click="toggleRowMenu($event, order)"
                            />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Menú flotante de acciones (lo comparten la tabla y las tarjetas) -->
        <Menu
            ref="rowMenu"
            id="row-menu"
            :model="rowMenuItems"
            :popup="true"
            class="!rounded-2xl !border !border-zinc-100 dark:!border-zinc-800 !shadow-xl !p-1.5 !min-w-[15rem]"
        />

        <!-- ==================== MODALES ==================== -->

        <ProductionOrderModal
            v-model:visible="orderModalVisible"
            :orderData="editingOrderData"
            @saved="onOrderSaved"
        />

        <ProductionOrderManagerModal
            v-model:visible="managerModalVisible"
            :order="selectedOrder"
            @saved="onManagerSaved"
        />
    </div>
</template>

<style scoped>
:deep(.p-datatable-tbody > tr > td) {
    overflow: visible;
}

:deep(.custom-progress .p-progressbar) {
    background-color: #f4f4f5;
    border-radius: 9999px;
    overflow: hidden;
}

:deep(.custom-progress .p-progressbar-value) {
    background: #3b82f6;
    border-radius: 9999px;
}

:deep(.custom-progress.delivery .p-progressbar-value) {
    background: #10b981;
}
</style>

<style>
/*
 * Estilos globales de la pestaña.
 *
 * No se usa `scoped` con ancestro `.dark` porque `:deep()` lo compila a
 * `.dark[data-v-xxx]`, que nunca coincide con <html class="dark">. Por eso las
 * variantes oscuras se escriben aquí con `html.dark`.
 */

/* Barra de progreso en modo oscuro */
html.dark .custom-progress .p-progressbar {
    background-color: #27272a;
}

/* --- Barra de filtros: controles con la misma altura/radio --- */
.tpsp-order-filters .p-inputtext {
    height: 2.75rem;
    border-radius: 0.75rem;
    border: 1px solid #e4e4e7;
    background: #ffffff;
    color: #18181b;
    font-size: 0.875rem;
    box-shadow: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

html.dark .tpsp-order-filters .p-inputtext {
    border-color: #3f3f46;
    background: #09090b;
    color: #fafafa;
}

.tpsp-order-filters .p-inputtext::placeholder {
    color: #a1a1aa;
}

html.dark .tpsp-order-filters .p-inputtext::placeholder {
    color: #71717a;
}

.tpsp-order-filters .p-inputtext:enabled:hover {
    border-color: #d4d4d8;
}

html.dark .tpsp-order-filters .p-inputtext:enabled:hover {
    border-color: #52525b;
}

.tpsp-order-filters .p-inputtext:enabled:focus {
    border-color: #a1a1aa;
    box-shadow: 0 0 0 3px rgba(24, 24, 27, 0.08);
}

html.dark .tpsp-order-filters .p-inputtext:enabled:focus {
    border-color: #71717a;
    box-shadow: 0 0 0 3px rgba(250, 250, 250, 0.08);
}

.tpsp-order-filters .p-select {
    height: 2.75rem;
    border-radius: 0.75rem;
    border: 1px solid #e4e4e7;
    background: #ffffff;
    box-shadow: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

html.dark .tpsp-order-filters .p-select {
    border-color: #3f3f46;
    background: #09090b;
}

.tpsp-order-filters .p-select .p-select-label {
    display: flex;
    align-items: center;
    padding: 0 0.75rem;
    font-size: 0.875rem;
    color: #18181b;
}

html.dark .tpsp-order-filters .p-select .p-select-label {
    color: #fafafa;
}

.tpsp-order-filters .p-select .p-select-label.p-placeholder {
    color: #a1a1aa;
}

html.dark .tpsp-order-filters .p-select .p-select-label.p-placeholder {
    color: #71717a;
}

.tpsp-order-filters .p-select .p-select-dropdown {
    width: 2.25rem;
    color: #a1a1aa;
}

.tpsp-order-filters .p-select:not(.p-disabled):hover {
    border-color: #d4d4d8;
}

html.dark .tpsp-order-filters .p-select:not(.p-disabled):hover {
    border-color: #52525b;
}

.tpsp-order-filters .p-select:not(.p-disabled).p-focus {
    border-color: #a1a1aa;
    box-shadow: 0 0 0 3px rgba(24, 24, 27, 0.08);
}

html.dark .tpsp-order-filters .p-select:not(.p-disabled).p-focus {
    border-color: #71717a;
    box-shadow: 0 0 0 3px rgba(250, 250, 250, 0.08);
}

/* --- Tabla estilo Apple --- */
.apple-table .p-datatable-thead > tr > th {
    background-color: transparent !important;
    color: #52525b !important;
    border-bottom: 1px solid #e4e4e7 !important;
    font-size: 0.8rem;
}

.apple-table .p-datatable-tbody > tr {
    background-color: transparent !important;
}

.apple-table .p-datatable-tbody > tr:not(:last-child) > td {
    border-bottom: 1px solid #f4f4f5 !important;
}

html.dark .apple-table .p-datatable-thead > tr > th,
.dark .apple-table .p-datatable-thead > tr > th {
    background-color: transparent !important;
    color: #a1a1aa !important;
    border-bottom: 1px solid #27272a !important;
}

html.dark .apple-table .p-datatable-tbody > tr:not(:last-child) > td,
.dark .apple-table .p-datatable-tbody > tr:not(:last-child) > td {
    border-bottom: 1px solid #27272a !important;
}

.zinc-table .p-datatable-thead > tr > th {
    background-color: transparent !important;
    color: #71717a !important;
    font-size: 0.75rem;
    text-transform: uppercase;
    border-bottom: 1px solid #e4e4e7 !important;
}

.zinc-table .p-datatable-tbody > tr:not(:last-child) > td {
    border-bottom: 1px solid #f4f4f5 !important;
}

.dark .zinc-table .p-datatable-thead > tr > th {
    border-bottom: 1px solid #27272a !important;
    color: #a1a1aa !important;
}

.dark .zinc-table .p-datatable-tbody > tr:not(:last-child) > td {
    border-bottom: 1px solid #27272a !important;
}
</style>
