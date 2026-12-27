<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { TASK_STATUS_OPTIONS, useActiveTask } from '@/Composables/useActiveTask';

/**
 * Asistente de tareas: acompaña al usuario en todos los módulos.
 *
 * Cerrado es un dock discreto en la esquina inferior derecha con la tarea
 * «En proceso» en curso. Al abrirlo, un drawer lateral muestra todos los datos
 * de la tarea (proyecto, fechas, prioridad, tiempo, actividades y descripción)
 * y permite cambiar el estado o marcar actividades sin salir de la página.
 * Se refresca al navegar, al volver a la pestaña y cada 45 segundos.
 */
const {
    state,
    selectedTask,
    isBusy,
    refresh,
    openDrawer,
    closeDrawer,
    selectTask,
    changeStatus,
    toggleActivity,
} = useActiveTask();

const now = ref(Date.now());
let clockTimer = null;
let poller = null;

const isMultiple = computed(() => state.tasks.length > 1);

// --- Tiempo -----------------------------------------------------------------
// El servidor guarda los minutos cerrados; la sesión abierta (time log sin
// end_time) se suma en vivo para que el reloj avance en pantalla.
const liveMinutes = (task) => {
    if (!task) return 0;

    const base = Number(task.total_invested_minutes) || 0;
    if (!task.active_started_at) return base;

    const startedAt = new Date(task.active_started_at).getTime();
    if (Number.isNaN(startedAt)) return base;

    return base + Math.max(0, Math.floor((now.value - startedAt) / 60000));
};

const formatMinutes = (minutes) => {
    const total = Math.max(0, Math.floor(minutes || 0));
    const hours = Math.floor(total / 60);
    const minutesLeft = total % 60;

    return `${String(hours).padStart(2, '0')}:${String(minutesLeft).padStart(2, '0')}`;
};

const clockValue = (task) => formatMinutes(liveMinutes(task));

// --- Fechas -----------------------------------------------------------------
const formatDate = (value) => {
    if (!value) return '—';

    return new Date(`${value}T00:00:00`).toLocaleDateString('es-MX', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
};

const todayString = computed(() => {
    const date = new Date(now.value);
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
});

const isOverdue = (task) => Boolean(task?.end_date) && task.end_date < todayString.value;

// --- Actividades --------------------------------------------------------------
const progress = (task) => {
    const activities = task?.activities ?? [];
    const done = activities.filter((activity) => activity.is_done).length;

    return {
        done,
        total: activities.length,
        percent: activities.length ? Math.round((done / activities.length) * 100) : 0,
    };
};

// --- Enlace al proyecto -------------------------------------------------------
const projectUrl = (task) => (task?.project ? `${route('projects.show', task.project.id)}#task-${task.id}` : null);

// --- Ciclo de vida ------------------------------------------------------------
const handleKeydown = (event) => {
    if (event.key === 'Escape' && state.isDrawerOpen) {
        closeDrawer();
    }
};

const handleVisibility = () => {
    if (document.visibilityState === 'visible') {
        refresh();
    }
};

onMounted(() => {
    refresh();
    clockTimer = setInterval(() => {
        now.value = Date.now();
    }, 15000);
    poller = setInterval(refresh, 45000);
    window.addEventListener('keydown', handleKeydown);
    document.addEventListener('visibilitychange', handleVisibility);
});

onBeforeUnmount(() => {
    if (clockTimer) clearInterval(clockTimer);
    if (poller) clearInterval(poller);
    window.removeEventListener('keydown', handleKeydown);
    document.removeEventListener('visibilitychange', handleVisibility);
});
</script>

<template>
    <!-- Fondo del drawer -->
    <transition
        enter-active-class="transition-opacity duration-300"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition-opacity duration-200"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div
            v-if="state.isDrawerOpen"
            class="fixed inset-0 z-[60] bg-zinc-950/40 backdrop-blur-sm"
            @click="closeDrawer"
        ></div>
    </transition>

    <!-- Drawer lateral (tarjeta redondeada pegada al borde derecho) -->
    <transition
        enter-active-class="transition duration-300 ease-out"
        enter-from-class="translate-x-[110%] opacity-0"
        enter-to-class="translate-x-0 opacity-100"
        leave-active-class="transition duration-200 ease-in"
        leave-from-class="translate-x-0 opacity-100"
        leave-to-class="translate-x-[110%] opacity-0"
    >
        <aside
            v-if="state.isDrawerOpen"
            role="dialog"
            aria-modal="true"
            aria-label="Asistente de tareas"
            class="fixed bottom-3 right-3 top-3 z-[70] flex w-[calc(100vw-1.5rem)] max-w-[27rem] flex-col overflow-hidden rounded-[2rem] border border-gray-200/80 bg-white shadow-2xl shadow-zinc-900/20 dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-black/50"
        >
            <!-- Encabezado -->
            <div class="relative shrink-0 border-b border-gray-100 bg-gradient-to-br from-blue-50 via-white to-white px-5 pb-4 pt-5 dark:border-zinc-800 dark:from-blue-950/30 dark:via-zinc-900 dark:to-zinc-900">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <span class="relative flex h-2.5 w-2.5">
                            <span
                                v-if="selectedTask"
                                class="absolute inline-flex h-full w-full animate-ping rounded-full bg-blue-400 opacity-75"
                            ></span>
                            <span
                                class="relative inline-flex h-2.5 w-2.5 rounded-full"
                                :class="selectedTask ? 'bg-blue-500' : 'bg-gray-400 dark:bg-zinc-600'"
                            ></span>
                        </span>
                        <p
                            class="text-[10px] font-bold uppercase tracking-[0.18em]"
                            :class="selectedTask ? 'text-blue-600 dark:text-blue-400' : 'text-gray-400 dark:text-zinc-500'"
                        >
                            {{ selectedTask ? 'Tarea en proceso' : 'Asistente de tareas' }}
                        </p>
                    </div>

                    <button
                        type="button"
                        @click="closeDrawer"
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
                        aria-label="Cerrar asistente"
                    >
                        <i class="pi pi-times text-sm"></i>
                    </button>
                </div>

                <h2 v-if="selectedTask" class="mt-2 pr-2 text-lg font-bold leading-snug text-gray-900 dark:text-white">
                    {{ selectedTask.title }}
                </h2>
            </div>

            <!-- Contenido con scroll -->
            <div class="custom-scrollbar flex-1 space-y-5 overflow-y-auto px-5 py-5">
                <template v-if="selectedTask">
                    <!-- Selector cuando hay varias tareas en proceso -->
                    <div v-if="isMultiple" class="custom-scrollbar flex gap-2 overflow-x-auto pb-1">
                        <button
                            v-for="task in state.tasks"
                            :key="task.id"
                            type="button"
                            @click="selectTask(task.id)"
                            class="max-w-[11rem] shrink-0 truncate rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors"
                            :class="task.id === selectedTask.id
                                ? 'border-blue-500 bg-blue-50 text-blue-700 dark:border-blue-500/60 dark:bg-blue-950/40 dark:text-blue-300'
                                : 'border-gray-200 bg-white text-gray-500 hover:border-blue-200 hover:text-blue-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400 dark:hover:border-blue-800 dark:hover:text-blue-300'"
                            :title="task.title"
                        >
                            {{ task.title }}
                        </button>
                    </div>


                    <!-- Confirmación de tarea completada mientras siguen otras -->
                    <div
                        v-if="state.completedTask"
                        class="flex items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 dark:border-emerald-800/60 dark:bg-emerald-950/30"
                    >
                        <p class="flex min-w-0 items-center gap-2 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
                            <i class="pi pi-check-circle shrink-0"></i>
                            <span class="truncate">«{{ state.completedTask.title }}» completada</span>
                        </p>
                        <button
                            type="button"
                            @click="state.completedTask = null"
                            class="shrink-0 text-emerald-500 transition-colors hover:text-emerald-700 dark:hover:text-emerald-200"
                            aria-label="Descartar aviso"
                        >
                            <i class="pi pi-times text-xs"></i>
                        </button>
                    </div>

                    <!-- Estado -->
                    <section>
                        <p class="mb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                            Estado
                        </p>
                        <div class="grid grid-cols-3 gap-1 rounded-2xl bg-gray-100 p-1 dark:bg-zinc-800/70">
                            <button
                                v-for="option in TASK_STATUS_OPTIONS"
                                :key="option.value"
                                type="button"
                                :disabled="isBusy"
                                @click="changeStatus(selectedTask, option.value)"
                                class="flex items-center justify-center gap-1.5 rounded-xl px-2 py-2 text-[11px] font-bold transition-all disabled:cursor-not-allowed disabled:opacity-70"
                                :class="selectedTask.status === option.value
                                    ? ['bg-white shadow-sm dark:bg-zinc-900', option.activeClass]
                                    : 'text-gray-500 hover:text-gray-700 dark:text-zinc-400 dark:hover:text-zinc-200'"
                            >
                                <i
                                    :class="state.busyTaskId === selectedTask.id && selectedTask.status === option.value ? 'pi pi-spin pi-spinner' : option.icon"
                                    class="text-[11px]"
                                ></i>
                                <span class="truncate">{{ option.label }}</span>
                            </button>
                        </div>
                    </section>

                    <!-- Detalles -->
                    <section>
                        <p class="mb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                            Detalles
                        </p>
                        <div class="grid grid-cols-2 gap-2.5">
                            <div class="col-span-2 flex items-center justify-between gap-3 rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <div class="min-w-0">
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">Proyecto</p>
                                    <p class="mt-0.5 truncate text-sm font-semibold text-gray-800 dark:text-zinc-100">
                                        {{ selectedTask.project?.name || 'Sin proyecto' }}
                                    </p>
                                    <p v-if="selectedTask.project?.client_name" class="truncate text-[11px] text-gray-400 dark:text-zinc-500">
                                        {{ selectedTask.project.client_name }}
                                    </p>
                                </div>
                                <Link
                                    v-if="projectUrl(selectedTask)"
                                    :href="projectUrl(selectedTask)"
                                    @click="closeDrawer"
                                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 transition-colors hover:border-blue-200 hover:text-blue-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400 dark:hover:border-blue-800 dark:hover:text-blue-300"
                                    title="Ver tarea en el proyecto"
                                >
                                    <i class="pi pi-external-link text-xs"></i>
                                </Link>
                            </div>


                            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">Prioridad</p>
                                <p
                                    class="mt-1 flex items-center gap-1.5 text-sm font-semibold"
                                    :class="selectedTask.is_high_priority ? 'text-red-500 dark:text-red-400' : 'text-gray-700 dark:text-zinc-200'"
                                >
                                    <i :class="selectedTask.is_high_priority ? 'pi pi-flag-fill' : 'pi pi-flag'" class="text-xs"></i>
                                    {{ selectedTask.is_high_priority ? 'Alta' : 'Normal' }}
                                </p>
                            </div>

                            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">Tiempo invertido</p>
                                <p class="mt-1 flex items-center gap-1.5 font-mono text-sm font-bold text-cyan-700 dark:text-cyan-400">
                                    <i class="pi pi-clock text-xs"></i>
                                    {{ clockValue(selectedTask) }} hrs
                                </p>
                                <p
                                    v-if="selectedTask.active_started_at"
                                    class="mt-1 flex items-center gap-1 text-[10px] font-semibold text-blue-500 dark:text-blue-400"
                                >
                                    <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-blue-500"></span>
                                    Sesión en curso
                                </p>
                            </div>

                            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">Inicio</p>
                                <p class="mt-1 flex items-center gap-1.5 text-sm font-semibold text-gray-700 dark:text-zinc-200">
                                    <i class="pi pi-play text-[10px] opacity-60"></i>
                                    {{ formatDate(selectedTask.start_date) }}
                                </p>
                            </div>

                            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">Entrega</p>
                                <p
                                    class="mt-1 flex items-center gap-1.5 text-sm font-semibold"
                                    :class="isOverdue(selectedTask) ? 'text-red-500 dark:text-red-400' : 'text-gray-700 dark:text-zinc-200'"
                                >
                                    <i class="pi pi-check-square text-[10px] opacity-60"></i>
                                    {{ formatDate(selectedTask.end_date) }}
                                    <span
                                        v-if="isOverdue(selectedTask)"
                                        class="rounded bg-red-50 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide dark:bg-red-950/40"
                                    >
                                        Vencida
                                    </span>
                                </p>
                            </div>

                            <div class="col-span-2 flex items-center gap-3 rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                                <img
                                    v-if="selectedTask.assignee?.profile_photo_url"
                                    :src="selectedTask.assignee.profile_photo_url"
                                    :alt="selectedTask.assignee.name"
                                    class="h-8 w-8 shrink-0 rounded-full border border-white object-cover shadow-sm dark:border-zinc-700"
                                />
                                <div
                                    v-else
                                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-400 dark:border-zinc-700 dark:bg-zinc-900"
                                >
                                    <i class="pi pi-user text-xs"></i>
                                </div>
                                <div class="min-w-0">
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">Responsable</p>
                                    <p class="truncate text-sm font-semibold text-gray-800 dark:text-zinc-100">
                                        {{ selectedTask.assignee?.name || 'Sin asignar' }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </section>


                    <!-- Actividades -->
                    <section v-if="selectedTask.activities?.length">
                        <div class="mb-2 flex items-center justify-between">
                            <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                                Actividades
                            </p>
                            <span class="text-[11px] font-bold tabular-nums text-gray-500 dark:text-zinc-400">
                                {{ progress(selectedTask).done }}/{{ progress(selectedTask).total }}
                            </span>
                        </div>
                        <div class="mb-3 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-zinc-800">
                            <div
                                class="h-full rounded-full bg-blue-500 transition-all duration-500"
                                :style="{ width: `${progress(selectedTask).percent}%` }"
                            ></div>
                        </div>
                        <ul class="space-y-1">
                            <li v-for="activity in selectedTask.activities" :key="activity.id">
                                <button
                                    type="button"
                                    :disabled="state.busyActivityId === activity.id"
                                    @click="toggleActivity(selectedTask, activity)"
                                    class="flex w-full items-start gap-2.5 rounded-xl px-3 py-2 text-left transition-colors hover:bg-gray-50 disabled:cursor-wait dark:hover:bg-zinc-800/60"
                                >
                                    <i
                                        :class="activity.is_done ? 'pi pi-check-circle text-emerald-500' : 'pi pi-circle text-gray-300 dark:text-zinc-600'"
                                        class="mt-0.5 shrink-0 text-sm"
                                    ></i>
                                    <span
                                        class="text-sm leading-snug"
                                        :class="activity.is_done ? 'text-gray-400 line-through dark:text-zinc-500' : 'font-medium text-gray-700 dark:text-zinc-200'"
                                    >
                                        {{ activity.title }}
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </section>

                    <!-- Descripción -->
                    <section v-if="selectedTask.description">
                        <p class="mb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                            Descripción
                        </p>
                        <p class="rounded-2xl border border-gray-100 bg-gray-50/70 px-4 py-3 text-sm leading-relaxed text-gray-600 dark:border-zinc-800 dark:bg-zinc-800/40 dark:text-zinc-300">
                            {{ selectedTask.description }}
                        </p>
                    </section>
                </template>


                <!-- Recién completada y ya no quedan tareas en proceso -->
                <div v-else-if="state.completedTask" class="flex flex-col items-center justify-center px-2 py-10 text-center">
                    <div class="flex h-16 w-16 items-center justify-center rounded-full bg-emerald-50 text-emerald-500 dark:bg-emerald-950/40 dark:text-emerald-400">
                        <i class="pi pi-check-circle text-3xl"></i>
                    </div>
                    <h3 class="mt-4 text-lg font-bold text-gray-900 dark:text-white">¡Tarea completada!</h3>
                    <p class="mt-1 max-w-xs text-sm text-gray-500 dark:text-zinc-400">
                        «{{ state.completedTask.title }}» se archivó en Completada.
                    </p>
                    <Link
                        v-if="state.completedTask.project_id"
                        :href="`${route('projects.show', state.completedTask.project_id)}#task-${state.completedTask.id}`"
                        @click="closeDrawer"
                        class="mt-5 inline-flex items-center gap-2 rounded-2xl border border-blue-200 bg-blue-50 px-4 py-2.5 text-sm font-bold text-blue-700 transition-colors hover:bg-blue-100 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-300"
                    >
                        <i class="pi pi-folder-open"></i>
                        Ver en el proyecto
                    </Link>
                    <button
                        type="button"
                        @click="closeDrawer"
                        class="mt-2 px-4 py-2 text-xs font-semibold text-gray-400 transition-colors hover:text-gray-600 dark:hover:text-zinc-200"
                    >
                        Cerrar
                    </button>
                </div>

                <!-- Sin tareas en proceso -->
                <div v-else class="flex flex-col items-center justify-center px-2 py-10 text-center">
                    <div class="flex h-16 w-16 items-center justify-center rounded-full bg-blue-50 text-blue-500 dark:bg-blue-950/40 dark:text-blue-400">
                        <i class="pi pi-sparkles text-2xl"></i>
                    </div>
                    <h3 class="mt-4 text-lg font-bold text-gray-900 dark:text-white">Sin tareas en proceso</h3>
                    <p class="mt-1 max-w-xs text-sm text-gray-500 dark:text-zinc-400">
                        Cuando marques una tarea como «En proceso» en un proyecto, aparecerá aquí para acompañarte mientras trabajas.
                    </p>
                    <Link
                        :href="route('projects.index')"
                        @click="closeDrawer"
                        class="mt-5 inline-flex items-center gap-2 rounded-2xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-bold text-gray-600 transition-colors hover:border-blue-200 hover:text-blue-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:border-blue-900 dark:hover:text-blue-300"
                    >
                        <i class="pi pi-briefcase"></i>
                        Ir a proyectos
                    </Link>
                </div>
            </div>


            <!-- Pie: enlace directo a la tarea dentro de Project/Show -->
            <div
                v-if="selectedTask && projectUrl(selectedTask)"
                class="shrink-0 border-t border-gray-100 bg-white/90 px-5 py-4 dark:border-zinc-800 dark:bg-zinc-900/90"
            >
                <Link
                    :href="projectUrl(selectedTask)"
                    @click="closeDrawer"
                    class="flex w-full items-center justify-center gap-2 rounded-2xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm font-bold text-blue-700 transition-colors hover:bg-blue-100 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-300 dark:hover:bg-blue-950/50"
                >
                    <i class="pi pi-folder-open"></i>
                    Ver tarea en el proyecto
                    <i class="pi pi-arrow-right text-xs"></i>
                </Link>
            </div>
        </aside>
    </transition>

    <!-- Dock flotante (esquina inferior derecha) -->
    <transition
        enter-active-class="transition duration-200 ease-out"
        enter-from-class="translate-y-3 opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition duration-150 ease-in"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-3 opacity-0"
    >
        <button
            v-if="!state.isDrawerOpen"
            type="button"
            @click="openDrawer()"
            class="group fixed bottom-5 right-5 z-50 flex items-center gap-3 rounded-3xl border p-3 pr-4 text-left shadow-xl shadow-zinc-900/10 backdrop-blur-xl transition-all duration-300 hover:-translate-y-0.5 hover:shadow-2xl dark:shadow-black/40"
            :class="selectedTask
                ? 'border-blue-200/80 bg-white/95 dark:border-blue-900/50 dark:bg-zinc-900/95'
                : 'border-gray-200/80 bg-white/90 dark:border-zinc-800 dark:bg-zinc-900/90'"
            :aria-label="selectedTask ? `Abrir asistente de la tarea ${selectedTask.title}` : 'Abrir asistente de tareas'"
        >
            <!-- Icono / indicador de sesión -->
            <span
                class="relative flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl"
                :class="selectedTask ? 'bg-blue-50 text-blue-600 dark:bg-blue-950/50 dark:text-blue-400' : 'bg-gray-100 text-gray-400 dark:bg-zinc-800 dark:text-zinc-500'"
            >
                <i :class="selectedTask ? 'pi pi-bolt' : 'pi pi-clipboard'" class="text-lg"></i>
                <span v-if="selectedTask" class="absolute -right-0.5 -top-0.5 flex h-3 w-3">
                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-blue-400 opacity-70"></span>
                    <span class="relative inline-flex h-3 w-3 rounded-full border-2 border-white bg-blue-500 dark:border-zinc-900"></span>
                </span>
            </span>

            <span v-if="selectedTask" class="hidden min-w-0 max-w-[13rem] flex-col sm:flex">
                <span class="flex items-center gap-1.5 text-[9px] font-bold uppercase tracking-[0.16em] text-blue-600 dark:text-blue-400">
                    En proceso
                    <span
                        v-if="state.tasks.length > 1"
                        class="rounded-full bg-blue-50 px-1.5 py-0.5 text-[9px] font-bold tabular-nums text-blue-600 dark:bg-blue-950/50 dark:text-blue-300"
                    >
                        +{{ state.tasks.length - 1 }}
                    </span>
                </span>
                <span class="truncate text-sm font-bold text-gray-800 dark:text-zinc-100">{{ selectedTask.title }}</span>
                <span class="flex items-center gap-2 text-[10px] font-semibold text-gray-400 dark:text-zinc-500">
                    <span class="flex items-center gap-1 font-mono text-cyan-700 dark:text-cyan-400">
                        <i class="pi pi-clock text-[9px]"></i>
                        {{ clockValue(selectedTask) }}
                    </span>
                    <template v-if="selectedTask.project?.name">
                        <span class="h-1 w-1 rounded-full bg-gray-300 dark:bg-zinc-600"></span>
                        <span class="truncate">{{ selectedTask.project.name }}</span>
                    </template>
                    <template v-if="selectedTask.activities?.length">
                        <span class="h-1 w-1 rounded-full bg-gray-300 dark:bg-zinc-600"></span>
                        <span class="tabular-nums">{{ progress(selectedTask).done }}/{{ progress(selectedTask).total }}</span>
                    </template>
                </span>
            </span>
            <span v-else class="hidden flex-col sm:flex">
                <span class="text-[9px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">Asistente</span>
                <span class="text-sm font-bold text-gray-600 dark:text-zinc-300">Sin tarea en proceso</span>
            </span>

            <i class="pi pi-angle-up ml-1 text-xs text-gray-300 transition-transform duration-300 group-hover:-translate-y-0.5 group-hover:text-blue-500 dark:text-zinc-600"></i>
        </button>
    </transition>
</template>

<style scoped>
/* El scrollbar fino se declara en AppLayout/Show con estilos scoped; aquí se
   replica para el cuerpo del drawer y el carrusel de tareas. */
.custom-scrollbar::-webkit-scrollbar {
    width: 4px;
    height: 4px;
}

.custom-scrollbar::-webkit-scrollbar-track {
    background: transparent;
}

.custom-scrollbar::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 2px;
}

.custom-scrollbar::-webkit-scrollbar-thumb:hover {
    background: #94a3b8;
}

:global(.dark) .custom-scrollbar::-webkit-scrollbar-thumb {
    background: #3f3f46;
}

:global(.dark) .custom-scrollbar::-webkit-scrollbar-thumb:hover {
    background: #52525b;
}
</style>

