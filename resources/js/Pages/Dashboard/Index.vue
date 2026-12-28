<script setup>
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import VisitMetrics from '@/Components/VisitMetrics.vue';
import QuotesKpi from './Components/QuotesKpi.vue';
import ClientsKpi from './Components/ClientsKpi.vue';
import ProjectsKpi from './Components/ProjectsKpi.vue';
import HostingsKpi from './Components/HostingsKpi.vue';
import PerformanceSection from './Components/PerformanceSection.vue';
import FinancialChart from './Components/FinancialChart.vue';
import InvoicedKpi from './Components/InvoicedKpi.vue';

// Se reciben los props del controlador de Laravel.
const props = defineProps({
    kpis: Object,
    // Pestaña activa resuelta en el servidor a partir de ?tab=visits.
    activeTab: { type: String, default: 'dashboard' },
    // Payload de las métricas de visitas (`initial` + `filters`). Solo llega
    // a administradores y solo cuando la pestaña de métricas está activa.
    visits: { type: Object, default: null },
});

const page = usePage();

// Las métricas de visitas son solo para administradores, igual que la ruta
// /admin/visits y el endpoint admin.visits.data que consume el panel.
const isAdmin = computed(() => page.props.auth?.user?.is_admin === true);

const normalizeTab = (tab) => (tab === 'visits' && isAdmin.value ? 'visits' : 'dashboard');

const currentTab = ref(normalizeTab(props.activeTab));

watch(
    () => props.activeTab,
    (tab) => {
        currentTab.value = normalizeTab(tab);
    },
);

const switching = ref(false);

/**
 * Cambia entre el dashboard y las métricas de visitas con una recarga parcial
 * de Inertia: solo viajan `activeTab` y `visits`, los KPIs ya cargados se
 * conservan y la URL refleja la pestaña (?tab=visits) para recargar o compartir.
 */
const switchTab = (tab) => {
    if (switching.value || tab === currentTab.value) return;

    switching.value = true;

    router.get(
        route('dashboard'),
        tab === 'visits' ? { tab: 'visits' } : {},
        {
            only: ['activeTab', 'visits'],
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                // El layout hace scroll sobre <main>, no sobre la ventana.
                document.querySelector('main.custom-scrollbar')?.scrollTo({ top: 0 });
            },
            onFinish: () => {
                switching.value = false;
            },
        },
    );
};
</script>

<template>
    <AppLayout :title="currentTab === 'visits' ? 'Métricas de Visitas' : 'Dashboard'">
        <div class="py-8">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-8">

                <!-- Selector de vista (centrado): Dashboard | Métricas de visitas -->
                <div v-if="isAdmin" class="flex justify-center">
                    <div
                        class="inline-flex max-w-full flex-wrap items-center justify-center gap-1 rounded-2xl border border-gray-100 bg-white/80 p-1.5 shadow-sm backdrop-blur-md transition-opacity dark:border-zinc-800 dark:bg-zinc-900/80"
                        :class="{ 'pointer-events-none opacity-60': switching }"
                    >
                        <button
                            type="button"
                            class="flex items-center gap-2 rounded-xl px-3 py-2 text-[13px] font-semibold transition-colors sm:px-5 sm:text-sm"
                            :class="currentTab === 'dashboard'
                                ? 'bg-gray-900 text-white shadow-sm dark:bg-zinc-100 dark:text-zinc-900'
                                : 'text-gray-500 hover:bg-gray-50 hover:text-gray-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-200'"
                            :aria-pressed="currentTab === 'dashboard'"
                            @click="switchTab('dashboard')"
                        >
                            <svg class="h-5 w-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h7.5" />
                            </svg>
                            <span>Dashboard</span>
                        </button>

                        <button
                            type="button"
                            class="flex items-center gap-2 rounded-xl px-3 py-2 text-[13px] font-semibold transition-colors sm:px-5 sm:text-sm"
                            :class="currentTab === 'visits'
                                ? 'bg-gray-900 text-white shadow-sm dark:bg-zinc-100 dark:text-zinc-900'
                                : 'text-gray-500 hover:bg-gray-50 hover:text-gray-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-200'"
                            :aria-pressed="currentTab === 'visits'"
                            @click="switchTab('visits')"
                        >
                            <svg class="h-5 w-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" />
                            </svg>
                            <span>Métricas de visitas</span>
                        </button>
                    </div>
                </div>

                <!-- Vista 1: Dashboard (opción por defecto) -->
                <template v-if="currentTab === 'dashboard'">

                <!-- 1. SECCIÓN DE DESEMPEÑO (Prioridad Alta) -->
                <!-- Le damos un borde un poco más destacado o un fondo sutilmente diferente para marcar jerarquía -->
                <section class="bg-white/60 dark:bg-zinc-900/60 backdrop-blur-md overflow-hidden shadow-sm border border-indigo-100 dark:border-zinc-700/50 rounded-[2rem] p-6 relative">
                    <!-- Decoración sutil de fondo -->
                    <div class="absolute top-0 right-0 -mr-16 -mt-16 w-64 h-64 rounded-full bg-indigo-50 dark:bg-indigo-900/10 blur-3xl -z-10 pointer-events-none"></div>
                    
                    <div class="flex items-center gap-3 mb-6 pl-1">
                        <div class="p-2 bg-indigo-100 dark:bg-indigo-500/20 rounded-xl text-indigo-600 dark:text-indigo-400">
                            <i class="pi pi-users text-xl m-2"></i>
                        </div>
                        <h2 class="text-xl font-bold text-gray-800 dark:text-white">Desempeño del Equipo</h2>
                    </div>

                    <PerformanceSection :data="kpis.performance" />
                </section>

                <!-- 2. RESUMEN GENERAL OPERATIVO -->
                <section class="bg-white/50 dark:bg-zinc-900/50 backdrop-blur-md overflow-hidden shadow-sm border border-gray-100 dark:border-zinc-800 rounded-[2rem] p-6">
                    <h2 class="text-xl font-bold text-gray-800 dark:text-white mb-6 pl-1">Resumen Operativo</h2>

                    <div class="flex flex-col gap-5">
                        <!-- Fila Superior: Cotizaciones (Grande) y Facturación -->
                        <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                            <div class="lg:col-span-2">
                                <QuotesKpi :data="kpis.quotes" />
                            </div>
                            <div class="lg:col-span-1">
                                <InvoicedKpi class="h-full" :data="kpis.clients" />
                            </div>
                        </div>

                        <!-- Fila Inferior: KPIs Rápidos (3 columnas) -->
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                            <ProjectsKpi :data="kpis.projects" />
                            <HostingsKpi :data="kpis.hostings" />
                            <ClientsKpi :data="kpis.clients" />
                        </div>
                    </div>
                </section>

                <!-- 3. ANÁLISIS FINANCIERO -->
                <section class="bg-white/50 dark:bg-zinc-900/50 backdrop-blur-md overflow-hidden shadow-sm border border-gray-100 dark:border-zinc-800 rounded-[2rem] p-6">
                     <div class="flex items-center justify-between mb-6 pl-1">
                         <h2 class="text-xl font-bold text-gray-800 dark:text-white">Análisis Financiero</h2>
                         <span class="text-xs text-gray-400 dark:text-zinc-500 uppercase tracking-widest font-semibold">Reporte Anual</span>
                     </div>
                     <FinancialChart :data="kpis.financials.income_chart" />
                </section>

                </template>

                <!-- Vista 2: Métricas de visitas -->
                <VisitMetrics
                    v-else-if="visits"
                    :initial="visits.initial"
                    :filters="visits.filters"
                />

            </div>
        </div>
    </AppLayout>
</template>