<script setup>
import { ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

// PrimeVue Components
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import Dropdown from 'primevue/dropdown';
import InputText from 'primevue/inputtext';
import Button from 'primevue/button';
import Tag from 'primevue/tag';

// --- PROPS ---
const props = defineProps({
    logs: { type: Object, required: true },
    filters: { type: Object, required: true },
    options: { type: Object, required: true },
});

// --- FILTROS ---
const model = ref(props.filters.model ?? null);
const action = ref(props.filters.action ?? null);
const user = ref(props.filters.user ? Number(props.filters.user) : null);
const search = ref(props.filters.search ?? '');

const modelOptions = [
    { value: null, label: 'Todos los módulos' },
    ...Object.entries(props.options.models).map(([value, label]) => ({ value, label })),
];

const actionOptions = [
    { value: null, label: 'Todas las acciones' },
    ...Object.entries(props.options.actions).map(([value, label]) => ({ value, label })),
];

const userOptions = [
    { value: null, label: 'Todos los usuarios' },
    ...props.options.users.map((item) => ({ value: item.id, label: item.name })),
];

const applyFilters = () => {
    router.get(route('admin.audit.index'), {
        model: model.value || undefined,
        action: action.value || undefined,
        user: user.value || undefined,
        search: search.value || undefined,
    }, { preserveState: true, preserveScroll: true, replace: true });
};

const clearFilters = () => {
    model.value = null;
    action.value = null;
    user.value = null;
    search.value = '';
    applyFilters();
};

// --- PRESENTACIÓN ---
const severityFor = (value) => ({
    created: 'success',
    updated: 'info',
    deleted: 'danger',
}[value] ?? 'secondary');

const formatDate = (value) => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString('es-MX', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};
</script>

<template>
    <AppLayout title="Auditoría">
        <div class="p-4 sm:p-6 lg:p-8">
            <div class="max-w-7xl mx-auto">
                <header class="mb-6">
                    <h1 class="text-3xl font-bold text-[#212121] dark:text-zinc-100">Auditoría</h1>
                    <p class="text-gray-400 dark:text-zinc-400 mt-1">
                        Quién creó, cambió o borró clientes, cotizaciones, pagos, hostings, inventario, eventos, contenido del sitio y usuarios.
                    </p>
                </header>

                <!-- Filtros -->
                <div class="bg-white dark:bg-zinc-900 border border-gray-100 dark:border-zinc-800 rounded-2xl p-4 mb-6 grid grid-cols-1 md:grid-cols-5 gap-3">
                    <Dropdown v-model="model" :options="modelOptions" optionLabel="label" optionValue="value"
                              placeholder="Módulo" class="w-full" @change="applyFilters" />
                    <Dropdown v-model="action" :options="actionOptions" optionLabel="label" optionValue="value"
                              placeholder="Acción" class="w-full" @change="applyFilters" />
                    <Dropdown v-model="user" :options="userOptions" optionLabel="label" optionValue="value"
                              placeholder="Usuario" filter class="w-full" @change="applyFilters" />
                    <InputText v-model="search" placeholder="Buscar por detalle o IP" class="w-full"
                               @keyup.enter="applyFilters" />
                    <div class="flex gap-2">
                        <Button label="Filtrar" icon="pi pi-search" class="!text-[var(--primary-text-color)]" @click="applyFilters" />
                        <Button label="Limpiar" severity="secondary" text @click="clearFilters" />
                    </div>
                </div>

                <!-- Tabla -->
                <div class="bg-white dark:bg-zinc-900 rounded-2xl shadow-sm border border-gray-100 dark:border-zinc-800 overflow-hidden">
                    <DataTable :value="logs.data" dataKey="id" stripedRows responsiveLayout="scroll">
                        <template #empty>
                            <div class="p-4 text-center text-gray-500">Todavía no hay movimientos registrados.</div>
                        </template>

                        <Column header="Fecha" style="width: 12rem">
                            <template #body="{ data }">
                                <span class="text-gray-600 dark:text-zinc-400">{{ formatDate(data.created_at) }}</span>
                            </template>
                        </Column>

                        <Column header="Usuario" style="width: 14rem">
                            <template #body="{ data }">
                                <div v-if="data.user" class="flex items-center gap-2">
                                    <img :src="data.user.profile_photo_url" :alt="data.user.name" class="w-7 h-7 rounded-full" />
                                    <span class="text-gray-800 dark:text-zinc-200">{{ data.user.name }}</span>
                                </div>
                                <span v-else class="text-gray-400 dark:text-zinc-500">Sistema</span>
                            </template>
                        </Column>

                        <Column header="Acción" style="width: 8rem">
                            <template #body="{ data }">
                                <Tag :value="data.action_label" :severity="severityFor(data.action)" />
                            </template>
                        </Column>

                        <Column header="Módulo" style="width: 9rem">
                            <template #body="{ data }">
                                <span class="font-semibold text-gray-700 dark:text-zinc-300">{{ data.model }}</span>
                                <span class="text-gray-400 dark:text-zinc-500"> #{{ data.auditable_id }}</span>
                            </template>
                        </Column>

                        <Column header="Detalle">
                            <template #body="{ data }">
                                <div class="font-medium text-gray-800 dark:text-zinc-200">{{ data.description || '—' }}</div>
                                <ul v-if="data.summary.length" class="mt-1 text-xs text-gray-500 dark:text-zinc-400 space-y-0.5">
                                    <li v-for="(line, index) in data.summary.slice(0, 4)" :key="index">• {{ line }}</li>
                                    <li v-if="data.summary.length > 4" class="italic">
                                        y {{ data.summary.length - 4 }} campo(s) más
                                    </li>
                                </ul>
                            </template>
                        </Column>

                        <Column field="ip_address" header="IP" style="width: 9rem">
                            <template #body="{ data }">
                                <span class="font-mono text-xs text-gray-500 dark:text-zinc-500">{{ data.ip_address || '—' }}</span>
                            </template>
                        </Column>
                    </DataTable>
                </div>

                <!-- Paginación -->
                <div v-if="logs.links.length > 3" class="flex flex-wrap items-center justify-between gap-3 mt-4">
                    <p class="text-sm text-gray-500 dark:text-zinc-500">
                        {{ logs.from ?? 0 }}–{{ logs.to ?? 0 }} de {{ logs.total }} movimientos
                    </p>
                    <nav class="flex flex-wrap gap-1">
                        <template v-for="(link, index) in logs.links" :key="index">
                            <Link v-if="link.url" :href="link.url" preserve-scroll
                                  class="px-3 py-1.5 rounded-lg text-sm border"
                                  :class="link.active
                                      ? 'bg-[#212121] text-white border-[#212121] dark:bg-white dark:text-gray-700'
                                      : 'bg-white dark:bg-zinc-900 text-gray-600 dark:text-zinc-400 border-gray-200 dark:border-zinc-700 hover:bg-gray-50 dark:hover:bg-zinc-800'"
                                  v-html="link.label" />
                            <span v-else
                                  class="px-3 py-1.5 rounded-lg text-sm text-gray-400 dark:text-zinc-600 border border-transparent"
                                  v-html="link.label" />
                        </template>
                    </nav>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
