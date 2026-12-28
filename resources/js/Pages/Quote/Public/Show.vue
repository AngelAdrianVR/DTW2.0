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
import { computed, onMounted, ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import Tooltip from 'primevue/tooltip';
import QuotePreview from '@/Components/QuotePreview.vue';
import SignaturePad from '@/Components/SignaturePad.vue';
import { collectDeviceInfo } from '@/utils/deviceInfo';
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
    signatureEnabled: { type: Boolean, default: true },
    contact: { type: Object, default: () => ({}) },
});

// Datos del dispositivo que se envían junto con la aceptación como evidencia.
// Se capturan al abrir la página para que confirmar sea inmediato.
const deviceInfo = ref(null);

onMounted(async () => {
    deviceInfo.value = await collectDeviceInfo();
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

/** Moneda con la que se cotizaron los servicios: MXN o USD. */
const quoteCurrency = computed(() => (props.quote.currency === 'USD' ? 'USD' : 'MXN'));
const formatMoney = (value) => formatCurrency(value, quoteCurrency.value);

const initialSelection = () => {
    const chosen = new Set(
        items.value.filter((item) => item.is_selected || item.is_required).map((item) => String(item.id)),
    );
    const byId = new Map(items.value.map((item) => [String(item.id), item]));

    // Un servicio incluido no puede quedar elegido sin el que lo incluye.
    [...chosen].forEach((id) => {
        const parentId = byId.get(id)?.included_in_item_id;

        if (parentId && byId.has(String(parentId))) {
            chosen.add(String(parentId));
        }
    });

    return items.value.filter((item) => chosen.has(String(item.id))).map((item) => item.id);
};

// La selección la dibuja y la mueve `QuotePreview`; aquí sólo se guarda.
const selectedIds = ref(initialSelection());

const isChosen = (item) => item.is_required || selectedIds.value.includes(item.id);
const selectedCount = computed(() => items.value.filter((item) => isChosen(item)).length);
const excludedItems = computed(() => items.value.filter((item) => !isChosen(item)));
const excludedCount = computed(() => excludedItems.value.length);

/**
 * Documento limpio: esconde del pliego los servicios que el cliente no quiso.
 * Mientras el link sigue abierto se muestran todos, porque el cliente está
 * eligiendo y necesita verlos para poder retomarlos. Si ya aceptó, la hoja
 * arranca limpia (sólo lo autorizado), igual que el documento para imprimir.
 */
const hideExcluded = ref(isAccepted.value);

// Si el cliente ya decidió (o el equipo reabrió), la hoja se re-sincroniza.
watch(
    () => props.quote.status,
    () => {
        selectedIds.value = initialSelection();
        hideExcluded.value = isAccepted.value;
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

// --- FORMULARIOS ---
// Nada es obligatorio: sólo se pide lo que el cliente quiera contar. Si no
// escribe su nombre, el hilo se firma con el cliente de la cotización (el
// equipo ya sabe de qué empresa viene la respuesta) y no se le piden datos.
const acceptOpen = ref(false);
const rejectOpen = ref(false);

const form = useForm({
    comment: '',
    signature: null,
});

const rejectForm = useForm({
    comment: '',
});

const commentForm = useForm({
    name: '',
    body: '',
});

// La firma no debe sobrevivir si el cliente cierra el modal sin aceptar.
watch(acceptOpen, (open) => {
    if (!open) {
        form.signature = null;
    } else if (!deviceInfo.value) {
        collectDeviceInfo().then((info) => {
            deviceInfo.value = info;
        });
    }
});

const accept = () => {
    form.transform((data) => {
        const payload = {
            comment: data.comment,
            items: selectedIds.value,
        };

        if (props.signatureEnabled && data.signature) {
            payload.signature = data.signature;
        }

        if (deviceInfo.value) {
            payload.device = deviceInfo.value;
        }

        return payload;
    }).post(route('quotes.public.accept', props.quote.public_token), {
        preserveScroll: true,
        onSuccess: () => {
            acceptOpen.value = false;
        },
    });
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

const formatDateTime = (value) => {
    if (!value) return '';
    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? ''
        : date.toLocaleString('es-MX', {
              day: '2-digit',
              month: 'short',
              year: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          });
};

const supportUrl = computed(() => whatsappUrl(props.contact?.whatsapp, 'Hola, tengo una duda sobre mi cotización.'));

const folio = computed(() => `COT-${String(props.quote.id).padStart(4, '0')}`);

/**
 * Imprime esta misma hoja. `QuotePreview` ya esconde los servicios que el
 * cliente dejó fuera cuando `hideExcluded` está activo, así el PDF respeta lo
 * que tiene en pantalla sin abrir una vista aparte.
 */
const printPage = () => window.print();

// --- ZOOM DEL DOCUMENTO ---
// Se aplica sólo a la hoja para que la barra de acciones siga visible. En
// impresión vuelve a 100% para que el PDF conserve el tamaño carta.
const ZOOM_MIN = 0.8;
const ZOOM_MAX = 1.6;
const ZOOM_STEP = 0.1;

const documentZoom = ref(1);
const zoomLabel = computed(() => `${Math.round(documentZoom.value * 100)}%`);
const canZoomOut = computed(() => documentZoom.value > ZOOM_MIN);
const canZoomIn = computed(() => documentZoom.value < ZOOM_MAX);

const setDocumentZoom = (value) => {
    const stepped = Math.round(value * 10) / 10;

    documentZoom.value = Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, stepped));
};

const zoomIn = () => setDocumentZoom(documentZoom.value + ZOOM_STEP);
const zoomOut = () => setDocumentZoom(documentZoom.value - ZOOM_STEP);
const resetZoom = () => setDocumentZoom(1);

const canSubmitAccept = computed(() => !form.processing && (items.value.length === 0 || selectedCount.value > 0));
</script>
<template>
    <Head :title="`Cotización ${folio}`" />

    <div class="quote-page min-h-screen bg-[#f4f3f7] font-sans text-slate-800 print:bg-white dark:bg-zinc-950 dark:text-zinc-200">
        <div class="mx-auto w-full max-w-[calc(21cm+3rem)] px-3 pb-32 pt-4 print:max-w-none print:px-0 print:pb-0 print:pt-0 sm:px-6 sm:pb-28 sm:pt-6">
            <!-- Barra de acciones fuera de la hoja. La vista pública no lleva flecha
                 de regreso: el cliente llegó desde un link y no tiene panel al cual volver. -->
            <div role="toolbar" aria-label="Acciones del documento"
                class="mb-3 flex flex-wrap items-center justify-end gap-2 rounded-xl border border-slate-200 bg-white p-2 shadow-sm print:hidden dark:border-zinc-800 dark:bg-zinc-900">
                <!-- Zoom propio del documento: no cambia el zoom del navegador -->
                <div class="flex items-center rounded-lg border border-slate-200 bg-white p-0.5 dark:border-zinc-700 dark:bg-zinc-900"
                    role="group" aria-label="Zoom del documento">
                    <button type="button" title="Alejar documento" aria-label="Alejar documento"
                        class="inline-flex h-6 w-6 items-center justify-center rounded text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 disabled:cursor-not-allowed disabled:opacity-40 dark:text-zinc-400 dark:hover:bg-zinc-700 dark:hover:text-zinc-100"
                        :disabled="!canZoomOut" @click="zoomOut">
                        <i class="pi pi-minus text-[9px]"></i>
                    </button>
                    <button type="button" title="Restablecer zoom al 100%"
                        aria-label="Restablecer zoom al 100%"
                        class="min-w-[42px] rounded px-1 py-0.5 text-[10.5px] font-bold tabular-nums text-slate-600 transition-colors hover:bg-slate-100 dark:text-zinc-300 dark:hover:bg-zinc-700"
                        @click="resetZoom">
                        {{ zoomLabel }}
                    </button>
                    <button type="button" title="Acercar documento" aria-label="Acercar documento"
                        class="inline-flex h-6 w-6 items-center justify-center rounded text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 disabled:cursor-not-allowed disabled:opacity-40 dark:text-zinc-400 dark:hover:bg-zinc-700 dark:hover:text-zinc-100"
                        :disabled="!canZoomIn" @click="zoomIn">
                        <i class="pi pi-plus text-[9px]"></i>
                    </button>
                </div>

                <!-- Muestra u oculta los servicios que el cliente dejó fuera -->
                <button v-if="excludedCount" type="button"
                    v-tooltip.bottom="hideExcluded ? 'Volver a mostrar todos los servicios' : 'Ocultar del documento los servicios que no quieres'"
                    :aria-pressed="hideExcluded"
                    :aria-label="hideExcluded ? 'Mostrar los servicios que no quieres' : 'Ocultar los servicios que no quieres'"
                    class="inline-flex h-8 items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 text-[13px] font-semibold text-slate-600 transition-colors hover:bg-slate-50 hover:text-slate-900 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800 dark:hover:text-white"
                    @click="hideExcluded = !hideExcluded">
                    <i :class="hideExcluded ? 'pi pi-eye' : 'pi pi-eye-slash'" class="text-[12px]"></i>
                    {{ hideExcluded ? 'Mostrar' : 'Ocultar' }}
                    <span class="tabular-nums">({{ excludedCount }})</span>
                </button>

                <button type="button"
                    class="inline-flex h-8 items-center gap-2 rounded-lg bg-black px-4 text-[13px] font-semibold text-white shadow-sm transition-colors hover:bg-neutral-800 dark:bg-white dark:text-slate-900 dark:hover:bg-zinc-200"
                    @click="printPage">
                    <i class="pi pi-print text-[12px]"></i>
                    Imprimir Documento
                </button>
            </div>

            <!-- Aviso de la operación anterior -->
            <div v-if="flash" class="mb-3 flex items-start gap-2.5 rounded-xl border px-4 py-3 text-[13px] font-medium print:hidden"
                :class="flash.type === 'error'
                    ? 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-900 dark:bg-rose-900/20 dark:text-rose-300'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900 dark:bg-emerald-900/20 dark:text-emerald-300'">
                <i class="pi mt-0.5 text-xs" :class="flash.type === 'error' ? 'pi-exclamation-circle' : 'pi-check-circle'"></i>
                <span>{{ flash.message }}</span>
            </div>
            <!-- La cotización aceptada ya se lee dentro del documento; aquí sólo
                 se avisa cuando el link ya no admite una decisión. -->
            <div v-if="!canDecide && !isAccepted" class="mb-3 flex items-start gap-3 rounded-xl border px-4 py-3 print:hidden"
                :class="isRejected
                    ? 'border-rose-200 bg-rose-50/80 dark:border-rose-900 dark:bg-rose-900/20'
                    : 'border-slate-200 bg-white dark:border-zinc-800 dark:bg-zinc-900'">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-xs"
                    :class="isRejected
                        ? 'bg-rose-100 text-rose-600 dark:bg-rose-900/40 dark:text-rose-300'
                        : 'bg-slate-100 text-slate-500 dark:bg-zinc-800 dark:text-zinc-300'">
                    <i :class="isRejected ? 'pi pi-times' : 'pi pi-clock'"></i>
                </span>
                <div>
                    <p class="text-[13px] font-bold"
                        :class="isRejected ? 'text-rose-800 dark:text-rose-300' : 'text-slate-800 dark:text-zinc-100'">
                        {{ isRejected ? 'Cotización rechazada' : 'Esta cotización ya no está abierta' }}
                    </p>
                    <p class="mt-0.5 text-[12px] leading-relaxed"
                        :class="isRejected ? 'text-rose-700 dark:text-rose-400' : 'text-slate-500 dark:text-zinc-400'">
                        <template v-if="isRejected">
                            Si quieres retomarla, escríbenos por WhatsApp y la reactivamos.
                        </template>
                        <template v-else>
                            La vigencia terminó el {{ formatDate(quote.valid_until) }}. Escríbenos y la actualizamos.
                        </template>
                    </p>
                </div>
            </div>

            <!-- LA HOJA: documento + selección + comentarios en un solo pliego -->
            <div class="public-sheet overflow-hidden bg-white shadow-xl print:overflow-visible print:shadow-none"
                :style="{ zoom: documentZoom }">
                <QuotePreview
                    :data="quote"
                    :client="quote.client"
                    :quoteId="quote.id"
                    :createdAt="quote.created_at"
                    :accepted="isAccepted"
                    :currency="quoteCurrency"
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
                            <span v-if="conversation.length" class="shrink-0 rounded-full border border-[#e1d8ee] bg-white px-2.5 py-0.5 text-[10px] font-bold text-[#6c5b7b]">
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
                                        <time class="text-[9.5px] text-slate-400">{{ response.type === 'accepted' ? formatDateTime(response.created_at) : formatDate(response.created_at) }}</time>
                                    </div>
                                    <p v-if="response.body" class="mt-1 whitespace-pre-wrap text-[11px] leading-relaxed text-slate-600">{{ response.body }}</p>
                                    <p v-if="response.subtotal" class="mt-1 text-[10px] font-semibold text-emerald-600">
                                        Total aceptado: {{ formatMoney(response.subtotal) }}
                                    </p>
                                    <div v-if="response.signature" class="mt-1.5">
                                        <p class="text-[9px] font-bold uppercase tracking-[0.14em] text-slate-400">Firma del cliente</p>
                                        <img :src="response.signature" alt="Firma digital del cliente"
                                            class="mt-1 h-20 w-auto max-w-full rounded-lg border border-slate-200 bg-white object-contain p-1">
                                    </div>
                                </div>
                            </article>
                        </div>
                        <p v-else class="mt-3 rounded-lg border border-dashed border-slate-200 px-3 py-3 text-center text-[10.5px] text-slate-400">
                            Todavía no hay mensajes. Si algo no está claro, pregúntanos aquí.
                        </p>
                        <form class="mt-3 rounded-xl border border-[#e7e2ef] bg-white p-3" @submit.prevent="sendComment">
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
                    Toca un servicio para ajustar tu cotización: el total se recalcula al instante.
                    Usa "Ocultar" para que al imprimir salgan sólo los servicios que quieres.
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
            <div class="mx-auto flex max-w-[calc(21cm+3rem)] items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <div class="min-w-0">
                    <p class="text-[9px] font-bold uppercase tracking-[0.14em] text-slate-400">
                        {{ pricedItems ? 'Total a pagar' : 'Monto de la cotización' }}
                    </p>
                    <p class="mt-0.5 flex flex-wrap items-baseline gap-x-2">
                        <span class="text-[20px] font-extrabold leading-none tracking-tight text-[#6c5b7b] dark:text-purple-300">
                            {{ formatMoney(payableTotal) }}
                        </span>
                        <span v-if="items.length" class="text-[10px] font-semibold tabular-nums text-slate-400">
                            {{ selectedCount }} de {{ items.length }}
                        </span>
                    </p>
                </div>

                <div class="flex shrink-0 items-center gap-2">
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
                        <span class="text-[15px] font-extrabold tabular-nums text-[#6c5b7b]">{{ formatMoney(payableTotal) }}</span>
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

                <div v-if="signatureEnabled">
                    <label class="mb-1 block text-[11px] font-semibold text-slate-500">
                        Firma digital
                        <span class="font-normal text-slate-400">(opcional)</span>
                    </label>
                    <SignaturePad v-model="form.signature" />
                    <small v-if="form.errors.signature" class="p-error">{{ form.errors.signature }}</small>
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

    /* El zoom es sólo para leer en pantalla; el PDF va al 100%. */
    .public-sheet {
        zoom: 1 !important;
    }

    /* Si el cliente imprime con un diálogo abierto, no debe salir en el PDF */
    :global(.p-dialog-mask),
    :global(.p-dialog) {
        display: none !important;
    }

    /* Los tooltips de PrimeVue viven en <body>, fuera de `print:hidden`. */
    :global(.p-tooltip),
    :global(.p-tooltip-arrow),
    :global(.p-tooltip-text),
    :global([data-pc-name='tooltip']),
    :global([role='tooltip']) {
        display: none !important;
    }
}
</style>






