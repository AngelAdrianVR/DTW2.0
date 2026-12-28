<script setup>
import { computed, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ToggleSwitch from 'primevue/toggleswitch';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';

const props = defineProps({
    quoteSignatureEnabled: { type: Boolean, default: true },
});

const page = usePage();
const toast = useToast();

const form = useForm({
    enabled: props.quoteSignatureEnabled,
});

watch(
    () => props.quoteSignatureEnabled,
    (value) => {
        form.enabled = value;
    },
);

watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.message) {
            toast.add({
                severity: flash.type === 'error' ? 'error' : 'success',
                summary: flash.type === 'error' ? 'Error' : 'Listo',
                detail: flash.message,
                life: 3200,
            });
        }
    },
    { deep: true, immediate: true },
);

const hasChanges = computed(() => form.enabled !== props.quoteSignatureEnabled);

const saveQuoteSignature = () => {
    if (!hasChanges.value || form.processing) return;

    form.put(route('admin.settings.quoteSignature'), {
        preserveScroll: true,
    });
};
</script>

<template>
    <AppLayout title="Configuraciones generales">
        <Head title="Configuraciones generales" />
        <Toast />

        <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6 lg:p-8">
            <div>
                <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-[#6c5b7b] dark:text-purple-300">
                    Administración
                </p>
                <h1 class="mt-1 text-2xl font-bold text-gray-900 dark:text-white">Configuraciones generales</h1>
                <p class="mt-1 text-sm text-gray-500 dark:text-zinc-400">
                    Interruptores que cambian el comportamiento de la aplicación sin tocar código.
                </p>
            </div>

            <section class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex items-center gap-2.5 border-b border-gray-100 px-4 py-3.5 dark:border-zinc-800 sm:px-5">
                    <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-[#6c5b7b]/10 text-[12px] text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300">
                        <i class="pi pi-file-edit"></i>
                    </span>
                    <div>
                        <h2 class="text-sm font-bold text-gray-900 dark:text-white">Cotizaciones</h2>
                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">Aceptación desde el link público.</p>
                    </div>
                </div>

                <div class="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
                    <div class="flex min-w-0 items-start gap-3">
                        <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-500 dark:bg-zinc-800 dark:text-zinc-300">
                            <i class="pi pi-pencil"></i>
                        </span>
                        <div class="min-w-0">
                            <p class="text-sm font-bold text-gray-900 dark:text-white">Firma digital al aceptar</p>
                            <p class="mt-1 text-xs leading-relaxed text-gray-500 dark:text-zinc-400">
                                Muestra un espacio para que el cliente firme con el mouse o el dedo en el modal de
                                confirmación. La firma siempre es opcional para el cliente.
                            </p>
                            <p class="mt-1.5 flex items-start gap-1.5 text-[11px] leading-snug text-gray-400 dark:text-zinc-500">
                                <i class="pi pi-shield mt-0.5 text-[10px]"></i>
                                La hora, la IP y los datos del dispositivo se guardan siempre como evidencia de la
                                aceptación, aunque la firma esté desactivada.
                            </p>
                        </div>
                    </div>

                    <div class="flex shrink-0 items-center justify-between gap-3 sm:flex-col sm:items-end">
                        <div class="flex items-center gap-2.5">
                            <span class="text-[11px] font-bold uppercase tracking-wider"
                                :class="form.enabled ? 'text-emerald-600 dark:text-emerald-400' : 'text-gray-400 dark:text-zinc-500'">
                                {{ form.enabled ? 'Activada' : 'Desactivada' }}
                            </span>
                            <ToggleSwitch v-model="form.enabled" inputId="quote-signature-enabled"
                                aria-label="Firma digital en cotizaciones" />
                        </div>
                    </div>
                </div>

                <div class="flex items-center justify-between gap-3 border-t border-gray-100 bg-gray-50/60 px-4 py-3 dark:border-zinc-800 dark:bg-white/[0.02] sm:px-5">
                    <p v-if="form.errors.enabled" class="text-[11px] font-semibold text-rose-600">{{ form.errors.enabled }}</p>
                    <p v-else class="text-[11px] text-gray-400 dark:text-zinc-500">
                        {{ hasChanges ? 'Hay cambios sin guardar.' : 'Los cambios se aplican a los links que se abran después de guardar.' }}
                    </p>
                    <button
                        type="button"
                        class="inline-flex shrink-0 items-center gap-2 rounded-xl bg-[#6c5b7b] px-4 py-2 text-xs font-bold text-white shadow-sm transition-colors hover:bg-[#574963] disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="!hasChanges || form.processing"
                        @click="saveQuoteSignature"
                    >
                        <i class="pi" :class="form.processing ? 'pi-spin pi-spinner' : 'pi-check'"></i>
                        Guardar cambios
                    </button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
