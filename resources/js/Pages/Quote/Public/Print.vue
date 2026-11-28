<script setup>
/**
 * Versión imprimible de la cotización pública.
 *
 * Es el mismo documento que ve el cliente, sin la barra de decisión, para que
 * pueda guardarlo como PDF. No requiere sesión: el token del link es la única
 * credencial.
 */
import { Head, Link } from '@inertiajs/vue3';
import Button from 'primevue/button';
import QuotePreview from '@/Components/QuotePreview.vue';

const props = defineProps({
    quote: { type: Object, required: true },
});

const printPage = () => window.print();
</script>

<template>
    <Head :title="`COT-${String(quote.id).padStart(4, '0')} - ${quote.title || 'Cotización'}`" />

    <div class="flex min-h-screen flex-col items-center bg-gray-100 py-6 font-sans print:bg-white print:p-0 print:py-0 dark:bg-zinc-950">
        <div class="mb-4 flex w-full max-w-[21cm] items-center justify-between rounded-xl border border-gray-200 bg-white p-3 shadow-sm print:hidden dark:border-zinc-800 dark:bg-zinc-900">
            <Link :href="route('quotes.public.show', quote.public_token)">
                <Button icon="pi pi-arrow-left" severity="secondary" text rounded v-tooltip.top="'Volver a la cotización'" />
            </Link>
            <Button label="Imprimir / Guardar PDF" icon="pi pi-print" severity="contrast" size="small"
                class="!rounded-lg" @click="printPage" />
        </div>

        <div class="print-container w-full max-w-[21cm] bg-white text-left shadow-xl print:max-w-none print:shadow-none">
            <QuotePreview
                :data="quote"
                :client="quote.client"
                :quoteId="quote.id"
                :createdAt="quote.created_at"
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
