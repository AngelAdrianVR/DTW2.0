<script setup>
import { ref, watch, computed } from 'vue';
import { useToast } from 'primevue/usetoast';
import Dialog from 'primevue/dialog';
import Button from 'primevue/button';
import Dropdown from 'primevue/dropdown';
import InputNumber from 'primevue/inputnumber';
import InputText from 'primevue/inputtext';
import axios from 'axios';

import KitRequirementsPanel from '@/Components/TPSP/KitRequirementsPanel.vue';

const toast = useToast();

const props = defineProps({
    visible: Boolean,
    orderData: { type: Object, default: null },
});

const emit = defineEmits(['update:visible', 'saved']);

const visible = computed({
    get: () => props.visible,
    set: (val) => emit('update:visible', val),
});

const isEditing = ref(false);
const kitProducts = ref([]);
const loading = ref(false);
const warnings = ref([]);
// Si la orden ya se creó pero quedó abierta mostrando alertas, evitamos que
// un segundo clic en "Crear Orden" duplique el registro.
const createdOrderId = ref(null);

const form = ref({
    product_id: null,
    quantity_requested: 1,
    due_date: null,
});

// Cuando la orden ya tiene producción registrada se permite corregirla aquí, sin
// tener que borrar la orden: al bajar la cantidad solicitada, el backend pide
// explícitamente el nuevo valor de producción (requires_production_adjustment).
const producedInput = ref(0);
const adjustHint = ref('');

const hasProduction = computed(() => {
    return Boolean(isEditing.value && Number(props.orderData?.quantity_produced) > 0);
});

const deliveredQuantity = computed(() => Number(props.orderData?.quantity_delivered) || 0);

// En edición los materiales de la cantidad original ya se descontaron, así que
// solo hace falta material extra si se aumenta la cantidad (misma regla que
// TpspProductionOrderController::update()).
const requiredQuantity = computed(() => {
    const requested = Number(form.value.quantity_requested) || 0;

    if (!isEditing.value) {
        return requested;
    }

    const original = Number(props.orderData?.quantity_requested) || 0;

    return Math.max(0, requested - original);
});

const appleModalStyles = {
    root: { class: 'bg-white dark:bg-zinc-900 rounded-3xl shadow-2xl overflow-hidden border-0' },
    header: { class: 'px-6 py-5 border-b border-zinc-100 dark:border-zinc-800 bg-white/80 dark:bg-zinc-900/80 backdrop-blur-md text-xl font-semibold text-zinc-900 dark:text-zinc-100' },
    content: { class: 'p-6 bg-white dark:bg-zinc-900' },
    footer: { class: 'px-6 py-4 bg-zinc-50 dark:bg-zinc-900/50 flex justify-end gap-3 border-t border-zinc-100 dark:border-zinc-800' },
    mask: { class: 'backdrop-blur-sm bg-zinc-900/30 dark:bg-zinc-900/70 transition-all duration-300' }
};

const fetchKitProducts = async () => {
    try {
        const response = await axios.get('/tpsp/products', { params: { is_kit: true } });
        kitProducts.value = response.data;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Error', detail: 'No se pudieron cargar los kits', life: 3000 });
    }
};

const resetForm = () => {
    form.value = { product_id: null, quantity_requested: 1, due_date: null };
    isEditing.value = false;
    warnings.value = [];
    createdOrderId.value = null;
    producedInput.value = 0;
    adjustHint.value = '';
};

// Al abrir: si hay orderData, es edición; si no, es creación
watch(() => props.visible, async (val) => {
    if (val) {
        await fetchKitProducts();
        createdOrderId.value = null;
        warnings.value = [];
        if (props.orderData) {
            isEditing.value = true;
            form.value = {
                product_id: props.orderData.product_id,
                quantity_requested: props.orderData.quantity_requested,
                due_date: props.orderData.due_date || null,
            };
            producedInput.value = Number(props.orderData.quantity_produced) || 0;
            adjustHint.value = '';
        } else {
            resetForm();
        }
    }
});

const submit = async () => {
    // La orden ya quedó creada y solo estamos mostrando alertas: volver a enviar
    // el formulario duplicaría el registro.
    if (createdOrderId.value) {
        acknowledgeWarnings();
        return;
    }

    loading.value = true;
    warnings.value = [];
    try {
        if (isEditing.value) {
            const payload = { ...form.value };

            // Solo se envía si la orden ya tiene producción: así el backend acepta
            // reducir la cantidad solicitada ajustando las unidades terminadas.
            if (hasProduction.value) {
                payload.quantity_produced = Number(producedInput.value) || 0;
            }

            adjustHint.value = '';

            const response = await axios.put(`/tpsp/production-orders/${props.orderData.id}`, payload);
            if (response.data.warnings && response.data.warnings.length > 0) {
                warnings.value = response.data.warnings;
                toast.add({ severity: 'warn', summary: 'Actualizado con alertas', detail: 'Revisa las advertencias de inventario.', life: 8000 });
            } else {
                toast.add({ severity: 'success', summary: 'Éxito', detail: 'Orden actualizada correctamente.', life: 3000 });
                emit('update:visible', false);
                emit('saved');
            }
        } else {
            const response = await axios.post('/tpsp/production-orders', form.value);
            createdOrderId.value = response.data.id ?? null;

            if (response.data.warnings && response.data.warnings.length > 0) {
                warnings.value = response.data.warnings;
                toast.add({ severity: 'warn', summary: 'Creado con alertas', detail: 'Revisa las advertencias de inventario.', life: 8000 });
            } else {
                toast.add({ severity: 'success', summary: 'Éxito', detail: 'Orden de producción creada.', life: 3000 });
                emit('update:visible', false);
                emit('saved');
            }
        }
    } catch (error) {
        const data = error.response?.data ?? {};

        if (data.requires_production_adjustment) {
            adjustHint.value = data.message || '';
            producedInput.value = Math.min(
                Number(producedInput.value) || 0,
                Number(form.value.quantity_requested) || 0,
            );
            toast.add({
                severity: 'warn',
                summary: 'Ajusta la producción',
                detail: 'Corrige las unidades ya producidas y guarda de nuevo.',
                life: 6000,
            });
            return;
        }

        toast.add({ severity: 'error', summary: 'Error', detail: data.message || 'No se pudo guardar la orden.', life: 4000 });
    } finally {
        loading.value = false;
    }
};

const acknowledgeWarnings = () => {
    warnings.value = [];
    emit('update:visible', false);
    emit('saved');
};

</script>

<template>
    <Dialog
        v-model:visible="visible"
        :modal="true"
        :header="isEditing ? 'Editar Orden de Producción' : 'Nueva Orden de Producción'"
        :style="{ width: '100%', maxWidth: '36rem', margin: '1rem' }"
        :pt="appleModalStyles"
        :dismissableMask="true"
    >
        <div class="flex flex-col gap-5 mt-2">
            <div class="flex flex-col gap-2">
                <label for="orderProduct" class="text-sm font-medium text-zinc-700 dark:text-zinc-300 ml-1">Producto Terminado</label>
                <Dropdown
                    id="orderProduct"
                    v-model="form.product_id"
                    :options="kitProducts"
                    optionLabel="name"
                    optionValue="id"
                    placeholder="Selecciona un producto"
                    :disabled="isEditing"
                    class="w-full !rounded-xl !border-zinc-200 dark:!border-zinc-700 dark:!bg-zinc-950 shadow-sm"
                    :pt="{ input: { class: 'dark:text-zinc-200' }, panel: { class: 'rounded-xl shadow-lg border-0 dark:bg-zinc-800' } }"
                />
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div class="flex flex-col gap-2">
                    <label for="orderQuantity" class="text-sm font-medium text-zinc-700 dark:text-zinc-300 ml-1">Cantidad a Producir</label>
                    <InputNumber
                        id="orderQuantity"
                        v-model="form.quantity_requested"
                        mode="decimal"
                        :min="1"
                        class="w-full"
                        inputClass="!w-full !rounded-xl !border-zinc-200 dark:!border-zinc-700 dark:!bg-zinc-950 dark:!text-zinc-100 shadow-sm p-3"
                    />
                </div>
                <div class="flex flex-col gap-2">
                    <label for="orderDueDate" class="text-sm font-medium text-zinc-700 dark:text-zinc-300 ml-1">Fecha de entrega</label>
                    <InputText
                        id="orderDueDate"
                        v-model="form.due_date"
                        type="date"
                        class="w-full !rounded-xl !border-zinc-200 dark:!border-zinc-700 dark:!bg-zinc-950 dark:!text-zinc-100 shadow-sm p-3"
                    />
                </div>
            </div>

            <!-- Producción ya registrada: se corrige aquí, sin borrar la orden -->
            <div
                v-if="hasProduction"
                class="rounded-2xl border p-4 flex flex-col gap-3"
                :class="adjustHint ? 'border-amber-200 dark:border-amber-800/50 bg-amber-50/60 dark:bg-amber-900/20' : 'border-blue-100 dark:border-blue-900/50 bg-blue-50/50 dark:bg-blue-950/20'"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="flex flex-col gap-0.5">
                        <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Unidades ya producidas</p>
                        <p class="text-[0.7rem] text-zinc-500 dark:text-zinc-400 leading-relaxed">
                            Puedes corregirlas si te equivocaste: el stock del producto terminado se ajusta solo.
                        </p>
                    </div>
                    <InputNumber
                        v-model="producedInput"
                        :min="0"
                        :max="Number(form.quantity_requested) || 0"
                        :useGrouping="false"
                        class="!w-28 shrink-0"
                        inputClass="!w-full !rounded-xl !py-1.5 !text-sm !text-center !font-bold"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[0.7rem] text-zinc-500 dark:text-zinc-400">
                    <span><i class="pi pi-check-circle mr-1 text-emerald-500"></i>Entregadas: {{ deliveredQuantity }} u.</span>
                    <span>No puede ser menor a lo entregado ni mayor a lo solicitado.</span>
                </div>

                <p v-if="adjustHint" class="text-[0.7rem] font-medium text-amber-700 dark:text-amber-400">
                    <i class="pi pi-exclamation-triangle mr-1"></i>{{ adjustHint }}
                </p>
            </div>

            <!-- Materiales del kit: aviso automático de faltantes + entrada rápida de inventario -->
            <KitRequirementsPanel
                :product-id="requiredQuantity > 0 ? form.product_id : null"
                :quantity="requiredQuantity"
            />

            <!-- Panel de Advertencias de Inventario -->
            <div v-if="warnings.length > 0" class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800/40 rounded-2xl p-4 flex flex-col gap-3">
                <div class="flex items-center gap-2">
                    <i class="pi pi-exclamation-triangle text-amber-600 dark:text-amber-400 text-lg"></i>
                    <span class="font-bold text-amber-800 dark:text-amber-300 text-sm">Alertas de Inventario</span>
                </div>
                <ul class="list-disc list-inside flex flex-col gap-1.5">
                    <li v-for="(w, i) in warnings" :key="i" class="text-xs text-amber-700 dark:text-amber-400 leading-relaxed">{{ w }}</li>
                </ul>
                <p class="text-[0.65rem] text-amber-600/70 dark:text-amber-500/60 mt-1">
                    La orden ya quedó guardada y los materiales se descontaron (por eso el stock quedó negativo).
                    Para la próxima, repón el material desde el panel de materiales: ahí mismo se registra la
                    entrada de inventario sin salir de esta ventana.
                </p>
            </div>
        </div>
        <template #footer>
            <template v-if="warnings.length > 0">
                <Button label="Entendido, Cerrar" @click="acknowledgeWarnings" class="!px-5 !py-2.5 !rounded-xl !bg-amber-500 hover:!bg-amber-600 !text-white !border-0 font-medium mt-4" />
            </template>
            <template v-else>
                <Button label="Cancelar" @click="visible = false" class="!px-5 !py-2.5 !rounded-xl !text-zinc-600 dark:!text-zinc-300 hover:!bg-zinc-100 dark:hover:!bg-zinc-800 !bg-transparent !border-0 font-medium mt-4" />
                <Button :label="isEditing ? 'Actualizar Orden' : 'Crear Orden'" @click="submit" :loading="loading" class="!px-5 !py-2.5 !rounded-xl !text-[var(--primary-text-color)] font-medium mt-4" />
            </template>
        </template>
    </Dialog>
</template>
