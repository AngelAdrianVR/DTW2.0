<script setup>
import { ref, computed } from 'vue';
import { Link, Head, useForm, router } from '@inertiajs/vue3';
import { useToast } from 'primevue/usetoast';
import AppLayout from '@/Layouts/AppLayout.vue';
import Button from 'primevue/button';
import ProgressBar from 'primevue/progressbar';
import Dialog from 'primevue/dialog';
import InputNumber from 'primevue/inputnumber';
import Calendar from 'primevue/calendar';
import Textarea from 'primevue/textarea';
import Toast from 'primevue/toast';
import Menu from 'primevue/menu';
import ConfirmDialog from 'primevue/confirmdialog';
import { useConfirm } from "primevue/useconfirm";
import { copyToClipboard, quoteShareUrl } from '@/utils/quoteShare';
import { isIncluded, itemsTotal } from '@/utils/quoteMoney';

// --- PROPS ---
const props = defineProps({
    quote: { type: Object, required: true },
    whatsappPhone: { type: String, default: null },
});

// --- STATE MANAGEMENT ---
const toast = useToast();
const confirm = useConfirm();
const isUpdatingStatus = ref(false);
const isPaymentDialogVisible = ref(false);
const isDateDialogVisible = ref(false);
const selectedStageLabel = ref('');
const isEditingPayment = ref(false);
const selectedPaymentId = ref(null);
const paymentMenu = ref();
const selectedPaymentForMenu = ref(null);

// --- FORMS ---
const invoiceForm = useForm({ invoice_file: null });
const replyForm = useForm({ body: '' });

// --- LINK PÚBLICO (WhatsApp) ---
const publicUrl = computed(() => props.quote.public_url || '');

const shareOnWhatsApp = () => {
    if (!publicUrl.value) return;

    window.open(quoteShareUrl(props.quote, publicUrl.value, props.whatsappPhone), '_blank', 'noopener');
};

const copyPublicLink = async () => {
    if (!publicUrl.value) return;

    const copied = await copyToClipboard(publicUrl.value);

    toast.add({
        severity: copied ? 'success' : 'error',
        summary: copied ? 'Link copiado' : 'No se pudo copiar',
        detail: copied ? 'Pégalo donde quieras enviarlo.' : publicUrl.value,
        life: 4000,
    });
};

// --- MENÚ ÚNICO DE COMPARTIR ---
const shareMenu = ref();

const toggleShareMenu = (event) => shareMenu.value?.toggle(event);

// La impresión se hace desde el link público: es el documento que ve el
// cliente y ya incluye su propia barra de acciones para imprimir o guardar PDF.
const openPrintableLink = () => {
    if (!publicUrl.value) return;

    window.open(publicUrl.value, '_blank', 'noopener');
};

const shareMenuItems = computed(() => {
    const items = [];

    if (publicUrl.value) {
        items.push(
            { label: 'Copiar link público', icon: 'pi pi-link', command: copyPublicLink },
            { label: 'Imprimir cotización', icon: 'pi pi-print', command: openPrintableLink },
            { label: 'Enviar por WhatsApp', icon: 'pi pi-whatsapp', command: shareOnWhatsApp },
        );
    }

    return items;
});

const shareStatusLabel = computed(() => {
    if (!props.quote.views_count) {
        return 'El cliente todavía no abre el link.';
    }

    const veces = props.quote.views_count === 1 ? 'vez' : 'veces';
    const last = props.quote.viewed_at ? ` · última ${formatDateShort(props.quote.viewed_at)}` : '';

    return `Link abierto ${props.quote.views_count} ${veces}${last}`;
});

// --- CONCEPTOS ---
const quoteItems = computed(() => props.quote.items || []);
const quotedItemsTotal = computed(() => itemsTotal(quoteItems.value));

// --- HILO CON EL CLIENTE ---
const conversation = computed(() => [...(props.quote.responses || [])].reverse());

// Evidencia de la aceptación hecha por el cliente desde el link público:
// última respuesta de tipo `accepted` (incluye IP, dispositivo y firma).
const acceptedResponse = computed(
    () => (props.quote.responses || []).find((response) => response.type === 'accepted') || null,
);

const acceptedDevice = computed(() => acceptedResponse.value?.device_info || null);

const acceptedDeviceDetails = computed(() => {
    const device = acceptedDevice.value;

    if (!device) return [];

    return [
        { label: 'Tipo de dispositivo', value: device.type },
        { label: 'Sistema operativo', value: device.os },
        { label: 'Navegador', value: device.browser },
        { label: 'Modelo', value: device.model },
        { label: 'Plataforma', value: device.platform },
        { label: 'Pantalla', value: device.screen },
        { label: 'Idioma', value: device.language },
        { label: 'Zona horaria', value: device.timezone },
    ].filter((detail) => detail.value);
});

const formatDateTime = (value) => {
    if (!value) return 'N/A';

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? 'N/A'
        : date.toLocaleString('es-MX', {
              day: '2-digit',
              month: 'short',
              year: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          });
};

const responseTitle = (response) => {
    if (response.type === 'accepted') return 'Aceptó la cotización';
    if (response.type === 'rejected') return 'Rechazó la cotización';

    return response.author === 'team' ? 'Respondió el equipo' : 'Comentario del cliente';
};

const sendReply = () => {
    replyForm.post(route('quotes.responses.store', props.quote.id), {
        preserveScroll: true,
        onSuccess: () => {
            replyForm.reset();
            toast.add({ severity: 'success', summary: 'Respuesta enviada', detail: 'El cliente la verá en el link de la cotización.', life: 3000 });
        },
        onError: () => {
            toast.add({ severity: 'error', summary: 'Error', detail: 'No se pudo enviar la respuesta.', life: 3000 });
        },
    });
};

const paymentForm = useForm({
    quote_id: props.quote.id,
    client_id: props.quote.client_id,
    amount: null,
    payment_date: new Date().toISOString().slice(0, 10),
    notes: '',
    receipt: null,
    _method: 'post', // Necesario para Laravel cuando enviamos archivos en PUT/PATCH
});

const dateForm = useForm({
    field: '',
    date: null,
});

// --- TIMELINE LOGIC (APPLE STYLE CON FECHAS) ---
const stages = computed(() => {
    const isRejected = props.quote.status === 'Rechazado';
    
    return [
        { id: 'Pendiente', label: 'Pendiente', icon: 'pi pi-history', color: 'bg-green-500', date: props.quote.created_at, dateField: 'created_at' },
        { id: 'Enviado', label: 'Enviado', icon: 'pi pi-send', color: 'bg-green-500', date: props.quote.sent_at, dateField: 'sent_at' },
        { id: isRejected ? 'Rechazado' : 'Aceptado', label: isRejected ? 'Rechazado' : 'Aceptado', icon: isRejected ? 'pi pi-times' : 'pi pi-check', color: isRejected ? 'bg-[#EF4444]' : 'bg-green-500', date: isRejected ? props.quote.rejected_at : props.quote.accepted_at, dateField: isRejected ? 'rejected_at' : 'accepted_at' },
        { id: 'Pagado', label: 'Pagado', icon: 'pi pi-verified', color: 'bg-green-500', date: props.quote.paid_at, dateField: 'paid_at' }
    ];
});

const currentStageIndex = computed(() => {
    return stages.value.findIndex(s => s.id === props.quote.status);
});

// Riel del stepper: el riel vive entre el 12.5% y el 87.5% del ancho, así que
// el relleno se escala a ese 75% disponible.
const progressFill = computed(() => {
    if (currentStageIndex.value <= 0) return '0%';
    return `${(currentStageIndex.value / (stages.value.length - 1)) * 75}%`;
});

// El avance siempre es verde esmeralda: no debe heredar el color de los ajustes.
const progressTone = 'from-emerald-400 to-emerald-500 dark:from-emerald-400/80 dark:to-emerald-500';

const currentStage = computed(() => stages.value[Math.max(currentStageIndex.value, 0)]);
const stepNumber = computed(() => Math.max(currentStageIndex.value, 0) + 1);

// Acción secundaria del stepper (rechazar / reactivar) sin duplicar botones
const statusToggle = computed(() => {
    if (props.quote.status === 'Rechazado') {
        return { id: 'Aceptado', label: 'Marcar como aceptada', icon: 'pi pi-check' };
    }

    if (['Enviado', 'Aceptado'].includes(props.quote.status)) {
        return { id: 'Rechazado', label: 'Marcar como rechazada', icon: 'pi pi-times' };
    }

    return null;
});

const stepState = (index) => {
    if (index < currentStageIndex.value) return 'done';
    if (index === currentStageIndex.value) return 'current';

    return 'todo';
};

const stepClasses = (index) => {
    const base = 'group relative flex h-11 w-11 items-center justify-center rounded-full text-sm font-bold transition-all duration-300';
    const clickable = canUpdateTo(stages.value[index].id) ? 'cursor-pointer hover:scale-105' : 'cursor-default';

    if (stepState(index) === 'todo') {
        // Fondo opaco también en oscuro: el riel no debe verse a través del paso.
        return `${base} bg-white text-gray-300 ring-1 ring-gray-300 dark:bg-zinc-800 dark:text-zinc-500 dark:ring-white/15 ${clickable}`;
    }

    if (stepState(index) === 'done') {
        return `${base} bg-emerald-500 text-white shadow-sm ring-4 ring-emerald-500/15 ${clickable}`;
    }

    const current = 'bg-emerald-500 text-white ring-4 ring-emerald-500/20';

    return `${base} shadow-md ${current} ${clickable}`;
};

const stepLabelClasses = (index) => {
    // Cada estado lleva fondo propio para tapar el riel que pasa por detrás.
    if (stepState(index) === 'todo') {
        return 'bg-gray-50 text-gray-400 ring-gray-200/80 dark:bg-zinc-800 dark:text-zinc-500 dark:ring-white/10';
    }

    if (stepState(index) === 'current') {
        // Verde esmeralda translúcido, como la pastilla de estado.
        return 'bg-emerald-500/10 text-emerald-600 ring-emerald-500/30 shadow-sm dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-400/30';
    }

    return 'bg-emerald-50 text-emerald-700 ring-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-400/25';
};

const canUpdateTo = (targetStatus) => {
    if (isUpdatingStatus.value) return false;
    
    const currentStatus = props.quote.status;
    
    if (currentStatus === 'Pendiente') {
        return ['Enviado', 'Pagado'].includes(targetStatus);
    }
    if (currentStatus === 'Enviado') {
        return ['Aceptado', 'Rechazado', 'Pagado'].includes(targetStatus);
    }
    if (currentStatus === 'Aceptado') {
        return ['Enviado', 'Rechazado', 'Pagado'].includes(targetStatus);
    }
    if (currentStatus === 'Rechazado') {
        return ['Aceptado', 'Enviado'].includes(targetStatus);
    }
    if (currentStatus === 'Pagado') {
        return ['Aceptado'].includes(targetStatus);
    }
    
    return false;
};

const changeQuoteStatus = (newStatus) => {
    if (!canUpdateTo(newStatus)) return;
    
    const payload = { status: newStatus };

    // Si pasa a Pagado, enviamos la fecha del último pago para evitar que se ponga la fecha actual
    if (newStatus === 'Pagado' && props.quote.payments && props.quote.payments.length > 0) {
        const latestPayment = [...props.quote.payments].sort((a, b) => new Date(b.payment_date) - new Date(a.payment_date))[0];
        payload.date = latestPayment.payment_date;
    }
    
    isUpdatingStatus.value = true;
    router.put(route('quotes.updateStatus', { quote: props.quote.id }), payload, {
        preserveScroll: true,
        onSuccess: () => {
            toast.add({ severity: 'success', summary: 'Éxito', detail: 'Estado actualizado correctamente.', life: 3000 });
        },
        onError: () => {
            toast.add({ severity: 'error', summary: 'Error', detail: 'No se pudo actualizar el estado.', life: 3000 });
        },
        onFinish: () => {
            isUpdatingStatus.value = false;
        }
    });
};

// Función para actualizar el estado automáticamente cuando se salda la cuenta
const checkAutoStatusUpdate = () => {
    setTimeout(() => {
        if (remainingBalance.value <= 0 && props.quote.status !== 'Pagado') {
            changeQuoteStatus('Pagado');
        } else if (remainingBalance.value > 0 && props.quote.status === 'Pagado') {
            changeQuoteStatus('Aceptado'); 
        }
    }, 300); // 300ms de retraso para asegurar que los props estén actualizados
};

// --- DATE EDITOR LOGIC ---
const openDateEditor = (stage) => {
    selectedStageLabel.value = stage.label;
    dateForm.field = stage.dateField;
    // Si ya hay fecha, la precarga en el calendario, si no, usa la fecha actual
    dateForm.date = stage.date ? new Date(stage.date) : new Date();
    isDateDialogVisible.value = true;
};

const submitDateChange = () => {
    // Formatear la fecha para evitar problemas de zona horaria con Javascript (YYYY-MM-DD HH:mm:ss)
    const formattedDate = dateForm.date.toISOString().slice(0, 19).replace('T', ' ');
    
    dateForm.transform((data) => ({
        ...data,
        date: formattedDate
    })).put(route('quotes.updateDates', props.quote.id), {
        preserveScroll: true,
        onSuccess: () => {
            isDateDialogVisible.value = false;
            toast.add({ severity: 'success', summary: 'Éxito', detail: 'Fecha actualizada correctamente.', life: 3000 });
        },
        onError: () => {
            toast.add({ severity: 'error', summary: 'Error', detail: 'Hubo un problema al guardar la fecha.', life: 3000 });
        }
    });
};

// --- SUBMIT INVOICE ---
const submitInvoice = () => {
    invoiceForm.post(route('quotes.invoices.store', props.quote.id), {
        preserveScroll: true,
        onSuccess: () => {
            invoiceForm.reset('invoice_file');
            const fileInput = document.getElementById('invoice-input');
            if (fileInput) fileInput.value = '';
            toast.add({ severity: 'success', summary: 'Éxito', detail: 'Archivo adjuntado correctamente', life: 3000 });
        },
    });
};

const invoices = computed(() => props.quote.media?.filter(file => file.collection_name === 'invoices') || []);

// --- PAYMENT LOGIC ---
const totalPaid = computed(() => {
    if (!props.quote.payments) return 0;
    return props.quote.payments.reduce((sum, p) => sum + parseFloat(p.amount), 0);
});

// Total contractual: lo aceptado si el cliente ya decidió, si no lo cotizado.
// Se toma del servidor (`final_amount`) para que el saldo nunca difiera del
// que calcula QuoteBalanceService.
const contractTotal = computed(() => {
    const value = parseFloat(props.quote.final_amount);

    return Number.isFinite(value) ? value : 0;
});

// Total cotizado con IVA y retención, para comparar cuando el cliente dejó
// servicios fuera.
const quotedFinal = computed(() => {
    if (props.quote.accepted_subtotal === null) {
        return contractTotal.value;
    }

    const base = parseFloat(props.quote.amount) || 0;
    const discount = parseFloat(props.quote.percentage_discount) || 0;
    let amount = base - (base * discount) / 100;

    // La retención se recalcula sobre el monto cotizado (el guardado es el de
    // lo aceptado, que puede ser menor).
    const isr = props.quote.needs_invoice && props.quote.client?.regimen_fiscal === 'persona_moral'
        ? Math.round(amount * 0.0125 * 100) / 100
        : 0;

    if (props.quote.needs_invoice) {
        amount *= 1.16;
    }

    amount -= isr;

    return Math.max(0, amount);
});

const remainingBalance = computed(() => {
    return Math.max(0, contractTotal.value - totalPaid.value);
});

const openPaymentDialog = () => {
    isEditingPayment.value = false;
    paymentForm.reset();
    paymentForm.clearErrors();
    paymentForm.quote_id = props.quote.id;
    paymentForm.client_id = props.quote.client_id;
    paymentForm.amount = remainingBalance.value > 0 ? remainingBalance.value : null;
    paymentForm._method = 'post';
    isPaymentDialogVisible.value = true;
};

const openEditPaymentDialog = (payment) => {
    isEditingPayment.value = true;
    selectedPaymentId.value = payment.id;
    paymentForm.clearErrors();
    
    paymentForm.amount = parseFloat(payment.amount);
    paymentForm.payment_date = new Date(payment.payment_date);
    paymentForm.notes = payment.notes || '';
    paymentForm.receipt = null; 
    paymentForm._method = 'put'; 

    isPaymentDialogVisible.value = true;
};

const closePaymentDialog = () => {
    isPaymentDialogVisible.value = false;
    setTimeout(() => {
        paymentForm.reset();
        isEditingPayment.value = false;
        selectedPaymentId.value = null;
    }, 200);
};

const submitPayment = () => {
    if (isEditingPayment.value) {
        paymentForm.post(route('client-payments.update', selectedPaymentId.value), {
            preserveScroll: true,
            onSuccess: () => {
                closePaymentDialog();
                toast.add({ severity: 'success', summary: 'Éxito', detail: 'Pago actualizado correctamente', life: 3000 });
                checkAutoStatusUpdate();
            },
            onError: (errors) => {
                const errorMessages = Object.values(errors).join(' ');
                toast.add({ severity: 'error', summary: 'Error', detail: errorMessages || 'No se pudo actualizar el pago.', life: 3000 });
            }
        });
    } else {
        paymentForm.post(route('client-payments.store'), {
            preserveScroll: true,
            onSuccess: () => {
                closePaymentDialog();
                toast.add({ severity: 'success', summary: 'Éxito', detail: 'Pago registrado correctamente', life: 3000 });
                checkAutoStatusUpdate();
            },
            onError: (errors) => {
                const errorMessages = Object.values(errors).join(' ');
                toast.add({ severity: 'error', summary: 'Error', detail: errorMessages || 'No se pudo registrar el pago.', life: 3000 });
            }
        });
    }
};

const confirmDeletePayment = (payment) => {
    confirm.require({
        message: '¿Estás seguro de que quieres eliminar este pago? Esta acción actualizará el saldo y el estado de la cotización si es necesario.',
        header: 'Confirmar Eliminación',
        icon: 'pi pi-exclamation-triangle',
        acceptClass: '!bg-red-600 hover:!bg-red-700 !border-0 !rounded-xl !px-4 !py-2 !text-[var(--primary-text-color)]',
        acceptLabel: 'Sí, eliminar',
        rejectLabel: 'Cancelar',
        rejectClass: 'p-button-text !text-zinc-600 dark:!text-zinc-600 !rounded-xl !px-4 !py-2 hover:!bg-zinc-100',
        accept: () => {
            router.delete(route('client-payments.destroy', payment.id), {
                preserveScroll: true,
                onSuccess: () => {
                    toast.add({ severity: 'success', summary: 'Éxito', detail: 'Pago eliminado correctamente', life: 3000 });
                    checkAutoStatusUpdate();
                },
                onError: () => {
                    toast.add({ severity: 'error', summary: 'Error', detail: 'Hubo un problema al eliminar el pago.', life: 3000 });
                }
            });
        }
    });
};

const togglePaymentMenu = (event, payment) => {
    selectedPaymentForMenu.value = payment;
    paymentMenu.value.toggle(event);
};

const paymentMenuItems = computed(() => {
    if (!selectedPaymentForMenu.value) return [];
    
    return [
        {
            label: 'Editar',
            icon: 'pi pi-pencil',
            command: () => openEditPaymentDialog(selectedPaymentForMenu.value)
        },
        {
            label: 'Eliminar',
            icon: 'pi pi-trash',
            command: () => confirmDeletePayment(selectedPaymentForMenu.value)
        }
    ];
});

// --- HELPERS ---

// Estado sin "chip": punto de color + texto (look de documento, no de dashboard)
const statusDot = computed(() => {
    const map = {
        'Pendiente': 'bg-blue-500',
        'Enviado': 'bg-amber-500',
        'Aceptado': 'bg-emerald-500',
        'Rechazado': 'bg-rose-500',
        'Pagado': 'bg-emerald-600',
    };

    return map[props.quote.status] || 'bg-gray-400 dark:bg-zinc-500';
});

const statusText = computed(() => {
    const map = {
        'Pendiente': 'text-blue-600 dark:text-blue-300',
        'Enviado': 'text-amber-600 dark:text-amber-300',
        'Aceptado': 'text-emerald-600 dark:text-emerald-300',
        'Rechazado': 'text-rose-600 dark:text-rose-300',
        'Pagado': 'text-emerald-700 dark:text-emerald-400',
    };

    return map[props.quote.status] || 'text-gray-500 dark:text-zinc-400';
});

const formatDate = (dateString) => {
    if (!dateString) return 'N/A';
    const date = new Date(dateString);
    date.setMinutes(date.getMinutes() + date.getTimezoneOffset());
    return date.toLocaleDateString('es-MX', { day: 'numeric', month: 'long', year: 'numeric' });
};

const formatDateShort = (dateString) => {
    if (!dateString) return '';
    const date = new Date(dateString);
    date.setMinutes(date.getMinutes() + date.getTimezoneOffset());
    return date.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }).replace('.', '');
};

const quoteCurrency = computed(() => (props.quote.currency === 'USD' ? 'USD' : 'MXN'));

const formatCurrency = (value) => {
    const numericValue = parseFloat(value);
    if (isNaN(numericValue)) return '$0.00';

    const currency = quoteCurrency.value;

    return new Intl.NumberFormat(currency === 'USD' ? 'en-US' : 'es-MX', {
        style: 'currency',
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(numericValue);
};

const deleteFile = (fileId) => {
    confirm.require({
        message: '¿Estás seguro de que quieres eliminar este archivo adjunto?',
        header: 'Confirmar Eliminación',
        icon: 'pi pi-info-circle',
        acceptClass: 'p-button-danger',
        acceptLabel: 'Eliminar',
        rejectLabel: 'Cancelar',
        accept: () => {
            router.delete(route('quotes.invoices.destroy', { quote: props.quote.id, media: fileId }), { preserveScroll: true });
        }
    });
};

const getReceiptUrl = (payment) => {
    if (payment.media && payment.media.length > 0) return payment.media[0].original_url;
    if (payment.receipt_path || payment.receipt) return '/storage/' + (payment.receipt_path || payment.receipt);
    if (payment.receipt_url) return payment.receipt_url;
    return null;
};

// HELPER PARA IDENTIFICAR TIPO DE ARCHIVO
const getFileInfo = (fileName) => {
    if (!fileName) return { icon: 'pi pi-file', colorClass: 'bg-gray-50 text-gray-500 dark:bg-gray-900/20 dark:text-gray-400', label: 'Desconocido' };
    
    const ext = fileName.split('.').pop().toLowerCase();
    
    switch (ext) {
        case 'pdf': 
            return { icon: 'pi pi-file-pdf', colorClass: 'bg-red-50 text-red-600 dark:bg-red-900/20 dark:text-red-400', label: 'PDF' };
        case 'xml': 
            return { icon: 'pi pi-code', colorClass: 'bg-purple-50 text-purple-600 dark:bg-purple-900/20 dark:text-purple-400', label: 'XML' };
        case 'jpg':
        case 'jpeg':
        case 'png': 
            return { icon: 'pi pi-image', colorClass: 'bg-blue-50 text-blue-600 dark:bg-blue-900/20 dark:text-blue-400', label: ext.toUpperCase() };
        default: 
            return { icon: 'pi pi-file', colorClass: 'bg-gray-50 text-gray-600 dark:bg-gray-900/20 dark:text-gray-400', label: ext.toUpperCase() };
    }
};

// --- PRESENTACIÓN (rediseño de la vista) ---

// Pastilla de estado: siempre verde esmeralda translúcido, sin heredar el tema.
const statusTheme = computed(() => ({
    pill: 'bg-emerald-500/10 text-emerald-600 ring-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-400/30',
    dot: 'bg-emerald-500',
    halo: 'ring-emerald-500/15',
}));

// Avance de cobranza: porcentaje pagado del total contractual.
const paidProgress = computed(() => {
    if (contractTotal.value <= 0) return 0;

    const percent = (totalPaid.value / contractTotal.value) * 100;

    return Math.min(100, Math.round(percent));
});
</script>

<template>
    <Head :title="`Cotización #${quote.id}`" />

    <AppLayout title="Detalle de Cotización">
        <Toast />
        <ConfirmDialog />

        <!-- El ancho se ancla al mismo contenedor del navbar del AppLayout
             (max-w-7xl) para que la vista nunca sobresalga del header. -->
        <div class="mx-auto w-full max-w-7xl pb-10">

            <!-- ══ Ruta, estatus y folio (fuera del recuadro) ═════════════ -->
            <div class="mb-3 px-1">
                <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
                    <Link :href="route('quotes.index')"
                        class="group inline-flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 transition hover:text-[#6c5b7b] dark:text-zinc-500 dark:hover:text-purple-300">
                        <i class="pi pi-arrow-left text-[9px] transition-transform group-hover:-translate-x-0.5"></i>
                        Cotizaciones
                    </Link>

                    <!-- Estatus actual -->
                    <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[10px] font-bold uppercase tracking-[0.14em] ring-1 ring-inset"
                        :class="statusTheme.pill">
                        <span class="flex h-1.5 w-1.5 rounded-full ring-4" :class="[statusTheme.dot, statusTheme.halo]"></span>
                        {{ quote.status }}
                    </span>
                </div>

                <!-- Folio y acciones principales, al mismo nivel -->
                <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
                    <p class="min-w-0 break-words text-[1.6rem] font-extrabold leading-tight tracking-tight text-gray-900 dark:text-white sm:text-[2.1rem]">
                        Cotización <span class="font-light text-gray-300 dark:text-zinc-600">#</span>{{ quote.id }}
                    </p>

                    <div class="ml-auto flex shrink-0 flex-wrap items-center gap-2">
                        <!-- Un solo botón que agrupa: copiar, imprimir y WhatsApp -->
                        <button type="button" @click="toggleShareMenu"
                            class="group inline-flex h-10 items-center gap-2 rounded-full border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-600 shadow-sm transition hover:-translate-y-px hover:border-[var(--primary-color)] hover:text-gray-900 hover:shadow dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-300 dark:hover:border-[var(--primary-color)] dark:hover:text-white">
                            <i class="pi pi-share-alt text-[13px] text-[var(--primary-color)]"></i>
                            <span class="hidden sm:inline">Compartir</span>
                            <i class="pi pi-angle-down text-[10px] text-gray-400 transition-transform group-hover:translate-y-0.5"></i>
                        </button>
                        <Menu ref="shareMenu" :model="shareMenuItems" popup />

                        <Link v-if="quote.status !== 'Pagado'" :href="route('quotes.edit', quote.id)"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-full bg-[var(--primary-color)] px-5 text-sm font-semibold !text-[var(--primary-text-color)] shadow-[0_12px_26px_-16px_rgba(15,23,42,0.45)] transition hover:-translate-y-px hover:bg-[var(--primary-hover-color)]">
                            <i class="pi pi-pencil text-[12px]"></i> Editar
                        </Link>
                        <!-- Pagado es un estado contable: se edita regresando a Aceptado -->
                        <span v-else v-tooltip.top="'Para editar, regresa la cotización a Aceptado'"
                            class="inline-flex h-10 cursor-default items-center justify-center gap-2 rounded-full border border-dashed border-gray-200 px-4 text-sm font-semibold text-gray-400 dark:border-zinc-700 dark:text-zinc-600">
                            <i class="pi pi-lock text-[12px]"></i> Editar
                        </span>
                    </div>
                </div>

                <!-- Veces que el cliente ha abierto el link público -->
                <div class="mt-2 flex flex-wrap items-center gap-2 text-[11px] sm:text-xs">
                    <span class="inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-1 font-medium ring-1 ring-inset"
                        :class="quote.views_count
                            ? 'bg-emerald-500/10 text-emerald-600 ring-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-400/30'
                            : 'bg-gray-50 text-gray-500 ring-gray-200/70 dark:bg-white/5 dark:text-zinc-400 dark:ring-white/10'">
                        <i class="pi pi-eye text-[10px]"></i>
                        {{ shareStatusLabel }}
                    </span>
                </div>
            </div>

            <!-- ══ Avance de la cotización ══════════════════════════════ -->
            <section class="mt-4 rounded-2xl border border-gray-100 bg-white p-4 shadow-sm dark:border-zinc-800 dark:bg-zinc-900 sm:p-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-gray-400 dark:text-zinc-500">Avance de la cotización</p>
                        <p class="mt-1 text-sm font-bold text-gray-900 dark:text-white">
                            <span class="font-medium text-gray-400 dark:text-zinc-500">Paso {{ stepNumber }} de {{ stages.length }}</span>
                            <span class="mx-1.5 text-gray-300 dark:text-zinc-600">·</span>{{ currentStage.label }}
                        </p>
                    </div>

                    <button v-if="statusToggle" type="button" @click="changeQuoteStatus(statusToggle.id)" :disabled="isUpdatingStatus"
                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-bold transition disabled:opacity-50"
                        :class="statusToggle.id === 'Rechazado'
                            ? 'text-rose-500 hover:bg-rose-500/10 dark:text-rose-400'
                            : 'text-emerald-600 hover:bg-emerald-500/10 dark:text-emerald-400'">
                        <i :class="[statusToggle.icon, 'text-[10px]']"></i>
                        {{ statusToggle.label }}
                    </button>
                </div>

                <div class="relative mt-6">
                    <!-- Riel y avance (los pasos miden 44px: el riel cruza su centro) -->
                    <div class="absolute left-[12.5%] right-[12.5%] top-[19px] h-1.5 rounded-full bg-gray-200/80 dark:bg-white/10"></div>
                    <div class="absolute left-[12.5%] top-[19px] h-1.5 rounded-full bg-gradient-to-r transition-all duration-700 ease-out"
                        :class="progressTone" :style="{ width: progressFill }"></div>

                    <!-- Pasos -->
                    <div class="relative grid grid-cols-4">
                        <div v-for="(stage, index) in stages" :key="stage.id" class="flex min-w-0 flex-col items-center text-center">
                            <button type="button" @click="changeQuoteStatus(stage.id)" :disabled="!canUpdateTo(stage.id)"
                                :class="[stepClasses(index), isUpdatingStatus && canUpdateTo(stage.id) ? 'opacity-60' : '']">
                                <span v-if="canUpdateTo(stage.id)"
                                    class="pointer-events-none absolute -top-9 left-1/2 z-20 hidden -translate-x-1/2 whitespace-nowrap rounded-xl bg-gray-900 px-2.5 py-1 text-[10px] font-bold text-white opacity-0 shadow-lg transition-opacity duration-200 group-hover:opacity-100 sm:block dark:bg-white dark:text-gray-900">
                                    Cambiar a {{ stage.label }}
                                </span>
                                <i v-if="isUpdatingStatus && canUpdateTo(stage.id)" class="pi pi-spinner pi-spin text-xs"></i>
                                <i v-else :class="stage.icon" class="text-xs"></i>
                            </button>

                            <p class="relative z-10 mt-2 inline-flex max-w-full items-center justify-center rounded-full px-2 py-0.5 text-[11px] font-semibold leading-none ring-1 ring-inset transition-colors"
                                :class="stepLabelClasses(index)">{{ stage.label }}</p>

                            <button v-if="index <= currentStageIndex" type="button" @click="openDateEditor(stage)"
                                class="mt-1 inline-flex max-w-full items-center gap-1 rounded-full px-2 py-1 text-[9px] font-semibold text-gray-400 transition hover:bg-gray-100 hover:text-gray-700 dark:text-zinc-500 dark:hover:bg-white/10 dark:hover:text-zinc-200">
                                <i class="pi pi-calendar text-[8px]"></i>
                                <span class="truncate capitalize">{{ stage.date ? formatDateShort(stage.date) : 'Definir' }}</span>
                            </button>
                            <span v-else class="mt-1 block h-[26px]"></span>
                        </div>
                    </div>
                </div>

                <p class="mt-2 text-center text-[10px] font-medium text-gray-400 dark:text-zinc-600">
                    Toca un paso para actualizar el estado · las fechas se editan con el calendario
                </p>
            </section>

            <!-- ══ Contenido ════════════════════════════════════════════ -->
            <div class="mt-4 grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <!-- Columna principal -->
                <div class="min-w-0 space-y-4 xl:col-span-8">
                    <!-- Información general -->
                    <section class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[12px] text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300">
                                    <i class="pi pi-info-circle"></i>
                                </span>
                                <h3 class="text-sm font-bold text-gray-900 dark:text-white">Información general</h3>
                            </div>
                            <span class="text-[10px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">
                                {{ quoteItems.length }} conceptos
                            </span>
                        </div>

                        <div class="p-4 sm:p-5">
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <!-- Cliente -->
                                <div class="flex items-center gap-3 rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-[#6c5b7b] to-[#4b3f5b] text-sm font-bold uppercase text-white">
                                        {{ quote.client?.name ? quote.client.name.charAt(0) : '?' }}
                                    </div>
                                    <div class="min-w-0">
                                        <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Cliente</p>
                                        <p class="truncate text-sm font-semibold text-gray-900 dark:text-white">{{ quote.client?.name || 'Sin cliente' }}</p>
                                        <p class="truncate text-[10px] text-gray-400 dark:text-zinc-500">{{ quote.client?.tax_id || 'Sin RFC' }}</p>
                                    </div>
                                </div>

                                <!-- Vigencia -->
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Vigencia</p>
                                    <p class="mt-1 truncate text-sm font-semibold capitalize text-gray-900 dark:text-white">{{ formatDate(quote.valid_until) }}</p>
                                    <p class="mt-0.5 inline-flex items-center gap-1 text-[10px] text-gray-400 dark:text-zinc-500">
                                        <i class="pi pi-calendar text-[9px]"></i> Fecha límite de la propuesta
                                    </p>
                                </div>

                                <!-- Duración -->
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Duración estimada</p>
                                    <p class="mt-1 truncate text-sm font-semibold text-gray-900 dark:text-white">
                                        {{ quote.work_days ? `${quote.work_days} días hábiles` : 'Por definir' }}
                                    </p>
                                    <p class="mt-0.5 inline-flex items-center gap-1 text-[10px] text-gray-400 dark:text-zinc-500">
                                        <i class="pi pi-stopwatch text-[9px]"></i> Tiempo de entrega
                                    </p>
                                </div>

                                <!-- Forma de pago -->
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Forma de pago</p>
                                    <p class="mt-1 truncate text-sm font-semibold text-gray-900 dark:text-white">{{ quote.payment_type || 'Por definir' }}</p>
                                    <p class="mt-0.5 inline-flex items-center gap-1 text-[10px] text-gray-400 dark:text-zinc-500">
                                        <i class="pi pi-credit-card text-[9px]"></i> {{ quote.needs_invoice ? 'Con factura' : 'Sin factura' }}
                                    </p>
                                </div>
                            </div>

                            <!-- Alcances / notas -->
                            <div v-if="quote.description" class="mt-3 rounded-xl bg-gray-50/70 p-4 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Alcances y notas</p>
                                <div class="prose-sm mt-2 max-w-none whitespace-pre-wrap break-words leading-relaxed text-gray-600 dark:text-zinc-300" v-html="quote.description"></div>
                            </div>
                        </div>
                    </section>

                    <!-- Servicios cotizados: qué aceptó y qué dejó fuera el cliente -->
                    <section v-if="quoteItems.length" class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[12px] text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300">
                                    <i class="pi pi-list"></i>
                                </span>
                                <h3 class="text-sm font-bold text-gray-900 dark:text-white">Servicios cotizados</h3>
                            </div>
                            <span class="text-[10px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">{{ quoteItems.length }} conceptos</span>
                        </div>

                        <div class="px-4 py-2 sm:px-5">
                            <ul class="divide-y divide-gray-100 dark:divide-zinc-800">
                                <li v-for="item in quoteItems" :key="item.id" class="flex items-start justify-between gap-4 py-3">
                                    <div class="flex min-w-0 items-start gap-2.5">
                                        <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[10px]"
                                            :class="item.is_selected
                                                ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300'
                                                : 'bg-gray-100 text-gray-400 dark:bg-white/5 dark:text-zinc-500'">
                                            <i :class="item.is_selected ? 'pi pi-check' : 'pi pi-minus'"></i>
                                        </span>
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <p class="text-sm font-semibold text-gray-800 dark:text-zinc-100">{{ item.name }}</p>
                                                <span v-if="item.is_selected" class="rounded-full bg-emerald-50 px-2 py-0.5 text-[9px] font-black uppercase tracking-wider text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300">Aceptado</span>
                                                <span v-else-if="quote.accepted_subtotal !== null" class="rounded-full bg-gray-100 px-2 py-0.5 text-[9px] font-black uppercase tracking-wider text-gray-400 dark:bg-white/5 dark:text-zinc-500">No aceptado</span>
                                                <span v-if="item.included_in_name" class="rounded-full bg-[#6c5b7b]/10 px-2 py-0.5 text-[9px] font-black uppercase tracking-wider text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">Incluido en: {{ item.included_in_name }}</span>
                                            </div>
                                            <p v-if="item.description" class="mt-1 break-words text-xs leading-relaxed text-gray-500 dark:text-zinc-400">{{ item.description }}</p>
                                            <p class="mt-1 text-[10px] font-medium text-gray-400 dark:text-zinc-500">
                                                <template v-if="quote.show_item_quantities !== false">{{ item.quantity }} × </template>
                                                {{ isIncluded(item) ? 'Incluido' : formatCurrency(item.unit_price) }}
                                            </p>
                                        </div>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        <p class="text-sm font-bold text-gray-900 dark:text-zinc-100">{{ isIncluded(item) ? 'Incluido' : formatCurrency(item.subtotal) }}</p>
                                    </div>
                                </li>
                            </ul>
                        </div>

                        <div class="grid grid-cols-2 gap-2 border-t border-gray-100 bg-gray-50/50 p-4 dark:border-zinc-800 dark:bg-white/[0.02] sm:px-5">
                            <div class="rounded-xl bg-white px-3 py-2 ring-1 ring-inset ring-gray-100 dark:bg-white/5 dark:ring-white/10">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Total cotizado</p>
                                <p class="mt-0.5 break-words text-sm font-extrabold text-gray-900 tabular-nums dark:text-white">{{ formatCurrency(quotedItemsTotal) }}</p>
                            </div>
                            <div v-if="quote.accepted_subtotal !== null"
                                class="rounded-xl bg-emerald-50 px-3 py-2 ring-1 ring-inset ring-emerald-500/20 dark:bg-emerald-500/10 dark:ring-emerald-400/20">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-emerald-600/80 dark:text-emerald-300/80">Aceptado</p>
                                <p class="mt-0.5 break-words text-sm font-extrabold text-emerald-700 tabular-nums dark:text-emerald-300">{{ formatCurrency(quote.accepted_subtotal) }}</p>
                            </div>
                            <div v-else class="rounded-xl bg-white px-3 py-2 ring-1 ring-inset ring-gray-100 dark:bg-white/5 dark:ring-white/10">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Sin respuesta</p>
                                <p class="mt-0.5 text-sm font-extrabold text-gray-400 dark:text-zinc-500">Pendiente</p>
                            </div>
                        </div>
                    </section>

                    <!-- Evidencia de aceptación: hora, IP, dispositivo y firma -->
                    <section v-if="quote.accepted_at || acceptedResponse"
                        class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-50 text-[12px] text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300">
                                    <i class="pi pi-verified"></i>
                                </span>
                                <div class="min-w-0">
                                    <h3 class="text-sm font-bold text-gray-900 dark:text-white">Evidencia de aceptación</h3>
                                    <p class="mt-0.5 text-[11px] leading-snug text-gray-400 dark:text-zinc-500">
                                        Quién aceptó, cuándo y desde qué dispositivo quedó registrado.
                                    </p>
                                </div>
                            </div>
                            <span v-if="acceptedResponse?.signature"
                                class="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-[9px] font-black uppercase tracking-wider text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300">
                                Firmada
                            </span>
                        </div>

                        <div class="space-y-3 p-4 sm:p-5">
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Fecha y hora</p>
                                    <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">
                                        {{ formatDateTime(quote.accepted_at || acceptedResponse.created_at) }}
                                    </p>
                                </div>
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Aceptó</p>
                                    <p class="mt-1 truncate text-sm font-semibold text-gray-900 dark:text-white">
                                        {{ acceptedResponse?.author_name || quote.client?.name || 'Cliente' }}
                                    </p>
                                    <p v-if="acceptedResponse?.author_email" class="truncate text-[10px] text-gray-400 dark:text-zinc-500">
                                        {{ acceptedResponse.author_email }}
                                    </p>
                                </div>
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Dirección IP</p>
                                    <p class="mt-1 break-all font-mono text-sm font-semibold text-gray-900 dark:text-white">
                                        {{ acceptedResponse?.ip_address || 'No registrada' }}
                                    </p>
                                </div>
                                <div class="rounded-xl bg-gray-50/80 p-3.5 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:ring-white/10">
                                    <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">Dispositivo</p>
                                    <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">
                                        {{ acceptedDevice
                                            ? [acceptedDevice.type, acceptedDevice.model || acceptedDevice.os].filter(Boolean).join(' · ')
                                            : (acceptedResponse ? 'Sin datos del dispositivo' : 'Aceptada desde el panel') }}
                                    </p>
                                    <p v-if="acceptedDevice?.os" class="truncate text-[10px] text-gray-400 dark:text-zinc-500">
                                        {{ [acceptedDevice.os, acceptedDevice.browser].filter(Boolean).join(' · ') }}
                                    </p>
                                </div>
                            </div>

                            <div v-if="acceptedDeviceDetails.length"
                                class="rounded-xl border border-gray-100 p-3.5 dark:border-zinc-800">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">
                                    Detalle del dispositivo
                                </p>
                                <dl class="mt-2 grid grid-cols-1 gap-x-4 gap-y-2 text-xs sm:grid-cols-2 lg:grid-cols-3">
                                    <div v-for="detail in acceptedDeviceDetails" :key="detail.label" class="min-w-0">
                                        <dt class="text-[10px] font-medium text-gray-400 dark:text-zinc-500">{{ detail.label }}</dt>
                                        <dd class="truncate font-semibold text-gray-700 dark:text-zinc-200">{{ detail.value }}</dd>
                                    </div>
                                </dl>
                            </div>

                            <div v-if="acceptedResponse?.user_agent">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">
                                    Navegador (User-Agent)
                                </p>
                                <p class="mt-1 break-all rounded-xl bg-gray-50 px-3 py-2 font-mono text-[10px] leading-relaxed text-gray-500 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:text-zinc-400 dark:ring-white/10">
                                    {{ acceptedResponse.user_agent }}
                                </p>
                            </div>

                            <div v-if="acceptedResponse?.signature">
                                <p class="text-[9px] font-bold uppercase tracking-[0.12em] text-gray-400 dark:text-zinc-500">
                                    Firma digital del cliente
                                </p>
                                <div class="mt-1.5 inline-block max-w-full rounded-xl border border-gray-200 bg-white p-2 dark:border-zinc-700">
                                    <img :src="acceptedResponse.signature" alt="Firma digital del cliente"
                                        class="h-28 w-auto max-w-full object-contain">
                                </div>
                            </div>

                            <p v-if="!acceptedResponse"
                                class="rounded-xl bg-gray-50/70 px-3 py-2 text-[11px] text-gray-400 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:text-zinc-500 dark:ring-white/10">
                                La aceptación se marcó manualmente desde el panel, por eso no hay IP, dispositivo ni firma del cliente.
                            </p>
                        </div>
                    </section>

                    <!-- Hilo con el cliente: lo que escribe el equipo se ve en el link público -->
                    <section class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[12px] text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300">
                                    <i class="pi pi-comments"></i>
                                </span>
                                <div class="min-w-0">
                                    <h3 class="text-sm font-bold text-gray-900 dark:text-white">Conversación con el cliente</h3>
                                    <p class="mt-0.5 text-[11px] leading-snug text-gray-400 dark:text-zinc-500">
                                        Aquí quedan las decisiones y dudas. El cliente ve este hilo en el link de la cotización.
                                    </p>
                                </div>
                            </div>
                            <span v-if="conversation.length" class="shrink-0 rounded-full bg-gray-50 px-2 py-0.5 text-[10px] font-bold text-gray-400 ring-1 ring-inset ring-gray-200/70 dark:bg-white/5 dark:text-zinc-500 dark:ring-white/10">
                                {{ conversation.length }}
                            </span>
                        </div>

                        <div class="p-4 sm:p-5">
                            <div v-if="conversation.length" class="custom-scrollbar max-h-80 space-y-3 overflow-y-auto pr-1">
                                <div v-for="response in conversation" :key="response.id" class="flex gap-2.5">
                                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-bold"
                                        :class="response.author === 'team' ? 'bg-[#6c5b7b]/10 text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300' : 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'">
                                        {{ (response.author_name || (response.author === 'team' ? 'D' : 'C')).charAt(0).toUpperCase() }}
                                    </div>
                                    <div class="min-w-0 flex-1 rounded-2xl px-3.5 py-2.5 ring-1 ring-inset"
                                        :class="response.author === 'team'
                                            ? 'bg-[#6c5b7b]/[0.06] ring-[#6c5b7b]/10 dark:bg-purple-500/10 dark:ring-purple-400/15'
                                            : 'bg-gray-50 ring-gray-100 dark:bg-white/[0.04] dark:ring-white/10'">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-[11px] font-bold text-gray-700 dark:text-zinc-200">
                                                {{ response.author_name || (response.author === 'team' ? 'DTW' : 'Cliente') }}
                                                <span class="ml-1 font-normal text-gray-400 dark:text-zinc-500">· {{ responseTitle(response) }}</span>
                                            </p>
                                            <span class="text-[10px] text-gray-400 dark:text-zinc-500">{{ formatDateShort(response.created_at) }}</span>
                                        </div>
                                        <p v-if="response.body" class="mt-1 whitespace-pre-wrap break-words text-xs leading-relaxed text-gray-600 dark:text-zinc-300">{{ response.body }}</p>
                                        <p v-if="response.subtotal" class="mt-1 text-[10px] font-semibold text-emerald-600 dark:text-emerald-400">
                                            Total aceptado: {{ formatCurrency(response.subtotal) }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <p v-else class="rounded-xl bg-gray-50/70 px-3.5 py-6 text-center text-xs italic text-gray-400 ring-1 ring-inset ring-gray-100 dark:bg-white/[0.03] dark:text-zinc-500 dark:ring-white/10">
                                Todavía no hay mensajes en este hilo.
                            </p>

                            <form @submit.prevent="sendReply" class="mt-4 space-y-2">
                                <Textarea v-model="replyForm.body" rows="3" autoResize class="w-full !text-sm"
                                    placeholder="Escribe una respuesta para el cliente..." />
                                <small v-if="replyForm.errors.body" class="p-error">{{ replyForm.errors.body }}</small>
                                <div class="flex items-center justify-between gap-2">
                                    <p class="hidden text-[10px] font-medium text-gray-400 sm:block dark:text-zinc-500">
                                        <i class="pi pi-eye mr-1 text-[9px]"></i> Visible para el cliente
                                    </p>
                                    <Button type="submit" label="Responder" icon="pi pi-send" size="small" rounded
                                        class="font-semibold !text-[var(--primary-text-color)]"
                                        :loading="replyForm.processing" :disabled="!replyForm.body" />
                                </div>
                            </form>
                        </div>
                    </section>
                </div>

                <!-- Columna derecha: finanzas y acciones -->
                <div class="min-w-0 space-y-4 xl:col-span-4">
                    <!-- Resumen financiero -->
                    <section class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[12px] text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300">
                                    <i class="pi pi-chart-pie"></i>
                                </span>
                                <h3 class="text-sm font-bold text-gray-900 dark:text-white">Resumen financiero</h3>
                            </div>
                            <span class="rounded-full px-2 py-0.5 text-[9px] font-black uppercase tracking-wider ring-1 ring-inset" :class="statusTheme.pill">{{ quote.status }}</span>
                        </div>

                        <div class="p-4 sm:p-5">
                            <!-- Total destacado -->
                            <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-[#6c5b7b] via-[#5f5070] to-[#4b3f5b] p-4 text-white shadow-[0_18px_40px_-28px_rgba(76,63,91,0.95)]">
                                <div class="pointer-events-none absolute -right-10 -top-12 h-32 w-32 rounded-full bg-white/10 blur-2xl"></div>
                                <div class="relative">
                                    <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-white/60">Total a pagar</p>
                                    <p class="mt-1 break-words text-2xl font-extrabold leading-tight tracking-tight tabular-nums sm:text-3xl">{{ formatCurrency(contractTotal) }}</p>

                                    <div class="mt-3 flex items-center justify-between text-[11px] font-semibold text-white/80">
                                        <span>Pagado {{ formatCurrency(totalPaid) }}</span>
                                        <span class="tabular-nums">{{ paidProgress }}%</span>
                                    </div>
                                    <div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-white/20">
                                        <div class="h-full rounded-full bg-white/85 transition-all duration-700 ease-out" :style="{ width: `${paidProgress}%` }"></div>
                                    </div>

                                    <div class="mt-3 flex items-center justify-between gap-2 rounded-xl bg-white/10 px-3 py-2">
                                        <span class="text-[10px] font-bold uppercase tracking-[0.12em] text-white/70">Saldo restante</span>
                                        <span class="break-words text-sm font-extrabold tabular-nums"
                                            :class="remainingBalance > 0.01 ? 'text-white' : 'text-emerald-200'">{{ formatCurrency(remainingBalance) }}</span>
                                    </div>
                                </div>
                            </div>

                            <!-- Comparación cuando el cliente aceptó sólo una parte -->
                            <div v-if="quote.accepted_subtotal !== null && quote.accepted_subtotal !== quote.amount"
                                class="mt-3 rounded-xl bg-emerald-50 px-3 py-2.5 ring-1 ring-inset ring-emerald-500/20 dark:bg-emerald-500/10 dark:ring-emerald-400/20">
                                <div class="flex items-center justify-between gap-2 text-[11px] text-emerald-700/70 dark:text-emerald-300/70">
                                    <span>Total cotizado</span>
                                    <span class="line-through tabular-nums">{{ formatCurrency(quotedFinal) }}</span>
                                </div>
                                <div class="mt-0.5 flex items-center justify-between gap-2 text-sm font-bold text-emerald-700 dark:text-emerald-300">
                                    <span>Total aceptado</span>
                                    <span class="tabular-nums">{{ formatCurrency(contractTotal) }}</span>
                                </div>
                            </div>

                            <!-- Desglose -->
                            <dl class="mt-4 space-y-2 text-sm">
                                <div class="flex items-center justify-between gap-3">
                                    <dt class="text-gray-500 dark:text-zinc-400">{{ quote.accepted_subtotal !== null ? 'Subtotal aceptado' : 'Subtotal' }}</dt>
                                    <dd class="font-semibold tabular-nums text-gray-900 dark:text-zinc-100">{{ formatCurrency(quote.subtotal ?? quote.amount) }}</dd>
                                </div>

                                <div v-if="quote.percentage_discount > 0"
                                    class="flex items-center justify-between gap-3 rounded-xl bg-rose-50 px-3 py-2 text-rose-600 dark:bg-rose-500/10 dark:text-rose-300">
                                    <dt class="flex min-w-0 items-center gap-1.5 text-xs font-medium">
                                        <i class="pi pi-tag text-[10px]"></i>
                                        <span class="truncate">Descuento ({{ quote.percentage_discount }}%)</span>
                                    </dt>
                                    <dd class="shrink-0 text-xs font-bold tabular-nums">- {{ formatCurrency(((quote.accepted_subtotal ?? quote.amount) * quote.percentage_discount) / 100) }}</dd>
                                </div>

                                <div v-if="quote.needs_invoice"
                                    class="flex items-center justify-between gap-3 rounded-xl bg-sky-50 px-3 py-2 text-sky-600 dark:bg-sky-500/10 dark:text-sky-300">
                                    <dt class="flex min-w-0 items-center gap-1.5 text-xs font-medium">
                                        <i class="pi pi-receipt text-[10px]"></i>
                                        <span class="truncate">IVA (16%)</span>
                                    </dt>
                                    <dd class="shrink-0 text-xs font-bold tabular-nums">+ {{ formatCurrency((quote.subtotal ?? (quote.amount - ((quote.amount * (quote.percentage_discount || 0)) / 100))) * 0.16) }}</dd>
                                </div>

                                <div v-if="quote.aplica_retencion && quote.isr_retention > 0"
                                    class="flex items-center justify-between gap-3 rounded-xl bg-amber-50 px-3 py-2 text-amber-600 dark:bg-amber-500/10 dark:text-amber-300">
                                    <dt class="flex min-w-0 items-center gap-1.5 text-xs font-medium">
                                        <i class="pi pi-minus-circle text-[10px]"></i>
                                        <span class="truncate">Retención ISR (1.25%)</span>
                                    </dt>
                                    <dd class="shrink-0 text-xs font-bold tabular-nums">- {{ formatCurrency(quote.isr_retention) }}</dd>
                                </div>

                                <div v-if="totalPaid > 0" class="flex items-center justify-between gap-3 border-t border-gray-100 pt-2 text-emerald-600 dark:border-zinc-800 dark:text-emerald-400">
                                    <dt class="flex items-center gap-1.5 text-xs font-medium">
                                        <i class="pi pi-check-circle text-[10px]"></i> Pagado
                                    </dt>
                                    <dd class="text-xs font-bold tabular-nums">{{ formatCurrency(totalPaid) }}</dd>
                                </div>
                            </dl>

                            <p class="mt-3 text-right text-[10px] leading-snug text-gray-400 dark:text-zinc-500">
                                <span v-if="quote.aplica_retencion && quote.isr_retention > 0">Total con IVA interno y retención ISR (RESICO).</span>
                                <span v-else-if="quote.needs_invoice">Total con IVA interno reflejado.</span>
                                <span v-else>Total sin IVA.</span>
                            </p>
                        </div>
                    </section>

                    <!-- Historial de pagos -->
                    <section class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-50 text-[12px] text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300">
                                    <i class="pi pi-history"></i>
                                </span>
                                <h3 class="text-sm font-bold text-gray-900 dark:text-white">Historial de pagos</h3>
                            </div>
                            <Button v-if="['Aceptado', 'Pagado'].includes(quote.status)"
                                @click="openPaymentDialog"
                                icon="pi pi-plus"
                                class="!h-8 !w-8 !rounded-full !border-none !bg-emerald-50 !p-0 !text-emerald-600 hover:!bg-emerald-100 dark:!bg-emerald-500/15 dark:!text-emerald-300 dark:hover:!bg-emerald-500/25"
                                v-tooltip.top="'Registrar nuevo pago'" />
                        </div>

                        <div class="p-4 sm:p-5">
                            <div v-if="quote.payments && quote.payments.length > 0" class="custom-scrollbar max-h-[400px] space-y-3 overflow-y-auto pr-1">
                                <article v-for="payment in quote.payments" :key="payment.id"
                                    class="group relative rounded-xl border border-gray-100 bg-gray-50/70 p-3.5 transition hover:border-emerald-200 hover:bg-white hover:shadow-sm dark:border-zinc-800 dark:bg-white/[0.03] dark:hover:border-emerald-500/30 dark:hover:bg-white/[0.06]">
                                    <div class="absolute right-1.5 top-1.5">
                                        <Button icon="pi pi-ellipsis-v" @click="(e) => togglePaymentMenu(e, payment)" class="!h-6 !w-6 !rounded-full !border-none !bg-transparent !p-0 !text-gray-400 hover:!text-gray-600 dark:hover:!text-zinc-200" text />
                                    </div>

                                    <div class="flex items-start gap-3 pr-6">
                                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300">
                                            <i class="pi pi-dollar text-[11px]"></i>
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                                                <p class="text-sm font-extrabold tabular-nums text-gray-900 dark:text-white">{{ formatCurrency(payment.amount) }}</p>
                                                <span class="rounded-full bg-white px-2 py-0.5 text-[10px] font-semibold text-gray-500 ring-1 ring-inset ring-gray-200/70 dark:bg-white/5 dark:text-zinc-400 dark:ring-white/10">{{ formatDate(payment.payment_date) }}</span>
                                            </div>
                                            <p v-if="payment.notes" class="mt-1.5 break-words rounded-lg bg-white/80 px-2 py-1 text-[11px] italic text-gray-500 ring-1 ring-inset ring-gray-100 dark:bg-white/5 dark:text-zinc-400 dark:ring-white/5">
                                                {{ payment.notes }}
                                            </p>
                                            <a v-if="getReceiptUrl(payment)" :href="getReceiptUrl(payment)" target="_blank"
                                                class="mt-2 inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-[10px] font-bold text-emerald-700 transition hover:bg-emerald-100 dark:bg-emerald-500/15 dark:text-emerald-300 dark:hover:bg-emerald-500/25">
                                                <i class="pi pi-file text-[10px]"></i> Ver comprobante
                                            </a>
                                        </div>
                                    </div>
                                </article>
                            </div>

                            <div v-else class="rounded-xl border border-dashed border-gray-200 bg-gray-50/60 px-4 py-7 text-center dark:border-zinc-700 dark:bg-white/[0.03]">
                                <i class="pi pi-wallet mb-2 block text-2xl text-gray-300 dark:text-zinc-600"></i>
                                <p class="text-xs text-gray-500 dark:text-zinc-400">Aún no hay pagos registrados.</p>
                                <Button v-if="['Aceptado', 'Pagado'].includes(quote.status)" @click="openPaymentDialog" label="Registrar primer pago" text size="small" class="mt-1 font-semibold !text-emerald-600 dark:!text-emerald-400" />
                            </div>

                            <!-- Menú contextual para las opciones del pago -->
                            <Menu ref="paymentMenu" id="payment_menu" :model="paymentMenuItems" :popup="true" />
                        </div>
                    </section>

                    <!-- Adjuntos y facturas -->
                    <section class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                        <div class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-sky-50 text-[12px] text-sky-600 dark:bg-sky-500/15 dark:text-sky-300">
                                    <i class="pi pi-paperclip"></i>
                                </span>
                                <h3 class="text-sm font-bold text-gray-900 dark:text-white">Adjuntos y facturas</h3>
                            </div>
                            <span v-if="invoices.length" class="rounded-full bg-gray-50 px-2 py-0.5 text-[10px] font-bold text-gray-400 ring-1 ring-inset ring-gray-200/70 dark:bg-white/5 dark:text-zinc-500 dark:ring-white/10">{{ invoices.length }}</span>
                        </div>

                        <div class="p-4 sm:p-5">
                            <form @submit.prevent="submitInvoice">
                                <label for="invoice-input"
                                    class="group flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-gray-200 bg-gray-50/70 px-4 py-5 text-center transition hover:border-[#6c5b7b]/40 hover:bg-white dark:border-zinc-700 dark:bg-white/[0.03] dark:hover:border-purple-400/40 dark:hover:bg-white/[0.06]">
                                    <i v-if="!invoiceForm.invoice_file" class="pi pi-cloud-upload text-2xl text-gray-400 transition group-hover:text-[#6c5b7b] dark:group-hover:text-purple-300"></i>
                                    <i v-else class="pi pi-check-circle text-2xl text-emerald-500"></i>
                                    <p v-if="!invoiceForm.invoice_file" class="text-xs text-gray-500 dark:text-zinc-400">
                                        <span class="font-semibold text-gray-700 dark:text-zinc-200">Click para subir</span> un archivo
                                    </p>
                                    <p v-else class="max-w-[90%] truncate text-xs font-semibold text-emerald-600 dark:text-emerald-400">{{ invoiceForm.invoice_file.name }}</p>
                                    <p class="text-[10px] font-medium text-gray-400 dark:text-zinc-500">PDF, XML, JPG o PNG</p>
                                    <input id="invoice-input" type="file" @input="invoiceForm.invoice_file = $event.target.files[0]" class="hidden" accept=".pdf,.xml,.jpg,.png,.jpeg" />
                                </label>

                                <div v-if="invoiceForm.invoice_file" class="animate-fade-in-up mt-3">
                                    <Button type="submit" label="Subir archivo" icon="pi pi-upload" class="w-full !rounded-xl font-semibold !text-[var(--primary-text-color)]" :loading="invoiceForm.processing" />
                                </div>
                                <p v-if="invoiceForm.errors.invoice_file" class="mt-2 text-center text-[10px] text-red-500">{{ invoiceForm.errors.invoice_file }}</p>
                                <ProgressBar v-if="invoiceForm.progress" :value="invoiceForm.progress.percentage" class="mt-3 !h-1" :showValue="false" />
                            </form>

                            <div v-if="invoices.length > 0" class="mt-4">
                                <ul class="space-y-2">
                                    <li v-for="file in invoices" :key="file.id"
                                        class="group flex items-center justify-between gap-2 rounded-xl border border-gray-100 bg-gray-50/70 p-2.5 transition hover:bg-white hover:shadow-sm dark:border-zinc-800 dark:bg-white/[0.03] dark:hover:bg-white/[0.06]">
                                        <a :href="file.original_url" target="_blank" rel="noopener noreferrer" class="flex min-w-0 flex-1 items-center gap-2.5">
                                            <div :class="['flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg', getFileInfo(file.file_name).colorClass]">
                                                <i :class="[getFileInfo(file.file_name).icon, 'text-base']"></i>
                                            </div>
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate text-xs font-semibold text-gray-900 transition group-hover:text-[#6c5b7b] dark:text-zinc-100 dark:group-hover:text-purple-300">
                                                    {{ file.file_name }}
                                                </p>
                                                <div class="mt-0.5 flex items-center gap-1.5">
                                                    <span :class="['rounded-md px-1.5 py-0.5 text-[9px] font-bold', getFileInfo(file.file_name).colorClass]">
                                                        {{ getFileInfo(file.file_name).label }}
                                                    </span>
                                                    <span class="truncate text-[10px] text-gray-400 dark:text-zinc-500">{{ (file.size / 1024).toFixed(2) }} KB</span>
                                                </div>
                                            </div>
                                        </a>
                                        <Button @click="deleteFile(file.id)" icon="pi pi-trash"
                                            class="!h-8 !w-8 !rounded-full !border-none !bg-transparent !p-0 !text-gray-400 hover:!bg-red-50 hover:!text-red-500 dark:hover:!bg-red-500/15" text />
                                    </li>
                                </ul>
                            </div>

                            <div v-else class="mt-4 rounded-xl border border-dashed border-gray-200 px-4 py-5 text-center dark:border-zinc-700">
                                <i class="pi pi-folder-open mb-1.5 block text-2xl text-gray-300 dark:text-zinc-600"></i>
                                <p class="text-[11px] text-gray-500 dark:text-zinc-500">No hay archivos adjuntos aún.</p>
                            </div>
                        </div>
                    </section>
                </div>
                <!-- /Columna derecha -->
            </div>
            <!-- /Contenido -->
        </div>

        <!-- Diálogo para registrar / editar pago -->
        <Dialog v-model:visible="isPaymentDialogVisible" modal :header="isEditingPayment ? 'Editar Pago' : 'Registrar Pago'" :breakpoints="{ '1199px': '75vw', '575px': '90vw' }" :style="{ width: '28rem', maxWidth: '100%' }"
            :pt="{
                root: { class: 'dark:bg-zinc-900 rounded-2xl shadow-2xl border-0 m-4 sm:m-0' },
                header: { class: 'pt-5 sm:pt-6 px-5 sm:px-6 pb-0 bg-transparent' },
                content: { class: 'px-5 sm:px-6 pb-5 sm:pb-6 pt-4 bg-transparent' }
            }">
            <template #header>
                <div class="flex w-full items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-100 dark:bg-emerald-500/20">
                        <i :class="isEditingPayment ? 'pi pi-pencil' : 'pi pi-dollar'" class="text-lg font-bold text-emerald-600 dark:text-emerald-400"></i>
                    </div>
                    <div class="flex min-w-0 flex-col">
                        <span class="truncate text-lg font-bold tracking-tight text-gray-800 dark:text-white sm:text-xl">{{ isEditingPayment ? 'Editar Pago' : 'Registrar Pago' }}</span>
                        <span class="text-[10px] text-gray-500 dark:text-zinc-400 sm:text-xs">{{ quote.quote_code || `COT-${quote.id}` }}</span>
                    </div>
                </div>
            </template>
            <form @submit.prevent="submitPayment">
                <div class="mt-2 flex flex-col gap-4">
                    <div class="flex flex-col gap-1.5">
                        <label for="amount" class="text-xs font-semibold text-gray-700 dark:text-zinc-300">Monto del Pago <span class="text-red-500">*</span></label>
                        <InputNumber id="amount" v-model="paymentForm.amount" mode="currency" currency="MXN"
                            locale="es-MX" class="w-full !rounded-xl" :class="{ 'p-invalid': paymentForm.errors.amount }" required />
                        <small v-if="paymentForm.errors.amount" class="p-error">{{ paymentForm.errors.amount }}</small>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="payment_date" class="text-xs font-semibold text-gray-700 dark:text-zinc-300">Fecha del Pago <span class="text-red-500">*</span></label>
                        <Calendar id="payment_date" v-model="paymentForm.payment_date" dateFormat="yy-mm-dd" class="w-full !rounded-xl"
                            :class="{ 'p-invalid': paymentForm.errors.payment_date }" required />
                        <small v-if="paymentForm.errors.payment_date" class="p-error">{{ paymentForm.errors.payment_date }}</small>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="notes" class="text-xs font-semibold text-gray-700 dark:text-zinc-300">Notas (Opcional)</label>
                        <Textarea id="notes" v-model="paymentForm.notes" rows="2" class="w-full !rounded-xl" />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="receipt" class="text-xs font-semibold text-gray-700 dark:text-zinc-300">
                            Comprobante (Opcional)
                            <span v-if="isEditingPayment" class="ml-1 font-normal text-gray-400">- Selecciona un archivo sólo si deseas reemplazar el actual.</span>
                        </label>
                        <input type="file" id="receipt" @input="paymentForm.receipt = $event.target.files[0]"
                            class="block w-full cursor-pointer text-xs text-gray-500 transition-colors file:mr-3 file:rounded-xl file:border-0 file:bg-emerald-50 file:px-3.5 file:py-2 file:text-xs file:font-semibold file:text-emerald-700 hover:file:bg-emerald-100 dark:file:bg-white/10 dark:file:text-emerald-300 sm:text-sm"
                            accept=".pdf,.jpg,.jpeg,.png" />
                    </div>
                </div>
            </form>
            <template #footer>
                <div class="mt-4 flex w-full justify-end gap-2">
                    <Button label="Cancelar" text severity="secondary" @click="closePaymentDialog" class="!rounded-xl font-semibold" />
                    <Button :label="isEditingPayment ? 'Actualizar' : 'Guardar'" icon="pi pi-check" @click="submitPayment" :loading="paymentForm.processing"
                        class="!rounded-xl !border-emerald-600 !bg-emerald-600 font-semibold !text-[var(--primary-text-color)] hover:!border-emerald-700 hover:!bg-emerald-700" />
                </div>
            </template>
        </Dialog>

        <!-- Diálogo para editar la fecha de un paso -->
        <Dialog v-model:visible="isDateDialogVisible" modal :breakpoints="{ '1199px': '75vw', '575px': '90vw' }" :style="{ width: '22rem', maxWidth: '100%' }"
            :pt="{
                root: { class: 'dark:bg-zinc-900 rounded-2xl shadow-2xl border-0 m-4 sm:m-0' },
                header: { class: 'pt-5 px-5 pb-0 bg-transparent' },
                content: { class: 'px-5 pb-5 pt-4 bg-transparent' }
            }">
            <template #header>
                <div class="flex w-full items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-sky-50 dark:bg-sky-500/20">
                        <i class="pi pi-calendar-plus text-lg font-bold text-sky-500 dark:text-sky-400"></i>
                    </div>
                    <div class="flex min-w-0 flex-col">
                        <span class="truncate text-base font-bold tracking-tight text-gray-800 dark:text-white sm:text-lg">Editar Fecha</span>
                        <span class="text-[10px] text-gray-500 dark:text-zinc-400 sm:text-xs">Estado: {{ selectedStageLabel }}</span>
                    </div>
                </div>
            </template>
            <form @submit.prevent="submitDateChange">
                <div class="mt-2 flex flex-col gap-4">
                    <div class="flex flex-col gap-1.5">
                        <label class="text-xs font-semibold text-gray-700 dark:text-zinc-300">Selecciona la nueva fecha</label>
                        <Calendar v-model="dateForm.date" dateFormat="dd/mm/yy" class="w-full !rounded-xl" :showIcon="true" />
                    </div>
                </div>
            </form>
            <template #footer>
                <div class="mt-4 flex w-full justify-end gap-2">
                    <Button label="Cancelar" text severity="secondary" @click="isDateDialogVisible = false" class="!rounded-xl font-semibold" />
                    <Button label="Guardar" icon="pi pi-check" @click="submitDateChange" :loading="dateForm.processing"
                        class="!rounded-xl font-semibold !text-[var(--primary-text-color)]" />
                </div>
            </template>
        </Dialog>

    </AppLayout>
</template>

<style scoped>
.animate-fade-in-up { animation: fadeInUp 0.3s ease-out; }
@keyframes fadeInUp { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }

.prose { line-height: 1.8; }
.prose h1, .prose h2, .prose h3 { color: inherit; font-weight: 700; margin-top: 1.25em; margin-bottom: 0.5em; }
.prose ul { list-style-type: disc; padding-left: 1.25em; margin-top: 0.75em; margin-bottom: 0.75em; }
.prose p { margin-bottom: 0.75em; }

/* Scrollbar fino tipo Apple para el historial de pagos y la conversación */
.custom-scrollbar::-webkit-scrollbar { width: 4px; height: 4px; }
.custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
.custom-scrollbar::-webkit-scrollbar-thumb { background-color: #d4d4d8; border-radius: 20px; }
.dark .custom-scrollbar::-webkit-scrollbar-thumb { background-color: #52525b; }
.custom-scrollbar:hover::-webkit-scrollbar-thumb { background-color: #a1a1aa; }

/* Los inputs de PrimeVue ocupan todo el ancho disponible */
:deep(.p-inputtext), :deep(.p-dropdown), :deep(.p-textarea) {
    width: 100%;
}
</style>
