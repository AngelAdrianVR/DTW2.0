<script setup>
/**
 * Cotización pública (/cotizacion/{token}).
 *
 * Es la página que el cliente abre desde el link de WhatsApp. No hay login.
 * Diseño de dos columnas en escritorio:
 *
 *   izquierda → elige qué servicios acepta y deja sus dudas;
 *   derecha   → la plantilla de la cotización (el mismo documento del PDF).
 *
 * En móvil el orden es: selección → documento → conversación.
 *
 * Los importes se calculan aquí sólo para mostrarlos; la cifra que se guarda
 * la decide `App\Services\QuoteTotalsService` al momento de aceptar.
 */
import { computed, ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import Checkbox from 'primevue/checkbox';
import Tooltip from 'primevue/tooltip';
import QuotePreview from '@/Components/QuotePreview.vue';
import {
    finalAmountFor,
    formatCurrency,
    hasItemPricing,
    isIncluded,
    isrRetentionFor,
    itemsTotal,
    round2,
    subtotalFor,
    toNumber,
} from '@/utils/quoteMoney';
import { whatsappUrl } from '@/utils/quoteShare';

const props = defineProps({
    quote: { type: Object, required: true },
    canDecide: { type: Boolean, default: false },
    contact: { type: Object, default: () => ({}) },
});

// Directiva local: la página no depende del registro global de `app.js`.
const vTooltip = Tooltip;

const page = usePage();

// --- AVISO DE LA OPERACIÓN ANTERIOR ---
const flash = ref(page.props.flash?.message ? { ...page.props.flash } : null);

watch(
    () => page.props.flash,
    (value) => {
        if (value?.message) {
            flash.value = { ...value };
        }
    },
);

// --- CONCEPTOS Y SELECCIÓN ---
const items = computed(() => props.quote.items || []);
const isAccepted = computed(() => ['Aceptado', 'Pagado'].includes(props.quote.status));
const isRejected = computed(() => props.quote.status === 'Rechazado');

/** ¿La cotización se cobra por conceptos con precio (y no con monto global)? */
const pricedItems = computed(() => hasItemPricing(items.value));

const selectedIds = ref(items.value.filter((item) => item.is_selected || item.is_required).map((item) => item.id));

const isChosen = (item) => item.is_required || selectedIds.value.includes(item.id);

const toggleItem = (item) => {
    if (item.is_required) return;

    selectedIds.value = isChosen(item)
        ? selectedIds.value.filter((id) => id !== item.id)
        : [...selectedIds.value, item.id];
};

const selectedCount = computed(() => items.value.filter((item) => isChosen(item)).length);
const optionalItems = computed(() => items.value.filter((item) => !item.is_required));
const allChosen = computed(
    () => optionalItems.value.length > 0 && optionalItems.value.every((item) => isChosen(item)),
);

/** Botón «Seleccionar todo / Quitar todo». Los obligatorios nunca se sueltan. */
const toggleAll = () => {
    selectedIds.value = allChosen.value
        ? items.value.filter((item) => item.is_required).map((item) => item.id)
        : items.value.map((item) => item.id);
};

const selectedTotal = computed(() => itemsTotal(items.value.filter((item) => isChosen(item))));
const quotedTotal = computed(() => itemsTotal(items.value));
// --- DINERO (proyección; el servidor guarda la cifra definitiva) ---
const discountPct = computed(() => toNumber(props.quote.percentage_discount));

/**
 * Base del cobro: los conceptos elegidos. Si la cotización se capturó con un
 * monto global (ningún concepto con precio), se usa ese monto.
 */
const chargeBase = computed(() => (pricedItems.value ? selectedTotal.value : toNumber(props.quote.amount)));

const afterDiscount = computed(() => subtotalFor(chargeBase.value, discountPct.value));
const ivaAmount = computed(() => (props.quote.needs_invoice ? round2(afterDiscount.value * 0.16) : 0));
const isrAmount = computed(() =>
    props.quote.needs_invoice && props.quote.client?.regimen_fiscal === 'persona_moral'
        ? isrRetentionFor(chargeBase.value, discountPct.value)
        : 0,
);

const payableTotal = computed(() =>
    finalAmountFor({
        base: chargeBase.value,
        discount: discountPct.value,
        needsInvoice: Boolean(props.quote.needs_invoice),
        isrRetention: isrAmount.value,
        appliesRetention: isrAmount.value > 0,
    }),
);

// --- VIGENCIA ---
const expiry = computed(() => {
    if (!props.quote.valid_until) return null;

    const end = new Date(props.quote.valid_until);
    if (Number.isNaN(end.getTime())) return null;

    const today = new Date();
    const days = Math.round(
        (Date.UTC(end.getFullYear(), end.getMonth(), end.getDate()) -
            Date.UTC(today.getFullYear(), today.getMonth(), today.getDate())) /
            86400000,
    );

    let label = `Vigente ${days} días más`;
    if (days < 0) label = `Venció hace ${Math.abs(days)} ${Math.abs(days) === 1 ? 'día' : 'días'}`;
    else if (days === 0) label = 'Vence hoy';
    else if (days === 1) label = 'Vence mañana';

    return { days, label, tone: days < 0 ? 'expired' : days <= 5 ? 'soon' : 'ok' };
});

const expiryClass = computed(() => {
    if (expiry.value?.tone === 'expired') {
        return 'border-rose-200 bg-rose-50 text-rose-600 dark:border-rose-900 dark:bg-rose-900/20 dark:text-rose-300';
    }

    if (expiry.value?.tone === 'soon') {
        return 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900 dark:bg-amber-900/20 dark:text-amber-300';
    }

    return 'border-slate-200 bg-white text-slate-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400';
});

// --- FORMULARIOS ---
const form = useForm({
    name: '',
    email: '',
    comment: '',
});

const commentForm = useForm({
    name: '',
    email: '',
    body: '',
});

const accept = () => {
    form.transform((data) => ({ ...data, items: selectedIds.value }))
        .post(route('quotes.public.accept', props.quote.public_token), { preserveScroll: true });
};

const reject = () => {
    // Sin `items`: rechazar es sobre el paquete completo.
    form.transform((data) => data)
        .post(route('quotes.public.reject', props.quote.public_token), { preserveScroll: true });
};

const sendComment = () => {
    commentForm.post(route('quotes.public.comment', props.quote.public_token), {
        preserveScroll: true,
        onSuccess: () => commentForm.reset('body'),
    });
};

// --- TEXTOS ---
const statusLabel = computed(() => {
    if (isAccepted.value) return 'Aceptada';
    if (isRejected.value) return 'Rechazada';
    if (props.quote.status === 'Enviado') return 'En revisión';

    return 'Pendiente';
});

const statusClass = computed(() => {
    if (isAccepted.value) {
        return 'bg-emerald-50 text-emerald-600 border-emerald-100 dark:border-emerald-900 dark:bg-emerald-900/20 dark:text-emerald-300';
    }

    if (isRejected.value) {
        return 'bg-rose-50 text-rose-600 border-rose-100 dark:border-rose-900 dark:bg-rose-900/20 dark:text-rose-300';
    }

    return 'bg-amber-50 text-amber-600 border-amber-100 dark:border-amber-900 dark:bg-amber-900/20 dark:text-amber-300';
});

const statusDot = computed(() => {
    if (isAccepted.value) return 'bg-emerald-500';
    if (isRejected.value) return 'bg-rose-500';

    return 'bg-amber-500';
});

/** Hilo completo, del más viejo al más nuevo (la API los entrega al revés). */
const conversation = computed(() => [...(props.quote.responses || [])].reverse());

const responseTitle = (response) => {
    if (response.type === 'accepted') return 'Aceptó la cotización';
    if (response.type === 'rejected') return 'Rechazó la cotización';

    return '';
};

const initials = (value, fallback = '?') => {
    const parts = String(value || fallback).trim().split(/\s+/).slice(0, 2);

    return parts.map((part) => part.charAt(0)).join('').toUpperCase();
};

const formatDate = (value) => {
    if (!value) return '';
    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? ''
        : date.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
};

const supportUrl = computed(() => whatsappUrl(props.contact?.whatsapp, 'Hola, tengo una duda sobre mi cotización.'));

const folio = computed(() => `COT-${String(props.quote.id).padStart(4, '0')}`);

const pdfUrl = computed(() => route('quotes.public.pdf', props.quote.public_token));
</script>

<template>
    <Head :title="`Cotización ${folio}`" />

    <div class="quote-page min-h-screen bg-[#f5f4f8] font-sans text-slate-800 dark:bg-zinc-950 dark:text-zinc-200">
        <!-- Barra superior -->
        <header class="sticky top-0 z-30 border-b border-slate-200/70 bg-white/85 backdrop-blur-md dark:border-zinc-800 dark:bg-zinc-900/85">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <a href="/" class="flex items-center gap-2" aria-label="DTW">
                    <img src="/images/black_logo.png" alt="DTW" class="h-7 w-auto object-contain sm:h-8" />
                </a>

                <div class="flex items-center gap-2 sm:gap-3">
                    <span class="hidden font-mono text-[11px] font-semibold tracking-wider text-slate-400 sm:inline">{{ folio }}</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase tracking-wider" :class="statusClass">
                        <span class="h-1.5 w-1.5 rounded-full" :class="statusDot"></span>
                        {{ statusLabel }}
                    </span>
                    <a :href="pdfUrl" target="_blank" rel="noopener noreferrer" v-tooltip.bottom="'Abrir versión imprimible'" aria-label="Abrir versión imprimible">
                        <Button icon="pi pi-print" severity="secondary" text rounded class="!h-9 !w-9" />
                    </a>
                </div>
            </div>
        </header>

        <!-- Encabezado de la propuesta -->
        <section class="mx-auto max-w-7xl px-4 pt-6 sm:px-6 sm:pt-8">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="min-w-0">
                    <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-[#6c5b7b] dark:text-purple-300">Propuesta de proyecto</p>
                    <h1 class="mt-1.5 font-display text-[26px] font-extrabold leading-[1.15] tracking-tight text-slate-900 sm:text-3xl dark:text-zinc-50">
                        {{ quote.title || 'Cotización de servicios' }}
                    </h1>
                    <p class="mt-2 text-[13px] text-slate-500 dark:text-zinc-400">
                        Preparada para
                        <strong class="font-semibold text-slate-700 dark:text-zinc-200">{{ quote.client?.name || 'tu proyecto' }}</strong>
                        · Emitida el {{ formatDate(quote.created_at) }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span v-if="expiry" class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-[11px] font-semibold" :class="expiryClass">
                        <i class="pi pi-calendar-clock text-[10px]"></i>
                        {{ expiry.label }}
                    </span>
                    <span v-if="items.length" class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3 py-1 text-[11px] font-semibold text-slate-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400">
                        <i class="pi pi-list-check text-[10px]"></i>
                        {{ items.length }} {{ items.length === 1 ? 'servicio' : 'servicios' }}
                    </span>
                </div>
            </div>

            <!-- Aviso de la operación anterior -->
            <div v-if="flash" class="mt-5 flex items-start gap-2.5 rounded-xl border px-4 py-3 text-[13px] font-medium"
                :class="flash.type === 'error'
                    ? 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-900 dark:bg-rose-900/20 dark:text-rose-300'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900 dark:bg-emerald-900/20 dark:text-emerald-300'">
                <i class="pi mt-0.5 text-xs" :class="flash.type === 'error' ? 'pi-exclamation-circle' : 'pi-check-circle'"></i>
                <span>{{ flash.message }}</span>
            </div>
        </section>

        <main class="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8">
            <!-- Estado cuando la cotización ya no se puede decidir -->
            <div v-if="!canDecide" class="mb-5 flex flex-col gap-4 rounded-2xl border p-5 sm:flex-row sm:items-center sm:justify-between"
                :class="isAccepted
                    ? 'border-emerald-200 bg-emerald-50/80 dark:border-emerald-900 dark:bg-emerald-900/20'
                    : isRejected
                        ? 'border-rose-200 bg-rose-50/80 dark:border-rose-900 dark:bg-rose-900/20'
                        : 'border-slate-200 bg-white dark:border-zinc-800 dark:bg-zinc-900'">
                <div class="flex items-start gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-sm"
                        :class="isAccepted
                            ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-300'
                            : isRejected
                                ? 'bg-rose-100 text-rose-600 dark:bg-rose-900/40 dark:text-rose-300'
                                : 'bg-slate-100 text-slate-500 dark:bg-zinc-800 dark:text-zinc-300'">
                        <i :class="isAccepted ? 'pi pi-check' : isRejected ? 'pi pi-times' : 'pi pi-clock'"></i>
                    </span>
                    <div>
                        <p class="text-sm font-bold"
                            :class="isAccepted ? 'text-emerald-800 dark:text-emerald-300' : isRejected ? 'text-rose-800 dark:text-rose-300' : 'text-slate-800 dark:text-zinc-100'">
                            {{ isAccepted ? 'Cotización aceptada' : isRejected ? 'Cotización rechazada' : 'Esta cotización ya no está abierta' }}
                        </p>
                        <p class="mt-0.5 text-[13px] leading-relaxed"
                            :class="isAccepted ? 'text-emerald-700 dark:text-emerald-400' : isRejected ? 'text-rose-700 dark:text-rose-400' : 'text-slate-500 dark:text-zinc-400'">
                            <template v-if="isAccepted">
                                Total aceptado: <strong>{{ formatCurrency(quote.final_amount) }}</strong>
                                <span v-if="quote.accepted_at"> · {{ formatDate(quote.accepted_at) }}</span>
                            </template>
                            <template v-else-if="isRejected">
                                Si quieres retomarla, escríbenos por WhatsApp y la reactivamos.
                            </template>
                            <template v-else>
                                La vigencia terminó el {{ formatDate(quote.valid_until) }}. Escríbenos y la actualizamos.
                            </template>
                        </p>
                    </div>
                </div>
                <a :href="pdfUrl" target="_blank" rel="noopener noreferrer" class="shrink-0">
                    <Button label="Ver documento" icon="pi pi-file-pdf" severity="secondary" outlined class="!rounded-xl !text-xs !font-bold" />
                </a>
            </div>

            <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,25rem)_minmax(0,1fr)] lg:gap-8">
                <!-- IZQUIERDA · Elige los servicios (orden 1 en móvil) -->
                <section v-if="canDecide" class="order-1 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-[0_1px_2px_rgba(15,23,42,0.04),0_24px_48px_-40px_rgba(15,23,42,0.45)] lg:col-start-1 lg:row-start-1 dark:border-zinc-800 dark:bg-zinc-900">
                    <header class="flex items-start gap-3 border-b border-slate-100 px-5 py-4 dark:border-zinc-800">
                        <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">
                            <i class="pi pi-check-square text-sm"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-[15px] font-bold text-slate-900 dark:text-zinc-100">Elige los servicios</h2>
                            <p class="mt-0.5 text-[11.5px] leading-relaxed text-slate-500 dark:text-zinc-400">
                                Acepta el paquete completo o sólo lo que necesitas. Lo que dejes fuera no se cobra.
                            </p>
                        </div>
                        <span class="hidden shrink-0 rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-bold text-slate-500 sm:inline dark:bg-zinc-800 dark:text-zinc-400">
                            {{ selectedCount }}/{{ items.length }}
                        </span>
                    </header>

                    <!-- Lista de servicios -->
                    <div v-if="items.length" class="px-2 py-2 sm:px-3">
                        <div class="mb-1 flex items-center justify-between gap-2 px-2">
                            <button type="button" class="inline-flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-[#6c5b7b] transition-colors hover:text-[#55465f] disabled:cursor-not-allowed disabled:opacity-40 dark:text-purple-300"
                                :disabled="optionalItems.length === 0" @click="toggleAll">
                                <i :class="allChosen ? 'pi pi-times-circle' : 'pi pi-check-circle'" class="text-[11px]"></i>
                                {{ allChosen ? 'Quitar todo' : 'Seleccionar todo' }}
                            </button>
                            <span class="text-[10.5px] font-medium text-slate-400 sm:hidden">{{ selectedCount }} de {{ items.length }}</span>
                        </div>

                        <div class="space-y-1">
                            <div v-for="item in items" :key="item.id">
                                <div role="checkbox" :aria-checked="isChosen(item)" :aria-disabled="item.is_required"
                                    :tabindex="item.is_required ? -1 : 0"
                                    class="flex items-start gap-3 rounded-xl border px-3 py-3 transition-colors"
                                    :class="[
                                        isChosen(item)
                                            ? 'border-[#6c5b7b]/35 bg-[#6c5b7b]/[0.045]'
                                            : 'border-transparent hover:border-slate-200 hover:bg-slate-50/80 dark:hover:border-zinc-700 dark:hover:bg-zinc-800/40',
                                        item.is_required ? 'cursor-default' : 'cursor-pointer',
                                    ]"
                                    @click="toggleItem(item)"
                                    @keydown.enter.prevent="toggleItem(item)"
                                    @keydown.space.prevent="toggleItem(item)">
                                    <span class="mt-0.5 shrink-0" @click.stop>
                                        <Checkbox :modelValue="isChosen(item)" :binary="true" :disabled="item.is_required"
                                            @update:modelValue="() => toggleItem(item)" />
                                    </span>

                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <p class="text-[13px] font-semibold leading-snug text-slate-800 dark:text-zinc-100">{{ item.name }}</p>
                                            <span v-if="item.is_required" class="rounded bg-slate-100 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-slate-500 dark:bg-zinc-800 dark:text-zinc-400">Obligatorio</span>
                                            <span v-if="isIncluded(item)" class="rounded bg-[#6c5b7b]/10 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">Incluido</span>
                                        </div>
                                        <p v-if="item.quantity > 1 && !isIncluded(item)" class="mt-0.5 text-[11px] text-slate-400">
                                            {{ item.quantity }} × {{ formatCurrency(item.unit_price) }}
                                        </p>
                                        <p v-if="item.description" class="mt-1 text-[11.5px] leading-relaxed text-slate-500 dark:text-zinc-400">{{ item.description }}</p>
                                    </div>

                                    <div class="shrink-0 pl-1 text-right">
                                        <p class="text-[13px] font-bold tabular-nums" :class="isChosen(item) ? 'text-slate-900 dark:text-zinc-50' : 'text-slate-400 dark:text-zinc-500'">
                                            {{ isIncluded(item) ? 'Incluido' : formatCurrency(item.subtotal) }}
                                        </p>
                                        <p v-if="!isChosen(item)" class="mt-0.5 text-[9.5px] font-bold uppercase tracking-wide text-slate-400">Fuera</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <p v-else class="px-5 py-4 text-[12px] leading-relaxed text-slate-500 dark:text-zinc-400">
                        Esta cotización se cobra como un solo paquete, sin desglose por servicio.
                        Revisa el documento y acepta cuando estés de acuerdo.
                    </p>

                    <!-- Resumen del cobro -->
                    <div class="border-t border-slate-100 bg-slate-50/70 px-5 py-4 dark:border-zinc-800 dark:bg-zinc-800/30">
                        <div class="flex items-end justify-between gap-3">
                            <div>
                                <p class="text-[9.5px] font-bold uppercase tracking-[0.14em] text-slate-400">
                                    {{ pricedItems ? 'Total a pagar' : 'Monto de la cotización' }}
                                </p>
                                <p class="mt-1 text-[26px] font-extrabold leading-none tracking-tight text-[#6c5b7b] dark:text-purple-300">
                                    {{ formatCurrency(payableTotal) }}
                                </p>
                            </div>
                            <div class="text-right text-[10.5px] leading-relaxed text-slate-500 dark:text-zinc-400">
                                <p v-if="discountPct > 0" class="font-bold text-emerald-600 dark:text-emerald-400">Descuento {{ discountPct }}% aplicado</p>
                                <p v-if="quote.needs_invoice">IVA 16% incluido</p>
                                <p v-if="isrAmount > 0">Retención ISR aplicada</p>
                            </div>
                        </div>
                        <p v-if="pricedItems && selectedTotal < quotedTotal" class="mt-1.5 text-[10.5px] text-slate-400">
                            Cotización completa: {{ formatCurrency(quotedTotal) }} · sólo pagas lo que seleccionas.
                        </p>
                    </div>

                    <!-- Datos y aceptación -->
                    <div class="border-t border-slate-100 px-5 py-4 dark:border-zinc-800">
                        <p class="text-[9.5px] font-bold uppercase tracking-[0.14em] text-slate-400">Tus datos</p>

                        <div class="mt-2.5 grid gap-2.5 sm:grid-cols-2">
                            <div>
                                <label for="accept-name" class="mb-1 block text-[11px] font-semibold text-slate-500 dark:text-zinc-400">Nombre *</label>
                                <InputText id="accept-name" v-model="form.name" placeholder="Nombre y apellido" class="w-full !text-sm" :class="{ 'p-invalid': form.errors.name }" />
                                <small v-if="form.errors.name" class="p-error">{{ form.errors.name }}</small>
                            </div>
                            <div>
                                <label for="accept-email" class="mb-1 block text-[11px] font-semibold text-slate-500 dark:text-zinc-400">Correo</label>
                                <InputText id="accept-email" v-model="form.email" type="email" placeholder="opcional" class="w-full !text-sm" :class="{ 'p-invalid': form.errors.email }" />
                                <small v-if="form.errors.email" class="p-error">{{ form.errors.email }}</small>
                            </div>
                        </div>

                        <div class="mt-2.5">
                            <label for="accept-comment" class="mb-1 block text-[11px] font-semibold text-slate-500 dark:text-zinc-400">¿Algo que debamos saber?</label>
                            <Textarea id="accept-comment" v-model="form.comment" rows="2" autoResize class="w-full !text-sm"
                                placeholder="Fechas, dudas o condiciones especiales (opcional)" />
                            <small v-if="form.errors.comment" class="p-error">{{ form.errors.comment }}</small>
                        </div>

                        <p v-if="form.errors.items" class="mt-2 rounded-lg bg-rose-50 px-3 py-2 text-[11px] font-semibold text-rose-600 dark:bg-rose-900/20 dark:text-rose-300">
                            {{ form.errors.items }}
                        </p>

                        <div class="mt-4 flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <Button type="button" label="No por ahora" icon="pi pi-times" severity="secondary" text
                                class="!rounded-xl !text-[12px] !font-semibold !text-slate-500" :loading="form.processing" @click="reject" />
                            <Button type="button" label="Aceptar cotización" icon="pi pi-check"
                                class="accept-btn !rounded-xl !px-5 !py-2.5 !text-[13px] !font-bold"
                                :loading="form.processing" :disabled="items.length > 0 && selectedCount === 0" @click="accept" />
                        </div>

                        <p class="mt-2.5 text-[10.5px] leading-relaxed text-slate-400 sm:text-right">
                            Al aceptar, el equipo de DTW te contacta para coordinar el inicio del proyecto.
                        </p>
                    </div>
                </section>

                <!-- IZQUIERDA · Dudas y comentarios (orden 3 en móvil) -->
                <section class="order-3 overflow-hidden rounded-2xl border border-slate-200 bg-white lg:col-start-1 dark:border-zinc-800 dark:bg-zinc-900">
                    <header class="flex items-start gap-3 border-b border-slate-100 px-5 py-4 dark:border-zinc-800">
                        <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500 dark:bg-zinc-800 dark:text-zinc-300">
                            <i class="pi pi-comments text-xs"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-[14px] font-bold text-slate-900 dark:text-zinc-100">Dudas y comentarios</h2>
                            <p class="mt-0.5 text-[11.5px] leading-relaxed text-slate-500 dark:text-zinc-400">
                                Lo que preguntes queda registrado con esta cotización.
                            </p>
                        </div>
                        <span v-if="conversation.length" class="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-500 dark:bg-zinc-800 dark:text-zinc-400">
                            {{ conversation.length }}
                        </span>
                    </header>

                    <div class="px-4 py-4 sm:px-5">
                        <div v-if="conversation.length" class="space-y-3">
                            <article v-for="response in conversation" :key="response.id" class="flex gap-2.5">
                                <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-[9.5px] font-bold"
                                    :class="response.author === 'team'
                                        ? 'bg-[#6c5b7b] text-white'
                                        : 'bg-slate-200 text-slate-600 dark:bg-zinc-700 dark:text-zinc-200'">
                                    {{ response.author === 'team' ? 'DTW' : initials(response.author_name, 'Tú') }}
                                </span>
                                <div class="min-w-0 flex-1 rounded-xl border px-3 py-2.5"
                                    :class="response.author === 'team'
                                        ? 'border-[#6c5b7b]/20 bg-[#6c5b7b]/[0.06] dark:border-purple-400/20 dark:bg-purple-400/[0.08]'
                                        : 'border-slate-200 bg-white dark:border-zinc-700 dark:bg-zinc-800/50'">
                                    <div class="flex flex-wrap items-center justify-between gap-x-2 gap-y-0.5">
                                        <p class="text-[11px] font-bold text-slate-700 dark:text-zinc-200">
                                            {{ response.author_name || (response.author === 'team' ? 'Equipo DTW' : 'Cliente') }}
                                            <span v-if="responseTitle(response)" class="ml-1 font-medium text-slate-400">{{ responseTitle(response) }}</span>
                                        </p>
                                        <time class="text-[10px] text-slate-400">{{ formatDate(response.created_at) }}</time>
                                    </div>
                                    <p v-if="response.body" class="mt-1 whitespace-pre-wrap text-[12px] leading-relaxed text-slate-600 dark:text-zinc-300">{{ response.body }}</p>
                                    <p v-if="response.subtotal" class="mt-1 text-[10.5px] font-semibold text-emerald-600 dark:text-emerald-400">
                                        Total aceptado: {{ formatCurrency(response.subtotal) }}
                                    </p>
                                </div>
                            </article>
                        </div>
                        <p v-else class="rounded-xl border border-dashed border-slate-200 px-3 py-4 text-center text-[11.5px] text-slate-400 dark:border-zinc-700">
                            Todavía no hay mensajes. Si algo no está claro, pregúntanos aquí.
                        </p>

                        <form class="mt-4 rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 dark:border-zinc-800 dark:bg-zinc-800/30" @submit.prevent="sendComment">
                            <p class="text-[9.5px] font-bold uppercase tracking-[0.14em] text-slate-400">Déjanos tu duda</p>

                            <div class="mt-2.5 grid gap-2.5 sm:grid-cols-2">
                                <div>
                                    <InputText v-model="commentForm.name" placeholder="Tu nombre *" class="w-full !text-sm" :class="{ 'p-invalid': commentForm.errors.name }" />
                                    <small v-if="commentForm.errors.name" class="p-error">{{ commentForm.errors.name }}</small>
                                </div>
                                <div>
                                    <InputText v-model="commentForm.email" type="email" placeholder="Tu correo (opcional)" class="w-full !text-sm" :class="{ 'p-invalid': commentForm.errors.email }" />
                                    <small v-if="commentForm.errors.email" class="p-error">{{ commentForm.errors.email }}</small>
                                </div>
                            </div>

                            <Textarea v-model="commentForm.body" rows="3" autoResize class="mt-2.5 w-full !text-sm"
                                placeholder="Escribe tu pregunta o comentario..." />
                            <small v-if="commentForm.errors.body" class="p-error">{{ commentForm.errors.body }}</small>

                            <div class="mt-2.5 flex justify-end">
                                <Button type="submit" label="Enviar comentario" icon="pi pi-send"
                                    class="send-btn !rounded-xl !px-4 !py-2 !text-[12px] !font-bold"
                                    :loading="commentForm.processing" :disabled="!commentForm.body || !commentForm.name" />
                            </div>
                        </form>
                    </div>
                </section>

                <!-- DERECHA · Plantilla de la cotización (orden 2 en móvil) -->
                <div class="order-2 lg:order-none lg:col-start-2 lg:row-span-2 lg:row-start-1">
                    <div class="lg:sticky lg:top-[4.75rem]">
                        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-[0_1px_2px_rgba(15,23,42,0.04),0_30px_60px_-45px_rgba(15,23,42,0.55)] dark:border-zinc-800">
                            <div class="flex items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/80 px-4 py-2.5 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <div class="flex min-w-0 items-center gap-2">
                                    <i class="pi pi-file-edit text-[11px] text-[#6c5b7b] dark:text-purple-300"></i>
                                    <p class="truncate text-[10px] font-bold uppercase tracking-[0.12em] text-slate-500 dark:text-zinc-400">
                                        Documento · {{ folio }}
                                    </p>
                                </div>
                                <a :href="pdfUrl" target="_blank" rel="noopener noreferrer"
                                    class="inline-flex shrink-0 items-center gap-1 text-[10.5px] font-bold text-[#6c5b7b] hover:underline dark:text-purple-300">
                                    <i class="pi pi-external-link text-[9px]"></i>
                                    Abrir PDF
                                </a>
                            </div>

                            <div class="doc-scroll lg:max-h-[calc(100vh-9rem)] lg:overflow-y-auto">
                                <QuotePreview
                                    :data="quote"
                                    :client="quote.client"
                                    :quoteId="quote.id"
                                    :createdAt="quote.created_at"
                                />
                            </div>
                        </div>

                        <p class="mt-2 text-center text-[10px] leading-relaxed text-slate-400 dark:text-zinc-500">
                            <template v-if="canDecide">Plantilla oficial de la cotización. El total de tu selección aparece en el panel de la izquierda.</template>
                            <template v-else>Plantilla oficial de la cotización.</template>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Ayuda -->
            <footer class="mt-10 flex flex-col items-center gap-3 pb-4 text-center">
                <p class="text-[12px] text-slate-500 dark:text-zinc-400">
                    ¿Tienes dudas? Escríbenos y te respondemos el mismo día.
                </p>
                <div class="flex flex-wrap items-center justify-center gap-2">
                    <a v-if="supportUrl" :href="supportUrl" target="_blank" rel="noopener noreferrer">
                        <Button label="WhatsApp" icon="pi pi-whatsapp" size="small"
                            class="!rounded-xl !border-emerald-600 !bg-emerald-600 !text-white hover:!bg-emerald-700" />
                    </a>
                    <a v-if="contact.email" :href="`mailto:${contact.email}`">
                        <Button :label="contact.email" icon="pi pi-envelope" severity="secondary" outlined size="small" class="!rounded-xl" />
                    </a>
                </div>
                <p class="text-[9.5px] uppercase tracking-[0.18em] text-slate-300 dark:text-zinc-600">
                    dtw.com.mx · Zapopan, Jalisco, MX
                </p>
            </footer>
        </main>
    </div>
</template>

<style scoped>
/* El morado de la plantilla de cotización: mismo acento en documento y botones. */
.quote-page {
    --qp: #6c5b7b;
    --qp-deep: #574963;
}

/* Botón principal (Aceptar cotización) */
.accept-btn {
    background-color: var(--qp);
    border: 1px solid var(--qp);
    color: #fff;
    box-shadow: 0 10px 24px -14px rgba(108, 91, 123, 0.9);
}

.accept-btn:hover {
    background-color: var(--qp-deep);
    border-color: var(--qp-deep);
    color: #fff;
}

.accept-btn:focus-visible {
    outline: 2px solid var(--qp);
    outline-offset: 2px;
}

/* Botón secundario (Enviar comentario) */
.send-btn {
    background-color: var(--qp);
    border: 1px solid var(--qp);
    color: #fff;
}

.send-btn:hover {
    background-color: var(--qp-deep);
    border-color: var(--qp-deep);
    color: #fff;
}

/* PrimeVue: checkbox y foco de inputs en el morado de la marca */
.doc-scroll {
    scrollbar-width: thin;
    scrollbar-color: #d8d4de transparent;
}

.doc-scroll::-webkit-scrollbar {
    width: 8px;
}

.doc-scroll::-webkit-scrollbar-thumb {
    background-color: #d8d4de;
    border-radius: 999px;
}

.doc-scroll::-webkit-scrollbar-track {
    background-color: transparent;
}

:deep(.p-checkbox-checked .p-checkbox-box) {
    background-color: var(--qp);
    border-color: var(--qp);
}

:deep(.p-checkbox-checked:not(.p-disabled):hover .p-checkbox-box) {
    background-color: var(--qp-deep);
    border-color: var(--qp-deep);
}

:deep(.p-checkbox-box) {
    border-radius: 0.4rem;
}

:deep(.p-inputtext:enabled:focus),
:deep(.p-textarea:enabled:focus) {
    border-color: var(--qp);
    box-shadow: 0 0 0 2px rgba(108, 91, 123, 0.18);
}
</style>









