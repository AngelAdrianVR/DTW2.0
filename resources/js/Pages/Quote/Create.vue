<script setup>
import { computed, ref } from 'vue';
import { useForm, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import QuoteForm from '@/Components/QuoteForm.vue';
import QuotePreview from '@/Components/QuotePreview.vue';

const props = defineProps({
    clients: { type: Array, required: true },
    bankAccounts: { type: Array, default: () => [] },
});

// El catálogo se administra desde el modal del formulario. Se mantiene local
// para que la vista previa se actualice al crear, editar o borrar una cuenta.
const bankAccounts = ref([...props.bankAccounts]);

const form = useForm({
    client_id: null,
    title: null,
    description: null,
    amount: null,
    amount_usd: null,
    currency: 'MXN',
    valid_until: new Date(Date.now() + 30 * 24 * 60 * 60 * 1000),
    payment_type: null,
    work_days: null,
    budgeted_hours: null,
    percentage_discount: null,
    show_process: false,
    show_benefits: false,
    show_bank_info: false,
    bank_account_id: props.bankAccounts[0]?.id ?? null,
    show_tax_breakdown: false,
    needs_invoice: false,
    pricing_mode: 'global',
    items: [
        { name: '', description: '', quantity: 1, unit_price: null, is_included: false, is_selected: true, is_required: false },
    ],
});

// En modo global los conceptos no forman parte del documento.
const isServices = computed(() => form.pricing_mode === 'services');

const selectedBankAccount = computed(
    () => bankAccounts.value.find((account) => String(account.id) === String(form.bank_account_id)) || null,
);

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

const today = new Date();

// El servidor exige nombre en cada concepto y descarta los vacíos: se envían
// sólo los que tienen nombre y, en modo global, ningún concepto.
const submit = () => {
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
    })).post(route('quotes.store'), { preserveScroll: true });
};
</script>

<template>
    <AppLayout title="Crear Cotización">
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
                            mode="create"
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
                                        <QuotePreview :data="previewData" :client="selectedClient" quoteId="XXXX"
                                            :createdAt="today" :currency="previewCurrency" />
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
