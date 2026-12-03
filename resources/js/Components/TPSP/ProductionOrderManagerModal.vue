<script setup>
import { ref, computed, watch } from 'vue';
import { useToast } from 'primevue/usetoast';
import { useConfirm } from 'primevue/useconfirm';
import Dialog from 'primevue/dialog';
import Button from 'primevue/button';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
import ToggleSwitch from 'primevue/toggleswitch';
import DatePicker from 'primevue/datepicker';
import Select from 'primevue/select';
import Tag from 'primevue/tag';
import Divider from 'primevue/divider';
import axios from 'axios';

/**
 * Modal único de la orden de producción.
 *
 * Antes había 3 botones separados (agregar producción / entregar / historial y
 * pagos) y cada uno abría su propio modal, así que completar una entrega eran
 * 4 ventanas. Aquí todo vive en un formulario con 3 pasos opcionales
 * (producción -> entrega -> cobro) que se guardan de una sola vez, y debajo se
 * ve el historial de entregas con el desglose de abonos.
 */
const toast = useToast();
const confirm = useConfirm();

const props = defineProps({
    visible: Boolean,
    order: { type: Object, default: null },
});

const emit = defineEmits(['update:visible', 'saved']);

const visible = computed({
    get: () => props.visible,
    set: (val) => emit('update:visible', val),
});

const appleModalStyles = {
    root: { class: 'tpsp-manager bg-white dark:bg-zinc-900 rounded-3xl shadow-2xl overflow-hidden border-0' },
    header: { class: 'px-6 py-5 border-b border-zinc-100 dark:border-zinc-800 bg-white/80 dark:bg-zinc-900/80 backdrop-blur-md' },
    content: { class: 'p-5 sm:p-6 bg-zinc-50/40 dark:bg-zinc-900 max-h-[70vh] overflow-y-auto' },
    footer: { class: 'px-6 py-4 bg-white dark:bg-zinc-900/50 border-t border-zinc-100 dark:border-zinc-800' },
    mask: { class: 'backdrop-blur-sm bg-zinc-900/30 dark:bg-zinc-900/70 transition-all duration-300' },
};

const loading = ref(false);
const saving = ref(false);
const summary = ref(null);

// Paso 1 - produccion
const productionEnabled = ref(false);
const productionQty = ref(1);

// Paso 2 - entrega
const deliveryEnabled = ref(false);
const deliveryQty = ref(0);
const unitPrice = ref(null);
const deliveryDate = ref(new Date());

// Paso 3 - cobro
const paymentEnabled = ref(false);
const paymentAmount = ref(0);
const paymentDate = ref(new Date());
const paymentMethod = ref('Efectivo');
const paymentNotes = ref('');
const paymentTarget = ref(null); // id de una entrega existente o 'new'

const paymentMethods = ['Efectivo', 'Transferencia', 'Tarjeta', 'Depósito', 'Otro'];

const currentOrder = computed(() => summary.value?.order ?? null);
const progress = computed(() => summary.value?.progress ?? {
    requested: 0, produced: 0, delivered: 0, pending_to_produce: 0, available_to_deliver: 0, can_move: false,
});
const deliveries = computed(() => summary.value?.deliveries ?? []);
const totals = computed(() => summary.value?.totals ?? { total_sold: 0, total_paid: 0, balance: 0 });
const canMove = computed(() => progress.value.can_move);

const deliveriesWithBalance = computed(() => deliveries.value.filter((delivery) => delivery.balance > 0));

const paymentOptions = computed(() => {
    const options = [];

    if (deliveryEnabled.value) {
        options.push({ label: 'Nueva entrega (la de este formulario)', value: 'new' });
    }

    deliveriesWithBalance.value.forEach((delivery) => {
        options.push({
            label: `Entrega ${deliveries.value.indexOf(delivery) + 1} · ${delivery.quantity} u. · saldo ${formatCurrency(delivery.balance)}`,
            value: delivery.id,
        });
    });

    return options;
});

const selectedDelivery = computed(() => {
    if (!paymentTarget.value || paymentTarget.value === 'new') return null;

    return deliveries.value.find((delivery) => delivery.id === paymentTarget.value) || null;
});

// Tope del abono: el saldo de la entrega elegida (o el total de la entrega nueva).
const paymentCap = computed(() => {
    if (paymentTarget.value === 'new') {
        return Math.max(0, (Number(deliveryQty.value) || 0) * (Number(unitPrice.value) || 0));
    }

    return selectedDelivery.value ? Math.max(0, selectedDelivery.value.balance) : 0;
});

const deliveryTotal = computed(() => Math.max(0, (Number(deliveryQty.value) || 0) * (Number(unitPrice.value) || 0)));

// Lo máximo que se puede entregar en este guardado: lo que ya había disponible
// más lo que se está produciendo en el paso 1 (así se puede producir y entregar
// de una sola vez). Nunca supera lo que falta de la orden.
const deliverableMax = computed(() => {
    const inProduction = productionEnabled.value ? (Number(productionQty.value) || 0) : 0;
    const projected = progress.value.available_to_deliver + inProduction;
    const remaining = progress.value.requested - progress.value.delivered;

    return Math.max(0, Math.min(projected, remaining));
});

// Cuánto falta por entregar según lo que pide la orden.
const remainingToDeliver = computed(() => Math.max(0, progress.value.requested - progress.value.delivered));

const pendingActions = computed(() => {
    const actions = [];

    if (productionEnabled.value && Number(productionQty.value) > 0) {
        actions.push(`+${productionQty.value} producida(s)`);
    }

    if (deliveryEnabled.value && Number(deliveryQty.value) > 0) {
        actions.push(`${deliveryQty.value} entregada(s)`);
    }

    if (paymentEnabled.value && Number(paymentAmount.value) > 0) {
        actions.push(`abono de ${formatCurrency(paymentAmount.value)}`);
    }

    return actions;
});

const canSave = computed(() => pendingActions.value.length > 0);

// --- Helpers de formato ---
function formatCurrency(value) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value));
}

function formatDate(dateString) {
    if (!dateString) return 'Sin fecha';
    try {
        const date = new Date(dateString);
        const utcDate = new Date(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate());
        return utcDate.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC' })
            .replace('.', '').replace(' de ', '-');
    } catch (e) {
        return dateString;
    }
}

function toDateString(value) {
    if (!value) return null;
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return null;
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/**
 * Cobro con la misma paleta que la tabla de órdenes (morado, ámbar, rosa y
 * contorno gris) para no confundirlo con el estado de la orden.
 */
const PAYMENT_TAG_CLASSES = {
    paid: '!bg-purple-200 !text-purple-800 !border !border-purple-300 dark:!bg-purple-500/30 dark:!text-purple-100 dark:!border-purple-400/40',
    partial: '!bg-amber-200 !text-amber-900 !border !border-amber-300 dark:!bg-amber-400/30 dark:!text-amber-100 dark:!border-amber-400/40',
    unpaid: '!bg-rose-200 !text-rose-800 !border !border-rose-300 dark:!bg-rose-500/30 dark:!text-rose-100 dark:!border-rose-400/40',
    nosale: '!bg-zinc-100 !text-zinc-500 !border !border-zinc-300 dark:!bg-zinc-800 dark:!text-zinc-400 dark:!border-zinc-600',
};

const getPaymentTagClass = (key) => PAYMENT_TAG_CLASSES[key] || PAYMENT_TAG_CLASSES.nosale;

function deliveryPaymentStatus(delivery) {
    if (delivery.total_price <= 0) return { label: 'Sin costo', key: 'nosale' };
    if (delivery.balance <= 0) return { label: 'Pagada', key: 'paid' };
    if (delivery.amount_paid > 0) return { label: 'Parcial', key: 'partial' };
    return { label: 'Pendiente', key: 'unpaid' };
}

function orderStatusSeverity(status) {
    switch (status) {
        case 'Pendiente': return 'secondary';
        case 'En Progreso': return 'info';
        case 'Completado': return 'success';
        case 'Cancelado': return 'danger';
        default: return 'secondary';
    }
}

function lastUnitPrice() {
    if (!deliveries.value.length) return null;
    return Number(deliveries.value[deliveries.value.length - 1].unit_price);
}

function firstDeliveryWithBalance() {
    return deliveriesWithBalance.value[0] ?? null;
}

// --- Datos ---
const fetchSummary = async () => {
    if (!props.order) return;
    loading.value = true;
    try {
        const response = await axios.get(`/tpsp/production-orders/${props.order.id}/summary`);
        summary.value = response.data;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Error', detail: 'No se pudo cargar el detalle de la orden.', life: 4000 });
    } finally {
        loading.value = false;
    }
};

const resetInputs = () => {
    productionEnabled.value = false;
    productionQty.value = Math.max(1, progress.value.pending_to_produce);
    deliveryEnabled.value = false;
    deliveryQty.value = progress.value.available_to_deliver;
    unitPrice.value = lastUnitPrice();
    deliveryDate.value = new Date();
    paymentEnabled.value = false;
    paymentAmount.value = 0;
    paymentDate.value = new Date();
    paymentMethod.value = 'Efectivo';
    paymentNotes.value = '';
    paymentTarget.value = firstDeliveryWithBalance()?.id ?? null;
};

watch(() => props.visible, async (val) => {
    if (val && props.order) {
        summary.value = null;
        await fetchSummary();
        resetInputs();
    }
});

// --- Interruptores de cada paso ---
const toggleProduction = () => {
    if (productionEnabled.value) {
        productionQty.value = Math.max(1, progress.value.pending_to_produce);
        // Si ya venía armando una entrega, se ajusta al nuevo tope disponible.
        if (deliveryEnabled.value) deliveryQty.value = deliverableMax.value;
    }
};

const toggleDelivery = () => {
    if (deliveryEnabled.value) {
        deliveryQty.value = deliverableMax.value;
        if (unitPrice.value === null) unitPrice.value = lastUnitPrice();
        if (!paymentTarget.value) paymentTarget.value = 'new';
        return;
    }

    // Si apagamos la entrega y el abono apuntaba a ella, re-apuntar a una existente.
    if (paymentTarget.value === 'new') {
        paymentTarget.value = firstDeliveryWithBalance()?.id ?? null;
        if (!paymentTarget.value) paymentEnabled.value = false;
    }
};

const togglePayment = () => {
    if (!paymentEnabled.value) return;

    if (!paymentTarget.value) {
        paymentTarget.value = deliveryEnabled.value ? 'new' : (firstDeliveryWithBalance()?.id ?? null);
    }

    if (!paymentTarget.value) {
        paymentEnabled.value = false;
        toast.add({ severity: 'info', summary: 'Sin saldo', detail: 'No hay entregas con saldo pendiente por cobrar.', life: 3000 });
        return;
    }

    paymentAmount.value = paymentCap.value;
};

const selectDeliveryForPayment = (delivery) => {
    paymentTarget.value = delivery.id;
    paymentEnabled.value = true;
    paymentAmount.value = delivery.balance;
};

const fillFullPayment = () => {
    paymentAmount.value = paymentCap.value;
};

// --- Guardar (los 3 pasos en un solo boton) ---
const save = async () => {
    if (!currentOrder.value || !canSave.value) return;

    const produce = productionEnabled.value ? Number(productionQty.value) || 0 : 0;
    const deliver = deliveryEnabled.value ? Number(deliveryQty.value) || 0 : 0;
    const pay = paymentEnabled.value ? Number(paymentAmount.value) || 0 : 0;

    if (deliver > deliverableMax.value) {
        toast.add({ severity: 'error', summary: 'Cantidad excedida', detail: `Solo puedes entregar ${deliverableMax.value} unidad(es) con lo producido.`, life: 4000 });
        return;
    }

    if (deliver > 0 && (unitPrice.value === null || unitPrice.value === undefined)) {
        toast.add({ severity: 'warn', summary: 'Falta el precio', detail: 'Captura el precio unitario de la entrega.', life: 3000 });
        return;
    }

    if (pay > 0 && pay > paymentCap.value + 0.009) {
        toast.add({ severity: 'error', summary: 'Abono excedido', detail: `El saldo es de ${formatCurrency(paymentCap.value)}.`, life: 4000 });
        return;
    }
    saving.value = true;
    const done = [];

    try {
        if (produce > 0) {
            await axios.post(`/tpsp/production-orders/${currentOrder.value.id}/add-progress`, { quantity: produce });
            done.push(`+${produce} producida(s)`);
        }

        let newDeliveryId = null;

        if (deliver > 0) {
            const response = await axios.post(`/tpsp/production-orders/${currentOrder.value.id}/deliver`, {
                quantity: deliver,
                delivery_date: toDateString(deliveryDate.value),
                unit_price: Number(unitPrice.value),
            });
            newDeliveryId = response.data.delivery_id ?? null;
            done.push(`${deliver} entregada(s)`);
        }

        if (pay > 0) {
            const targetId = paymentTarget.value === 'new' ? newDeliveryId : paymentTarget.value;

            if (!targetId) {
                throw new Error('No se encontro la entrega a la que se aplicaria el abono.');
            }

            await axios.post(`/tpsp/production-orders/deliveries/${targetId}/payments`, {
                amount: pay,
                payment_date: toDateString(paymentDate.value),
                method: paymentMethod.value,
                notes: paymentNotes.value || null,
            });
            done.push(`abono de ${formatCurrency(pay)}`);
        }

        toast.add({ severity: 'success', summary: 'Guardado', detail: `Se registro: ${done.join(' - ')}.`, life: 4000 });
        emit('saved');
        await fetchSummary();
        resetInputs();
    } catch (error) {
        const detail = error.response?.data?.message
            || Object.values(error.response?.data?.errors ?? {})[0]?.[0]
            || error.message
            || 'No se pudo guardar el movimiento.';

        toast.add({
            severity: 'error',
            summary: done.length ? `Se guardo: ${done.join(' - ')}` : 'Error',
            detail,
            life: 6000,
        });

        // Re-sincronizar para mostrar lo que si quedo guardado.
        await fetchSummary();
        resetInputs();
    } finally {
        saving.value = false;
    }
};

const removePayment = (delivery, payment) => {
    confirm.require({
        message: `¿Eliminar el abono de ${formatCurrency(payment.amount)} del ${formatDate(payment.payment_date)}?`,
        header: 'Eliminar abono',
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: 'Si, eliminar',
        rejectLabel: 'Cancelar',
        acceptClass: '!bg-red-600 hover:!bg-red-700 !border-0 !rounded-xl !px-4 !py-2 !text-white',
        rejectClass: 'p-button-text !text-zinc-600 !rounded-xl !px-4 !py-2',
        accept: async () => {
            try {
                await axios.delete(`/tpsp/production-orders/deliveries/${delivery.id}/payments/${payment.id}`);
                toast.add({ severity: 'success', summary: 'Abono eliminado', detail: 'El saldo de la entrega se actualizo.', life: 3000 });
                emit('saved');
                await fetchSummary();
                resetInputs();
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Error', detail: error.response?.data?.message || 'No se pudo eliminar el abono.', life: 4000 });
            }
        },
    });
};
</script>

<template>
    <Dialog
        v-model:visible="visible"
        modal
        :pt="appleModalStyles"
        :style="{ width: '100%', maxWidth: '56rem' }"
        :dismissableMask="true"
        :draggable="false"
        :blockScroll="true"
    >
        <template #header>
            <div class="flex items-start justify-between gap-4 w-full">
                <div class="flex flex-col gap-1">
                    <span class="text-[0.65rem] font-bold uppercase tracking-[0.2em] text-zinc-400">
                        Orden {{ currentOrder?.order_number ?? currentOrder?.id ?? '-' }}
                    </span>
                    <span class="text-lg sm:text-xl font-semibold text-zinc-900 dark:text-zinc-50">
                        {{ currentOrder?.product?.name ?? 'Gestionar orden' }}
                    </span>
                </div>
                <Tag
                    v-if="currentOrder"
                    :value="currentOrder.status"
                    :severity="orderStatusSeverity(currentOrder.status)"
                    rounded
                    class="!text-[0.7rem] !px-3 !py-1"
                />
            </div>
        </template>

        <div v-if="loading || !summary" class="flex flex-col items-center justify-center gap-3 py-16 text-zinc-400">
            <i class="pi pi-spin pi-spinner text-3xl"></i>
            <span class="text-sm">Cargando la orden...</span>
        </div>

        <div v-else class="flex flex-col gap-5">
            <!-- Resumen de avance -->
            <div class="grid grid-cols-3 gap-2 sm:gap-3">
                <div class="rounded-2xl border border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40 p-3">
                    <p class="text-[0.6rem] font-bold uppercase tracking-wider text-zinc-400">Solicitado</p>
                    <p class="text-xl font-bold text-zinc-800 dark:text-zinc-100">{{ progress.requested }}</p>
                    <p class="text-[0.65rem] text-zinc-500">unidades en total</p>
                </div>
                <div class="rounded-2xl border border-blue-100 dark:border-blue-900/50 bg-blue-50/60 dark:bg-blue-950/20 p-3">
                    <p class="text-[0.6rem] font-bold uppercase tracking-wider text-blue-500">Producido</p>
                    <p class="text-xl font-bold text-blue-700 dark:text-blue-300">{{ progress.produced }}</p>
                    <p class="text-[0.65rem] text-blue-600/70 dark:text-blue-400/70">faltan {{ progress.pending_to_produce }}</p>
                </div>
                <div class="rounded-2xl border border-emerald-100 dark:border-emerald-900/50 bg-emerald-50/60 dark:bg-emerald-950/20 p-3">
                    <p class="text-[0.6rem] font-bold uppercase tracking-wider text-emerald-500">Entregado</p>
                    <p class="text-xl font-bold text-emerald-700 dark:text-emerald-300">{{ progress.delivered }}</p>
                    <p class="text-[0.65rem] text-emerald-600/70 dark:text-emerald-400/70">faltan {{ remainingToDeliver }} por entregar</p>
                </div>
            </div>
            <!-- Dinero -->
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 rounded-2xl bg-zinc-900 dark:bg-zinc-950 px-4 py-3 text-white">
                <div class="flex-1">
                    <p class="text-[0.6rem] uppercase tracking-wider text-zinc-400">Vendido</p>
                    <p class="text-base font-semibold">{{ formatCurrency(totals.total_sold) }}</p>
                </div>
                <div class="hidden sm:block w-px h-8 bg-white/10"></div>
                <div class="flex-1">
                    <p class="text-[0.6rem] uppercase tracking-wider text-zinc-400">Pagado</p>
                    <p class="text-base font-semibold text-emerald-400">{{ formatCurrency(totals.total_paid) }}</p>
                </div>
                <div class="hidden sm:block w-px h-8 bg-white/10"></div>
                <div class="flex-1">
                    <p class="text-[0.6rem] uppercase tracking-wider text-zinc-400">Saldo</p>
                    <p class="text-base font-semibold" :class="totals.balance > 0 ? 'text-amber-300' : 'text-emerald-400'">
                        {{ formatCurrency(totals.balance) }}
                    </p>
                </div>
            </div>

            <!-- Paso 1 · producción -->
            <div
                class="rounded-2xl border transition-colors"
                :class="productionEnabled ? 'border-blue-200 dark:border-blue-900/60 bg-blue-50/40 dark:bg-blue-950/10' : 'border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40'"
            >
                <div class="flex items-start justify-between gap-3 p-4">
                    <div class="flex items-start gap-3">
                        <div class="w-7 h-7 shrink-0 rounded-full bg-blue-100 dark:bg-blue-900/50 text-blue-600 dark:text-blue-300 flex items-center justify-center text-xs font-bold">1</div>
                        <div>
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Registrar producción</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Suma unidades terminadas al inventario del kit.</p>
                        </div>
                    </div>
                    <ToggleSwitch
                        v-model="productionEnabled"
                        :disabled="!canMove || progress.pending_to_produce === 0"
                        @update:modelValue="toggleProduction"
                    />
                </div>

                <div v-if="productionEnabled" class="px-4 pb-4 flex flex-col gap-3">
                    <div class="flex flex-col sm:flex-row sm:items-end gap-3">
                        <div class="flex flex-col gap-1.5 sm:w-52">
                            <label class="field-label">Unidades terminadas ahora</label>
                            <InputNumber
                                v-model="productionQty"
                                :min="1"
                                :max="progress.pending_to_produce"
                                :useGrouping="false"
                                class="w-full"
                            />
                        </div>
                        <Button
                            label="Todo"
                            icon="pi pi-angle-double-right"
                            severity="secondary"
                            outlined
                            class="!rounded-xl !h-11 !px-4 !text-xs"
                            @click="productionQty = progress.pending_to_produce"
                        />
                        <span class="text-[0.7rem] text-zinc-500 dark:text-zinc-400 sm:pb-3">
                            de {{ progress.pending_to_produce }} pendiente(s)
                        </span>
                    </div>
                    <p class="text-[0.7rem] text-blue-600 dark:text-blue-300">
                        <i class="pi pi-info-circle mr-1"></i>
                        Quedarán {{ Math.max(0, progress.pending_to_produce - (Number(productionQty) || 0)) }} unidad(es) por producir y {{ progress.produced + (Number(productionQty) || 0) }} en total.
                    </p>
                </div>

                <p v-else-if="progress.pending_to_produce === 0" class="px-4 pb-4 text-xs text-emerald-600 dark:text-emerald-400">
                    <i class="pi pi-check-circle mr-1"></i>La producción de esta orden ya está completa.
                </p>
            </div>
            <!-- Paso 2 · entrega -->
            <div
                class="rounded-2xl border transition-colors"
                :class="deliveryEnabled ? 'border-emerald-200 dark:border-emerald-900/60 bg-emerald-50/40 dark:bg-emerald-950/10' : 'border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40'"
            >
                <div class="flex items-start justify-between gap-3 p-4">
                    <div class="flex items-start gap-3">
                        <div class="w-7 h-7 shrink-0 rounded-full bg-emerald-100 dark:bg-emerald-900/50 text-emerald-600 dark:text-emerald-300 flex items-center justify-center text-xs font-bold">2</div>
                        <div>
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Entregar al cliente</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Descuenta del inventario y genera la venta.</p>
                        </div>
                    </div>
                    <ToggleSwitch
                        v-model="deliveryEnabled"
                        :disabled="!canMove || deliverableMax === 0"
                        @update:modelValue="toggleDelivery"
                    />
                </div>

                <div v-if="deliveryEnabled" class="px-4 pb-4 flex flex-col gap-3">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Cantidad <span class="normal-case tracking-normal text-zinc-400">(disp. {{ deliverableMax }})</span></label>
                            <InputNumber
                                v-model="deliveryQty"
                                :min="1"
                                :max="deliverableMax"
                                :useGrouping="false"
                                class="w-full"
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Precio unitario</label>
                            <InputNumber
                                v-model="unitPrice"
                                mode="currency"
                                currency="MXN"
                                locale="es-MX"
                                :minFractionDigits="2"
                                class="w-full"
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Fecha de entrega</label>
                            <DatePicker
                                v-model="deliveryDate"
                                dateFormat="dd/mm/yy"
                                showIcon
                                iconDisplay="input"
                                class="w-full"
                            />
                        </div>
                    </div>
                    <div class="flex items-center justify-between rounded-xl bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-100 dark:border-emerald-900/40 px-3 py-2">
                        <span class="text-[0.7rem] font-semibold uppercase tracking-wider text-emerald-700 dark:text-emerald-300">Total de esta entrega</span>
                        <span class="text-sm font-bold text-emerald-700 dark:text-emerald-300">{{ formatCurrency(deliveryTotal) }}</span>
                    </div>
                </div>

                <p v-else-if="deliverableMax === 0" class="px-4 pb-4 text-xs text-zinc-500 dark:text-zinc-400">
                    <i class="pi pi-info-circle mr-1"></i>
                    {{ remainingToDeliver <= 0 ? 'Ya entregaste todo lo que pide la orden.' : 'Activa el paso 1 y produce unidades para poder entregar.' }}
                </p>
            </div>
            <!-- Paso 3 · cobro -->
            <div
                class="rounded-2xl border transition-colors"
                :class="paymentEnabled ? 'border-amber-200 dark:border-amber-900/60 bg-amber-50/40 dark:bg-amber-950/10' : 'border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40'"
            >
                <div class="flex items-start justify-between gap-3 p-4">
                    <div class="flex items-start gap-3">
                        <div class="w-7 h-7 shrink-0 rounded-full bg-amber-100 dark:bg-amber-900/50 text-amber-600 dark:text-amber-300 flex items-center justify-center text-xs font-bold">3</div>
                        <div>
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Registrar cobro</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Puedes abonar varias veces a la misma entrega.</p>
                        </div>
                    </div>
                    <ToggleSwitch
                        v-model="paymentEnabled"
                        :disabled="paymentOptions.length === 0"
                        @update:modelValue="togglePayment"
                    />
                </div>

                <div v-if="paymentEnabled" class="px-4 pb-4 flex flex-col gap-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Entrega a cobrar</label>
                            <Select
                                v-model="paymentTarget"
                                :options="paymentOptions"
                                optionLabel="label"
                                optionValue="value"
                                placeholder="Selecciona una entrega"
                                class="w-full"
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Monto del abono</label>
                            <div class="flex gap-2">
                                <InputNumber
                                    v-model="paymentAmount"
                                    mode="currency"
                                    currency="MXN"
                                    locale="es-MX"
                                    :min="0"
                                    :max="paymentCap"
                                    :minFractionDigits="2"
                                    class="flex-1"
                                />
                                <Button
                                    label="Liquidar"
                                    severity="secondary"
                                    outlined
                                    class="!rounded-xl !h-11 !px-4 !text-xs !whitespace-nowrap"
                                    @click="fillFullPayment"
                                />
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Fecha del abono</label>
                            <DatePicker
                                v-model="paymentDate"
                                dateFormat="dd/mm/yy"
                                showIcon
                                iconDisplay="input"
                                class="w-full"
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Método</label>
                            <Select
                                v-model="paymentMethod"
                                :options="paymentMethods"
                                class="w-full"
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label class="field-label">Nota (opcional)</label>
                            <InputText v-model="paymentNotes" placeholder="Ej. pago parcial" class="w-full" />
                        </div>
                    </div>

                    <div class="flex items-center justify-between rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-100 dark:border-amber-900/40 px-3 py-2 text-[0.7rem] font-medium text-amber-700 dark:text-amber-300">
                        <span>Saldo actual: <strong>{{ formatCurrency(paymentCap) }}</strong></span>
                        <span>Quedaría: <strong>{{ formatCurrency(Math.max(0, paymentCap - (Number(paymentAmount) || 0))) }}</strong></span>
                    </div>
                </div>

                <p v-else-if="paymentOptions.length === 0" class="px-4 pb-4 text-xs text-zinc-500 dark:text-zinc-400">
                    <i class="pi pi-info-circle mr-1"></i>No hay entregas con saldo pendiente por cobrar.
                </p>
            </div>
            <Divider class="!my-0" />

            <!-- Historial de entregas -->
            <div class="flex flex-col gap-2">
                <div class="flex items-center justify-between">
                    <p class="text-[0.65rem] font-bold uppercase tracking-widest text-zinc-400">Entregas y abonos</p>
                    <span class="text-[0.65rem] font-semibold text-zinc-400">{{ deliveries.length }} entrega(s)</span>
                </div>

                <div v-if="deliveries.length === 0" class="rounded-2xl border border-dashed border-zinc-200 dark:border-zinc-800 py-8 text-center text-xs text-zinc-400">
                    Todavía no hay entregas registradas en esta orden.
                </div>

                <div
                    v-for="(delivery, index) in deliveries"
                    :key="delivery.id"
                    class="rounded-2xl border border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40 p-3.5"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">
                                Entrega {{ index + 1 }} · {{ delivery.quantity }} u.
                            </p>
                            <p class="text-[0.7rem] text-zinc-500 dark:text-zinc-400">
                                {{ formatDate(delivery.delivery_date) }} · {{ formatCurrency(delivery.unit_price) }} c/u
                            </p>
                        </div>
                        <Tag
                            :value="deliveryPaymentStatus(delivery).label"
                            :class="['!text-[0.65rem] !px-2.5 !py-0.5 rounded-full', getPaymentTagClass(deliveryPaymentStatus(delivery).key)]"
                        />
                    </div>

                    <div class="grid grid-cols-3 gap-2 mt-3 text-center">
                        <div class="rounded-xl bg-zinc-50 dark:bg-zinc-900 py-1.5">
                            <p class="text-[0.55rem] uppercase tracking-wider text-zinc-400">Total</p>
                            <p class="text-xs font-semibold text-zinc-700 dark:text-zinc-200">{{ formatCurrency(delivery.total_price) }}</p>
                        </div>
                        <div class="rounded-xl bg-emerald-50 dark:bg-emerald-950/30 py-1.5">
                            <p class="text-[0.55rem] uppercase tracking-wider text-emerald-500">Pagado</p>
                            <p class="text-xs font-semibold text-emerald-700 dark:text-emerald-300">{{ formatCurrency(delivery.amount_paid) }}</p>
                        </div>
                        <div class="rounded-xl py-1.5" :class="delivery.balance > 0 ? 'bg-amber-50 dark:bg-amber-950/30' : 'bg-zinc-50 dark:bg-zinc-900'">
                            <p class="text-[0.55rem] uppercase tracking-wider" :class="delivery.balance > 0 ? 'text-amber-500' : 'text-zinc-400'">Saldo</p>
                            <p class="text-xs font-semibold" :class="delivery.balance > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-zinc-500'">{{ formatCurrency(delivery.balance) }}</p>
                        </div>
                    </div>

                    <div v-if="delivery.payments.length || delivery.legacy_paid > 0" class="mt-3 pt-2 border-t border-dashed border-zinc-100 dark:border-zinc-800 flex flex-col gap-1">
                        <div
                            v-for="payment in delivery.payments"
                            :key="payment.id"
                            class="flex items-center justify-between gap-2 text-[0.7rem] text-zinc-600 dark:text-zinc-300"
                        >
                            <span class="flex items-center gap-1.5">
                                <i class="pi pi-check-circle text-emerald-500 text-[0.65rem]"></i>
                                <strong>{{ formatCurrency(payment.amount) }}</strong>
                                <span class="text-zinc-400">{{ payment.method || 'Sin método' }} · {{ formatDate(payment.payment_date) }}</span>
                            </span>
                            <Button
                                icon="pi pi-times"
                                text
                                rounded
                                severity="danger"
                                class="!w-6 !h-6 !p-0"
                                v-tooltip.top="'Eliminar abono'"
                                @click="removePayment(delivery, payment)"
                            />
                        </div>
                        <p v-if="delivery.legacy_paid > 0" class="text-[0.7rem] text-zinc-400 italic">
                            Abono previo sin desglose: {{ formatCurrency(delivery.legacy_paid) }}
                        </p>
                    </div>

                    <Button
                        v-if="delivery.balance > 0"
                        :label="`Abonar a esta entrega · ${formatCurrency(delivery.balance)}`"
                        icon="pi pi-wallet"
                        severity="secondary"
                        outlined
                        class="!rounded-xl !h-9 !mt-3 !px-4 !text-xs w-full sm:w-auto"
                        @click="selectDeliveryForPayment(delivery)"
                    />
                </div>
            </div>
        </div>

        <template #footer>
            <div v-if="summary" class="flex flex-col-reverse sm:flex-row sm:items-center gap-3 w-full">
                <div class="flex-1 text-xs text-zinc-500 dark:text-zinc-400">
                    <template v-if="pendingActions.length">
                        Se registrará:
                        <span class="font-semibold text-zinc-700 dark:text-zinc-200">{{ pendingActions.join(' · ') }}</span>
                    </template>
                    <template v-else-if="!canMove">
                        <i class="pi pi-lock text-[0.7rem] mr-1"></i>Orden {{ currentOrder?.status.toLowerCase() }}: solo consulta y cobros.
                    </template>
                    <template v-else>
                        Activa un paso para registrar algo.
                    </template>
                </div>
                <div class="flex items-center gap-2 justify-end">
                    <Button
                        label="Cerrar"
                        severity="secondary"
                        text
                        class="!rounded-xl !px-4 !py-2.5 !text-zinc-600 dark:!text-zinc-300"
                        @click="visible = false"
                    />
                    <Button
                        label="Guardar"
                        icon="pi pi-check"
                        :loading="saving"
                        :disabled="!canSave || saving"
                        class="!rounded-xl !px-5 !py-2.5 !shadow-lg !shadow-zinc-900/10 !text-[var(--primary-text-color)]"
                        @click="save"
                    />
                </div>
            </div>
        </template>
    </Dialog>
</template>

<style>
/*
 * Estilos del modal de gestión.
 *
 * Este bloque NO es `scoped` a propósito: `.dark :deep(.x)` compila a
 * `.dark[data-v-xxx] .x`, que nunca coincide con <html class="dark">. Por eso
 * todo se prefija con `.tpsp-manager` (la clase que se pasa al Dialog), así el
 * alcance queda limitado al modal y las variantes oscuras sí aplican.
 */

/* Etiquetas de campo */
.tpsp-manager .field-label {
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: #71717a;
    line-height: 1;
}

html.dark .tpsp-manager .field-label {
    color: #a1a1aa;
}

/* Inputs de texto, números y fechas (todos comparten .p-inputtext) */
.tpsp-manager .p-inputtext {
    width: 100%;
    height: 2.75rem;
    padding: 0 0.75rem;
    border-radius: 0.75rem;
    border: 1px solid #e4e4e7;
    background: #ffffff;
    color: #18181b;
    font-size: 0.875rem;
    box-shadow: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

html.dark .tpsp-manager .p-inputtext {
    border-color: #3f3f46;
    background: #09090b;
    color: #fafafa;
}

.tpsp-manager .p-inputtext::placeholder {
    color: #a1a1aa;
}

html.dark .tpsp-manager .p-inputtext::placeholder {
    color: #71717a;
}

.tpsp-manager .p-inputtext:enabled:hover {
    border-color: #d4d4d8;
}

html.dark .tpsp-manager .p-inputtext:enabled:hover {
    border-color: #52525b;
}

.tpsp-manager .p-inputtext:enabled:focus {
    border-color: #a1a1aa;
    box-shadow: 0 0 0 3px rgba(24, 24, 27, 0.08);
}

html.dark .tpsp-manager .p-inputtext:enabled:focus {
    border-color: #71717a;
    box-shadow: 0 0 0 3px rgba(250, 250, 250, 0.08);
}

/* Espacio para el icono del calendario */
.tpsp-manager .p-datepicker .p-inputtext {
    padding-right: 2.4rem;
}

/* InputNumber ocupa todo el ancho disponible */
.tpsp-manager .p-inputnumber {
    display: flex;
    width: 100%;
}

/* Select con la misma altura y radio que los inputs */
.tpsp-manager .p-select {
    width: 100%;
    height: 2.75rem;
    border-radius: 0.75rem;
    border: 1px solid #e4e4e7;
    background: #ffffff;
    box-shadow: none;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

html.dark .tpsp-manager .p-select {
    border-color: #3f3f46;
    background: #09090b;
}

.tpsp-manager .p-select .p-select-label {
    display: flex;
    align-items: center;
    padding: 0 0.75rem;
    font-size: 0.875rem;
    color: #18181b;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

html.dark .tpsp-manager .p-select .p-select-label {
    color: #fafafa;
}

.tpsp-manager .p-select .p-select-label.p-placeholder {
    color: #a1a1aa;
}

html.dark .tpsp-manager .p-select .p-select-label.p-placeholder {
    color: #71717a;
}

.tpsp-manager .p-select .p-select-dropdown {
    width: 2.25rem;
    color: #a1a1aa;
}

.tpsp-manager .p-select:not(.p-disabled):hover {
    border-color: #d4d4d8;
}

html.dark .tpsp-manager .p-select:not(.p-disabled):hover {
    border-color: #52525b;
}

.tpsp-manager .p-select:not(.p-disabled).p-focus {
    border-color: #a1a1aa;
    box-shadow: 0 0 0 3px rgba(24, 24, 27, 0.08);
}

html.dark .tpsp-manager .p-select:not(.p-disabled).p-focus {
    border-color: #71717a;
    box-shadow: 0 0 0 3px rgba(250, 250, 250, 0.08);
}
</style>
