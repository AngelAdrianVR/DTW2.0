<script setup>
/**
 * Selector y administrador de cuentas bancarias de la cotización.
 *
 * Se abre desde el formulario y hace dos cosas en el mismo lugar:
 *  - elegir la cuenta que se imprimirá;
 *  - crear, editar o eliminar cuentas del catálogo.
 *
 * Las operaciones van por Axios (JSON) para que el formulario de la cotización
 * no se recargue ni pierda lo que el usuario lleva capturado.
 */
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import Dialog from 'primevue/dialog';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import ConfirmDialog from 'primevue/confirmdialog';
import Tooltip from 'primevue/tooltip';
import { useConfirm } from 'primevue/useconfirm';

const props = defineProps({
    visible: { type: Boolean, default: false },
    accounts: { type: Array, default: () => [] },
    modelValue: { type: [Number, String], default: null },
});

const emit = defineEmits(['update:visible', 'update:modelValue', 'accounts-updated']);

const confirm = useConfirm();

// Directiva local para que los tooltips funcionen aunque el componente se
// monte en cualquier página.
const vTooltip = Tooltip;

const visible = computed({
    get: () => props.visible,
    set: (value) => emit('update:visible', value),
});

const accounts = ref([]);
const loading = ref(false);
const saving = ref(false);
const mode = ref('list'); // list | form
const editingId = ref(null);
const message = ref('');
const error = ref('');
const fieldErrors = ref({});

const form = reactive({
    bank_name: '',
    account_holder: '',
    account_number: '',
    clabe: '',
});

const modalStyles = {
    root: { class: 'bg-white dark:bg-zinc-900 rounded-3xl shadow-2xl overflow-hidden border-0 w-full mx-2 sm:mx-0' },
    header: { class: 'px-6 py-5 border-b border-zinc-100 dark:border-zinc-800 bg-white/80 dark:bg-zinc-900/80 backdrop-blur-md text-xl font-semibold text-zinc-900 dark:text-zinc-100' },
    content: { class: 'p-6 bg-white dark:bg-zinc-900' },
    footer: { class: 'px-6 py-4 bg-zinc-50 dark:bg-zinc-900/50 flex flex-col sm:flex-row justify-end gap-3 border-t border-zinc-100 dark:border-zinc-800' },
    mask: { class: 'backdrop-blur-sm bg-zinc-900/30 dark:bg-zinc-900/70 transition-all duration-300' },
};

const isSelected = (account) => String(account.id) === String(props.modelValue);

// Laravel devuelve los errores como arreglo; los que validamos en el navegador
// llegan como texto. Este helper unifica la lectura para la plantilla.
const fieldError = (name) => {
    const value = fieldErrors.value[name];

    return Array.isArray(value) ? value[0] : (value || '');
};

const resetForm = () => {
    form.bank_name = '';
    form.account_holder = '';
    form.account_number = '';
    form.clabe = '';
    editingId.value = null;
    fieldErrors.value = {};
    error.value = '';
};

const sortAccounts = (list) => [...list].sort((a, b) => {
    const bank = String(a.bank_name || '').localeCompare(String(b.bank_name || ''), 'es');

    return bank !== 0 ? bank : Number(a.id) - Number(b.id);
});

const startCreate = () => {
    resetForm();
    message.value = '';
    mode.value = 'form';
};

const startEdit = (account) => {
    resetForm();
    form.bank_name = account.bank_name || '';
    form.account_holder = account.account_holder || '';
    form.account_number = account.account_number || '';
    form.clabe = account.clabe || '';
    editingId.value = account.id;
    message.value = '';
    mode.value = 'form';
};

const cancelForm = () => {
    resetForm();
    mode.value = 'list';
};

const choose = (account) => {
    emit('update:modelValue', account.id);
    visible.value = false;
};

const loadAccounts = async () => {
    loading.value = true;
    error.value = '';

    try {
        const { data } = await axios.get(route('bank-accounts.index'));
        accounts.value = sortAccounts(data);
        emit('accounts-updated', accounts.value);

        // Si la cuenta elegida ya no existe, se cae a la primera disponible.
        if (props.modelValue && ! accounts.value.some((account) => String(account.id) === String(props.modelValue))) {
            emit('update:modelValue', accounts.value[0]?.id ?? null);
        }

        mode.value = accounts.value.length ? 'list' : 'form';
        if (! accounts.value.length) {
            resetForm();
        }
    } catch (e) {
        // Sin conexión no se bloquea el modal: se usa lo que ya venía en props.
        accounts.value = sortAccounts(props.accounts);
        mode.value = accounts.value.length ? 'list' : 'form';
        error.value = 'No se pudieron cargar las cuentas. Revisa tu conexión e inténtalo de nuevo.';
    } finally {
        loading.value = false;
    }
};

const save = async () => {
    saving.value = true;
    error.value = '';
    fieldErrors.value = {};

    const payload = {
        bank_name: form.bank_name.trim(),
        account_holder: form.account_holder.trim(),
        account_number: form.account_number.trim() || null,
        clabe: form.clabe.trim() || null,
    };

    if (! payload.account_number && ! payload.clabe) {
        fieldErrors.value = { account_number: 'Captura el número de cuenta o la CLABE.' };
        saving.value = false;

        return;
    }

    try {
        const { data } = editingId.value
            ? await axios.put(route('bank-accounts.update', editingId.value), payload)
            : await axios.post(route('bank-accounts.store'), payload);

        if (editingId.value) {
            accounts.value = sortAccounts(accounts.value.map((account) => (
                String(account.id) === String(data.id) ? data : account
            )));
            message.value = 'Cuenta actualizada.';
        } else {
            accounts.value = sortAccounts([...accounts.value, data]);
            message.value = 'Cuenta creada y seleccionada.';
            // La cuenta recién creada es la que el usuario quiere usar.
            emit('update:modelValue', data.id);
        }

        emit('accounts-updated', accounts.value);
        resetForm();
        mode.value = 'list';
    } catch (e) {
        const validationErrors = e.response?.data?.errors || {};
        fieldErrors.value = validationErrors;
        error.value = Object.keys(validationErrors).length
            ? ''
            : (e.response?.data?.message || 'No se pudo guardar la cuenta. Revisa los datos.');
    } finally {
        saving.value = false;
    }
};

const remove = (account) => {
    confirm.require({
        message: `¿Eliminar la cuenta "${account.bank_name}"? Las cotizaciones que la usen dejarán de mostrar estos datos.`,
        header: 'Eliminar cuenta bancaria',
        icon: 'pi pi-exclamation-triangle',
        rejectProps: { label: 'Cancelar', severity: 'secondary', outlined: true },
        acceptProps: { label: 'Eliminar', severity: 'danger' },
        accept: async () => {
            error.value = '';

            try {
                await axios.delete(route('bank-accounts.destroy', account.id));

                const remaining = accounts.value.filter((item) => String(item.id) !== String(account.id));
                accounts.value = remaining;
                emit('accounts-updated', remaining);

                if (isSelected(account)) {
                    emit('update:modelValue', remaining[0]?.id ?? null);
                }

                message.value = 'Cuenta eliminada.';
                mode.value = remaining.length ? 'list' : 'form';
                if (! remaining.length) {
                    resetForm();
                }
            } catch (e) {
                error.value = e.response?.data?.message || 'No se pudo eliminar la cuenta.';
            }
        },
    });
};

watch(
    () => props.visible,
    (open) => {
        if (! open) return;

        resetForm();
        message.value = '';
        error.value = '';
        accounts.value = sortAccounts(props.accounts);
        loadAccounts();
    },
);
</script>

<template>
    <Dialog
        v-model:visible="visible"
        modal
        header="Cuentas bancarias"
        :style="{ width: '100%', maxWidth: '44rem' }"
        :pt="modalStyles"
        :dismissableMask="!saving"
        :closable="!saving"
        :closeOnEscape="!saving"
    >
        <div class="min-h-[12rem]">
            <div v-if="loading" class="flex items-center justify-center gap-2 py-12 text-xs text-gray-500 dark:text-zinc-400">
                <i class="pi pi-spin pi-spinner text-[#6c5b7b]"></i>
                Cargando cuentas...
            </div>

            <template v-else>
                <div v-if="message" class="mb-3 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-[11px] font-medium text-emerald-700 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300">
                    <i class="pi pi-check-circle mr-1"></i>{{ message }}
                </div>
                <div v-if="error" class="mb-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-[11px] font-medium text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                    <i class="pi pi-exclamation-circle mr-1"></i>{{ error }}
                </div>

                <!-- LISTA: elegir / editar / eliminar -->
                <template v-if="mode === 'list'">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">Elige una cuenta</h3>
                            <p class="mt-0.5 text-[11px] leading-snug text-gray-500 dark:text-zinc-400">
                                La cuenta marcada es la que se imprime en la cotización.
                            </p>
                        </div>
                        <Button
                            label="Nueva cuenta"
                            icon="pi pi-plus"
                            size="small"
                            class="!rounded-lg"
                            @click="startCreate"
                        />
                    </div>


                    <div v-if="accounts.length" class="mt-3 max-h-[55vh] space-y-2 overflow-y-auto pr-0.5">
                        <div
                            v-for="account in accounts"
                            :key="account.id"
                            class="flex items-center gap-2 rounded-xl border p-2.5 transition-colors"
                            :class="isSelected(account)
                                ? 'border-[#6c5b7b] bg-[#faf9fc] ring-1 ring-[#6c5b7b]/20 dark:border-purple-400 dark:bg-purple-500/20 dark:ring-purple-400/30'
                                : 'border-gray-200 bg-white hover:border-[#c9bfd6] dark:border-zinc-700 dark:bg-zinc-900 dark:hover:border-purple-400/50'"
                        >
                            <button
                                type="button"
                                class="flex min-w-0 flex-1 items-start gap-2.5 rounded-lg p-0.5 text-left"
                                @click="choose(account)"
                            >
                                <span
                                    class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border"
                                    :class="isSelected(account)
                                        ? 'border-[#6c5b7b] bg-[#6c5b7b] text-white dark:border-purple-400 dark:bg-purple-500'
                                        : 'border-gray-300 bg-white text-transparent dark:border-zinc-600 dark:bg-zinc-900'"
                                >
                                    <i class="pi pi-check text-[9px]"></i>
                                </span>
                                <span class="min-w-0">
                                    <span class="block text-xs font-bold text-gray-900 dark:text-zinc-100">
                                        {{ account.bank_name }}
                                    </span>
                                    <span class="mt-0.5 block truncate text-[11px] text-gray-600 dark:text-zinc-400">
                                        {{ account.account_holder }}
                                    </span>
                                    <span class="mt-0.5 block truncate font-mono text-[10px] text-gray-500 dark:text-zinc-500">
                                        <template v-if="account.clabe">CLABE {{ account.clabe }}</template>
                                        <template v-if="account.clabe && account.account_number"> · </template>
                                        <template v-if="account.account_number">Cuenta {{ account.account_number }}</template>
                                    </span>
                                </span>
                            </button>

                            <div class="flex shrink-0 items-center gap-0.5">
                                <Button
                                    icon="pi pi-pencil"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Editar cuenta"
                                    v-tooltip.top="'Editar'"
                                    @click="startEdit(account)"
                                />
                                <Button
                                    icon="pi pi-trash"
                                    text
                                    rounded
                                    size="small"
                                    severity="danger"
                                    aria-label="Eliminar cuenta"
                                    v-tooltip.top="'Eliminar'"
                                    @click="remove(account)"
                                />
                            </div>
                        </div>
                    </div>

                    <div v-else class="mt-4 rounded-xl border border-dashed border-gray-300 bg-gray-50 px-4 py-6 text-center dark:border-zinc-700 dark:bg-zinc-800/40">
                        <i class="pi pi-credit-card text-xl text-gray-300 dark:text-zinc-600"></i>
                        <p class="mt-2 text-xs font-semibold text-gray-700 dark:text-zinc-200">Aún no tienes cuentas guardadas</p>
                        <p class="mt-1 text-[11px] text-gray-500 dark:text-zinc-400">
                            Crea la primera para elegirla en tus cotizaciones.
                        </p>
                    </div>

                    <div class="mt-4 flex justify-end border-t border-gray-100 pt-3 dark:border-zinc-800">
                        <Button label="Cerrar" severity="secondary" text @click="visible = false" />
                    </div>
                </template>


                <!-- FORMULARIO: crear o editar -->
                <template v-else>
                    <div class="flex items-center gap-2">
                        <Button
                            icon="pi pi-arrow-left"
                            text
                            rounded
                            size="small"
                            aria-label="Volver a la lista"
                            @click="cancelForm"
                        />
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-zinc-100">
                                {{ editingId ? 'Editar cuenta' : 'Nueva cuenta' }}
                            </h3>
                            <p class="text-[11px] text-gray-500 dark:text-zinc-400">
                                Los datos aparecerán impresos en la cotización.
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="flex flex-col gap-1">
                            <label for="bank-name" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-zinc-400">
                                Banco <span class="text-red-500">*</span>
                            </label>
                            <InputText
                                id="bank-name"
                                v-model.trim="form.bank_name"
                                class="w-full"
                                :class="{ 'p-invalid': fieldErrors.bank_name }"
                                placeholder="Ej. BBVA México"
                                autocomplete="off"
                            />
                            <small v-if="fieldError('bank_name')" class="text-[10px] text-red-600">{{ fieldError('bank_name') }}</small>
                        </div>

                        <div class="flex flex-col gap-1">
                            <label for="bank-holder" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-zinc-400">
                                Beneficiario <span class="text-red-500">*</span>
                            </label>
                            <InputText
                                id="bank-holder"
                                v-model.trim="form.account_holder"
                                class="w-full"
                                :class="{ 'p-invalid': fieldErrors.account_holder }"
                                placeholder="Nombre completo o razón social"
                                autocomplete="off"
                            />
                            <small v-if="fieldError('account_holder')" class="text-[10px] text-red-600">{{ fieldError('account_holder') }}</small>
                        </div>

                        <div class="flex flex-col gap-1">
                            <label for="bank-account" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-zinc-400">
                                Número de cuenta
                            </label>
                            <InputText
                                id="bank-account"
                                v-model.trim="form.account_number"
                                class="w-full"
                                :class="{ 'p-invalid': fieldErrors.account_number }"
                                placeholder="Opcional si capturas la CLABE"
                                autocomplete="off"
                            />
                            <small v-if="fieldError('account_number')" class="text-[10px] text-red-600">{{ fieldError('account_number') }}</small>
                        </div>

                        <div class="flex flex-col gap-1">
                            <label for="bank-clabe" class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-zinc-400">
                                CLABE
                            </label>
                            <InputText
                                id="bank-clabe"
                                v-model.trim="form.clabe"
                                class="w-full font-mono"
                                :class="{ 'p-invalid': fieldErrors.clabe }"
                                placeholder="18 dígitos"
                                inputmode="numeric"
                                maxlength="18"
                                autocomplete="off"
                            />
                            <small v-if="fieldError('clabe')" class="text-[10px] text-red-600">{{ fieldError('clabe') }}</small>
                        </div>
                    </div>


                    <p class="mt-2 text-[10px] leading-snug text-gray-400 dark:text-zinc-500">
                        Captura al menos la cuenta o la CLABE. La CLABE debe tener 18 dígitos.
                    </p>

                    <div class="mt-4 flex flex-col-reverse gap-2 border-t border-gray-100 pt-3 sm:flex-row sm:justify-end dark:border-zinc-800">
                        <Button label="Cancelar" severity="secondary" text @click="cancelForm" />
                        <Button
                            :label="editingId ? 'Guardar cambios' : 'Crear y usar cuenta'"
                            icon="pi pi-check"
                            size="small"
                            class="!rounded-lg"
                            :loading="saving"
                            @click="save"
                        />
                    </div>
                </template>
            </template>
        </div>

        <ConfirmDialog />
    </Dialog>
</template>

