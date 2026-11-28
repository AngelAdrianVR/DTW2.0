<script setup>
/**
 * Formulario compartido de cotizaciones.
 *
 * Lo usan `Quote/Create.vue` y `Quote/Edit.vue` para que las dos pantallas se
 * lean igual: mismas secciones, mismos anchos y el mismo resumen de dinero.
 *
 * El formulario (`useForm`) vive en la página y se pasa como prop; aquí sólo se
 * pinta y se calculan los totales con `quoteMoney`, la misma aritmética que usa
 * el servidor en `QuoteTotalsService`.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import Editor from 'primevue/editor';
import Dropdown from 'primevue/dropdown';
import InputText from 'primevue/inputtext';
import InputNumber from 'primevue/inputnumber';
import DatePicker from 'primevue/datepicker';
import Button from 'primevue/button';
import Checkbox from 'primevue/checkbox';
import Tooltip from 'primevue/tooltip';
import QuoteItemsEditor from '@/Components/QuoteItemsEditor.vue';
import {
    IVA_RATE,
    finalAmountFor,
    formatCurrency,
    isIncluded,
    isrRetentionFor,
    itemsTotal,
    round2,
    subtotalFor,
    toNumber,
} from '@/utils/quoteMoney';

const props = defineProps({
    form: { type: Object, required: true },
    clients: { type: Array, required: true },
    mode: { type: String, default: 'create' },
    quote: { type: Object, default: null },
    showSelection: { type: Boolean, default: false },
});

const isEdit = computed(() => props.mode === 'edit');

// Directiva local de tooltips (PrimeVue no la registra globalmente en este proyecto).
const vTooltip = Tooltip;

// `services`: el monto sale de los conceptos. `global`: un monto único.
const isServices = computed(() => props.form.pricing_mode === 'services');

// Ya aceptada, la base contractual son los conceptos marcados (igual que
// `Quote::contractBase()` en el servidor); si no, todos los conceptos.
const itemsAmount = computed(() => itemsTotal(props.form.items, { onlySelected: props.showSelection }));
const billableCount = computed(() => (props.form.items || []).filter((item) => !isIncluded(item)).length);

const baseAmount = computed(() =>
    isServices.value ? itemsAmount.value : toNumber(props.form.amount),
);
const netAmount = computed(() => subtotalFor(baseAmount.value, props.form.percentage_discount));
const discountAmount = computed(() => round2(baseAmount.value - netAmount.value));
const ivaAmount = computed(() =>
    props.form.needs_invoice ? round2(netAmount.value * IVA_RATE) : 0,
);

const selectedClient = computed(
    () => props.clients.find((client) => client.id === props.form.client_id) || null,
);

// La retención sólo aplica a persona moral con factura, igual que en el servidor.
const retentionAmount = computed(() => {
    if (!props.form.needs_invoice || selectedClient.value?.regimen_fiscal !== 'persona_moral') {
        return 0;
    }

    return isrRetentionFor(baseAmount.value, props.form.percentage_discount);
});

const totalEstimated = computed(() =>
    finalAmountFor({
        base: baseAmount.value,
        discount: props.form.percentage_discount,
        needsInvoice: props.form.needs_invoice,
        isrRetention: retentionAmount.value,
        appliesRetention: retentionAmount.value > 0,
    }),
);

const switchPricingMode = (mode) => {
    if (props.form.pricing_mode === mode) return;

    props.form.pricing_mode = mode;

    if (mode === 'services' && (props.form.items || []).length === 0) {
        props.form.items = [
            { name: '', description: '', quantity: 1, unit_price: null, is_selected: true, is_required: false },
        ];
    }
};

const paymentOptions = ref([
    'Pago en una sola exhibición',
    '2 pagos (50% al inicio y 50% a la entrega del proyecto)',
    '3 pagos (30% al inicio, 40% al desarrollo y 30% a la entrega)',
]);
</script>

<template>
    <div class="apple-form min-w-0 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6 lg:p-8 dark:border-zinc-800 dark:bg-zinc-900">
        <header class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-100 pb-5 dark:border-zinc-800">
            <div class="min-w-0">
                <h1 class="text-xl font-semibold tracking-tight text-gray-900 sm:text-2xl dark:text-zinc-100">
                    {{ isEdit ? 'Editar cotización' : 'Nueva cotización' }}
                </h1>
                <p class="mt-1 text-xs leading-relaxed text-gray-500 dark:text-zinc-500">
                    <span v-if="isEdit" class="font-mono">COT-{{ quote?.id }}</span>
                    <span v-if="isEdit"> · </span>
                    Los campos con <span class="font-semibold text-red-500">*</span> son obligatorios.
                </p>
            </div>
            <span v-if="isEdit && quote?.status"
                class="shrink-0 rounded-full bg-gray-100 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-gray-500 dark:bg-zinc-800 dark:text-zinc-400">
                {{ quote.status }}
            </span>
        </header>

        <div class="mt-6 space-y-7">
            <!-- 1 · Cliente y proyecto -->
            <section class="border-t border-gray-100 pt-6 first:border-t-0 first:pt-0 dark:border-zinc-800">
                <div class="mb-4 flex items-start gap-3">
                    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#6c5b7b]/10 text-[11px] font-bold text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">1</span>
                    <div class="min-w-0">
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">Cliente y proyecto</h2>
                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">A quién se le cotiza y cómo se llama el trabajo.</p>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="client" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Cliente <span class="text-red-500">*</span></label>
                        <Dropdown inputId="client" v-model="form.client_id" :options="clients" optionLabel="name"
                            optionValue="id" placeholder="Buscar cliente..." class="w-full"
                            :class="{ 'p-invalid': form.errors.client_id }" filter />
                        <div v-if="selectedClient && (selectedClient.tax_id || selectedClient.address)"
                            class="rounded-lg border border-gray-100 bg-gray-50 p-2.5 text-[11px] leading-tight text-gray-600 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-gray-400">
                            <p v-if="selectedClient.tax_id" class="font-medium text-gray-700 dark:text-gray-300">
                                RFC: <span class="font-normal">{{ selectedClient.tax_id }}</span>
                            </p>
                            <p v-if="selectedClient.address" class="mt-0.5">{{ selectedClient.address }}</p>
                        </div>
                        <small v-if="form.errors.client_id" class="p-error">{{ form.errors.client_id }}</small>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="title" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Título del proyecto <span class="text-red-500">*</span></label>
                        <InputText id="title" v-model="form.title" class="w-full" :class="{ 'p-invalid': form.errors.title }"
                            placeholder="Ej: Rediseño de sitio web" />
                        <small v-if="form.errors.title" class="p-error">{{ form.errors.title }}</small>
                    </div>
                </div>
            </section>

            <!-- 2 · Cómo se cobra -->
            <section class="border-t border-gray-100 pt-6 dark:border-zinc-800">
                <div class="mb-4 flex items-start gap-3">
                    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#6c5b7b]/10 text-[11px] font-bold text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">2</span>
                    <div class="min-w-0">
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">Cómo se cobra</h2>
                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">Elige entre desglosar servicios o cobrar un monto único.</p>
                    </div>
                </div>

                <div class="grid gap-2 rounded-xl bg-gray-100 p-1.5 sm:grid-cols-2 dark:bg-zinc-800/60">
                    <button type="button" @click="switchPricingMode('services')"
                        class="flex items-start gap-2.5 rounded-lg px-3 py-2 text-left transition-colors"
                        :class="isServices ? 'bg-white shadow-sm dark:bg-zinc-900' : 'hover:bg-white/60 dark:hover:bg-zinc-900/40'">
                        <i class="pi pi-list mt-0.5 text-[13px]"
                            :class="isServices ? 'text-[#6c5b7b] dark:text-purple-300' : 'text-gray-400'"></i>
                        <span class="min-w-0">
                            <span class="block text-xs font-bold"
                                :class="isServices ? 'text-gray-900 dark:text-zinc-100' : 'text-gray-500 dark:text-zinc-400'">Por conceptos</span>
                            <span class="block text-[10px] leading-snug text-gray-400">El cliente acepta sólo lo que necesita</span>
                        </span>
                    </button>
                    <button type="button" @click="switchPricingMode('global')"
                        class="flex items-start gap-2.5 rounded-lg px-3 py-2 text-left transition-colors"
                        :class="!isServices ? 'bg-white shadow-sm dark:bg-zinc-900' : 'hover:bg-white/60 dark:hover:bg-zinc-900/40'">
                        <i class="pi pi-calculator mt-0.5 text-[13px]"
                            :class="!isServices ? 'text-[#6c5b7b] dark:text-purple-300' : 'text-gray-400'"></i>
                        <span class="min-w-0">
                            <span class="block text-xs font-bold"
                                :class="!isServices ? 'text-gray-900 dark:text-zinc-100' : 'text-gray-500 dark:text-zinc-400'">Monto global</span>
                            <span class="block text-[10px] leading-snug text-gray-400">Un solo precio por todo el proyecto</span>
                        </span>
                    </button>
                </div>
                <!-- SECCION_2_B -->
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="amount" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">
                            Monto MXN <span v-if="!isServices" class="text-red-500">*</span>
                        </label>
                        <InputNumber v-if="!isServices" inputId="amount" v-model="form.amount" mode="currency" currency="MXN"
                            locale="es-MX" class="w-full" :class="{ 'p-invalid': form.errors.amount }" placeholder="$0.00" />
                        <div v-else class="field-static">{{ formatCurrency(itemsAmount) }}</div>
                        <small v-if="!isServices" class="text-[10px] leading-snug text-gray-400">Sin IVA.</small>
                        <small v-else class="text-[10px] leading-snug text-gray-400">Se calcula con los servicios de abajo.</small>
                        <small v-if="form.errors.amount" class="p-error">{{ form.errors.amount }}</small>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="amount_usd" class="flex items-center justify-between gap-2 text-[11px] font-semibold uppercase tracking-wider text-gray-500">
                            <span>Monto USD</span>
                            <span class="font-normal normal-case text-gray-400">Opcional</span>
                        </label>
                        <InputNumber inputId="amount_usd" v-model="form.amount_usd" mode="currency" currency="USD" locale="en-US"
                            class="w-full" :class="{ 'p-invalid': form.errors.amount_usd }" placeholder="$0.00" />
                        <small class="text-[10px] leading-snug text-gray-400">Referencia para clientes en dólares.</small>
                        <small v-if="form.errors.amount_usd" class="p-error">{{ form.errors.amount_usd }}</small>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="percentage_discount" class="flex items-center justify-between gap-2 text-[11px] font-semibold uppercase tracking-wider text-gray-500">
                            <span>Descuento</span>
                            <span class="font-normal normal-case text-gray-400">0 – 100 %</span>
                        </label>
                        <InputNumber inputId="percentage_discount" v-model="form.percentage_discount" :min="0" :max="100"
                            suffix=" %" class="w-full" :class="{ 'p-invalid': form.errors.percentage_discount }" placeholder="0 %" />
                        <small class="text-[10px] leading-snug text-gray-400">Se aplica antes del IVA.</small>
                        <small v-if="form.errors.percentage_discount" class="p-error">{{ form.errors.percentage_discount }}</small>
                    </div>
                </div>

                <div v-if="baseAmount > 0" class="mt-4 rounded-xl border border-gray-100 bg-gray-50/70 px-4 py-3 dark:border-zinc-800 dark:bg-zinc-800/30">
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-[11px] sm:grid-cols-4">
                        <div>
                            <dt class="text-gray-400">Subtotal</dt>
                            <dd class="font-semibold text-gray-800 dark:text-zinc-200">{{ formatCurrency(baseAmount) }}</dd>
                        </div>
                        <div v-if="discountAmount > 0">
                            <dt class="text-gray-400">Descuento {{ form.percentage_discount }}%</dt>
                            <dd class="font-semibold text-red-600 dark:text-red-400">−{{ formatCurrency(discountAmount) }}</dd>
                        </div>
                        <div v-if="ivaAmount > 0">
                            <dt class="text-gray-400">IVA 16%</dt>
                            <dd class="font-semibold text-gray-800 dark:text-zinc-200">+{{ formatCurrency(ivaAmount) }}</dd>
                        </div>
                        <div v-if="retentionAmount > 0">
                            <dt class="text-gray-400">Retención ISR</dt>
                            <dd class="font-semibold text-red-600 dark:text-red-400">−{{ formatCurrency(retentionAmount) }}</dd>
                        </div>
                    </dl>
                    <div class="mt-2 flex items-baseline justify-between gap-3 border-t border-dashed border-gray-200 pt-2 dark:border-zinc-700">
                        <span class="text-[11px] uppercase tracking-wider text-gray-400">Total estimado</span>
                        <span class="text-base font-bold text-gray-900 dark:text-zinc-100">{{ formatCurrency(totalEstimated) }}</span>
                    </div>
                    <p class="mt-1 text-[10px] leading-snug text-gray-400">El total definitivo se recalcula al guardar con la selección aceptada.</p>
                </div>
            </section>

            <!-- 3 · Entrega y condiciones -->
            <section class="border-t border-gray-100 pt-6 dark:border-zinc-800">
                <div class="mb-4 flex items-start gap-3">
                    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#6c5b7b]/10 text-[11px] font-bold text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">3</span>
                    <div class="min-w-0">
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">Entrega y condiciones</h2>
                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">Cuándo se entrega, cuánto trabajo implica y cómo se paga.</p>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="work_days" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Días de entrega <span class="text-red-500">*</span></label>
                        <InputNumber inputId="work_days" v-model="form.work_days" :min="1" suffix=" días" class="w-full"
                            :class="{ 'p-invalid': form.errors.work_days }" placeholder="Ej: 15" />
                        <small v-if="form.errors.work_days" class="p-error">{{ form.errors.work_days }}</small>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="budgeted_hours" class="flex items-center justify-between gap-2 text-[11px] font-semibold uppercase tracking-wider text-gray-500">
                            <span>Horas presup.</span>
                            <span class="font-normal normal-case text-gray-400">Interno</span>
                        </label>
                        <InputNumber inputId="budgeted_hours" v-model="form.budgeted_hours" :min="1" suffix=" hrs" class="w-full"
                            :class="{ 'p-invalid': form.errors.budgeted_hours }" placeholder="Ej: 40" />
                        <small class="text-[10px] text-gray-400">No se imprime en la cotización.</small>
                        <small v-if="form.errors.budgeted_hours" class="p-error">{{ form.errors.budgeted_hours }}</small>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="valid_until" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Vigencia <span class="text-red-500">*</span></label>
                        <DatePicker inputId="valid_until" v-model="form.valid_until" dateFormat="dd/mm/yy" class="w-full"
                            :class="{ 'p-invalid': form.errors.valid_until }" />
                        <small class="text-[10px] text-gray-400">Fecha límite para aceptar el precio.</small>
                        <small v-if="form.errors.valid_until" class="p-error">{{ form.errors.valid_until }}</small>
                    </div>

                    <div class="flex min-w-0 flex-col gap-1.5 sm:col-span-2 lg:col-span-3">
                        <label for="payment_type" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Condiciones de pago <span class="text-red-500">*</span></label>
                        <Dropdown inputId="payment_type" v-model="form.payment_type" :options="paymentOptions" editable
                            placeholder="Selecciona o escribe..." class="w-full" :class="{ 'p-invalid': form.errors.payment_type }" />
                        <small v-if="form.errors.payment_type" class="p-error">{{ form.errors.payment_type }}</small>
                    </div>
                </div>
            </section>

            <!-- 4 · Servicios -->
            <section class="border-t border-gray-100 pt-6 dark:border-zinc-800">
                <div class="mb-4 flex items-start gap-3">
                    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#6c5b7b]/10 text-[11px] font-bold text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">4</span>
                    <div class="min-w-0">
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">Servicios</h2>
                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">
                            <template v-if="isServices">Cada renglón es un servicio con su precio. Si algo va incluido en otro concepto, marca «Sin costo»: se imprime como «Incluido» y no suma al total.</template>
                            <template v-else>Cobras un monto global: describe aquí abajo lo que incluye el trabajo.</template>
                        </p>
                    </div>
                    <span v-if="isServices" class="ml-auto hidden shrink-0 rounded-full bg-gray-100 px-2.5 py-1 text-[10px] font-semibold text-gray-500 sm:block dark:bg-zinc-800 dark:text-zinc-400">
                        {{ billableCount }} con precio
                    </span>
                </div>

                <template v-if="isServices">
                    <QuoteItemsEditor v-model="form.items" :showSelection="showSelection" :errors="form.errors" />
                    <small v-if="form.errors.items" class="p-error">{{ form.errors.items }}</small>
                </template>

                <!-- El texto enriquecido vive dentro de Servicios: es el contenido cuando se cobra un monto global -->
                <div class="flex min-w-0 flex-col gap-1.5" :class="isServices ? 'mt-5 border-t border-dashed border-gray-200 pt-5 dark:border-zinc-700' : ''">
                    <div class="flex items-center justify-between gap-2 text-[11px] font-semibold uppercase tracking-wider text-gray-500">
                        <span>Alcances y notas</span>
                        <span class="font-normal normal-case text-gray-400">Opcional</span>
                    </div>
                    <Editor v-model="form.description" editorStyle="height: 220px" :class="{ 'p-invalid': form.errors.description }">
                        <template #toolbar>
                            <span class="ql-formats">
                                <select class="ql-header">
                                    <option value="1">Título 1</option>
                                    <option value="2">Título 2</option>
                                    <option selected>Párrafo</option>
                                </select>
                                <select class="ql-size">
                                    <option value="small">Pequeña</option>
                                    <option selected>Normal</option>
                                    <option value="large">Grande</option>
                                </select>
                            </span>
                            <span class="ql-formats">
                                <button class="ql-bold" title="Negrita"></button>
                                <button class="ql-italic" title="Cursiva"></button>
                                <button class="ql-underline" title="Subrayado"></button>
                            </span>
                            <span class="ql-formats">
                                <select class="ql-align" title="Alineación"></select>
                                <select class="ql-color" title="Color de texto"></select>
                                <select class="ql-background" title="Color de fondo"></select>
                            </span>
                            <span class="ql-formats">
                                <button class="ql-list" value="ordered" title="Lista numerada"></button>
                                <button class="ql-list" value="bullet" title="Lista viñetas"></button>
                            </span>
                            <span class="ql-formats">
                                <button class="ql-clean" title="Limpiar formato"></button>
                            </span>
                        </template>
                    </Editor>
                    <small class="text-[10px] leading-snug text-gray-400">Qué incluye y qué no incluye. Se imprime en la cotización.</small>
                    <small v-if="form.errors.description" class="p-error">{{ form.errors.description }}</small>
                    <small v-if="!isServices" class="text-[10px] leading-snug text-gray-400">
                        ¿Quieres desglosar el precio servicio por servicio? Cambia a
                        <button type="button" class="font-semibold text-[#6c5b7b] underline-offset-2 hover:underline dark:text-purple-300" @click="switchPricingMode('services')">«Por conceptos»</button>
                        en el paso 2.
                    </small>
                </div>
            </section>

            <!-- 5 · Secciones extra -->
            <section class="border-t border-gray-100 pt-6 dark:border-zinc-800">
                <div class="mb-4 flex items-start gap-3">
                    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#6c5b7b]/10 text-[11px] font-bold text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">5</span>
                    <div class="min-w-0">
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">Secciones extra</h2>
                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">Qué más aparece impreso en la cotización.</p>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 xl:grid-cols-3">
                    <div class="flex items-center gap-2.5 rounded-lg border border-gray-100 bg-gray-50/60 px-3 py-2.5 dark:border-zinc-800 dark:bg-zinc-800/30">
                        <Checkbox v-model="form.show_process" inputId="show_process" :binary="true" />
                        <label for="show_process" class="cursor-pointer text-xs font-medium text-gray-700 dark:text-zinc-300">Proceso de trabajo</label>
                    </div>
                    <div class="flex items-center gap-2.5 rounded-lg border border-gray-100 bg-gray-50/60 px-3 py-2.5 dark:border-zinc-800 dark:bg-zinc-800/30">
                        <Checkbox v-model="form.show_benefits" inputId="show_benefits" :binary="true" />
                        <label for="show_benefits" class="cursor-pointer text-xs font-medium text-gray-700 dark:text-zinc-300">Beneficios</label>
                    </div>
                    <div class="flex items-center gap-2.5 rounded-lg border border-gray-100 bg-gray-50/60 px-3 py-2.5 dark:border-zinc-800 dark:bg-zinc-800/30">
                        <Checkbox v-model="form.show_bank_info" inputId="show_bank_info" :binary="true" />
                        <label for="show_bank_info" class="cursor-pointer text-xs font-medium text-gray-700 dark:text-zinc-300">Datos bancarios</label>
                    </div>
                    <div class="flex items-center gap-2.5 rounded-lg border border-amber-200/70 bg-amber-50/70 px-3 py-2.5 dark:border-amber-500/30 dark:bg-amber-500/10"
                        v-tooltip.top="'Muestra el desglose de IVA y retenciones en la cotización impresa.'">
                        <Checkbox v-model="form.show_tax_breakdown" inputId="show_tax_breakdown" :binary="true" />
                        <label for="show_tax_breakdown" class="cursor-pointer text-xs font-semibold text-amber-700 dark:text-amber-300">Desglose fiscal</label>
                    </div>
                    <div class="flex items-center gap-2.5 rounded-lg border border-blue-200/70 bg-blue-50/70 px-3 py-2.5 dark:border-blue-500/30 dark:bg-blue-500/10"
                        v-tooltip.top="'Agrega el 16% de IVA al total para que coincida con los pagos.'">
                        <Checkbox v-model="form.needs_invoice" inputId="needs_invoice" :binary="true" />
                        <label for="needs_invoice" class="cursor-pointer text-xs font-semibold text-blue-700 dark:text-blue-300">Se factura (+IVA)</label>
                    </div>
                </div>
            </section>
        </div>

        <footer class="mt-8 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-5 dark:border-zinc-800">
            <Link :href="route('quotes.index')"
                class="text-xs font-medium text-gray-500 transition-colors hover:text-gray-900 dark:text-zinc-400 dark:hover:text-zinc-100">
                Cancelar y volver
            </Link>
            <div class="flex items-center gap-3">
                <span v-if="baseAmount > 0" class="text-xs text-gray-500 dark:text-zinc-400">
                    Total estimado:
                    <strong class="text-sm font-bold text-gray-900 dark:text-zinc-100">{{ formatCurrency(totalEstimated) }}</strong>
                </span>
                <Button type="submit" :label="isEdit ? 'Guardar cambios' : 'Crear cotización'" icon="pi pi-check"
                    size="small" :loading="form.processing" class="!rounded-xl" />
            </div>
        </footer>
    </div>
</template>

<style>
/* Estilos del Formulario
   Ojo con los nombres: en PrimeVue 4 el Dropdown se pinta como `p-select`
   (`.p-dropdown` ya no existe), el calendario es `p-datepicker` y el editor
   `p-editor`. Con los nombres viejos los campos no tomaban el ancho ni el tema
   y se veían encimados. */
.apple-form .p-inputtext,
.apple-form .p-inputnumber-input,
.apple-form .p-datepicker-input { background-color: #f9fafb; border: 1px solid #f3f4f6; border-radius: 0.5rem; padding: 0.6rem 0.75rem; font-size: 0.875rem; transition: all 0.2s ease; box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.02); }
.apple-form .p-inputtext:focus,
.apple-form .p-inputnumber-input:focus,
.apple-form .p-datepicker-input:focus { background-color: #ffffff; border-color: var(--p-primary-color); box-shadow: 0 0 0 3px rgba(121, 34, 236, 0.2); }

/* Select (Dropdown): el padding va en la etiqueta, no en el contenedor. */
.apple-form .p-select { background-color: #f9fafb; border: 1px solid #f3f4f6; border-radius: 0.5rem; padding: 0; transition: all 0.2s ease; box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.02); }
.apple-form .p-select-label { padding: 0.6rem 0.75rem; font-size: 0.875rem; }
.apple-form .p-select.p-focus { background-color: #ffffff; border-color: var(--p-primary-color); box-shadow: 0 0 0 3px rgba(121, 34, 236, 0.2); }

/* Todos los campos ocupan su columna: sin esto los números y las fechas se ven chuecos. */
.apple-form .p-select,
.apple-form .p-inputnumber,
.apple-form .p-textarea,
.apple-form .p-datepicker,
.apple-form .p-editor { width: 100%; min-width: 0; }
.apple-form .p-inputtext,
.apple-form .p-datepicker-input { width: 100%; }

/* Valor calculado que se muestra en lugar de un input (monto por conceptos). */
.apple-form .field-static { display: flex; min-height: 2.55rem; align-items: center; border-radius: 0.5rem; border: 1px solid #f3f4f6; background-color: #f9fafb; padding: 0.6rem 0.75rem; font-size: 0.875rem; font-weight: 700; color: #111827; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.apple-form .field-static.is-muted { font-weight: 400; font-style: italic; color: #9ca3af; }

.apple-form .p-editor { border-radius: 0.5rem; overflow: hidden; }
.apple-form .p-editor .p-editor-toolbar { background-color: #f9fafb; border: 1px solid #f3f4f6; border-bottom: none; }
.apple-form .p-editor .p-editor-content { border: 1px solid #f3f4f6; font-size: 0.875rem; }
.apple-form .p-editor .p-editor-content .ql-editor { min-height: 100%; }

.dark .apple-form .p-inputtext,
.dark .apple-form .p-inputnumber-input,
.dark .apple-form .p-datepicker-input { background-color: #27272a; border-color: #3f3f46; color: #f4f4f5; }
.dark .apple-form .p-inputtext:focus,
.dark .apple-form .p-inputnumber-input:focus,
.dark .apple-form .p-datepicker-input:focus { background-color: #18181b; }
.dark .apple-form .p-select { background-color: #27272a; border-color: #3f3f46; color: #f4f4f5; }
.dark .apple-form .p-select.p-focus { background-color: #18181b; }
.dark .apple-form .p-select-label,
.dark .apple-form .p-select .p-select-dropdown { color: #f4f4f5; }
.dark .apple-form .field-static { background-color: #27272a; border-color: #3f3f46; color: #f4f4f5; }
.dark .apple-form .p-editor .p-editor-toolbar { background-color: #27272a; border-color: #3f3f46; }
.dark .apple-form .p-editor .p-editor-content { background-color: #18181b; border-color: #3f3f46 !important; color: #f4f4f5; }
.dark .apple-form .p-editor .p-editor-content .ql-editor { color: #f4f4f5; }
</style>

