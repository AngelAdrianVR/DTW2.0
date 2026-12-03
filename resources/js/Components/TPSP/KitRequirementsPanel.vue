<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { useToast } from 'primevue/usetoast';
import Button from 'primevue/button';
import InputNumber from 'primevue/inputnumber';
import Tag from 'primevue/tag';
import axios from 'axios';

/**
 * Panel de materiales de un kit dentro del modal de órdenes de producción.
 *
 * Flujo que resuelve:
 * 1. Al elegir kit + cantidad consulta /tpsp/products/{id}/requirements.
 * 2. Si falta material lo muestra con el faltante exacto por componente.
 * 3. Permite capturar cuánto entra y registra la ENTRADA de inventario
 *    (/tpsp/inventory/supply) sin salir a la pestaña de Productos.
 */
const props = defineProps({
    productId: { type: [Number, String], default: null },
    quantity: { type: [Number, String], default: 1 },
});

const emit = defineEmits(['supplied']);

const toast = useToast();

const loading = ref(false);
const saving = ref(false);
const requirements = ref(null);
const supplies = ref({});

let requestToken = 0;
let debounceTimer = null;

const components = computed(() => requirements.value?.components ?? []);
const isKit = computed(() => requirements.value?.is_kit === true);
const missing = computed(() => components.value.filter((c) => c.shortage > 0));
const hasShortage = computed(() => missing.value.length > 0);

const maxProducible = computed(() => {
    const values = components.value
        .map((c) => c.max_units)
        .filter((v) => v !== null && v !== undefined);

    return values.length ? Math.min(...values) : null;
});

const formatQty = (value) => {
    const number = Number(value) || 0;

    return Number.isInteger(number) ? String(number) : number.toFixed(2);
};

const fetchRequirements = async () => {
    if (!props.productId) {
        requirements.value = null;
        return;
    }

    const token = ++requestToken;
    loading.value = true;

    try {
        const { data } = await axios.get(`/tpsp/products/${props.productId}/requirements`, {
            params: { quantity: Number(props.quantity) || 1 },
        });

        if (token !== requestToken) return;

        requirements.value = data;

        // Precargamos el faltante exacto de cada componente.
        const next = {};
        (data.components || []).forEach((component) => {
            next[component.product_id] = Number(component.shortage) || 0;
        });
        supplies.value = next;
    } catch (error) {
        if (token === requestToken) {
            requirements.value = null;
        }
    } finally {
        if (token === requestToken) {
            loading.value = false;
        }
    }
};

// La cantidad se captura con InputNumber: esperamos un poco antes de pedir.
watch(
    () => [props.productId, props.quantity],
    () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(fetchRequirements, 250);
    },
    { immediate: true }
);

onBeforeUnmount(() => clearTimeout(debounceTimer));

const itemsToSupply = () =>
    missing.value
        .map((component) => ({
            product_id: component.product_id,
            quantity: Number(supplies.value[component.product_id]) || 0,
        }))
        .filter((item) => item.quantity > 0);

const pendingTotal = computed(() => itemsToSupply().reduce((acc, item) => acc + item.quantity, 0));

const fillShortages = () => {
    const next = { ...supplies.value };
    missing.value.forEach((component) => {
        next[component.product_id] = Number(component.shortage) || 0;
    });
    supplies.value = next;
};

const registerEntries = async () => {
    const items = itemsToSupply();

    if (!items.length) {
        toast.add({
            severity: 'warn',
            summary: 'Sin cantidades',
            detail: 'Indica cuánto material vas a ingresar al inventario.',
            life: 3000,
        });
        return;
    }

    saving.value = true;

    try {
        const quantity = Number(props.quantity) || 1;

        await axios.post('/tpsp/inventory/supply', {
            items,
            type: 'Entrada de material',
            notes: `Entrada por reposición de materiales para producir ${formatQty(quantity)} unidad(es) de ${requirements.value?.product_name ?? 'kit'}.`,
            kit_product_id: props.productId,
        });

        toast.add({
            severity: 'success',
            summary: 'Entrada registrada',
            detail: 'El inventario se actualizó correctamente.',
            life: 4000,
        });

        emit('supplied');
        await fetchRequirements();
    } catch (error) {
        toast.add({
            severity: 'error',
            summary: 'Error',
            detail: error.response?.data?.message || 'No se pudo registrar la entrada de inventario.',
            life: 5000,
        });
    } finally {
        saving.value = false;
    }
};
</script>

<template>
    <div v-if="productId" class="flex flex-col gap-3">
        <!-- Cargando -->
        <div v-if="loading && !requirements" class="flex items-center gap-2 text-xs text-zinc-400 dark:text-zinc-500 ml-1">
            <i class="pi pi-spin pi-spinner" style="font-size: 0.8rem"></i>
            <span>Revisando inventario disponible...</span>
        </div>

        <template v-else-if="isKit && components.length > 0">
            <!-- Encabezado del panel -->
            <div class="flex items-center justify-between gap-2">
                <span class="text-sm font-medium text-zinc-700 dark:text-zinc-300 flex items-center gap-2 ml-1">
                    <i class="pi pi-box text-zinc-400" style="font-size: 0.85rem"></i>
                    Materiales del kit
                </span>
                <Tag
                    v-if="hasShortage"
                    :value="`Faltan ${missing.length}`"
                    severity="warning"
                    class="!rounded-md text-[0.65rem] font-bold"
                />
                <Tag
                    v-else
                    value="Inventario suficiente"
                    severity="success"
                    class="!rounded-md text-[0.65rem] font-bold"
                />
            </div>

            <!-- Lista de componentes -->
            <div class="flex flex-col gap-2 max-h-64 overflow-y-auto pr-1">
                <div
                    v-for="component in components"
                    :key="component.product_id"
                    class="rounded-2xl border p-3 flex flex-col gap-2 transition-colors"
                    :class="component.shortage > 0
                        ? 'border-amber-200 dark:border-amber-800/50 bg-amber-50/70 dark:bg-amber-900/10'
                        : 'border-zinc-100 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-950/40'"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-semibold text-sm text-zinc-800 dark:text-zinc-100 truncate">
                                {{ component.name }}
                            </p>
                            <p class="text-[0.7rem] text-zinc-500 dark:text-zinc-400">
                                {{ formatQty(component.quantity_required) }} {{ component.unit_of_measure }} por kit
                                <span v-if="component.sku" class="text-zinc-400">· {{ component.sku }}</span>
                            </p>
                        </div>
                        <i
                            :class="component.shortage > 0
                                ? 'pi pi-exclamation-triangle text-amber-500'
                                : 'pi pi-check-circle text-emerald-500'"
                            style="font-size: 0.9rem"
                        ></i>
                    </div>

                    <div class="grid grid-cols-3 gap-2 text-[0.7rem]">
                        <div>
                            <span class="block text-zinc-400 dark:text-zinc-500 font-medium">Requerido</span>
                            <span class="font-bold text-zinc-700 dark:text-zinc-200">{{ formatQty(component.required_total) }}</span>
                        </div>
                        <div>
                            <span class="block text-zinc-400 dark:text-zinc-500 font-medium">Stock</span>
                            <span class="font-bold" :class="component.stock < 0 ? 'text-red-500' : 'text-zinc-700 dark:text-zinc-200'">
                                {{ formatQty(component.stock) }}
                            </span>
                        </div>
                        <div>
                            <span class="block text-zinc-400 dark:text-zinc-500 font-medium">Falta</span>
                            <span class="font-bold" :class="component.shortage > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-400'">
                                {{ formatQty(component.shortage) }}
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="component.shortage > 0"
                        class="flex items-center gap-2 pt-2 border-t border-amber-200/70 dark:border-amber-800/40"
                    >
                        <label
                            :for="`supply-${component.product_id}`"
                            class="text-[0.7rem] font-medium text-amber-700 dark:text-amber-400 shrink-0"
                        >
                            Ingresar al inventario
                        </label>
                        <InputNumber
                            :id="`supply-${component.product_id}`"
                            v-model="supplies[component.product_id]"
                            :min="0"
                            :maxFractionDigits="2"
                            class="ml-auto"
                            inputClass="!w-24 !rounded-xl !border-amber-200 dark:!border-amber-800/60 dark:!bg-zinc-950 dark:!text-zinc-100 shadow-sm !py-1.5 !text-sm"
                        />
                    </div>
                </div>
            </div>
        </template>

        <!-- Acciones de reposición -->
        <div
            v-if="isKit && hasShortage"
            class="flex flex-col sm:flex-row sm:items-center gap-3 rounded-2xl bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800/40 p-3"
        >
            <p class="text-[0.7rem] text-amber-700 dark:text-amber-400 leading-relaxed flex-1">
                Puedes registrar la entrada aquí mismo: se crea el movimiento
                <strong>Entrada de material</strong> y el stock se actualiza sin salir de esta orden.
            </p>
            <div class="flex gap-2 shrink-0">
                <Button
                    label="Rellenar faltantes"
                    icon="pi pi-refresh"
                    class="!rounded-xl !bg-white dark:!bg-zinc-800 !text-amber-700 dark:!text-amber-400 !border-amber-200 dark:!border-amber-800/60 !px-3 !py-2 !text-xs font-medium shadow-sm"
                    @click="fillShortages"
                />
                <Button
                    :label="pendingTotal > 0 ? `Registrar entrada (${formatQty(pendingTotal)})` : 'Registrar entrada'"
                    icon="pi pi-plus-circle"
                    :loading="saving"
                    :disabled="saving || pendingTotal <= 0"
                    class="!rounded-xl !bg-amber-500 hover:!bg-amber-600 !border-0 !text-white !px-3 !py-2 !text-xs font-medium shadow-sm"
                    @click="registerEntries"
                />
            </div>
        </div>

        <p
            v-else-if="isKit && maxProducible !== null"
            class="text-[0.7rem] text-emerald-600 dark:text-emerald-400 ml-1 flex items-center gap-1.5"
        >
            <i class="pi pi-check" style="font-size: 0.7rem"></i>
            Con el stock actual se pueden producir {{ formatQty(maxProducible) }} kit(s).
        </p>
    </div>
</template>

