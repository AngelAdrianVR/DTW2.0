<script setup>
/**
 * Cotización pública (/cotizacion/{token}).
 *
 * Es la página que el cliente abre desde el link de WhatsApp. No hay login.
 * Una sola columna: el documento es el protagonista y la selección de
 * servicios, los comentarios y la aceptación viven dentro de la misma hoja
 * (los controles se ocultan al imprimir, así que el PDF sale limpio).
 *
 * Los importes se calculan aquí sólo para mostrarlos; la cifra que se guarda
 * la decide `App\Services\QuoteTotalsService` al momento de aceptar.
 */
import { computed, ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import Tooltip from 'primevue/tooltip';
import QuotePreview from '@/Components/QuotePreview.vue';
import {
    finalAmountFor,
    formatCurrency,
    hasItemPricing,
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

const initialSelection = () =>
    items.value.filter((item) => item.is_selected || item.is_required).map((item) => item.id);

// La selección la dibuja y la mueve `QuotePreview`; aquí sólo se guarda.
const selectedIds = ref(initialSelection());

const isChosen = (item) => item.is_required || selectedIds.value.includes(item.id);
const selectedCount = computed(() => items.value.filter((item) => isChosen(item)).length);
const excludedItems = computed(() => items.value.filter((item) => !isChosen(item)));
const excludedCount = computed(() => excludedItems.value.length);

/**
 * Documento limpio: esconde del pliego los servicios que el cliente no quiso.
 * Empieza mostrando todo (aquí el cliente está eligiendo y necesita verlos para
 * poder retomarlos); el interruptor vive en la barra de la hoja y también aplica
 * a lo que se imprime o guarda como PDF.
 */
const hideExcluded = ref(false);

// Si el cliente ya decidió (o el equipo reabrió), la hoja se re-sincroniza.
watch(
    () => props.quote.status,
    () => {
        selectedIds.value = initialSelection();
    },
);

const selectedTotal = computed(() => itemsTotal(items.value.filter((item) => isChosen(item))));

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
// Nada es obligatorio: sólo se pide lo que el cliente quiera contar. Si no
// escribe su nombre, el hilo se firma con el cliente de la cotización (el
// equipo ya sabe de qué empresa viene la respuesta) y no se le piden datos.
const acceptOpen = ref(false);
const rejectOpen = ref(false);

const form = useForm({
    comment: '',
});

const rejectForm = useForm({
    comment: '',
});

const commentForm = useForm({
    name: '',
    body: '',
});

const accept = () => {
    form.transform((data) => ({ ...data, items: selectedIds.value })).post(
        route('quotes.public.accept', props.quote.public_token),
        {
            preserveScroll: true,
            onSuccess: () => {
                acceptOpen.value = false;
            },
        },
    );
};

const reject = () => {
    // Sin `items`: rechazar es sobre el paquete completo.
    rejectForm
        .transform((data) => data)
        .post(route('quotes.public.reject', props.quote.public_token), {
            preserveScroll: true,
            onSuccess: () => {
                rejectOpen.value = false;
            },
        });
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

/**
 * PDF del servidor con la selección que el cliente tiene en pantalla: la hoja
 * muestra lo autorizado y lo que queda fuera, y suma sólo lo autorizado.
 * Sin `items` el PDF caería en lo ya guardado, que durante la selección no
 * coincide con lo que el cliente ve.
 */
const pdfUrl = computed(() => {
    const base = route('quotes.public.pdf', props.quote.public_token);

    // Sin conceptos no hay nada que filtrar: el PDF es el documento completo.
    if (!items.value.length) return base;

    return `${base}?items=${encodeURIComponent(selectedIds.value.join(','))}`;
});

/** Imprime esta misma hoja (respeta la selección viva, sin recargar nada). */
const printPage = () => window.print();

const canSubmitAccept = computed(() => !form.processing && (items.value.length === 0 || selectedCount.value > 0));
</script>
<template>
    <Head :title="`Cotización ${folio}`" />

    <div class="quote-page min-h-screen bg-[#f4f3f7] font-sans text-slate-800 print:bg-white dark:bg-zinc-950 dark:text-zinc-200">
        <!-- Barra superior -->
        <header class="sticky top-0 z-30 border-b border-slate-200/70 bg-white/85 backdrop-blur-md print:hidden dark:border-zinc-800 dark:bg-zinc-900/85">
            <div class="mx-auto flex max-w-[52rem] items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <a href="/" class="flex items-center gap-2" aria-label="DTW">
                    <img src="/images/black_logo.png" alt="DTW" class="h-7 w-auto object-contain sm:h-8" />
                </a>

                <div class="flex items-center gap-2 sm:gap-3">
                    <span class="hidden font-mono text-[11px] font-semibold tracking-wider text-slate-400 sm:inline">{{ folio }}</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase tracking-wider" :class="statusClass">
                        <span class="h-1.5 w-1.5 rounded-full" :class="statusDot"></span>
                        {{ statusLabel }}
                    </span>
                    <a :href="pdfUrl" target="_blank" rel="noopener noreferrer" v-tooltip.bottom="'Abrir PDF con tu selección'" aria-label="Abrir PDF con tu selección">
                        <Button icon="pi pi-external-link" severity="secondary" text rounded class="!h-9 !w-9" />
                    </a>
                    <button type="button" v-tooltip.bottom="'Imprimir o guardar como PDF'"
                        aria-label="Imprimir o guardar como PDF"
                        class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                        @click="printPage">
                        <i class="pi pi-print text-[13px]"></i>
                    </button>
                </div>
            </div>
        </header>

        <div class="mx-auto w-full max-w-[52rem] px-3 pb-32 pt-5 print:max-w-none print:px-0 print:pb-0 print:pt-0 sm:px-6 sm:pb-28 sm:pt-7">
            <!-- Encabezado de la propuesta -->
            <section class="print:hidden">
                <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-[#6c5b7b] dark:text-purple-300">Propuesta de proyecto</p>
                <h1 class="mt-1.5 font-display text-[24px] font-extrabold leading-[1.15] tracking-tight text-slate-900 sm:text-[28px] dark:text-zinc-50">
                    {{ quote.title || 'Cotización de servicios' }}
                </h1>
                <p class="mt-2 text-[13px] text-slate-500 dark:text-zinc-400">
                    Preparada para
                    <strong class="font-semibold text-slate-700 dark:text-zinc-200">{{ quote.client?.name || 'tu proyecto' }}</strong>
                    · Emitida el {{ formatDate(quote.created_at) }}
                </p>

                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <span v-if="expiry" class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-[11px] font-semibold" :class="expiryClass">
                        <i class="pi pi-calendar-clock text-[10px]"></i>
                        {{ expiry.label }}
                    </span>
                    <span v-if="items.length" class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3 py-1 text-[11px] font-semibold text-slate-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400">
                        <i class="pi pi-list-check text-[10px]"></i>
                        {{ items.length }} {{ items.length === 1 ? 'servicio' : 'servicios' }}
                    </span>
                </div>
            </section>

            <!-- Aviso de la operación anterior -->
            <div v-if="flash" class="mt-4 flex items-start gap-2.5 rounded-xl border px-4 py-3 text-[13px] font-medium print:hidden"
                :class="flash.type === 'error'
                    ? 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-900 dark:bg-rose-900/20 dark:text-rose-300'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900 dark:bg-emerald-900/20 dark:text-emerald-300'">
                <i class="pi mt-0.5 text-xs" :class="flash.type === 'error' ? 'pi-exclamation-circle' : 'pi-check-circle'"></i>
                <span>{{ flash.message }}</span>
            </div>
            <!-- Estado cuando la cotización ya no se puede decidir -->
            <div v-if="!canDecide" class="mt-4 flex flex-col gap-3 rounded-2xl border p-4 print:hidden sm:flex-row sm:items-center sm:justify-between"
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

            <!-- LA HOJA: documento + selección + comentarios en un solo pliego -->
            <div class="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-[0_1px_2px_rgba(15,23,42,0.04),0_28px_56px_-42px_rgba(15,23,42,0.5)] print:mt-0 print:overflow-visible print:rounded-none print:border-0 print:shadow-none dark:border-zinc-800">
                <div class="flex items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/80 px-4 py-2.5 print:hidden dark:border-zinc-800 dark:bg-zinc-800/40">
                    <div class="flex min-w-0 items-center gap-2">
                        <i class="pi pi-file-edit text-[11px] text-[#6c5b7b] dark:text-purple-300"></i>
                        <p class="truncate text-[10px] font-bold uppercase tracking-[0.12em] text-slate-500 dark:text-zinc-400">
                            Documento · {{ folio }}
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2.5">
                        <!-- Interruptor: el documento se puede imprimir sin los servicios que no se quieren -->
                        <button v-if="excludedCount" type="button"
                            v-tooltip.bottom="hideExcluded ? 'Volver a mostrar todos los servicios' : 'Ocultar del documento los servicios que no quieres'"
                            :aria-pressed="hideExcluded"
                            :aria-label="hideExcluded ? 'Mostrar los servicios que no quieres' : 'Ocultar los servicios que no quieres'"
                            class="inline-flex items-center gap-1 rounded-lg px-1.5 py-0.5 text-[10.5px] font-bold transition-colors"
                            :class="hideExcluded
                                ? 'bg-[#6c5b7b] text-white hover:bg-[#574963] dark:bg-purple-500/80 dark:hover:bg-purple-500'
                                : 'text-slate-500 hover:bg-slate-100 hover:text-slate-800 dark:text-zinc-400 dark:hover:bg-zinc-700 dark:hover:text-zinc-100'"
                            @click="hideExcluded = !hideExcluded">
                            <i :class="hideExcluded ? 'pi pi-eye' : 'pi pi-eye-slash'" class="text-[9px]"></i>
                            {{ hideExcluded ? 'Mostrar' : 'Ocultar' }}
                            <span class="tabular-nums">({{ excludedCount }})</span>
                        </button>
                        <button type="button"
                            class="inline-flex items-center gap-1 text-[10.5px] font-bold text-[#6c5b7b] hover:underline dark:text-purple-300"
                            @click="printPage">
                            <i class="pi pi-print text-[9px]"></i>
                            Imprimir / PDF
                        </button>
                        <a :href="pdfUrl" target="_blank" rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 text-[10.5px] font-semibold text-slate-400 hover:text-slate-600 hover:underline dark:text-zinc-500 dark:hover:text-zinc-300">
                            <i class="pi pi-external-link text-[9px]"></i>
                            Abrir
                        </a>
                    </div>
                </div>

                <QuotePreview
                    :data="quote"
                    :client="quote.client"
                    :quoteId="quote.id"
                    :createdAt="quote.created_at"
                    :accepted="isAccepted"
                    :selectable="canDecide"
                    :hideExcluded="hideExcluded"
                    v-model:selectedIds="selectedIds"
                >
                    <!-- COMENTARIOS dentro de la hoja (no se imprimen) -->
                    <template #comments>
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-start gap-2">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-[#6c5b7b]/10 text-[#6c5b7b]">
                                    <i class="pi pi-comments text-[11px]"></i>
                                </span>
                                <div>
                                    <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-[#6c5b7b]">Comentarios</p>
                                    <p class="mt-0.5 text-[10.5px] leading-snug text-slate-500">
                                        Preguntas o ajustes sobre esta cotización. Este bloque no sale en el PDF.
                                    </p>
                                </div>
                            </div>
                            <span v-if="conversation.length" class="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-500">
                                {{ conversation.length }}
                            </span>
                        </div>

                        <div v-if="conversation.length" class="mt-3 max-h-72 space-y-2 overflow-y-auto pr-1">
                            <article v-for="response in conversation" :key="response.id" class="flex gap-2">
                                <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[9px] font-bold"
                                    :class="response.author === 'team' ? 'bg-[#6c5b7b] text-white' : 'bg-slate-200 text-slate-600'">
                                    {{ response.author === 'team' ? 'DTW' : initials(response.author_name, 'Tú') }}
                                </span>
                                <div class="min-w-0 flex-1 rounded-lg border px-2.5 py-2"
                                    :class="response.author === 'team' ? 'border-[#6c5b7b]/20 bg-[#6c5b7b]/[0.06]' : 'border-slate-200 bg-white'">
                                    <div class="flex flex-wrap items-center justify-between gap-x-2">
                                        <p class="text-[10.5px] font-bold text-slate-700">
                                            {{ response.author_name || (response.author === 'team' ? 'Equipo DTW' : 'Cliente') }}
                                            <span v-if="responseTitle(response)" class="ml-1 font-medium text-slate-400">{{ responseTitle(response) }}</span>
                                        </p>
                                        <time class="text-[9.5px] text-slate-400">{{ formatDate(response.created_at) }}</time>
                                    </div>
                                    <p v-if="response.body" class="mt-1 whitespace-pre-wrap text-[11px] leading-relaxed text-slate-600">{{ response.body }}</p>
                                    <p v-if="response.subtotal" class="mt-1 text-[10px] font-semibold text-emerald-600">
                                        Total aceptado: {{ formatCurrency(response.subtotal) }}
                                    </p>
                                </div>
                            </article>
                        </div>
                        <p v-else class="mt-3 rounded-lg border border-dashed border-slate-200 px-3 py-3 text-center text-[10.5px] text-slate-400">
                            Todavía no hay mensajes. Si algo no está claro, pregúntanos aquí.
                        </p>

                        <form class="mt-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3" @submit.prevent="sendComment">
                            <p class="text-[9px] font-bold uppercase tracking-[0.14em] text-slate-400">Déjanos tu duda</p>

                            <Textarea v-model="commentForm.body" rows="2" autoResize class="mt-2 w-full !text-[12px]"
                                placeholder="Escribe tu pregunta o comentario..." />
                            <small v-if="commentForm.errors.body" class="p-error">{{ commentForm.errors.body }}</small>

                            <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                                <InputText v-model="commentForm.name" placeholder="Tu nombre (opcional)"
                                    class="w-full !text-[11px] sm:w-44" />
                                <Button type="submit" label="Enviar" icon="pi pi-send"
                                    class="send-btn !rounded-lg !px-3 !py-1.5 !text-[11px] !font-bold"
                                    :loading="commentForm.processing" :disabled="!commentForm.body" />
                            </div>
                        </form>

                    </template>
                </QuotePreview>
            </div>

            <p class="mt-2 text-center text-[10px] leading-relaxed text-slate-400 print:hidden dark:text-zinc-500">
                <template v-if="canDecide">
                    Toca un servicio dentro del documento para ajustar tu cotización: el total y el PDF cambian al instante.
                    Puedes imprimirlo o guardarlo en PDF antes de aceptar.
                </template>
                <template v-else>Documento oficial de la cotización.</template>
            </p>
            <!-- Ayuda -->
            <footer class="mt-8 flex flex-col items-center gap-3 pb-2 text-center print:hidden">
                <p class="text-[12px] text-slate-500 dark:text-zinc-400">¿Tienes dudas? Escríbenos y te respondemos el mismo día.</p>
                <div class="flex flex-wrap items-center justify-center gap-2">
                    <a v-if="supportUrl" :href="supportUrl" target="_blank" rel="noopener noreferrer">
                        <Button label="WhatsApp" icon="pi pi-whatsapp" size="small"
                            class="!rounded-xl !border-emerald-600 !bg-emerald-600 !text-white hover:!bg-emerald-700" />
                    </a>
                    <a v-if="contact.email" :href="`mailto:${contact.email}`">
                        <Button :label="contact.email" icon="pi pi-envelope" severity="secondary" outlined size="small" class="!rounded-xl" />
                    </a>
                </div>
                <p class="text-[9.5px] uppercase tracking-[0.18em] text-slate-400 dark:text-zinc-600">dtw.com.mx · Zapopan, Jalisco, MX</p>
            </footer>
        </div>

        <!-- Barra fija de decisión -->
        <div v-if="canDecide" class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 backdrop-blur-md print:hidden dark:border-zinc-800 dark:bg-zinc-900/95">
            <div class="mx-auto flex max-w-[52rem] items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <div class="min-w-0">
                    <p class="text-[9px] font-bold uppercase tracking-[0.14em] text-slate-400">
                        {{ pricedItems ? 'Total a pagar' : 'Monto de la cotización' }}
                    </p>
                    <p class="mt-0.5 flex flex-wrap items-baseline gap-x-2">
                        <span class="text-[20px] font-extrabold leading-none tracking-tight text-[#6c5b7b] dark:text-purple-300">
                            {{ formatCurrency(payableTotal) }}
                        </span>
                        <span v-if="items.length" class="text-[10px] font-semibold tabular-nums text-slate-400">
                            {{ selectedCount }} de {{ items.length }}
                        </span>
                    </p>
                </div>

                <div class="flex shrink-0 items-center gap-2">
                    <button type="button" v-tooltip.top="'Imprimir o guardar PDF con tu selección'"
                        aria-label="Imprimir o guardar PDF con tu selección"
                        class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                        @click="printPage">
                        <i class="pi pi-print text-[13px]"></i>
                    </button>
                    <button type="button"
                        class="rounded-lg px-1.5 py-1 text-[11px] font-semibold text-slate-500 transition-colors hover:text-slate-800 disabled:opacity-50 dark:text-zinc-400 dark:hover:text-zinc-100"
                        :disabled="form.processing"
                        @click="rejectOpen = true">
                        No por ahora
                    </button>
                    <Button label="Aceptar cotización" icon="pi pi-check"
                        class="accept-btn !rounded-xl !px-4 !py-2.5 !text-[12.5px] !font-bold"
                        :disabled="items.length > 0 && selectedCount === 0"
                        @click="acceptOpen = true" />
                </div>
            </div>
        </div>
        <!-- Diálogo: aceptar -->
        <Dialog v-model:visible="acceptOpen" modal :draggable="false" :style="{ width: 'min(30rem, 94vw)' }">
            <template #header>
                <div class="flex items-center gap-2.5">
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[#6c5b7b]">
                        <i class="pi pi-check-circle text-sm"></i>
                    </span>
                    <div>
                        <p class="text-[14px] font-bold leading-tight text-slate-900">Aceptar cotización</p>
                        <p class="text-[11px] text-slate-500">
                            {{ items.length ? selectedCount + ' de ' + items.length + ' servicios seleccionados' : 'Paquete completo' }}
                        </p>
                    </div>
                </div>
            </template>

            <div class="space-y-3">
                <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                    <p class="text-[9px] font-bold uppercase tracking-[0.14em] text-slate-400">Vas a aceptar</p>
                    <ul v-if="items.length" class="mt-1 max-h-32 space-y-0.5 overflow-y-auto pr-1">
                        <li v-for="item in items.filter(isChosen)" :key="item.id" class="flex items-start gap-1.5 text-[11.5px] leading-snug text-slate-600">
                            <i class="pi pi-check mt-[3px] text-[8px] text-[#6c5b7b]"></i>
                            <span class="min-w-0">{{ item.name }}</span>
                        </li>
                    </ul>
                    <p v-else class="mt-1 text-[11.5px] text-slate-600">El paquete completo de la cotización.</p>

                    <div class="mt-2 flex items-center justify-between border-t border-slate-200 pt-2">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Total</span>
                        <span class="text-[15px] font-extrabold tabular-nums text-[#6c5b7b]">{{ formatCurrency(payableTotal) }}</span>
                    </div>

                    <div v-if="excludedItems.length" class="mt-2 border-t border-dashed border-slate-200 pt-2">
                        <p class="text-[9px] font-bold uppercase tracking-[0.14em] text-slate-400">No se incluye</p>
                        <ul class="mt-1 max-h-24 space-y-0.5 overflow-y-auto pr-1">
                            <li v-for="item in excludedItems" :key="item.id"
                                class="flex items-start gap-1.5 text-[11px] leading-snug text-slate-400">
                                <i class="pi pi-minus mt-[3px] text-[7px]"></i>
                                <span class="min-w-0 line-through">{{ item.name }}</span>
                            </li>
                        </ul>
                    </div>

                    <p class="mt-2 text-[10px] leading-snug text-slate-400">
                        Al aceptar, tu PDF y el registro de DTW quedan con estos servicios. Los que dejes fuera no se
                        cobran.
                    </p>
                </div>

                <div>
                    <label for="accept-comment" class="mb-1 block text-[11px] font-semibold text-slate-500">
                        ¿Algo que debamos saber?
                        <span class="font-normal text-slate-400">(opcional)</span>
                    </label>
                    <Textarea id="accept-comment" v-model="form.comment" rows="2" autoResize class="w-full !text-sm"
                        placeholder="Fechas, dudas o condiciones especiales" />
                    <small v-if="form.errors.comment" class="p-error">{{ form.errors.comment }}</small>
                </div>

                <p v-if="form.errors.items" class="rounded-lg bg-rose-50 px-3 py-2 text-[11px] font-semibold text-rose-600">
                    {{ form.errors.items }}
                </p>

                <p class="text-[10px] leading-relaxed text-slate-400">
                    Al aceptar, el equipo de DTW te contacta para coordinar el inicio del proyecto.
                </p>
            </div>

            <!-- Los botones van en el footer del diálogo: así quedan siempre a la
                 vista aunque la lista de servicios haga scroll. -->
            <template #footer>
                <div class="flex w-full flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
                    <Button type="button" label="Cancelar" severity="secondary" text
                        class="!rounded-xl !text-[12px] !font-semibold !text-slate-500" @click="acceptOpen = false" />
                    <Button type="button" label="Confirmar aceptación" icon="pi pi-check"
                        class="accept-btn !rounded-xl !px-4 !py-2.5 !text-[12.5px] !font-bold"
                        :loading="form.processing" :disabled="!canSubmitAccept" @click="accept" />
                </div>
            </template>
        </Dialog>
        <!-- Diálogo: rechazar -->
        <Dialog v-model:visible="rejectOpen" modal :draggable="false" :style="{ width: 'min(28rem, 94vw)' }">
            <template #header>
                <div class="flex items-center gap-2.5">
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-rose-50 text-rose-500">
                        <i class="pi pi-times-circle text-sm"></i>
                    </span>
                    <div>
                        <p class="text-[14px] font-bold leading-tight text-slate-900">¿No por ahora?</p>
                        <p class="text-[11px] text-slate-500">Cuéntanos por qué y lo tomamos en cuenta.</p>
                    </div>
                </div>
            </template>

            <div class="space-y-3">
                <div>
                    <label for="reject-comment" class="mb-1 block text-[11px] font-semibold text-slate-500">
                        Motivo
                        <span class="font-normal text-slate-400">(opcional)</span>
                    </label>
                    <Textarea id="reject-comment" v-model="rejectForm.comment" rows="3" autoResize class="w-full !text-sm"
                        placeholder="Presupuesto, tiempos, alcance..." />
                    <small v-if="rejectForm.errors.comment" class="p-error">{{ rejectForm.errors.comment }}</small>
                </div>

                <p class="text-[10px] leading-relaxed text-slate-400">
                    Si luego cambias de opinión, escríbenos y reactivamos la cotización.
                </p>
            </div>

            <template #footer>
                <div class="flex w-full flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
                    <Button type="button" label="Volver" severity="secondary" text
                        class="!rounded-xl !text-[12px] !font-semibold !text-slate-500" @click="rejectOpen = false" />
                    <Button type="button" label="Enviar respuesta" icon="pi pi-send" severity="danger"
                        class="!rounded-xl !px-4 !py-2.5 !text-[12.5px] !font-bold"
                        :loading="rejectForm.processing" :disabled="rejectForm.processing" @click="reject" />
                </div>
            </template>
        </Dialog>
    </div>
</template>

<style scoped>
/* El morado de la plantilla de cotización: mismo acento en documento y botones. */
.quote-page {
    --qp: #6c5b7b;
    --qp-deep: #574963;
}

/* Botón principal (Aceptar cotización): degradado del morado al tono más
   profundo, con un recorrido lento para que se note que ahí se decide.
   - La clase va duplicada a propósito: el tema de PrimeVue inyecta `.p-button`
     al final del <head> y si no, el degradado se perdería.
   - Los colores van literales y no con `var(--qp)`: el diálogo se teletransporta
     a <body>, fuera de `.quote-page`, y una variable no definida ahí dejaría el
     botón con fondo transparente (texto blanco sobre blanco). */
.accept-btn.accept-btn {
    background-image: linear-gradient(120deg, #8d6daa 0%, #6c5b7b 40%, #493b55 70%, #6c5b7b 100%);
    background-color: #6c5b7b;
    background-size: 220% 220%;
    background-position: 0% 50%;
    border: 1px solid #574963;
    color: #fff;
    box-shadow: 0 10px 24px -14px rgba(108, 91, 123, 0.95);
    animation: accept-flow 7s ease-in-out infinite;
    transition: background-position 0.5s ease, box-shadow 0.25s ease, transform 0.2s ease;
}

.accept-btn.accept-btn:hover {
    background-position: 100% 50%;
    border-color: #574963;
    color: #fff;
    box-shadow: 0 14px 30px -12px rgba(108, 91, 123, 0.85);
    transform: translateY(-1px);
    animation-play-state: paused;
}

.accept-btn.accept-btn:active {
    transform: translateY(0);
}

.accept-btn.accept-btn:focus-visible {
    outline: 2px solid #6c5b7b;
    outline-offset: 2px;
}

/* Sin servicios marcados (o mientras envía) el botón se apaga. */
.accept-btn.accept-btn:disabled {
    background-image: none;
    background-color: #a49aad;
    border-color: #a49aad;
    color: #fff;
    box-shadow: none;
    animation: none;
    transform: none;
}

@keyframes accept-flow {
    0%,
    100% {
        background-position: 0% 50%;
    }

    50% {
        background-position: 100% 50%;
    }
}

@media (prefers-reduced-motion: reduce) {
    .accept-btn.accept-btn {
        animation: none;
        transition: none;
    }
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

:deep(.p-inputtext:enabled:focus),
:deep(.p-textarea:enabled:focus) {
    /* Literales por lo mismo que el botón: los diálogos viven en <body>. */
    border-color: #6c5b7b;
    box-shadow: 0 0 0 2px rgba(108, 91, 123, 0.18);
}

/* Impresión: sólo el documento, en tamaño carta y sin sombras ni bordes */
@media print {
    @page {
        size: letter portrait;
        margin: 8mm;
    }

    :global(html),
    :global(body) {
        background: #fff !important;
        margin: 0 !important;
        padding: 0 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }

    /* Si el cliente imprime con un diálogo abierto, no debe salir en el PDF */
    :global(.p-dialog-mask),
    :global(.p-dialog) {
        display: none !important;
    }
}
</style>






