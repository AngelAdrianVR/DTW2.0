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
import Menu from 'primevue/menu';
import axios from 'axios';

/**
 * Modal único de la orden de producción.
 *
 * Antes había 3 botones separados (agregar producción / entregar / historial y
 * pagos) y cada uno abría su propio modal, así que completar una entrega eran
 * 4 ventanas. Aquí todo vive en un mismo modal: un formulario con 2 pasos
 * opcionales (producción -> entrega) que se guardan de una sola vez, y debajo
 * la bitácora de entregas con el desglose de abonos.
 *
 * La interfaz se adapta a lo que falta para evitar ruido visual: arriba hay un
 * resumen de etapas (producción / entrega / cobro) y solo se muestran los pasos
 * que de verdad se pueden capturar (registrar producción y entregar al
 * cliente). Abajo, la bitácora "Entregas y abonos" lista las entregas de la más
 * reciente a la más antigua y es donde se corrige o elimina una entrega y
 * donde se capturan, editan o eliminan los abonos de cada una.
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

// Abono nuevo sobre una entrega de la bitácora (solo uno abierto a la vez).
const paymentFormDeliveryId = ref(null);
const paymentAmount = ref(0);
const paymentDate = ref(new Date());
const paymentMethod = ref('Efectivo');
const paymentNotes = ref('');
const paymentSaving = ref(false);

// Edición de una entrega ya registrada.
const editingDeliveryId = ref(null);
const editDeliveryQty = ref(1);
const editUnitPrice = ref(null);
const editDeliveryDate = ref(new Date());
const editDeliverySaving = ref(false);

// Edición de un abono ya registrado.
const editingPaymentId = ref(null);
const editPaymentAmount = ref(0);
const editPaymentDate = ref(new Date());
const editPaymentMethod = ref('Efectivo');
const editPaymentNotes = ref('');
const editPaymentSaving = ref(false);

const paymentMethods = ['Efectivo', 'Transferencia', 'Tarjeta', 'Depósito', 'Otro'];

const currentOrder = computed(() => summary.value?.order ?? null);
const progress = computed(() => summary.value?.progress ?? {
    requested: 0, produced: 0, delivered: 0, pending_to_produce: 0, available_to_deliver: 0, can_move: false,
});
const deliveries = computed(() => summary.value?.deliveries ?? []);
const totals = computed(() => summary.value?.totals ?? { total_sold: 0, total_paid: 0, balance: 0 });
const canMove = computed(() => progress.value.can_move);

// Entregas de la más reciente a la más antigua, conservando su número
// cronológico (la primera entrega de la orden siempre es la #1).
const deliveriesDesc = computed(() =>
    deliveries.value
        .map((delivery, index) => ({ ...delivery, number: index + 1 }))
        .reverse(),
);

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

    return actions;
});

const canSave = computed(() => pendingActions.value.length > 0);

// --- Estado de la orden (para adaptar la interfaz y bajar el ruido visual) ---
// El modal cambia según lo que realmente falta:
//  · Producción pendiente, o cobros parciales en una orden abierta -> se ve todo.
//  · Producción completa sin cobros parciales -> se enfoca en lo pendiente
//    (entregar) y la bitácora se pliega si ya no hay nada que cobrar.
//  · Orden cerrada (Completado / Cancelado) -> sin capturas de producción ni
//    entrega; los abonos se registran en la bitácora si aún hay saldo.
const isCancelled = computed(() => currentOrder.value?.status === 'Cancelado');
const isOrderClosed = computed(() => ['Completado', 'Cancelado'].includes(currentOrder.value?.status));
const productionComplete = computed(() => progress.value.pending_to_produce === 0);
const deliveryComplete = computed(() => remainingToDeliver.value <= 0);
const hasPendingPayment = computed(() => totals.value.balance > 0.009);
const hasAnyPayment = computed(() => totals.value.total_paid > 0.009);
// "Parcialmente pagada": ya entró dinero pero todavía hay saldo.
const partiallyPaid = computed(() => hasAnyPayment.value && hasPendingPayment.value);

const compactMode = computed(() => {
    if (isOrderClosed.value) return true;
    if (!productionComplete.value) return false;

    return !partiallyPaid.value;
});

// Pasos accionables: solo se pinta lo que de verdad se puede capturar.
const showProductionStep = computed(() => !isOrderClosed.value && !productionComplete.value);
const showDeliveryStep = computed(() => !isOrderClosed.value && !deliveryComplete.value);
const hasNoPendingSteps = computed(
    () => !showProductionStep.value && !showDeliveryStep.value && !hasPendingPayment.value,
);

// La bitácora solo se pliega cuando ya no hay nada que hacer en ella (sin
// saldo por cobrar); si hay saldo, es donde se registran los abonos.
const detailsOpen = ref(false);
const collapseDetails = computed(() => compactMode.value && !hasPendingPayment.value);
const showDetails = computed(() => !collapseDetails.value || detailsOpen.value);

// Tono e hint de la tarjeta de cobro dentro del resumen de etapas.
const paymentTone = computed(() => {
    if (hasPendingPayment.value) return 'pending';

    return totals.value.total_sold > 0 ? 'done' : 'idle';
});

const paymentHint = computed(() => {
    if (totals.value.total_sold <= 0) return 'Sin ventas aún';
    if (hasPendingPayment.value) {
        return `Pagado ${formatCurrency(totals.value.total_paid)} de ${formatCurrency(totals.value.total_sold)}`;
    }

    return `Cobrado ${formatCurrency(totals.value.total_paid)}`;
});

const closedStatusMessage = computed(() => {
    if (isCancelled.value) return 'Orden cancelada: solo consulta.';

    return hasPendingPayment.value
        ? 'Orden completada: aún hay saldo por cobrar en Entregas y abonos.'
        : 'Orden completada y cobrada: solo consulta.';
});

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

/**
 * Mensaje legible de un error de axios (message del backend o el primer error
 * de validación).
 */
function errorMessage(error, fallback) {
    return error.response?.data?.message
        || Object.values(error.response?.data?.errors ?? {})[0]?.[0]
        || error.message
        || fallback;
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

const resetForms = ({ autoOpenPayment = false } = {}) => {
    productionEnabled.value = false;
    productionQty.value = Math.max(1, progress.value.pending_to_produce);
    deliveryEnabled.value = false;
    deliveryQty.value = progress.value.available_to_deliver;
    unitPrice.value = lastUnitPrice();
    deliveryDate.value = new Date();

    detailsOpen.value = false;
    closePaymentForm();
    cancelEditDelivery();
    cancelEditPayment();

    // Si la producción ya terminó y hay saldo, el abono es lo único pendiente:
    // se abre el formulario de la entrega más reciente que aún debe.
    if (autoOpenPayment && compactMode.value && hasPendingPayment.value) {
        const target = deliveriesDesc.value.find((delivery) => delivery.balance > 0);
        if (target) openPaymentForm(target);
    }
};

watch(() => props.visible, async (val) => {
    if (val && props.order) {
        summary.value = null;
        detailsOpen.value = false;
        await fetchSummary();
        resetForms({ autoOpenPayment: true });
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
    }
};

// --- Abonos: se capturan dentro de cada entrega de la bitácora ---
const openPaymentForm = (delivery) => {
    if (paymentFormDeliveryId.value === delivery.id) {
        closePaymentForm();
        return;
    }

    cancelEditPayment();
    paymentFormDeliveryId.value = delivery.id;
    paymentAmount.value = Math.max(0, delivery.balance);
    paymentDate.value = new Date();
    paymentMethod.value = 'Efectivo';
    paymentNotes.value = '';
};

const closePaymentForm = () => {
    paymentFormDeliveryId.value = null;
    paymentAmount.value = 0;
    paymentDate.value = new Date();
    paymentMethod.value = 'Efectivo';
    paymentNotes.value = '';
};

const fillFullPayment = (delivery) => {
    paymentAmount.value = Math.max(0, delivery.balance);
};

const submitPayment = async (delivery) => {
    const amount = Number(paymentAmount.value) || 0;

    if (!(amount > 0)) {
        toast.add({ severity: 'warn', summary: 'Falta el monto', detail: 'Captura el monto del abono.', life: 3000 });
        return;
    }

    if (amount > delivery.balance + 0.009) {
        toast.add({ severity: 'error', summary: 'Abono excedido', detail: `El saldo de la entrega es ${formatCurrency(delivery.balance)}.`, life: 4000 });
        return;
    }

    paymentSaving.value = true;

    try {
        await axios.post(`/tpsp/production-orders/deliveries/${delivery.id}/payments`, {
            amount,
            payment_date: toDateString(paymentDate.value),
            method: paymentMethod.value,
            notes: paymentNotes.value || null,
        });
        toast.add({ severity: 'success', summary: 'Abono registrado', detail: `Se registró un abono de ${formatCurrency(amount)}.`, life: 3000 });
        emit('saved');
        await fetchSummary();
        resetForms();
        detailsOpen.value = true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Error', detail: errorMessage(error, 'No se pudo registrar el abono.'), life: 4000 });
    } finally {
        paymentSaving.value = false;
    }
};

// --- Edición de una entrega ya registrada ---
// Máximo de unidades que puede tener la entrega: lo producido menos lo
// entregado en las demás entregas.
const editableMax = (delivery) => Math.max(
    delivery.quantity,
    progress.value.produced - progress.value.delivered + delivery.quantity,
);

const startEditDelivery = (delivery) => {
    closePaymentForm();
    cancelEditPayment();
    editingDeliveryId.value = delivery.id;
    editDeliveryQty.value = delivery.quantity;
    editUnitPrice.value = Number(delivery.unit_price);
    editDeliveryDate.value = delivery.delivery_date
        ? new Date(`${delivery.delivery_date}T12:00:00`)
        : new Date();
};

const cancelEditDelivery = () => {
    editingDeliveryId.value = null;
};

const submitEditDelivery = async (delivery) => {
    const qty = Number(editDeliveryQty.value) || 0;
    const price = Number(editUnitPrice.value);

    if (qty < 1) {
        toast.add({ severity: 'warn', summary: 'Falta la cantidad', detail: 'La entrega debe tener al menos 1 unidad.', life: 3000 });
        return;
    }

    if (qty > editableMax(delivery)) {
        toast.add({ severity: 'error', summary: 'Cantidad excedida', detail: `Solo puedes entregar hasta ${editableMax(delivery)} unidad(es) con lo producido.`, life: 4000 });
        return;
    }

    if (Number.isNaN(price) || price < 0) {
        toast.add({ severity: 'warn', summary: 'Falta el precio', detail: 'Captura el precio unitario de la entrega.', life: 3000 });
        return;
    }

    editDeliverySaving.value = true;

    try {
        await axios.put(`/tpsp/production-orders/deliveries/${delivery.id}`, {
            quantity: qty,
            unit_price: price,
            delivery_date: toDateString(editDeliveryDate.value),
        });
        toast.add({ severity: 'success', summary: 'Entrega actualizada', detail: 'Se recalcularon el stock y los totales.', life: 3000 });
        emit('saved');
        await fetchSummary();
        resetForms();
        detailsOpen.value = true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Error', detail: errorMessage(error, 'No se pudo actualizar la entrega.'), life: 5000 });
    } finally {
        editDeliverySaving.value = false;
    }
};

const removeDelivery = (delivery) => {
    const extra = delivery.amount_paid > 0 ? ' También se eliminarán sus abonos.' : '';

    confirm.require({
        message: `¿Eliminar la entrega ${delivery.number} (${delivery.quantity} u. · ${formatCurrency(delivery.total_price)})?${extra}`,
        header: 'Eliminar entrega',
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: 'Sí, eliminar',
        rejectLabel: 'Cancelar',
        acceptClass: '!bg-red-600 hover:!bg-red-700 !border-0 !rounded-xl !px-4 !py-2 !text-white',
        rejectClass: 'p-button-text !text-zinc-600 !rounded-xl !px-4 !py-2',
        accept: async () => {
            try {
                await axios.delete(`/tpsp/production-orders/deliveries/${delivery.id}`);
                toast.add({ severity: 'success', summary: 'Entrega eliminada', detail: 'El stock y el avance de la orden se actualizaron.', life: 3000 });
                emit('saved');
                await fetchSummary();
                resetForms();
                detailsOpen.value = true;
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Error', detail: errorMessage(error, 'No se pudo eliminar la entrega.'), life: 5000 });
            }
        },
    });
};

// --- Edición de un abono ya registrado ---
const startEditPayment = (delivery, payment) => {
    closePaymentForm();
    cancelEditDelivery();
    editingPaymentId.value = payment.id;
    editPaymentAmount.value = Number(payment.amount);
    editPaymentDate.value = payment.payment_date
        ? new Date(`${payment.payment_date}T12:00:00`)
        : new Date();
    editPaymentMethod.value = payment.method || 'Efectivo';
    editPaymentNotes.value = payment.notes || '';
};

const cancelEditPayment = () => {
    editingPaymentId.value = null;
};

const submitEditPayment = async (delivery, payment) => {
    const amount = Number(editPaymentAmount.value) || 0;
    // Tope: el saldo actual de la entrega más lo que ya tenía este abono.
    const max = delivery.balance + Number(payment.amount);

    if (!(amount > 0)) {
        toast.add({ severity: 'warn', summary: 'Falta el monto', detail: 'Captura el monto del abono.', life: 3000 });
        return;
    }

    if (amount > max + 0.009) {
        toast.add({ severity: 'error', summary: 'Abono excedido', detail: `El máximo para este abono es ${formatCurrency(max)}.`, life: 4000 });
        return;
    }

    editPaymentSaving.value = true;

    try {
        await axios.put(`/tpsp/production-orders/deliveries/${delivery.id}/payments/${payment.id}`, {
            amount,
            payment_date: toDateString(editPaymentDate.value),
            method: editPaymentMethod.value,
            notes: editPaymentNotes.value || null,
        });
        toast.add({ severity: 'success', summary: 'Abono actualizado', detail: 'El saldo de la entrega se recalculó.', life: 3000 });
        emit('saved');
        await fetchSummary();
        resetForms();
        detailsOpen.value = true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Error', detail: errorMessage(error, 'No se pudo actualizar el abono.'), life: 5000 });
    } finally {
        editPaymentSaving.value = false;
    }
};

// --- Guardar (producción y entrega en un solo botón) ---
const save = async () => {
    if (!currentOrder.value || !canSave.value) return;

    const produce = productionEnabled.value ? Number(productionQty.value) || 0 : 0;
    const deliver = deliveryEnabled.value ? Number(deliveryQty.value) || 0 : 0;

    if (deliver > deliverableMax.value) {
        toast.add({ severity: 'error', summary: 'Cantidad excedida', detail: `Solo puedes entregar ${deliverableMax.value} unidad(es) con lo producido.`, life: 4000 });
        return;
    }

    if (deliver > 0 && (unitPrice.value === null || unitPrice.value === undefined)) {
        toast.add({ severity: 'warn', summary: 'Falta el precio', detail: 'Captura el precio unitario de la entrega.', life: 3000 });
        return;
    }

    saving.value = true;
    const done = [];
    let newDeliveryId = null;

    try {
        if (produce > 0) {
            await axios.post(`/tpsp/production-orders/${currentOrder.value.id}/add-progress`, { quantity: produce });
            done.push(`+${produce} producida(s)`);
        }

        if (deliver > 0) {
            const response = await axios.post(`/tpsp/production-orders/${currentOrder.value.id}/deliver`, {
                quantity: deliver,
                delivery_date: toDateString(deliveryDate.value),
                unit_price: Number(unitPrice.value),
            });
            newDeliveryId = response.data.delivery_id ?? null;
            done.push(`${deliver} entregada(s)`);
        }

        toast.add({ severity: 'success', summary: 'Guardado', detail: `Se registró: ${done.join(' - ')}.`, life: 4000 });
        emit('saved');
        await fetchSummary();
        resetForms();

        // Si la entrega nueva quedó con saldo, se abre su formulario de abono.
        if (newDeliveryId) {
            const created = deliveries.value.find((delivery) => delivery.id === newDeliveryId);

            if (created && created.balance > 0) {
                detailsOpen.value = true;
                openPaymentForm(created);
            }
        }
    } catch (error) {
        toast.add({
            severity: 'error',
            summary: done.length ? `Se guardó: ${done.join(' - ')}` : 'Error',
            detail: errorMessage(error, 'No se pudo guardar el movimiento.'),
            life: 6000,
        });

        // Re-sincronizar para mostrar lo que sí quedó guardado.
        await fetchSummary();
        resetForms();
    } finally {
        saving.value = false;
    }
};

const removePayment = (delivery, payment) => {
    confirm.require({
        message: `¿Eliminar el abono de ${formatCurrency(payment.amount)} del ${formatDate(payment.payment_date)}?`,
        header: 'Eliminar abono',
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: 'Sí, eliminar',
        rejectLabel: 'Cancelar',
        acceptClass: '!bg-red-600 hover:!bg-red-700 !border-0 !rounded-xl !px-4 !py-2 !text-white',
        rejectClass: 'p-button-text !text-zinc-600 !rounded-xl !px-4 !py-2',
        accept: async () => {
            try {
                await axios.delete(`/tpsp/production-orders/deliveries/${delivery.id}/payments/${payment.id}`);
                toast.add({ severity: 'success', summary: 'Abono eliminado', detail: 'El saldo de la entrega se actualizó.', life: 3000 });
                emit('saved');
                await fetchSummary();
                resetForms();
                detailsOpen.value = true;
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Error', detail: errorMessage(error, 'No se pudo eliminar el abono.'), life: 4000 });
            }
        },
    });
};

// --- Menú de 3 puntos (editar / eliminar) de cada entrega y cada abono ---
// Un solo Menu popup compartido: al abrirlo se reemplazan sus opciones según
// la entrega o el abono sobre el que se hizo clic.
const actionMenu = ref(null);
const actionMenuItems = ref([]);

const toggleActionMenu = (event, items) => {
    actionMenuItems.value = items;
    actionMenu.value.toggle(event);
};

const toggleDeliveryMenu = (event, delivery) => {
    toggleActionMenu(event, [
        { label: 'Editar entrega', icon: 'pi pi-pencil', command: () => startEditDelivery(delivery) },
        { label: 'Eliminar entrega', icon: 'pi pi-trash', command: () => removeDelivery(delivery) },
    ]);
};

const togglePaymentMenu = (event, delivery, payment) => {
    toggleActionMenu(event, [
        { label: 'Editar abono', icon: 'pi pi-pencil', command: () => startEditPayment(delivery, payment) },
        { label: 'Eliminar abono', icon: 'pi pi-trash', command: () => removePayment(delivery, payment) },
    ]);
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
            <div class="flex items-start justify-between gap-4 w-full pr-4">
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
            <!-- Resumen de etapas: qué está completo y qué falta -->
            <div class="grid grid-cols-3 gap-2 sm:gap-3">
                <!-- Producción -->
                <div
                    class="rounded-2xl border p-2.5 sm:p-3 transition-colors"
                    :class="productionComplete
                        ? 'border-emerald-100 dark:border-emerald-900/50 bg-emerald-50/60 dark:bg-emerald-950/20'
                        : 'border-blue-100 dark:border-blue-900/50 bg-blue-50/60 dark:bg-blue-950/20'"
                >
                    <div class="flex items-center justify-between gap-1">
                        <p class="text-[0.55rem] sm:text-[0.6rem] font-bold uppercase tracking-wider" :class="productionComplete ? 'text-emerald-500' : 'text-blue-500'">Producción</p>
                        <i class="text-[0.75rem]" :class="productionComplete ? 'pi pi-check-circle text-emerald-500' : 'pi pi-cog text-blue-400'"></i>
                    </div>
                    <p class="mt-0.5 text-base sm:text-xl font-bold leading-tight" :class="productionComplete ? 'text-emerald-700 dark:text-emerald-300' : 'text-blue-700 dark:text-blue-300'">
                        {{ progress.produced }}<span class="text-[0.7rem] font-semibold text-zinc-400"> / {{ progress.requested }}</span>
                    </p>
                    <p class="text-[0.6rem] sm:text-[0.65rem] leading-tight" :class="productionComplete ? 'text-emerald-600/80 dark:text-emerald-400/80' : 'text-blue-600/80 dark:text-blue-400/80'">
                        {{ productionComplete ? 'Completa' : 'Faltan ' + progress.pending_to_produce }}
                    </p>
                </div>

                <!-- Entrega -->
                <div
                    class="rounded-2xl border p-2.5 sm:p-3 transition-colors"
                    :class="deliveryComplete
                        ? 'border-emerald-100 dark:border-emerald-900/50 bg-emerald-50/60 dark:bg-emerald-950/20'
                        : 'border-violet-100 dark:border-violet-900/50 bg-violet-50/60 dark:bg-violet-950/20'"
                >
                    <div class="flex items-center justify-between gap-1">
                        <p class="text-[0.55rem] sm:text-[0.6rem] font-bold uppercase tracking-wider" :class="deliveryComplete ? 'text-emerald-500' : 'text-violet-500'">Entrega</p>
                        <i class="text-[0.75rem]" :class="deliveryComplete ? 'pi pi-check-circle text-emerald-500' : 'pi pi-truck text-violet-400'"></i>
                    </div>
                    <p class="mt-0.5 text-base sm:text-xl font-bold leading-tight" :class="deliveryComplete ? 'text-emerald-700 dark:text-emerald-300' : 'text-violet-700 dark:text-violet-300'">
                        {{ progress.delivered }}<span class="text-[0.7rem] font-semibold text-zinc-400"> / {{ progress.requested }}</span>
                    </p>
                    <p class="text-[0.6rem] sm:text-[0.65rem] leading-tight" :class="deliveryComplete ? 'text-emerald-600/80 dark:text-emerald-400/80' : 'text-violet-600/80 dark:text-violet-400/80'">
                        {{ deliveryComplete ? 'Completa' : 'Faltan ' + remainingToDeliver }}
                    </p>
                </div>

                <!-- Cobro -->
                <div
                    class="rounded-2xl border p-2.5 sm:p-3 transition-colors"
                    :class="{
                        'border-amber-100 dark:border-amber-900/50 bg-amber-50/60 dark:bg-amber-950/20': paymentTone === 'pending',
                        'border-emerald-100 dark:border-emerald-900/50 bg-emerald-50/60 dark:bg-emerald-950/20': paymentTone === 'done',
                        'border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40': paymentTone === 'idle',
                    }"
                >
                    <div class="flex items-center justify-between gap-1">
                        <p
                            class="text-[0.55rem] sm:text-[0.6rem] font-bold uppercase tracking-wider"
                            :class="{ 'text-amber-500': paymentTone === 'pending', 'text-emerald-500': paymentTone === 'done', 'text-zinc-400': paymentTone === 'idle' }"
                        >Cobro</p>
                        <i
                            class="text-[0.75rem]"
                            :class="{ 'pi pi-wallet text-amber-500': paymentTone === 'pending', 'pi pi-check-circle text-emerald-500': paymentTone === 'done', 'pi pi-wallet text-zinc-400': paymentTone === 'idle' }"
                        ></i>
                    </div>
                    <p
                        class="mt-0.5 text-base sm:text-xl font-bold leading-tight"
                        :class="{ 'text-amber-700 dark:text-amber-300': paymentTone === 'pending', 'text-emerald-700 dark:text-emerald-300': paymentTone === 'done', 'text-zinc-500': paymentTone === 'idle' }"
                    >
                        {{ formatCurrency(totals.balance) }}
                    </p>
                    <p
                        class="text-[0.6rem] sm:text-[0.65rem] leading-tight"
                        :class="{ 'text-amber-600/80 dark:text-amber-400/80': paymentTone === 'pending', 'text-emerald-600/80 dark:text-emerald-400/80': paymentTone === 'done', 'text-zinc-400': paymentTone === 'idle' }"
                    >
                        {{ paymentHint }}
                    </p>
                </div>
            </div>

            <!-- Paso de producción: solo si falta por producir -->
            <div
                v-if="showProductionStep"
                class="rounded-2xl border transition-colors"
                :class="productionEnabled ? 'border-blue-200 dark:border-blue-900/60 bg-blue-50/40 dark:bg-blue-950/10' : 'border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40'"
            >
                <div class="flex items-start justify-between gap-3 p-4">
                    <div class="flex items-start gap-3">
                        <div class="w-7 h-7 shrink-0 rounded-full bg-blue-100 dark:bg-blue-900/50 text-blue-600 dark:text-blue-300 flex items-center justify-center text-[0.7rem]">
                            <i class="pi pi-cog"></i>
                        </div>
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

            </div>
            <!-- Paso de entrega: solo si falta por entregar -->
            <div
                v-if="showDeliveryStep"
                class="rounded-2xl border transition-colors"
                :class="deliveryEnabled ? 'border-violet-200 dark:border-violet-900/60 bg-violet-50/40 dark:bg-violet-950/10' : 'border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40'"
            >
                <div class="flex items-start justify-between gap-3 p-4">
                    <div class="flex items-start gap-3">
                        <div class="w-7 h-7 shrink-0 rounded-full bg-violet-100 dark:bg-violet-900/50 text-violet-600 dark:text-violet-300 flex items-center justify-center text-[0.7rem]">
                            <i class="pi pi-truck"></i>
                        </div>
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
                    <div class="flex items-center justify-between rounded-xl bg-violet-50 dark:bg-violet-950/30 border border-violet-100 dark:border-violet-900/40 px-3 py-2">
                        <span class="text-[0.7rem] font-semibold uppercase tracking-wider text-violet-700 dark:text-violet-300">Total de esta entrega</span>
                        <span class="text-sm font-bold text-violet-700 dark:text-violet-300">{{ formatCurrency(deliveryTotal) }}</span>
                    </div>
                </div>

                <p v-else-if="deliverableMax === 0" class="px-4 pb-4 text-xs text-zinc-500 dark:text-zinc-400">
                    <i class="pi pi-info-circle mr-1"></i>
                    {{ remainingToDeliver <= 0 ? 'Ya entregaste todo lo que pide la orden.' : 'Activa «Registrar producción» y produce unidades para poder entregar.' }}
                </p>
            </div>

            <!-- Sin pasos por capturar: orden cerrada y/o liquidada -->
            <div
                v-if="hasNoPendingSteps"
                class="flex flex-col items-center gap-1.5 rounded-2xl border border-dashed border-zinc-200 dark:border-zinc-800 px-4 py-6 text-center"
            >
                <i class="pi text-2xl" :class="isCancelled ? 'pi-ban text-zinc-400' : 'pi-check-circle text-emerald-500'"></i>
                <p class="text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                    {{ isCancelled ? 'Esta orden está cancelada' : 'Todo al día' }}
                </p>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                    {{ isCancelled ? 'No hay movimientos pendientes por registrar.' : 'La producción se entregó y se cobró por completo.' }}
                </p>
            </div>

            <!-- Cuando ya no hay nada que cobrar, la bitácora se pliega -->
            <div v-if="collapseDetails && deliveries.length > 0" class="flex justify-center">
                <Button
                    :label="detailsOpen ? 'Ocultar entregas y abonos' : 'Ver entregas y abonos (' + deliveries.length + ')'"
                    :icon="detailsOpen ? 'pi pi-angle-up' : 'pi pi-angle-down'"
                    iconPos="right"
                    severity="secondary"
                    text
                    class="!rounded-xl !text-xs !text-zinc-500 dark:!text-zinc-400"
                    @click="detailsOpen = !detailsOpen"
                />
            </div>

            <Divider v-if="showDetails" class="!my-0" />

            <!-- Entregas y abonos: bitácora (más reciente primero) + captura de abonos -->
            <div v-if="showDetails" class="flex flex-col gap-2.5">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-[0.65rem] font-bold uppercase tracking-widest text-zinc-400">Entregas y abonos</p>
                    <span class="text-[0.65rem] font-semibold text-zinc-400">{{ deliveries.length }} entrega(s) · más reciente primero</span>
                </div>

                <div v-if="deliveries.length === 0" class="rounded-2xl border border-dashed border-zinc-200 dark:border-zinc-800 py-8 text-center text-xs text-zinc-400">
                    Todavía no hay entregas registradas en esta orden.
                </div>

                <div
                    v-for="delivery in deliveriesDesc"
                    :key="delivery.id"
                    class="rounded-2xl border border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-950/40 p-3.5 flex flex-col gap-3"
                >
                    <!-- Encabezado de la entrega: identificación y acciones -->
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">
                                Entrega {{ delivery.number }} · {{ delivery.quantity }} u.
                            </p>
                            <p class="text-[0.7rem] text-zinc-500 dark:text-zinc-400">
                                {{ formatDate(delivery.delivery_date) }} · {{ formatCurrency(delivery.unit_price) }} c/u
                            </p>
                        </div>
                        <div class="flex items-center gap-0.5 shrink-0">
                            <Tag
                                :value="deliveryPaymentStatus(delivery).label"
                                :class="['!text-[0.65rem] !px-2.5 !py-0.5 rounded-full', getPaymentTagClass(deliveryPaymentStatus(delivery).key)]"
                            />
                            <Button
                                icon="pi pi-ellipsis-v"
                                text
                                rounded
                                severity="secondary"
                                class="!w-7 !h-7 !p-0 !text-zinc-500 dark:!text-zinc-400"
                                aria-haspopup="true"
                                aria-controls="ledger-menu"
                                v-tooltip.top="'Más acciones'"
                                @click="toggleDeliveryMenu($event, delivery)"
                            />
                        </div>
                    </div>

                    <!-- Edición de la entrega -->
                    <div
                        v-if="editingDeliveryId === delivery.id"
                        class="rounded-xl border border-blue-100 dark:border-blue-900/40 bg-blue-50/40 dark:bg-blue-950/10 p-3 flex flex-col gap-3"
                    >
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div class="flex flex-col gap-1.5">
                                <label class="field-label">Cantidad <span class="normal-case tracking-normal text-zinc-400">(máx. {{ editableMax(delivery) }})</span></label>
                                <InputNumber v-model="editDeliveryQty" :min="1" :max="editableMax(delivery)" :useGrouping="false" class="w-full" />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label class="field-label">Precio unitario</label>
                                <InputNumber v-model="editUnitPrice" mode="currency" currency="MXN" locale="es-MX" :minFractionDigits="2" class="w-full" />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label class="field-label">Fecha de entrega</label>
                                <DatePicker v-model="editDeliveryDate" dateFormat="dd/mm/yy" showIcon iconDisplay="input" class="w-full" />
                            </div>
                        </div>
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <span class="text-[0.7rem] font-semibold text-zinc-600 dark:text-zinc-300">
                                Nuevo total: {{ formatCurrency((Number(editDeliveryQty) || 0) * (Number(editUnitPrice) || 0)) }}
                            </span>
                            <div class="flex items-center justify-end gap-2">
                                <Button label="Cancelar" text severity="secondary" class="!rounded-xl !px-3 !py-1.5 !text-xs" @click="cancelEditDelivery" />
                                <Button label="Guardar cambios" icon="pi pi-check" :loading="editDeliverySaving" :disabled="editDeliverySaving" class="!rounded-xl !px-3 !py-1.5 !text-xs" @click="submitEditDelivery(delivery)" />
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2 text-center">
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

                    <!-- Abonos de esta entrega -->
                    <div v-if="delivery.payments.length || delivery.legacy_paid > 0" class="flex flex-col gap-2 border-t border-dashed border-zinc-100 dark:border-zinc-800 pt-2.5">
                        <p class="text-[0.6rem] font-bold uppercase tracking-wider text-zinc-400">Abonos</p>

                        <div v-for="payment in delivery.payments" :key="payment.id" class="flex flex-col gap-2">
                            <!-- Renglón del abono -->
                            <div v-if="editingPaymentId !== payment.id" class="flex items-center justify-between gap-2 text-[0.7rem] text-zinc-600 dark:text-zinc-300">
                                <span class="flex flex-wrap items-center gap-x-1.5">
                                    <i class="pi pi-check-circle text-emerald-500 text-[0.65rem]"></i>
                                    <strong>{{ formatCurrency(payment.amount) }}</strong>
                                    <span class="text-zinc-400">{{ payment.method || 'Sin método' }} · {{ formatDate(payment.payment_date) }}</span>
                                    <span v-if="payment.notes" class="text-zinc-400 italic">· {{ payment.notes }}</span>
                                </span>
                                <Button
                                    icon="pi pi-ellipsis-v"
                                    text
                                    rounded
                                    severity="secondary"
                                    class="!w-7 !h-7 !p-0 !text-zinc-400 shrink-0"
                                    aria-haspopup="true"
                                    aria-controls="ledger-menu"
                                    v-tooltip.top="'Más acciones'"
                                    @click="togglePaymentMenu($event, delivery, payment)"
                                />
                            </div>

                            <!-- Edición del abono -->
                            <div v-else class="rounded-xl border border-amber-100 dark:border-amber-900/40 bg-amber-50/40 dark:bg-amber-950/10 p-3 flex flex-col gap-3">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div class="flex flex-col gap-1.5">
                                        <label class="field-label">Monto del abono</label>
                                        <InputNumber v-model="editPaymentAmount" mode="currency" currency="MXN" locale="es-MX" :min="0" :max="delivery.balance + Number(payment.amount)" :minFractionDigits="2" class="w-full" />
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label class="field-label">Fecha del abono</label>
                                        <DatePicker v-model="editPaymentDate" dateFormat="dd/mm/yy" showIcon iconDisplay="input" class="w-full" />
                                    </div>
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div class="flex flex-col gap-1.5">
                                        <label class="field-label">Método</label>
                                        <Select v-model="editPaymentMethod" :options="paymentMethods" class="w-full" />
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label class="field-label">Nota (opcional)</label>
                                        <InputText v-model="editPaymentNotes" placeholder="Ej. pago parcial" class="w-full" />
                                    </div>
                                </div>
                                <div class="flex items-center justify-end gap-2">
                                    <Button label="Cancelar" text severity="secondary" class="!rounded-xl !px-3 !py-1.5 !text-xs" @click="cancelEditPayment" />
                                    <Button label="Guardar abono" icon="pi pi-check" :loading="editPaymentSaving" :disabled="editPaymentSaving" class="!rounded-xl !px-3 !py-1.5 !text-xs" @click="submitEditPayment(delivery, payment)" />
                                </div>
                            </div>
                        </div>

                        <p v-if="delivery.legacy_paid > 0" class="text-[0.7rem] text-zinc-400 italic">
                            Abono previo sin desglose: {{ formatCurrency(delivery.legacy_paid) }}
                        </p>
                    </div>

                    <!-- Registrar abono en esta entrega -->
                    <div v-if="delivery.balance > 0" class="flex flex-col gap-3">
                        <Button
                            :label="paymentFormDeliveryId === delivery.id
                                ? 'Ocultar formulario de abono'
                                : `Registrar abono · saldo ${formatCurrency(delivery.balance)}`"
                            :icon="paymentFormDeliveryId === delivery.id ? 'pi pi-angle-up' : 'pi pi-wallet'"
                            severity="secondary"
                            outlined
                            class="!rounded-xl !h-9 !px-4 !text-xs w-full sm:w-auto self-start"
                            @click="openPaymentForm(delivery)"
                        />

                        <div v-if="paymentFormDeliveryId === delivery.id" class="rounded-xl border border-amber-100 dark:border-amber-900/40 bg-amber-50/40 dark:bg-amber-950/10 p-3 flex flex-col gap-3">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="flex flex-col gap-1.5">
                                    <label class="field-label">Monto del abono</label>
                                    <div class="flex gap-2">
                                        <InputNumber
                                            v-model="paymentAmount"
                                            mode="currency"
                                            currency="MXN"
                                            locale="es-MX"
                                            :min="0"
                                            :max="delivery.balance"
                                            :minFractionDigits="2"
                                            class="flex-1"
                                        />
                                        <Button
                                            label="Liquidar"
                                            severity="secondary"
                                            outlined
                                            class="!rounded-xl !h-11 !px-4 !text-xs !whitespace-nowrap"
                                            @click="fillFullPayment(delivery)"
                                        />
                                    </div>
                                </div>
                                <div class="flex flex-col gap-1.5">
                                    <label class="field-label">Fecha del abono</label>
                                    <DatePicker v-model="paymentDate" dateFormat="dd/mm/yy" showIcon iconDisplay="input" class="w-full" />
                                </div>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="flex flex-col gap-1.5">
                                    <label class="field-label">Método</label>
                                    <Select v-model="paymentMethod" :options="paymentMethods" class="w-full" />
                                </div>
                                <div class="flex flex-col gap-1.5">
                                    <label class="field-label">Nota (opcional)</label>
                                    <InputText v-model="paymentNotes" placeholder="Ej. pago parcial" class="w-full" />
                                </div>
                            </div>
                            <div class="flex items-center justify-between rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-100 dark:border-amber-900/40 px-3 py-2 text-[0.7rem] font-medium text-amber-700 dark:text-amber-300">
                                <span>Saldo actual: <strong>{{ formatCurrency(delivery.balance) }}</strong></span>
                                <span>Quedaría: <strong>{{ formatCurrency(Math.max(0, delivery.balance - (Number(paymentAmount) || 0))) }}</strong></span>
                            </div>
                            <div class="flex items-center justify-end gap-2">
                                <Button label="Cancelar" text severity="secondary" class="!rounded-xl !px-3 !py-1.5 !text-xs" @click="closePaymentForm" />
                                <Button label="Guardar abono" icon="pi pi-check" :loading="paymentSaving" :disabled="paymentSaving" class="!rounded-xl !px-4 !py-1.5 !text-xs !shadow-lg !shadow-zinc-900/10 !text-[var(--primary-text-color)]" @click="submitPayment(delivery)" />
                            </div>
                        </div>
                    </div>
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
                        <i class="pi pi-lock text-[0.7rem] mr-1"></i>{{ closedStatusMessage }}
                    </template>
                    <template v-else-if="hasPendingPayment">
                        Registra los abonos pendientes en
                        <span class="font-semibold text-zinc-700 dark:text-zinc-200">Entregas y abonos</span>.
                    </template>
                    <template v-else-if="hasNoPendingSteps">
                        No hay nada pendiente por registrar.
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

        <!-- Menú flotante de acciones (editar / eliminar) de entregas y abonos -->
        <Menu
            ref="actionMenu"
            id="ledger-menu"
            :model="actionMenuItems"
            :popup="true"
            class="!rounded-2xl !border !border-zinc-100 dark:!border-zinc-800 !shadow-xl !p-1.5 !min-w-[11rem]"
        />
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
