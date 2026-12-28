<script setup>
/**
 * Editor de conceptos de una cotización.
 *
 * Cada renglón es un servicio con cantidad y precio. Si el precio queda vacío
 * o se marca «Sin costo», la cotización lo imprime como «Incluido» y no suma
 * al total (útil para cosas que ya van dentro de otro concepto). Si además se
 * elige «Incluido en», el documento indica qué servicio lo incluye.
 *
 * El interruptor «Cantidad y P. unitario» decide si el documento del cliente
 * imprime esas dos columnas; al apagarlo, cada servicio queda con un solo
 * precio (la cantidad se suma al precio si era distinta de 1).
 *
 * Cuando la cotización ya fue aceptada, aparece la casilla "En lo aceptado":
 * desmarcarla deja el servicio cotizado pero fuera del total a cobrar, que es
 * justo lo que el cliente decidió no llevar.
 */
import { computed, watch } from 'vue';
import InputText from 'primevue/inputtext';
import InputNumber from 'primevue/inputnumber';
import Textarea from 'primevue/textarea';
import Checkbox from 'primevue/checkbox';
import Button from 'primevue/button';
import Dropdown from 'primevue/dropdown';
import Tooltip from 'primevue/tooltip';
import {
    formatCurrency,
    isIncluded,
    itemSubtotal,
    itemsTotal,
    round2,
    toNumber,
} from '@/utils/quoteMoney';
import { newQuoteItemRow } from '@/utils/quoteItems';

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    // Moneda única para todos los renglones (MXN o USD).
    currency: { type: String, default: 'MXN' },
    // Imprime cantidad y precio unitario en el documento del cliente.
    showQuantities: { type: Boolean, default: true },
    showSelection: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['update:modelValue', 'update:currency', 'update:showQuantities']);

// Directiva local de tooltips (PrimeVue no la registra globalmente en este proyecto).
const vTooltip = Tooltip;

const currencyOptions = ['MXN', 'USD'];
const currentCurrency = computed(() => (props.currency === 'USD' ? 'USD' : 'MXN'));
const currencyLocale = computed(() => (currentCurrency.value === 'USD' ? 'en-US' : 'es-MX'));

const changeCurrency = (currency) => {
    if (currency !== currentCurrency.value) {
        emit('update:currency', currency);
    }
};

const rows = computed({
    get: () => props.modelValue || [],
    set: (value) => emit('update:modelValue', value),
});

const update = (index, key, value) => {
    rows.value = rows.value.map((row, i) => (i === index ? { ...row, [key]: value } : row));
};

const addRow = () => {
    rows.value = [...rows.value, newQuoteItemRow()];
};

const removeRow = (index) => {
    rows.value = rows.value.filter((_, i) => i !== index);
};

/**
 * «Sin costo» arranca desmarcado: un servicio nuevo se cobra salvo que se
 * marque. Al prender o apagar el interruptor el precio queda vacío (no en
 * cero), para escribir el monto directo sin borrar ceros. Al apagarlo también
 * se suelta el «Incluido en», porque un servicio con precio ya no va dentro de
 * otro.
 */
const toggleIncluded = (index, included) => {
    rows.value = rows.value.map((row, i) =>
        i === index
            ? {
                ...row,
                is_included: included,
                unit_price: null,
                included_in_uid: included ? row.included_in_uid ?? null : null,
            }
            : row,
    );
};

/**
 * El interruptor de columnas sólo limpia los borradores: si se apaga, cada
 * cantidad distinta de 1 se suma al precio para no perder el importe. El
 * estado del interruptor lo guarda el formulario padre.
 */
const toggleShowQuantities = (value) => {
    if (value === props.showQuantities) {
        return;
    }

    if (!value) {
        rows.value = rows.value.map((row) => {
            if (isIncluded(row)) {
                return row;
            }

            const quantity = toNumber(row.quantity);

            if (!quantity || quantity === 1) {
                return row;
            }

            return {
                ...row,
                quantity: 1,
                unit_price: round2(quantity * toNumber(row.unit_price)),
            };
        });
    }

    emit('update:showQuantities', value);
};

/** Servicios que pueden ser el padre de este renglón (con nombre y precio). */
const parentOptionsFor = (index) =>
    rows.value
        .map((row, i) => ({ row, i }))
        .filter(({ row, i }) => i !== index && !isIncluded(row) && String(row.name || '').trim() !== '')
        .map(({ row, i }) => ({ label: `${i + 1}. ${row.name}`, value: row.uid }));

/**
 * Si el servicio padre desaparece (o deja de tener precio), el renglón deja de
 * apuntarle. Se limpia solo para que nunca se guarde una referencia rota.
 */
watch(
    () => props.modelValue,
    (value) => {
        const list = value || [];
        const validParents = new Set(
            list
                .filter((row) => !isIncluded(row) && String(row.name || '').trim() !== '')
                .map((row) => row.uid),
        );

        if (!list.some((row) => row.included_in_uid && !validParents.has(row.included_in_uid))) {
            return;
        }

        emit(
            'update:modelValue',
            list.map((row) => (row.included_in_uid && !validParents.has(row.included_in_uid)
                ? { ...row, included_in_uid: null }
                : row)),
        );
    },
    { deep: true },
);

/**
 * Al enfocar el precio se limpia un cero ($0.00) para capturar el monto
 * directamente. Sólo aplica a renglones con precio; un «sin costo» está
 * deshabilitado.
 */
const clearZeroPrice = (index) => {
    const row = rows.value[index];

    if (!row || isIncluded(row)) {
        return;
    }

    const value = row.unit_price;

    if (value !== null && value !== undefined && value !== '' && toNumber(value) === 0) {
        update(index, 'unit_price', null);
    }
};

const total = computed(() => itemsTotal(rows.value));
const selectedTotal = computed(() => itemsTotal(rows.value, { onlySelected: true }));
const errorFor = (index, field) => props.errors?.[`items.${index}.${field}`];

/** Ayuda del interruptor: explica por qué el precio queda deshabilitado. */
const includedHint =
    'Un servicio «sin costo» ya está pagado dentro de otro concepto: se imprime como «Incluido» y no suma al total. Desmárcalo para capturar un precio.';

</script>

<template>
    <div class="overflow-hidden rounded-xl border border-gray-100 bg-gray-50/60 dark:border-zinc-800 dark:bg-zinc-800/20">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-2.5 dark:border-zinc-800">
            <div class="flex items-center gap-2">
                <h3 class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Servicios cotizados</h3>
                <span class="rounded-full bg-white px-2 py-0.5 text-[10px] font-bold text-gray-500 shadow-sm dark:bg-zinc-900 dark:text-zinc-400">
                    {{ rows.length }}
                </span>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex items-center gap-1.5">
                    <span class="text-[9px] font-bold uppercase tracking-wider text-gray-400">Moneda</span>
                    <div class="flex gap-0.5 rounded-lg bg-white p-0.5 shadow-sm ring-1 ring-gray-100 dark:bg-zinc-900 dark:ring-zinc-800"
                        role="group" aria-label="Moneda de los servicios">
                        <button v-for="option in currencyOptions" :key="option" type="button"
                            class="rounded-md px-2 py-0.5 text-[10px] font-bold transition-colors"
                            :class="currentCurrency === option
                                ? 'bg-[#6c5b7b] text-white shadow-sm'
                                : 'text-gray-400 hover:text-gray-700 dark:hover:text-zinc-200'"
                            :aria-pressed="currentCurrency === option" @click="changeCurrency(option)">
                            {{ option }}
                        </button>
                    </div>
                </div>
                <div v-tooltip.top="'Muestra las columnas de cantidad y precio unitario en el documento del cliente. Al ocultarlas, cada servicio lleva un solo precio.'"
                    class="flex items-center gap-1.5">
                    <Checkbox :modelValue="showQuantities" :binary="true" inputId="show-item-quantities"
                        @update:modelValue="toggleShowQuantities" />
                    <label for="show-item-quantities" class="cursor-pointer text-[9px] font-bold uppercase tracking-wider text-gray-400">
                        Cantidad y P. unitario
                    </label>
                </div>
                <Button type="button" label="Agregar servicio" icon="pi pi-plus" size="small" text
                    class="!text-[11px] !font-bold !text-[#6c5b7b] dark:!text-purple-300" @click="addRow" />
            </div>
        </div>

        <div v-if="rows.length === 0" class="px-4 py-8 text-center">
            <i class="pi pi-inbox text-xl text-gray-300 dark:text-zinc-600"></i>
            <p class="mt-2 text-xs italic text-gray-400">Sin servicios todavía. Agrega el primero.</p>
        </div>
        <div v-else class="space-y-2.5 p-3">
            <div v-for="(row, index) in rows" :key="row.uid || index"
                class="rounded-xl border border-gray-100 bg-white p-3 shadow-sm transition-shadow hover:shadow-md dark:border-zinc-800 dark:bg-zinc-900">
                <!-- Nombre del servicio -->
                <div class="flex items-start gap-2">
                    <span class="mt-[0.55rem] flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-[#6c5b7b]/10 text-[10px] font-bold text-[#6c5b7b] dark:bg-purple-400/10 dark:text-purple-300">
                        {{ index + 1 }}
                    </span>
                    <div class="min-w-0 flex-1">
                        <InputText v-model="row.name" :placeholder="`Servicio ${index + 1}`" class="w-full !text-sm"
                            :class="{ 'p-invalid': errorFor(index, 'name') }" />
                        <small v-if="errorFor(index, 'name')" class="p-error">{{ errorFor(index, 'name') }}</small>
                    </div>
                    <Button type="button" icon="pi pi-trash" severity="danger" text rounded
                        class="!h-8 !w-8 shrink-0 !p-0" v-tooltip.top="'Quitar servicio'" @click="removeRow(index)" />
                </div>

                <!-- Detalle -->
                <Textarea v-model="row.description" rows="2" class="mt-2 w-full !text-xs"
                    placeholder="Detalle del alcance (opcional)" />

                <!-- Dinero -->
                <div class="mt-2.5 grid gap-2.5"
                    :class="showQuantities ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-1 sm:grid-cols-2'">
                    <div v-if="showQuantities" class="flex min-w-0 flex-col gap-1">
                        <label class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">Cantidad</label>
                        <InputNumber v-model="row.quantity" :min="0.01" :max="9999" :minFractionDigits="0"
                            :maxFractionDigits="2" class="w-full" inputClass="!text-sm" />
                        <small v-if="errorFor(index, 'quantity')" class="p-error">{{ errorFor(index, 'quantity') }}</small>
                    </div>
                    <div class="flex min-w-0 flex-col gap-1">
                        <label class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                            {{ showQuantities ? 'Precio unitario' : 'Precio' }}
                        </label>
                        <InputNumber v-model="row.unit_price" mode="currency" :currency="currentCurrency"
                            :locale="currencyLocale" :key="`price-${index}-${currentCurrency}`"
                            :disabled="isIncluded(row)"
                            :placeholder="isIncluded(row) ? 'Sin costo' : (currentCurrency === 'USD' ? 'US$0.00' : '$0.00')"
                            :highlightOnFocus="true" @focus="clearZeroPrice(index)"
                            class="w-full" inputClass="!text-sm" />
                        <small v-if="errorFor(index, 'unit_price')" class="p-error">{{ errorFor(index, 'unit_price') }}</small>
                    </div>
                    <div v-if="showQuantities" class="flex min-w-0 flex-col gap-1">
                        <label class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">Importe</label>
                        <span class="field-static" :class="isIncluded(row) ? 'is-muted' : ''">
                            {{ isIncluded(row) ? 'Incluido' : formatCurrency(itemSubtotal(row), currentCurrency) }}
                        </span>
                        <small v-if="isIncluded(row)" class="text-[9.5px] leading-tight text-[#6c5b7b]/80 dark:text-purple-300/80">
                            No suma al total
                        </small>
                    </div>
                    <div class="flex min-w-0 flex-col gap-1">
                        <label class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">Cobro</label>
                        <div v-tooltip.top="includedHint"
                            class="flex min-h-[2.55rem] items-center gap-1.5 rounded-lg border px-2 transition-colors"
                            :class="isIncluded(row)
                                ? 'border-[#6c5b7b]/35 bg-[#6c5b7b]/[0.07]'
                                : 'border-gray-100 bg-gray-50 dark:border-zinc-800 dark:bg-zinc-800/50'">
                            <Checkbox :modelValue="isIncluded(row)" :binary="true" :inputId="`included-${index}`"
                                @update:modelValue="(value) => toggleIncluded(index, value)" />
                            <label :for="`included-${index}`" class="cursor-pointer text-[11px] font-medium text-gray-600 dark:text-zinc-300">
                                Sin costo
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Dentro de qué servicio va incluido (sólo «Sin costo») -->
                <div v-if="isIncluded(row)" class="mt-2.5 flex flex-col gap-1">
                    <label :for="`included-in-${index}`"
                        class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                        Incluido en
                    </label>
                    <Dropdown :modelValue="row.included_in_uid" :options="parentOptionsFor(index)"
                        optionLabel="label" optionValue="value" :inputId="`included-in-${index}`"
                        :disabled="parentOptionsFor(index).length === 0"
                        :placeholder="parentOptionsFor(index).length
                            ? 'Elige el servicio que lo incluye (opcional)'
                            : 'Agrega otro servicio con precio para poder elegirlo'"
                        class="w-full" :class="{ 'p-invalid': errorFor(index, 'included_in') }"
                        @update:modelValue="(value) => update(index, 'included_in_uid', value)" />
                    <small v-if="errorFor(index, 'included_in')" class="p-error">
                        {{ errorFor(index, 'included_in') }}
                    </small>
                    <small v-else-if="parentOptionsFor(index).length"
                        class="text-[10px] leading-snug text-gray-400">
                        Se imprime como «Incluido en: …» y no suma al total.
                    </small>
                </div>

                <!-- Selección del cliente (sólo si ya aceptó) -->
                <div v-if="showSelection"
                    class="mt-2.5 flex items-start gap-2 rounded-lg border border-emerald-200/70 bg-emerald-50/70 px-2.5 py-2 dark:border-emerald-500/30 dark:bg-emerald-500/10">
                    <Checkbox v-model="row.is_selected" :binary="true" :inputId="`selected-${index}`" />
                    <label :for="`selected-${index}`" class="cursor-pointer text-[11px] font-medium leading-snug text-emerald-700 dark:text-emerald-400">
                        Incluido en lo aceptado por el cliente
                    </label>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 bg-white px-4 py-2.5 dark:border-zinc-800 dark:bg-zinc-900">
            <p class="max-w-[24rem] text-[10px] leading-snug text-gray-400">
                «Sin costo» o precio vacío = se imprime como «Incluido» y no suma al total. Si eliges
                «Incluido en», el documento indica qué servicio lo incluye.
            </p>
            <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs">
                <span class="text-gray-500">Total cotizado ({{ currentCurrency }})
                    <strong class="text-gray-900 dark:text-zinc-100">{{ formatCurrency(total, currentCurrency) }}</strong>
                </span>
                <span v-if="showSelection" class="font-semibold text-emerald-600 dark:text-emerald-400">
                    Aceptado {{ formatCurrency(selectedTotal, currentCurrency) }}
                </span>
            </div>
        </div>
    </div>
</template>
