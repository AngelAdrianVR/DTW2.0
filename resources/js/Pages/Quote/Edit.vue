<script setup>
import { computed, ref } from 'vue';
import { useForm, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import QuoteForm from '@/Components/QuoteForm.vue';
import QuotePreview from '@/Components/QuotePreview.vue';

const props = defineProps({
    clients: { type: Array, required: true },
    quote: { type: Object, required: true },
    bankAccounts: { type: Array, default: () => [] },
});

// Si ya hay conceptos guardados, la cotización se cobra por conceptos.
const hasSavedItems = Array.isArray(props.quote.items) && props.quote.items.length > 0;

const bankAccounts = ref([...props.bankAccounts]);

const form = useForm({
    client_id: props.quote.client_id,
    title: props.quote.title,
    description: props.quote.description,
    amount: props.quote.amount,
    amount_usd: props.quote.amount_usd,
    currency: props.quote.currency || 'MXN',
    valid_until: new Date(props.quote.valid_until),
    payment_type: props.quote.payment_type || props.quote.Payment_type || '',
    work_days: props.quote.work_days,
    budgeted_hours: props.quote.budgeted_hours,
    percentage_discount: props.quote.percentage_discount,
    show_process: Boolean(props.quote.show_process),
    show_benefits: Boolean(props.quote.show_benefits),
    show_bank_info: Boolean(props.quote.show_bank_info),
    bank_account_id: props.quote.bank_account_id ?? props.bankAccounts[0]?.id ?? null,
    show_tax_breakdown: Boolean(props.quote.show_tax_breakdown),
    needs_invoice: Boolean(props.quote.needs_invoice),
    pricing_mode: hasSavedItems ? 'services' : 'global',
    items: (props.quote.items || []).map((item) => ({
        name: item.name,
        description: item.description,
        quantity: Number(item.quantity) || 1,
        unit_price: item.unit_price === null ? null : Number(item.unit_price),
        is_included: item.unit_price === null,
        is_selected: Boolean(item.is_selected),
        is_required: Boolean(item.is_required),
    })),
});

const isServices = computed(() => form.pricing_mode === 'services');

// Editar una cotización ya aceptada mueve lo que el cliente paga: aquí se
// puede ajustar qué servicios quedan dentro de lo aceptado.
const wasAccepted = computed(() =>
    Boolean(props.quote.accepted_at) || ['Aceptado', 'Pagado'].includes(props.quote.status),
);

const selectedBankAccount = computed(
    () => bankAccounts.value.find((account) => String(account.id) === String(form.bank_account_id)) || null,
);

// En modo global los conceptos no forman parte del documento.
const previewData = computed(() => ({
    ...form,
    items: isServices.value ? form.items : [],
    bank_account: selectedBankAccount.value,
}));

// La hoja del cliente usa la moneda elegida para los servicios. El monto
// global se captura en pesos, así que su vista previa se queda en MXN.
const previewCurrency = computed(() =>
    isServices.value && form.currency === 'USD' ? 'USD' : 'MXN',
);

const selectedClient = computed(() => {
    if (!form.client_id) return null;
    return props.clients.find(c => c.id === form.client_id);
});

/**
 * El modal devuelve el catálogo completo. Si la cuenta elegida desapareció,
 * se usa la primera disponible para no dejar la casilla sin datos.
 */
const updateBankAccounts = (accounts) => {
    bankAccounts.value = accounts;

    if (!accounts.some((account) => String(account.id) === String(form.bank_account_id))) {
        form.bank_account_id = accounts[0]?.id ?? null;
    }
};

const submit = () => {
    // Mismo criterio que en Create: conceptos sin nombre fuera y, en modo
    // global, la cotización deja de llevar conceptos.
    form.transform((data) => ({
        ...data,
        items: isServices.value
            ? (data.items || [])
                .filter((item) => String(item.name || '').trim() !== '')
                .map(({ is_included, ...item }) => ({
                    ...item,
                    // «Sin costo» se guarda como precio nulo (incluido).
                    unit_price: is_included ? null : item.unit_price,
                }))
            : [],
    })).put(route('quotes.update', props.quote.id), { preserveScroll: true });
};
</script>

<template>
    <AppLayout title="Editar Cotización">
        <div class="min-h-screen py-5 lg:py-8">
            <div class="mx-auto max-w-[90rem] px-4 sm:px-6 lg:px-8">
                <div class="mb-3">
                    <Link :href="route('quotes.index')"
                        class="inline-flex items-center text-sm font-medium text-gray-500 transition-colors hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-100">
                        <i class="pi pi-arrow-left mr-2 text-xs"></i> Volver a Cotizaciones
                    </Link>
                </div>

                <form @submit.prevent="submit">
                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_380px] xl:grid-cols-[minmax(0,1fr)_480px] xl:gap-8">
                        <QuoteForm
                            :form="form"
                            :clients="clients"
                            :bank-accounts="bankAccounts"
                            mode="edit"
                            :quote="quote"
                            :showSelection="wasAccepted"
                            @update:bankAccounts="updateBankAccounts"
                        />

                        <aside class="hidden lg:block">
                            <!-- La columna se estira con el formulario y el panel se
                                 queda pegado al viewport; su contenido scrollea aparte. -->
                            <div class="sticky top-6 flex h-[calc(100vh-11rem)] flex-col">
                                <div class="relative flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-gray-200 shadow-2xl dark:border-zinc-800">
                                    <span class="absolute right-0 top-0 z-20 rounded-bl-xl bg-[#6c5b7b] px-3 py-1 text-[9px] font-bold uppercase tracking-widest text-white shadow-md">
                                        Vista previa
                                    </span>
                                    <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain bg-white">
                                        <!-- En edición no se repite la etiqueta "Autorizada":
                                             el estado ya se ve en el formulario y el chip descuadra el encabezado. -->
                                        <QuotePreview :data="previewData" :client="selectedClient" :quoteId="quote.id"
                                            :createdAt="quote.created_at" :accepted="wasAccepted"
                                            :show-accepted-label="false" :currency="previewCurrency" />
                                    </div>
                                </div>
                                <p class="mt-3 shrink-0 px-1 text-[11px] leading-relaxed text-gray-400">
                                    Así verá el cliente la cotización; se actualiza mientras escribes.
                                </p>
                            </div>
                        </aside>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
