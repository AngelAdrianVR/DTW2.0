import { computed, reactive } from 'vue';
import axios from 'axios';
import { router, usePage } from '@inertiajs/vue3';

/**
 * Estado global del asistente de tareas (dock flotante + drawer de AppLayout).
 *
 * Sigue el patrón de usePomodoro: un solo estado reactivo compartido por el
 * layout. Las acciones hablan con TaskController por axios/JSON para no
 * recargar la vista; si el usuario está en Project/Show se refresca el prop
 * `project` con una recarga parcial de Inertia para que el kanban no quede
 * desfasado.
 */
const state = reactive({
    tasks: [],
    isDrawerOpen: false,
    selectedTaskId: null,
    busyTaskId: null,
    busyActivityId: null,
    completedTask: null,
});

// Mismos estados que usa TaskController::updateStatus (case-sensitive).
export const TASK_STATUS_OPTIONS = [
    {
        value: 'Pendiente',
        label: 'Pendiente',
        icon: 'pi pi-clock',
        activeClass: 'text-amber-600 dark:text-amber-400',
    },
    {
        value: 'En proceso',
        label: 'En proceso',
        icon: 'pi pi-play',
        activeClass: 'text-blue-600 dark:text-blue-400',
    },
    {
        value: 'Completada',
        label: 'Completada',
        icon: 'pi pi-check-circle',
        activeClass: 'text-emerald-600 dark:text-emerald-400',
    },
];

export function useActiveTask() {
    const page = usePage();

    const selectedTask = computed(
        () => state.tasks.find((task) => task.id === state.selectedTaskId) || state.tasks[0] || null,
    );

    const isBusy = computed(() => state.busyTaskId !== null);

    // --- Datos -----------------------------------------------------------------
    const refresh = async () => {
        try {
            const { data } = await axios.get(route('tasks.active'));
            state.tasks = data.tasks ?? [];

            // Si la tarea seleccionada salió de «En proceso», pasamos a la
            // siguiente disponible (o a null si ya no hay ninguna).
            if (!state.tasks.some((task) => task.id === state.selectedTaskId)) {
                state.selectedTaskId = state.tasks[0]?.id ?? null;
            }
        } catch (error) {
            console.error('No se pudieron cargar las tareas en proceso:', error);
        }
    };

    // El kanban de Project/Show vive en el prop `project`; la recarga parcial
    // con preserveState actualiza la vista sin cerrar el drawer ni perder lo
    // que el usuario tenga capturado en la página.
    const syncProjectPage = () => {
        if (page.component !== 'Project/Show') return;

        router.reload({
            only: ['project', 'totalTimeInvested'],
            preserveScroll: true,
            preserveState: true,
        });
    };

    // --- Drawer ----------------------------------------------------------------
    const openDrawer = (taskId = null) => {
        if (taskId !== null) {
            state.selectedTaskId = taskId;
        }
        state.completedTask = null;
        state.isDrawerOpen = true;
        refresh();
    };

    const closeDrawer = () => {
        state.isDrawerOpen = false;
        state.completedTask = null;
        state.selectedTaskId = null;
    };

    const selectTask = (taskId) => {
        state.selectedTaskId = taskId;
        state.completedTask = null;
    };

    // --- Acciones --------------------------------------------------------------
    const changeStatus = async (task, status) => {
        if (!task || state.busyTaskId !== null || task.status === status) return;

        const previousStatus = task.status;
        state.busyTaskId = task.id;
        task.status = status;

        try {
            await axios.patch(route('tasks.updateStatus', task.id), { status });

            if (status === 'Completada') {
                state.completedTask = {
                    id: task.id,
                    title: task.title,
                    project_id: task.project?.id ?? null,
                };
            }

            // Refrescamos la lista: si la tarea dejó de estar «En proceso»
            // desaparece del asistente y el drawer pasa a la siguiente o al
            // estado vacío / de felicitación.
            await refresh();
            syncProjectPage();
        } catch (error) {
            task.status = previousStatus;
            console.error('No se pudo actualizar el estado de la tarea:', error);
        } finally {
            state.busyTaskId = null;
        }
    };

    const toggleActivity = async (task, activity) => {
        if (!task || !activity || state.busyActivityId !== null) return;

        const previous = activity.is_done;
        activity.is_done = !previous;
        state.busyActivityId = activity.id;

        try {
            await axios.patch(route('tasks.activities.toggle', { task: task.id, activity: activity.id }));
            syncProjectPage();
        } catch (error) {
            activity.is_done = previous;
            console.error('No se pudo actualizar la actividad:', error);
        } finally {
            state.busyActivityId = null;
        }
    };

    return {
        state,
        selectedTask,
        isBusy,
        refresh,
        openDrawer,
        closeDrawer,
        selectTask,
        changeStatus,
        toggleActivity,
    };
}
