<script setup>
/**
 * Versión imprimible de la cotización pública.
 *
 * Es el mismo documento que ve el cliente, sin la barra de decisión, para que
 * pueda imprimirlo o guardarlo como PDF. No requiere sesión: el token del link
 * es la única credencial.
 *
 * `selectedIds` llega del `?items=` de la URL: son los servicios que el cliente
 * tiene marcados en pantalla. La hoja los pinta como autorizados y suma
 * únicamente esos; el resto (lo que el cliente no quiso) se puede ocultar del
 * documento con el botón de la barra, para mandarlo limpio.
 */
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import Button from 'primevue/button';
import QuotePreview from '@/Components/QuotePreview.vue';

const props = defineProps({
    quote: { type: Object, required: true },
    // null = sin filtro: se usa lo que ya está guardado en la cotización.
    selectedIds: { type: Array, default: null },
});

const folio = computed(() => `COT-${String(props.quote.id).padStart(4, '0')}`);

const items = computed(() => props.quote.items || []);
const isAccepted = computed(() => ['Aceptado', 'Pagado'].includes(props.quote.status));

/** Ids marcados en pantalla; `null` cuando el PDF no trae `?items=`. */
const chosenIds = computed(() =>
    Array.isArray(props.selectedIds) ? new Set(props.selectedIds.map((id) => String(id))) : null,
);

/**
 * Misma regla que `QuotePreview`: obligatorio siempre cuenta, lo marcado cuenta,
 * y sin `?items=` manda lo que quedó guardado (o todo si aún no se acepta).
 */
const isChosen = (item) => {
    if (!item) return false;
    if (item.is_required) return true;
    if (chosenIds.value) return chosenIds.value.has(String(item.id));

    return isAccepted.value ? Boolean(item.is_selected) : true;
};

/** Cuántos servicios entran al total (los obligatorios siempre cuentan). */
const authorizedCount = computed(() => items.value.filter((item) => isChosen(item)).length);

/** Cuántos quedaron fuera de la autorización del cliente. */
const excludedCount = computed(() => items.value.length - authorizedCount.value);

/**
 * Sólo tiene sentido esconder si hay algo autorizado que mostrar: un documento
 * sin servicios no se manda. `QuotePreview` aplica la misma regla.
 */
const canHide = computed(() => excludedCount.value > 0 && authorizedCount.value > 0);

/**
 * El PDF nace limpio: se manda sólo lo que el cliente autorizó. El botón de la
 * barra vuelve a mostrar los que dejó fuera, por si hay que revisarlos antes de
 * imprimir.
 */
const hideExcluded = ref(true);

const printPage = () => window.print();
</script>

<template>
    <Head :title="`COT-${String(quote.id).padStart(4, '0')} - ${quote.title || 'Cotización'}`" />

    <div class="flex min-h-screen flex-col items-center bg-gray-100 py-6 font-sans print:bg-white print:p-0 print:py-0 dark:bg-zinc-950">
        <div class="mb-4 flex w-full max-w-[21cm] items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-3 shadow-sm print:hidden dark:border-zinc-800 dark:bg-zinc-900">
            <div class="flex min-w-0 items-center gap-2">
                <Link :href="route('quotes.public.show', quote.public_token)">
                    <Button icon="pi pi-arrow-left" severity="secondary" text rounded v-tooltip.top="'Volver a la cotización'" />
                </Link>
                <div class="min-w-0">
                    <p class="truncate text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-zinc-400">
                        {{ folio }} · {{ authorizedCount }} de {{ items.length }} servicios
                        <span v-if="excludedCount"> · {{ excludedCount }} fuera</span>
                    </p>
                    <p class="text-[10px] text-gray-400 dark:text-zinc-500">
                        {{
                            canHide && hideExcluded
                                ? 'El documento se imprime sólo con lo autorizado.'
                                : 'Se cobra sólo lo autorizado. Usa "Guardar como PDF" en el diálogo de impresión.'
                        }}
                    </p>
                </div>
            </div>
            <div class="flex shrink-0 items-center gap-2">
                <!-- Muestra u oculta los servicios que el cliente dejó fuera -->
                <Button v-if="canHide"
                    v-tooltip.top="hideExcluded
                        ? 'Volver a mostrar los servicios que el cliente no quiso'
                        : 'Ocultarlos del documento para imprimirlo limpio'"
                    :label="(hideExcluded ? 'Mostrar' : 'Ocultar') + ' (' + excludedCount + ')'"
                    :icon="hideExcluded ? 'pi pi-eye' : 'pi pi-eye-slash'"
                    severity="secondary" outlined size="small"
                    :aria-pressed="!hideExcluded"
                    class="!shrink-0 !rounded-lg" @click="hideExcluded = !hideExcluded" />
                <Button label="Imprimir / Guardar PDF" icon="pi pi-print" severity="contrast" size="small"
                    class="!shrink-0 !rounded-lg" @click="printPage" />
            </div>
        </div>

        <div class="print-container w-full max-w-[21cm] bg-white text-left shadow-xl print:max-w-none print:rounded-none print:shadow-none">
            <QuotePreview
                :data="quote"
                :client="quote.client"
                :quoteId="quote.id"
                :createdAt="quote.created_at"
                :accepted="['Aceptado', 'Pagado'].includes(quote.status)"
                :selectedIds="selectedIds"
                :hideExcluded="canHide && hideExcluded"
            />
        </div>
    </div>
</template>

<style scoped>
@media print {
    @page {
        margin: 0 !important;
        size: letter portrait;
    }

    :global(body) {
        background-color: white !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    .print-container {
        padding: 0.5cm 0 !important;
        box-sizing: border-box !important;
        width: 100% !important;
        height: auto !important;
    }
}
</style>
