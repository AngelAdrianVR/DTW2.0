<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { Head, usePage, useForm, router, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

// Import PrimeVue components
import TabView from 'primevue/tabview';
import TabPanel from 'primevue/tabpanel';
import Avatar from 'primevue/avatar';
import Tag from 'primevue/tag';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';
import TaskFormDialog from '@/Components/MyComponents/TaskFormDialog.vue';
import { formatCurrency, quoteFolio } from '@/utils/quoteMoney';
import { useActiveTask } from '@/Composables/useActiveTask';

const page = usePage();

const toast = useToast();

const project = computed(() => page.props.project);
const allUsers = computed(() => page.props.users || []);

// El dock flotante del asistente (AppLayout) se alimenta de `tasks.active` y
// sólo se refresca al montar, al volver a la pestaña y cada 45 s. Esta vista
// conserva el estado entre visitas de Inertia (`preserveState`), así que hay
// que avisarle a mano cuando desde aquí cambia el estado, se edita o se borra
// una tarea: si no, el botón global queda desfasado hasta recargar.
const { refresh: refreshActiveTask } = useActiveTask();

// --- Tiempo invertido (métricas del encabezado) ---
const investedMinutes = computed(() =>
    (project.value?.tasks || []).reduce(
        (sum, task) => sum + (Number(task.total_invested_minutes) || 0),
        0,
    ),
);

const investedLabel = computed(() => {
    const minutes = investedMinutes.value;

    return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}m`;
});

// Resumen del tablero para el indicador de avance del encabezado.
const taskStats = computed(() => {
    const tasks = project.value?.tasks || [];
    const total = tasks.length;
    const done = tasks.filter((task) => task.status === 'Completada').length;
    const inProgress = tasks.filter((task) => task.status === 'En proceso').length;

    return {
        total,
        done,
        inProgress,
        pending: Math.max(total - done - inProgress, 0),
        percent: total ? Math.round((done / total) * 100) : 0,
    };
});

// --- Detalles de la cotización (pestaña «Detalles») ---
const quote = computed(() => project.value?.quote || null);
const quoteServices = computed(() => quote.value?.items || []);
const quoteCurrency = computed(() => quote.value?.currency || 'MXN');
const formatQuoteMoney = (value) => formatCurrency(value, quoteCurrency.value);

/**
 * La descripción de la cotización puede ser HTML enriquecido (editor Quill)
 * o texto plano con saltos de línea (calculadora). Se limpian sólo las reglas
 * que rompen el layout —igual que en la vista previa de la cotización— para
 * conservar negritas, listas y enters al mostrarla en la pestaña «Detalles».
 */
const cleanQuoteDescription = computed(() => {
    if (!quote.value?.description) return '';

    const html = String(quote.value.description)
        .replace(/word-break:\s*[^;]+;?/gi, '')
        .replace(/word-wrap:\s*[^;]+;?/gi, '')
        .replace(/overflow-wrap:\s*[^;]+;?/gi, '')
        .replace(/text-align:\s*justify;?/gi, '')
        .replace(/white-space:\s*[^;]+;?/gi, '');

    // El editor vacío guarda algo como `<p><br></p>`: sin texto ni imágenes
    // no hay nada que mostrar (y se conserva el aviso de «sin servicios»).
    const hasContent =
        /<img\b/i.test(html) ||
        html.replace(/<[^>]*>/g, '').replace(/&nbsp;/gi, ' ').trim() !== '';

    return hasContent ? html : '';
});

// El hilo llega del más reciente al más antiguo: se muestra cronológico.
const conversation = computed(() => [...(quote.value?.responses || [])].reverse());

const responseTitle = (response) => {
    if (response.type === 'accepted') return 'Aceptó la cotización';
    if (response.type === 'rejected') return 'Rechazó la cotización';

    return response.author === 'team' ? 'Respondió el equipo' : 'Comentario del cliente';
};

const formatLongDate = (dateString) => {
    if (!dateString) return '--';

    return new Date(dateString).toLocaleDateString('es-MX', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
};

const acceptedDate = computed(() => (quote.value?.accepted_at ? new Date(quote.value.accepted_at) : null));

/**
 * Entrega estimada: día de aceptación + los días de entrega cotizados,
 * contando sólo días hábiles (lunes a viernes).
 */
const estimatedDeliveryDate = computed(() => {
    if (!acceptedDate.value) return null;

    const workDays = Number(quote.value?.work_days || 0);
    if (workDays <= 0) return null;

    const date = new Date(acceptedDate.value);
    let pending = workDays;

    while (pending > 0) {
        date.setDate(date.getDate() + 1);
        const weekday = date.getDay();
        if (weekday !== 0 && weekday !== 6) {
            pending -= 1;
        }
    }

    return date;
});

// Un concepto "incluido" no tiene precio propio.
const isQuotedItemIncluded = (item) => item.unit_price === null || item.unit_price === undefined;

// Si el cliente aceptó sólo algunos conceptos, los demás quedan fuera.
const isQuotedItemNotAccepted = (item) =>
    quote.value?.accepted_subtotal !== null && quote.value?.accepted_subtotal !== undefined && item.is_selected === false;

// --- Reloj en Vivo para Tareas en Progreso ---
const currentTime = ref(new Date());
let timerInterval;

// --- Enlace directo a una tarea desde el asistente (#task-{id}) ---
// El dock flotante enlaza a projects.show + #task-{id}; al montar la vista
// hacemos scroll hasta la tarjeta del kanban y la resaltamos un momento.
const highlightedTaskId = ref(null);
let focusTimeout;
let highlightTimeout;

const focusTaskFromHash = () => {
    const match = window.location.hash.match(/^#task-(\d+)$/);
    if (!match) return;

    const taskId = Number(match[1]);

    // Pequeño respiro para que el TabPanel de tareas termine de pintar el
    // kanban antes de buscar la tarjeta.
    focusTimeout = setTimeout(() => {
        const card = document.getElementById(`task-${taskId}`);
        if (!card) return;

        card.scrollIntoView({ block: 'center', behavior: 'smooth' });
        highlightedTaskId.value = taskId;
        highlightTimeout = setTimeout(() => {
            highlightedTaskId.value = null;
        }, 2600);
    }, 300);
};

onMounted(() => {
    timerInterval = setInterval(() => {
        currentTime.value = new Date();
    }, 60000);

    focusTaskFromHash();
});

onUnmounted(() => {
    if (timerInterval) clearInterval(timerInterval);
    if (focusTimeout) clearTimeout(focusTimeout);
    if (highlightTimeout) clearTimeout(highlightTimeout);
});

const getOngoingDuration = (startTimeStr) => {
    if (!startTimeStr) return '0 m';
    const start = new Date(startTimeStr);
    const diffMs = currentTime.value - start;
    if (diffMs <= 0) return '0 m';

    const totalMinutes = Math.floor(diffMs / 60000);
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;

    if (hours > 0) {
        return `${hours}h ${minutes}m`;
    }
    return `${minutes} m`;
};

// --- Funciones de formato y limpieza ---
const cleanText = (text) => {
    if (!text) return '';
    try {
        const parsed = JSON.parse(text);
        if (parsed && parsed.ops) {
            return parsed.ops.map(op => op.insert).join('');
        }
    } catch (e) {}

    const doc = new DOMParser().parseFromString(text, 'text/html');
    return doc.body.textContent || "";
};

const formatMinutesToHours = (totalMinutes) => {
    if (!totalMinutes || totalMinutes <= 0) {
        return '00:00';
    }
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
};

const formatDate = (dateString) => {
    if (!dateString) return '--';
    const options = { month: 'short', day: 'numeric' };
    return new Date(dateString).toLocaleDateString('es-ES', options);
};

const formatDateTime = (dateString) => {
    if (!dateString) return '';
    const options = { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' };
    return new Date(dateString).toLocaleDateString('es-ES', options);
};

const timeInvestedByUser = computed(() => {
    if (!project.value || !project.value.tasks) return [];

    const timeByUser = project.value.tasks.reduce((acc, task) => {
        if (task.assignee && task.total_invested_minutes > 0) {
            const userId = task.assignee.id;
            if (!acc[userId]) {
                acc[userId] = { user: task.assignee, totalMinutes: 0 };
            }
            acc[userId].totalMinutes += task.total_invested_minutes;
        }
        return acc;
    }, {});

    return Object.values(timeByUser).map(item => ({
        ...item,
        formattedTime: formatMinutesToHours(item.totalMinutes),
    })).sort((a, b) => b.totalMinutes - a.totalMinutes);
});

// --- Filtro por persona ---
// Al hacer clic en el tiempo de un usuario se muestran sólo sus tareas en el
// kanban; un segundo clic (o «Quitar filtro») lo desactiva.
const selectedUserFilter = ref(null);

const isUserFilterActive = (user) => Boolean(user && selectedUserFilter.value?.id === user.id);

const toggleUserFilter = (user) => {
    if (!user) return;

    selectedUserFilter.value = isUserFilterActive(user)
        ? null
        : {
              id: user.id,
              name: user.name,
              profile_photo_url: user.profile_photo_url,
          };
};

const clearUserFilter = () => {
    selectedUserFilter.value = null;
};

const filteredTasks = computed(() => {
    const tasks = project.value?.tasks || [];

    if (!selectedUserFilter.value) return tasks;

    return tasks.filter((task) => task.assignee?.id === selectedUserFilter.value.id);
});

// --- Lógica para calcular la diferencia de horas ---
const timeDifference = computed(() => {
    if (!project.value || !project.value.budgeted_hours) return null;

    const budgetedMinutes = project.value.budgeted_hours * 60;
    const investedMinutes = project.value.tasks ? project.value.tasks.reduce((sum, task) => sum + (task.total_invested_minutes || 0), 0) : 0;

    const diffMinutes = budgetedMinutes - investedMinutes;
    const isOverBudget = diffMinutes < 0;
    const absDiff = Math.abs(diffMinutes);

    const hours = Math.floor(absDiff / 60);
    const minutes = absDiff % 60;

    return {
        isOverBudget,
        text: `${hours}h ${String(minutes).padStart(2, '0')}m`,
        rawDiff: diffMinutes
    };
});

// Tooltip del indicador de tiempo total invertido (incluye horas presupuestadas).
const investedTooltip = computed(() => {
    if (!project.value?.budgeted_hours || !timeDifference.value) {
        return 'Tiempo total invertido';
    }

    const restante = timeDifference.value.isOverBudget ? 'excedidas' : 'restantes';

    return `${investedLabel.value} de ${project.value.budgeted_hours}h presupuestadas · ${timeDifference.value.text} ${restante}`;
});

// --- State para Modales ---
const isCreateTaskModalVisible = ref(false);
const isEditTaskModalVisible = ref(false);
const isDeleteTaskConfirmVisible = ref(false);
const deletingTask = ref(false);
const selectedTask = ref(null);

// Aviso extra en la confirmación de borrado cuando la tarea tiene tiempo
// registrado: resume cuántas sesiones y minutos se eliminarán con ella.
const selectedTaskTimeWarning = computed(() => {
    const sessions = selectedTask.value?.time_logs?.length || 0;
    const minutes = Number(selectedTask.value?.total_invested_minutes || 0);

    if (sessions === 0 && minutes === 0) return null;

    const hours = Math.floor(minutes / 60);
    const rest = String(minutes % 60).padStart(2, '0');
    const label = `${hours}h ${rest}m`;
    const detail = sessions > 0
        ? `${sessions} ${sessions === 1 ? 'sesión' : 'sesiones'} de tiempo`
        : 'tiempo invertido';

    return `Esta tarea tiene ${detail} registrado (${label}). Se eliminará junto con la tarea y se descontará del proyecto.`;
});

// --- Formularios ---
const createTaskForm = useForm({
    project_id: project.value?.id,
    title: '',
    assigned_to: null,
    start_date: null,
    end_date: null,
    is_high_priority: false,
    activities: [],
});

const editTaskForm = useForm({
    title: '',
    assigned_to: null,
    start_date: null,
    end_date: null,
    is_high_priority: false,
    time_logs: [],
    activities: [],
});

// --- Actividades (checklist) de la tarea ---
// El checklist (agregar, ordenar y editar filas) vive en TaskFormDialog.vue;
// aquí sólo se conserva el orden para la vista previa del kanban.
// Las pendientes van arriba y las terminadas al final (sort estable).
const orderedActivities = (activities = []) =>
    [...activities].sort((a, b) => Number(Boolean(a.is_done)) - Number(Boolean(b.is_done)));

const activityProgress = (task) => {
    const activities = task.activities || [];

    return {
        done: activities.filter((activity) => activity.is_done).length,
        total: activities.length,
    };
};

const previewActivities = (task, limit = 2) => orderedActivities(task.activities || []).slice(0, limit);

// --- Manejo de Modales ---
const openCreateTaskModal = () => {
    createTaskForm.reset();
    createTaskForm.clearErrors();
    createTaskForm.project_id = project.value.id;
    isCreateTaskModalVisible.value = true;
};

const submitCreateTask = () => {
    createTaskForm
        .transform((data) => ({
            ...data,
            activities: (data.activities || []).filter((activity) => (activity.title || '').trim() !== ''),
        }))
        .post(route('tasks.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                isCreateTaskModalVisible.value = false;
                toast.add({ severity: 'success', summary: 'Éxito', detail: 'Tarea creada correctamente', life: 3000 });
            },
        });
};

const fillEditTaskForm = (task) => {
    editTaskForm.title = task.title;
    editTaskForm.assigned_to = task.assignee?.id || null;
    editTaskForm.start_date = task.start_date ? new Date(task.start_date) : null;
    editTaskForm.end_date = task.end_date ? new Date(task.end_date) : null;
    editTaskForm.is_high_priority = Boolean(task.is_high_priority);
    editTaskForm.activities = orderedActivities(
        (task.activities || []).map((activity) => ({
            id: activity.id,
            title: activity.title,
            is_done: Boolean(activity.is_done),
            _key: `activity-${activity.id}`,
        })),
    );
    // Los tiempos registrados se muestran del más reciente al más antiguo.
    editTaskForm.time_logs = task.time_logs
        ? JSON.parse(JSON.stringify(task.time_logs)).sort(
              (a, b) => new Date(b.start_time) - new Date(a.start_time),
          )
        : [];
};

const openEditTaskModal = (task) => {
    selectedTask.value = task;
    fillEditTaskForm(task);
    editTaskForm.clearErrors();
    isEditTaskModalVisible.value = true;
};

// El estado puede cambiar desde el asistente o el kanban mientras el modal está
// abierto; se lee siempre la versión fresca del prop `project`.
const editTaskStatus = computed(() => {
    const freshTask = (project.value?.tasks || []).find((task) => task.id === selectedTask.value?.id);

    return freshTask?.status || selectedTask.value?.status || null;
});

const submitUpdateTask = () => {
    if (!selectedTask.value) return;
    editTaskForm
        .transform((data) => ({
            ...data,
            activities: (data.activities || []).filter((activity) => (activity.title || '').trim() !== ''),
        }))
        .put(route('tasks.update', { task: selectedTask.value.id }), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                // El modal se queda abierto: refrescamos el formulario con lo que
                // guardó el servidor (ids de actividades nuevas, orden, etc.).
                const freshTask = (project.value?.tasks || []).find((task) => task.id === selectedTask.value?.id);
                if (freshTask) {
                    selectedTask.value = freshTask;
                    fillEditTaskForm(freshTask);
                }
                editTaskForm.clearErrors();
                // Título, fechas, prioridad y checklist también se muestran en
                // el asistente: se refresca para que el dock/drawer no queden
                // con datos viejos.
                refreshActiveTask();
                toast.add({ severity: 'success', summary: 'Guardado', detail: 'Tarea y actividades actualizadas', life: 3000 });
            },
        });
};

const askDeleteTask = () => {
    if (!selectedTask.value) return;
    isDeleteTaskConfirmVisible.value = true;
};

const cancelDeleteTask = () => {
    isDeleteTaskConfirmVisible.value = false;
};

const confirmDeleteTask = () => {
    if (!selectedTask.value || deletingTask.value) return;

    deletingTask.value = true;
    router.delete(route('tasks.destroy', { task: selectedTask.value.id }), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            isDeleteTaskConfirmVisible.value = false;
            isEditTaskModalVisible.value = false;
            selectedTask.value = null;
            // Si la tarea borrada estaba «En proceso», debe salir del dock.
            refreshActiveTask();
            toast.add({ severity: 'success', summary: 'Éxito', detail: 'Tarea eliminada exitosamente', life: 3000 });
        },
        onFinish: () => {
            deletingTask.value = false;
        },
    });
};

// --- Lógica Kanban (Desktop & Mobile Touch) ---
const statuses = ['Pendiente', 'En proceso', 'Completada'];

const tasksByStatus = computed(() => {
    const groupedTasks = { 'Pendiente': [], 'En proceso': [], 'Completada': [] };
    filteredTasks.value.forEach(task => {
        if (groupedTasks[task.status]) {
            groupedTasks[task.status].push(task);
        }
    });
    return groupedTasks;
});

const draggedTask = ref(null);

const onDragStart = (task) => {
    draggedTask.value = task;
};

const onDrop = (newStatus) => {
    if (!draggedTask.value || draggedTask.value.status === newStatus) {
        draggedTask.value = null;
        return;
    }

    const taskToMove = project.value.tasks.find(t => t.id === draggedTask.value.id);
    const originalStatus = taskToMove.status;

    if (taskToMove) {
        taskToMove.status = newStatus;
    }

    router.patch(route('tasks.updateStatus', { task: draggedTask.value.id }), {
        status: newStatus,
    }, {
        preserveScroll: true,
        preserveState: true,
        // El patch de Inertia no remonta el layout: se refresca el asistente
        // global para que el dock muestre la tarea «En proceso» (o la quite)
        // sin recargar la página.
        onSuccess: () => refreshActiveTask(),
        onError: (errors) => {
            if (taskToMove) {
                taskToMove.status = originalStatus;
            }
            console.error("Error al actualizar la tarea:", errors);
            toast.add({ severity: 'error', summary: 'Error', detail: 'No se pudo actualizar el estado', life: 3000 });
        },
        onFinish: () => {
            draggedTask.value = null;
        }
    });
};

// --- Touch Events (Mobile Drag & Drop) ---
const touchState = ref({
    task: null,
    clone: null,
    startX: 0,
    startY: 0,
    offsetX: 0,
    offsetY: 0,
    timer: null,
    isDragging: false,
    originalElement: null
});

const onTouchStart = (e, task) => {
    if (e.touches.length !== 1) return;
    const touch = e.touches[0];
    const target = e.currentTarget;
    const rect = target.getBoundingClientRect();

    touchState.value = {
        task: task,
        startX: touch.clientX,
        startY: touch.clientY,
        offsetX: touch.clientX - rect.left,
        offsetY: touch.clientY - rect.top,
        clone: null,
        originalElement: target,
        isDragging: false
    };

    // Timer para diferenciar entre tap y drag
    touchState.value.timer = setTimeout(() => {
        touchState.value.isDragging = true;
        const clone = target.cloneNode(true);
        touchState.value.clone = clone;

        // Estilar clon visual
        clone.style.position = 'fixed';
        clone.style.left = `${touch.clientX - touchState.value.offsetX}px`;
        clone.style.top = `${touch.clientY - touchState.value.offsetY}px`;
        clone.style.width = `${rect.width}px`;
        clone.style.zIndex = '9999';
        clone.style.opacity = '0.9';
        clone.style.pointerEvents = 'none'; // Clave para poder encontrar la columna debajo
        clone.style.transform = 'scale(1.05) rotate(2deg)';
        clone.style.boxShadow = '0 25px 50px -12px rgba(0, 0, 0, 0.25)';
        clone.style.transition = 'none';

        document.body.appendChild(clone);
        target.style.opacity = '0.4';

        // Pequeña vibración en móviles si lo soportan
        if (navigator.vibrate) navigator.vibrate(50);
    }, 300); // 300ms de press para que inicie el drag
};

const onTouchMove = (e) => {
    if (!touchState.value.task) return;
    const touch = e.touches[0];

    // Si aún no está arrastrando formalmente, checamos si el usuario scrolleó
    if (!touchState.value.isDragging) {
        const dx = touch.clientX - touchState.value.startX;
        const dy = touch.clientY - touchState.value.startY;
        if (Math.abs(dx) > 10 || Math.abs(dy) > 10) {
            clearTimeout(touchState.value.timer); // Cancelar drag (fue un scroll normal)
            touchState.value.task = null;
        }
        return;
    }

    e.preventDefault(); // Evitar scroll de la página si estamos arrastrando

    if (touchState.value.clone) {
        touchState.value.clone.style.left = `${touch.clientX - touchState.value.offsetX}px`;
        touchState.value.clone.style.top = `${touch.clientY - touchState.value.offsetY}px`;
    }
};

const onTouchEnd = (e) => {
    if (!touchState.value.task) return;
    clearTimeout(touchState.value.timer);

    if (touchState.value.isDragging) {
        e.preventDefault(); // Evitar el trigger del clic tras soltar

        const touch = e.changedTouches[0];

        // Ocultar clon temporalmente para ver qué hay debajo
        if (touchState.value.clone) {
            touchState.value.clone.style.display = 'none';
        }

        const elementBelow = document.elementFromPoint(touch.clientX, touch.clientY);

        if (touchState.value.clone) {
            document.body.removeChild(touchState.value.clone);
        }

        if (touchState.value.originalElement) {
            touchState.value.originalElement.style.opacity = '1';
        }

        // Buscar la columna kanban y disparar la actualización
        const column = elementBelow ? elementBelow.closest('.kanban-column') : null;
        if (column) {
            const newStatus = column.getAttribute('data-status');
            if (newStatus && newStatus !== touchState.value.task.status) {
                draggedTask.value = touchState.value.task;
                onDrop(newStatus);
            }
        }
    }

    // Reset estado
    touchState.value = { task: null, clone: null, originalElement: null };
};

const getStatusSeverity = (status) => {
    switch (status) {
        case 'Activo': case 'En proceso': return 'info';
        case 'Completado': return 'success';
        case 'Pendiente': return 'warn';
        case 'Cancelado': return 'danger';
        default: return 'secondary';
    }
};

const getKanbanHeaderStyle = (status) => {
     switch (status) {
        case 'Pendiente': return {
            container: 'border-gray-200/80 bg-white dark:border-zinc-700/70 dark:bg-zinc-900',
            square: 'bg-gray-400',
            text: 'text-gray-600 dark:text-zinc-300',
            count: 'bg-gray-100 text-gray-600 dark:bg-zinc-800 dark:text-zinc-300',
        };
        case 'En proceso': return {
            container: 'border-blue-100 bg-blue-50/80 dark:border-blue-900/50 dark:bg-blue-950/30',
            square: 'bg-blue-500',
            text: 'text-blue-800 dark:text-blue-300',
            count: 'bg-blue-100 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300',
        };
        case 'Completada': return {
            container: 'border-emerald-100 bg-emerald-50/80 dark:border-emerald-900/50 dark:bg-emerald-950/30',
            square: 'bg-emerald-500',
            text: 'text-emerald-800 dark:text-emerald-300',
            count: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
        };
        default: return {
            container: 'border-gray-200 bg-gray-50 dark:border-zinc-700 dark:bg-zinc-900',
            square: 'bg-gray-400',
            text: 'text-gray-600 dark:text-zinc-300',
            count: 'bg-gray-100 text-gray-600 dark:bg-zinc-800 dark:text-zinc-300',
        };
    }
}
</script>

<template>
    <AppLayout :title="project.name">
        <Head :title="'Proyecto: ' + project.name" />

        <div class="py-1">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">

                <Toast />

                <!-- Encabezado del proyecto -->
                <div class="relative overflow-hidden rounded-[1.5rem] border border-gray-100 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="pointer-events-none absolute inset-0 bg-gradient-to-br from-cyan-50 via-white to-white dark:from-cyan-950/25 dark:via-zinc-900 dark:to-zinc-900"></div>

                    <div class="relative p-3 md:p-4">
                        <!-- Fila superior: volver, estado, tiempo total, avance y acciones -->
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-2">
                            <Link :href="route('projects.index')"
                                  class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white shadow-sm transition-all duration-200 hover:bg-gray-50 hover:shadow dark:border-zinc-700 dark:bg-zinc-800 dark:hover:bg-zinc-700"
                                  v-tooltip.top="'Volver a proyectos'">
                                <i class="pi pi-arrow-left text-[11px] text-gray-500 dark:text-gray-300"></i>
                            </Link>

                            <Tag :value="project.status" :severity="getStatusSeverity(project.status)" />

                            <span class="hidden h-4 w-px bg-gray-200 dark:bg-zinc-700 sm:block"></span>

                            <!-- Tiempo total invertido -->
                            <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-bold"
                                  :class="timeDifference?.isOverBudget
                                      ? 'border-red-200 bg-red-50 text-red-600 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300'
                                      : 'border-cyan-100 bg-cyan-50/80 text-cyan-700 dark:border-cyan-500/25 dark:bg-cyan-500/10 dark:text-cyan-300'"
                                  v-tooltip.top="investedTooltip">
                                <i class="pi pi-clock text-[10px]"></i>
                                <span class="tabular-nums">{{ investedLabel }}</span>
                                <template v-if="project.budgeted_hours">
                                    <span class="h-3 w-px bg-current opacity-20"></span>
                                    <span class="font-semibold tabular-nums opacity-70">{{ project.budgeted_hours }}h presup.</span>
                                </template>
                            </span>

                            <!-- Avance de tareas -->
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-gray-200/80 bg-white/80 px-2.5 py-1 text-[11px] font-bold text-gray-600 dark:border-zinc-700 dark:bg-zinc-900/60 dark:text-zinc-300"
                                  v-tooltip.top="`${taskStats.percent}% completado · ${taskStats.inProgress} en proceso`">
                                <i class="pi pi-check-square text-[10px] text-emerald-500"></i>
                                <span class="tabular-nums">{{ taskStats.done }}/{{ taskStats.total }}</span>
                                <span class="tabular-nums opacity-60">{{ taskStats.percent }}%</span>
                            </span>

                            <!-- Acciones del proyecto -->
                            <div class="ml-auto flex items-center gap-1.5">
                                <Button icon="pi pi-pencil" outlined severity="secondary" size="small"
                                        class="!rounded-xl"
                                        v-tooltip.top="'Editar detalles'"
                                        @click="$inertia.visit(route('projects.edit', project.id))" />
                                <Button label="Nueva tarea" icon="pi pi-plus" size="small"
                                        class="!rounded-xl !font-bold !text-[var(--primary-text-color)] shadow-sm"
                                        @click="openCreateTaskModal" />
                            </div>
                        </div>

                        <!-- Título y datos generales -->
                        <div class="mt-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5">
                            <h1 class="flex min-w-0 items-baseline gap-1.5 text-lg font-extrabold leading-tight tracking-tight text-gray-900 dark:text-white md:text-xl">
                                <span class="shrink-0 text-sm font-bold tabular-nums text-gray-400 dark:text-zinc-500 md:text-base">#{{ project.id }}</span>
                                <span class="break-words">{{ project.name }}</span>
                            </h1>

                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] font-semibold text-gray-500 dark:text-zinc-400">
                                <span class="inline-flex items-center gap-1">
                                    <i class="pi pi-building text-[10px]"></i>
                                    {{ project.client?.name || 'Sin cliente' }}
                                </span>
                                <span class="inline-flex items-center gap-1" v-tooltip.top="'Fecha de inicio'">
                                    <i class="pi pi-play text-[9px]"></i>
                                    {{ formatDate(project.start_date) }}
                                </span>
                                <span class="inline-flex items-center gap-1" v-tooltip.top="'Fecha de entrega'">
                                    <i class="pi pi-flag text-[9px]"></i>
                                    {{ formatDate(project.end_date) }}
                                </span>
                            </div>
                        </div>

                        <!-- Tiempo registrado por persona: clic en una persona para filtrar sus tareas -->
                        <div v-if="timeInvestedByUser.length" class="mt-2.5 flex flex-wrap items-center gap-1.5">
                            <button v-for="item in timeInvestedByUser" :key="item.user.id"
                                    type="button"
                                    class="group inline-flex items-center gap-1.5 rounded-full border py-0.5 pl-1 pr-2.5 text-left transition-all duration-200"
                                    :class="isUserFilterActive(item.user)
                                        ? 'border-cyan-300 bg-cyan-50 ring-2 ring-cyan-200 dark:border-cyan-500/50 dark:bg-cyan-500/10 dark:ring-cyan-500/20'
                                        : 'border-gray-100 bg-white hover:border-cyan-200 hover:bg-cyan-50/50 dark:border-zinc-700 dark:bg-zinc-800/50 dark:hover:border-cyan-500/30'"
                                    :aria-pressed="isUserFilterActive(item.user)"
                                    :title="`${item.user.name} · ${item.formattedTime} h registradas — clic para ver solo sus tareas`"
                                    @click="toggleUserFilter(item.user)">
                                <Avatar :image="item.user.profile_photo_url" shape="circle" size="small" class="!h-6 !w-6" />
                                <span class="max-w-[9rem] truncate text-[11px] font-bold leading-tight text-gray-700 dark:text-gray-200">{{ item.user.name }}</span>
                                <span class="text-[10px] font-bold leading-tight tabular-nums text-cyan-600 dark:text-cyan-400">{{ item.formattedTime }}</span>
                                <i class="pi text-[9px] transition-colors"
                                   :class="isUserFilterActive(item.user)
                                       ? 'pi-check-circle text-cyan-600 dark:text-cyan-400'
                                       : 'pi-filter text-gray-300 group-hover:text-cyan-500 dark:text-zinc-600'"></i>
                            </button>
                        </div>

                    </div>
                </div>

                <!-- Pestañas: tareas (kanban) y detalles -->
                <div class="mt-4 rounded-[2rem] border border-gray-100 bg-white p-4 shadow-sm dark:border-zinc-800 dark:bg-zinc-900 md:p-6">
                    <TabView class="custom-tabview">
                        <TabPanel header="Tareas">
                            <!-- Filtro activo por persona -->
                            <div v-if="selectedUserFilter" class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-cyan-200/70 bg-cyan-50/70 px-4 py-2.5 dark:border-cyan-500/25 dark:bg-cyan-500/10">
                                <div class="flex min-w-0 items-center gap-2.5">
                                    <Avatar :image="selectedUserFilter.profile_photo_url" shape="circle" size="small" />
                                    <p class="min-w-0 text-xs font-bold text-cyan-800 dark:text-cyan-200">
                                        Mostrando solo las tareas de <span class="break-words">{{ selectedUserFilter.name }}</span>
                                        <span class="ml-1 font-semibold text-cyan-600/80 dark:text-cyan-300/80">
                                            ({{ filteredTasks.length }} {{ filteredTasks.length === 1 ? 'tarea' : 'tareas' }})
                                        </span>
                                    </p>
                                </div>
                                <button type="button"
                                        class="inline-flex items-center gap-1.5 rounded-full border border-cyan-200 bg-white px-3 py-1 text-[11px] font-bold text-cyan-700 transition-colors hover:bg-cyan-100 dark:border-cyan-500/30 dark:bg-zinc-900 dark:text-cyan-300 dark:hover:bg-cyan-500/20"
                                        @click="clearUserFilter">
                                    <i class="pi pi-times text-[9px]"></i>
                                    Quitar filtro
                                </button>
                            </div>

                            <!-- Clase kanban-column y data-status agregados para detectar el drop en móviles -->
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 md:gap-5" :class="selectedUserFilter ? 'mt-4' : 'mt-5'">
                                <div v-for="status in statuses" :key="status"
                                     class="flex flex-col bg-gray-50/60 dark:bg-zinc-800/20 rounded-3xl border border-gray-100 dark:border-zinc-800/60 h-full kanban-column"
                                     :data-status="status"
                                     @dragover.prevent @drop="onDrop(status)">

                                    <div class="p-3">
                                        <div class="flex items-center justify-between gap-2 rounded-2xl border px-3 py-2 shadow-sm transition-all"
                                             :class="getKanbanHeaderStyle(status).container">
                                            <div class="flex min-w-0 items-center gap-2">
                                                <span class="h-2.5 w-2.5 shrink-0 rounded-full shadow-sm" :class="getKanbanHeaderStyle(status).square"></span>
                                                <span class="truncate text-[11px] font-bold uppercase tracking-[0.12em]" :class="getKanbanHeaderStyle(status).text">
                                                    {{ status }}
                                                </span>
                                            </div>
                                            <span class="min-w-[1.75rem] rounded-full px-2 py-0.5 text-center text-xs font-extrabold tabular-nums"
                                                  :class="getKanbanHeaderStyle(status).count">
                                                {{ tasksByStatus[status].length }}
                                            </span>
                                        </div>
                                    </div>

                                    <div class="px-3 pb-3 space-y-3 overflow-y-auto max-h-[55vh] custom-scrollbar overflow-x-hidden">
                                        <div v-for="task in tasksByStatus[status]" :key="task.id"
                                             :id="'task-' + task.id"
                                             draggable="true"
                                             @dragstart="onDragStart(task)"
                                             @touchstart="onTouchStart($event, task)"
                                             @touchmove="onTouchMove($event)"
                                             @touchend="onTouchEnd($event)"
                                             @click="openEditTaskModal(task)"
                                             class="group flex flex-col h-52 bg-white dark:bg-zinc-900 p-4 rounded-2xl border border-gray-200/50 dark:border-zinc-800 shadow-sm cursor-grab active:cursor-grabbing hover:shadow-md hover:-translate-y-0.5 transition-all duration-300 relative select-none touch-manipulation overflow-hidden scroll-mt-6"
                                             :class="{ 'ring-2 ring-blue-500 ring-offset-2 ring-offset-white dark:ring-offset-zinc-900': highlightedTaskId === task.id }">

                                            <div class="flex justify-between items-start mb-1.5 pointer-events-none shrink-0">
                                                 <div class="flex items-start gap-2 flex-1 min-w-0">
                                                    <i v-if="task.is_high_priority" class="pi pi-flag-fill text-red-500 mt-1 drop-shadow-sm" style="font-size: 0.95rem;" v-tooltip.top="'Prioridad Alta'"></i>
                                                    <p class="font-bold text-gray-800 dark:text-gray-100 text-sm leading-snug line-clamp-2 break-words group-hover:text-cyan-600 dark:group-hover:text-cyan-400 transition-colors" :class="{'line-through text-gray-400 dark:text-gray-500': task.status === 'Completada'}">
                                                        {{ task.title }}
                                                    </p>
                                                </div>
                                            </div>

                                            <!-- Actividades de la tarea: sólo lectura en la tarjeta; se marcan desde el detalle -->
                                            <div class="flex-1 min-h-0 overflow-hidden mb-2 pointer-events-none">
                                                <div v-if="task.activities && task.activities.length" class="space-y-1">
                                                    <div class="flex items-center justify-between text-[10px] font-bold uppercase tracking-wide text-gray-400 dark:text-gray-500">
                                                        <span>Actividades</span>
                                                        <span class="tabular-nums">{{ activityProgress(task).done }}/{{ activityProgress(task).total }}</span>
                                                    </div>
                                                    <div v-for="activity in previewActivities(task)" :key="activity.id" class="flex items-center gap-1.5">
                                                        <i class="pi shrink-0"
                                                           :class="activity.is_done ? 'pi-check-circle text-emerald-500' : 'pi-circle text-gray-300 dark:text-gray-600'"
                                                           style="font-size: 0.7rem"></i>
                                                        <span class="text-xs leading-snug truncate"
                                                              :class="activity.is_done ? 'line-through text-gray-400 dark:text-gray-500' : 'text-gray-600 dark:text-gray-300'">
                                                            {{ activity.title }}
                                                        </span>
                                                    </div>
                                                </div>
                                                <p v-else-if="task.description" class="text-xs text-gray-500 dark:text-gray-400 line-clamp-2 leading-relaxed">
                                                    {{ cleanText(task.description) }}
                                                </p>
                                            </div>

                                            <div class="flex flex-col gap-2 pt-2 mt-auto border-t border-gray-50 dark:border-zinc-800/50 pointer-events-none shrink-0">
                                                <div class="flex items-center justify-between text-[10px] font-semibold tracking-wide text-gray-500 dark:text-gray-400 bg-gray-50/80 dark:bg-zinc-800/50 px-2 py-1.5 rounded-lg border border-gray-100 dark:border-zinc-700/50">
                                                    <div class="flex items-center gap-1.5" v-tooltip.top="'Inicio'">
                                                        <i class="pi pi-play text-gray-500 text-[9px]"></i>
                                                        <span>{{ formatDate(task.start_date) }}</span>
                                                    </div>
                                                    <div class="w-px h-3 bg-gray-200 dark:bg-zinc-700"></div>
                                                    <div class="flex items-center gap-1.5" v-tooltip.top="'Término'">
                                                        <i class="pi pi-check-square text-gray-500 text-[9px]"></i>
                                                        <span>{{ formatDate(task.end_date) }}</span>
                                                    </div>
                                                </div>

                                                <div class="flex items-center justify-between pointer-events-none">
                                                    <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-cyan-50 dark:bg-cyan-900/30 text-cyan-700 dark:text-cyan-400 text-xs font-bold border border-cyan-100 dark:border-cyan-800 shadow-sm" v-tooltip.top="'Tiempo Invertido'">
                                                        <i class="pi pi-clock" style="font-size: 0.7rem;"></i>
                                                        <span>{{ task.total_hours_invested || '00:00' }} hrs</span>
                                                    </div>

                                                    <Avatar v-if="task.assignee" :image="task.assignee.profile_photo_url" shape="circle" size="small" class="border-2 border-white dark:border-zinc-800 shadow-sm" v-tooltip.left="task.assignee.name" />
                                                    <div v-else class="w-6 h-6 rounded-full bg-gray-100 dark:bg-zinc-800 flex items-center justify-center text-gray-400 border border-gray-200 dark:border-zinc-700">
                                                        <i class="pi pi-user text-[10px]"></i>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div v-if="tasksByStatus[status].length === 0" class="flex flex-col items-center justify-center gap-1.5 rounded-2xl border border-dashed border-gray-200/80 py-10 dark:border-zinc-700/60">
                                            <i class="pi pi-inbox text-2xl text-gray-300 dark:text-gray-600"></i>
                                            <p class="text-xs font-medium text-gray-400 dark:text-gray-500">
                                                {{ selectedUserFilter ? `Sin tareas de ${selectedUserFilter.name}` : 'Sin tareas' }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </TabPanel>

                        <TabPanel header="Detalles">
                            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 mt-4">
                                <div class="lg:col-span-2 space-y-6">
                                    <!-- Detalles de la cotización que originó el proyecto -->
                                    <div class="bg-white dark:bg-zinc-900 rounded-2xl border border-gray-200 dark:border-zinc-800 overflow-hidden">
                                        <div class="flex flex-wrap items-start justify-between gap-3 px-6 pt-6 pb-4 border-b border-gray-100 dark:border-zinc-800">
                                            <div class="min-w-0">
                                                <h5 class="text-xs font-bold text-gray-400 uppercase tracking-wider">Detalles de la cotización</h5>
                                                <p v-if="quote?.title" class="mt-1 text-base font-bold text-gray-800 dark:text-white break-words">{{ quote.title }}</p>
                                            </div>
                                            <Link v-if="quote" :href="route('quotes.show', quote.id)"
                                                  class="inline-flex items-center gap-1.5 rounded-full bg-cyan-50 dark:bg-cyan-900/20 px-3 py-1 text-xs font-bold text-cyan-700 dark:text-cyan-300 border border-cyan-100 dark:border-cyan-800 hover:bg-cyan-100 dark:hover:bg-cyan-900/40 transition-colors">
                                                {{ quoteFolio(quote) }}
                                                <i class="pi pi-external-link text-[10px]"></i>
                                            </Link>
                                        </div>

                                        <div v-if="quote" class="p-6 space-y-8">
                                            <!-- Servicios cotizados -->
                                            <section>
                                                <div class="flex items-center justify-between mb-3">
                                                    <h6 class="text-sm font-bold text-gray-800 dark:text-white">Servicios cotizados</h6>
                                                    <span v-if="quoteServices.length" class="text-[10px] font-bold uppercase tracking-wide text-gray-400">{{ quoteServices.length }} conceptos</span>
                                                </div>
                                                <ul v-if="quoteServices.length" class="divide-y divide-gray-100 dark:divide-zinc-800 border border-gray-100 dark:border-zinc-800 rounded-xl overflow-hidden">
                                                    <li v-for="item in quoteServices" :key="item.id"
                                                        class="flex items-start justify-between gap-3 px-4 py-3 bg-gray-50/40 dark:bg-zinc-800/20"
                                                        :class="{ 'opacity-50': isQuotedItemNotAccepted(item) }">
                                                        <div class="min-w-0">
                                                            <div class="flex flex-wrap items-center gap-2">
                                                                <span class="text-sm font-semibold text-gray-800 dark:text-gray-100 break-words">{{ item.name }}</span>
                                                                <span v-if="isQuotedItemIncluded(item) && item.included_in_name"
                                                                      class="rounded-full bg-purple-50 dark:bg-purple-500/10 px-2 py-0.5 text-[10px] font-bold text-purple-700 dark:text-purple-300">
                                                                    Incluido en {{ item.included_in_name }}
                                                                </span>
                                                                <span v-if="isQuotedItemNotAccepted(item)"
                                                                      class="rounded-full bg-gray-100 dark:bg-zinc-800 px-2 py-0.5 text-[10px] font-bold text-gray-500 dark:text-gray-400">
                                                                    No aceptado
                                                                </span>
                                                            </div>
                                                            <p v-if="item.description" class="mt-0.5 text-xs text-gray-500 dark:text-gray-400 leading-relaxed whitespace-pre-wrap break-words">{{ cleanText(item.description) }}</p>
                                                        </div>
                                                        <div class="shrink-0 text-right">
                                                            <p class="text-sm font-bold font-mono text-gray-800 dark:text-white">
                                                                {{ isQuotedItemIncluded(item) ? 'Incluido' : formatQuoteMoney(item.subtotal) }}
                                                            </p>
                                                            <p v-if="quote.show_item_quantities && !isQuotedItemIncluded(item)" class="text-[10px] text-gray-400 dark:text-gray-500 tabular-nums">
                                                                {{ item.quantity }} × {{ formatQuoteMoney(item.unit_price) }}
                                                            </p>
                                                        </div>
                                                    </li>
                                                </ul>

                                                <!-- Alcances y notas. En una cotización con monto global
                                                     (sin conceptos) aquí va la descripción completa, que es
                                                     donde se describen los servicios. Se pinta como HTML
                                                     enriquecido para respetar enters, negritas y listas. -->
                                                <div v-if="cleanQuoteDescription" :class="quoteServices.length ? 'mt-4' : ''">
                                                    <p v-if="quoteServices.length" class="mb-2 text-[10px] font-bold uppercase tracking-wide text-gray-400 dark:text-gray-500">
                                                        Alcances y notas
                                                    </p>
                                                    <div
                                                        class="quote-details-html rounded-xl border border-gray-100 bg-gray-50/40 p-4 text-sm leading-relaxed text-gray-600 dark:border-zinc-800 dark:bg-zinc-800/20 dark:text-gray-300"
                                                        v-html="cleanQuoteDescription"
                                                    ></div>
                                                </div>

                                                <p v-if="!quoteServices.length && !cleanQuoteDescription" class="rounded-xl bg-gray-50/70 dark:bg-zinc-800/30 px-4 py-5 text-center text-xs italic text-gray-400 dark:text-gray-500">
                                                    La cotización no tiene servicios capturados.
                                                </p>
                                            </section>
                                            <!-- Conversación con el cliente -->
                                            <section>
                                                <div class="flex items-center justify-between mb-3">
                                                    <h6 class="text-sm font-bold text-gray-800 dark:text-white">Conversación con el cliente</h6>
                                                    <span v-if="conversation.length" class="text-[10px] font-bold uppercase tracking-wide text-gray-400">{{ conversation.length }} mensajes</span>
                                                </div>
                                                <div v-if="conversation.length" class="custom-scrollbar max-h-80 space-y-3 overflow-y-auto pr-1">
                                                    <div v-for="response in conversation" :key="response.id" class="flex gap-2.5">
                                                        <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-bold"
                                                             :class="response.author === 'team' ? 'bg-purple-50 text-purple-700 dark:bg-purple-500/15 dark:text-purple-300' : 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300'">
                                                            {{ (response.author_name || (response.author === 'team' ? 'D' : 'C')).charAt(0).toUpperCase() }}
                                                        </div>
                                                        <div class="min-w-0 flex-1 rounded-2xl px-3.5 py-2.5 border"
                                                             :class="response.author === 'team'
                                                                 ? 'bg-purple-50/60 border-purple-100 dark:bg-purple-500/10 dark:border-purple-400/15'
                                                                 : 'bg-gray-50 border-gray-100 dark:bg-zinc-800/40 dark:border-zinc-700'">
                                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                                <p class="text-[11px] font-bold text-gray-700 dark:text-gray-200">
                                                                    {{ response.author_name || (response.author === 'team' ? 'DTW' : 'Cliente') }}
                                                                    <span class="ml-1 font-normal text-gray-400 dark:text-gray-500">· {{ responseTitle(response) }}</span>
                                                                </p>
                                                                <span class="text-[10px] text-gray-400 dark:text-gray-500">{{ formatDateTime(response.created_at) }}</span>
                                                            </div>
                                                            <p v-if="response.body" class="mt-1 whitespace-pre-wrap break-words text-xs leading-relaxed text-gray-600 dark:text-gray-300">{{ response.body }}</p>
                                                            <p v-if="response.subtotal" class="mt-1 text-[10px] font-semibold text-emerald-600 dark:text-emerald-400">
                                                                Total aceptado: {{ formatQuoteMoney(response.subtotal) }}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </div>
                                                <p v-else class="rounded-xl bg-gray-50/70 dark:bg-zinc-800/30 px-4 py-5 text-center text-xs italic text-gray-400 dark:text-gray-500">
                                                    Todavía no hay mensajes en este hilo.
                                                </p>
                                            </section>
                                        </div>

                                        <div v-else class="px-6 py-8">
                                            <p class="text-sm italic text-gray-400 dark:text-gray-500">Este proyecto no está vinculado a una cotización.</p>
                                        </div>
                                    </div>
                                </div>

                                <div class="space-y-6">
                                     <div class="bg-gray-50 dark:bg-zinc-800/30 rounded-2xl p-6 border border-gray-200 dark:border-zinc-800">
                                        <h5 class="text-xs font-bold text-gray-400 uppercase tracking-wider mb-4">Información Clave</h5>
                                        <ul class="space-y-4 text-sm">
                                            <li class="flex justify-between">
                                                <span class="text-gray-500">Cliente</span>
                                                <span class="font-medium text-gray-800 dark:text-white">{{ project.client?.name || 'N/A' }}</span>
                                            </li>
                                            <li class="flex justify-between">
                                                <span class="text-gray-500">Presupuesto</span>
                                                <span class="font-mono font-medium text-gray-800 dark:text-white">${{ Number(project.budget).toLocaleString() }}</span>
                                            </li>
                                            <li class="h-px bg-gray-200 dark:bg-zinc-700 w-full my-2"></li>
                                            <li class="flex justify-between">
                                                <span class="text-gray-500">Inicio</span>
                                                <span class="text-gray-800 dark:text-white">{{ formatDate(project.start_date) }}</span>
                                            </li>
                                            <li class="flex justify-between">
                                                <span class="text-gray-500">Entrega</span>
                                                <span class="text-gray-800 dark:text-white">{{ formatDate(project.end_date) }}</span>
                                            </li>
                                            <template v-if="quote">
                                                <li class="h-px bg-gray-200 dark:bg-zinc-700 w-full my-2"></li>
                                                <li class="flex justify-between gap-3">
                                                    <span class="text-gray-500">Aceptación</span>
                                                    <span class="text-gray-800 dark:text-white text-right">
                                                        {{ quote.accepted_at ? formatLongDate(quote.accepted_at) : 'Pendiente' }}
                                                    </span>
                                                </li>
                                                <li class="flex justify-between gap-3">
                                                    <span class="text-gray-500">Días de entrega</span>
                                                    <span class="text-gray-800 dark:text-white text-right">
                                                        {{ quote.work_days ? `${quote.work_days} días hábiles` : 'Por definir' }}
                                                    </span>
                                                </li>
                                                <li class="flex justify-between gap-3">
                                                    <span class="text-gray-500">Entrega estimada</span>
                                                    <span class="text-right font-medium"
                                                          :class="estimatedDeliveryDate ? 'text-cyan-700 dark:text-cyan-400' : 'text-gray-400 dark:text-gray-500'">
                                                        <template v-if="estimatedDeliveryDate">{{ formatLongDate(estimatedDeliveryDate) }}</template>
                                                        <template v-else-if="quote.accepted_at">Por definir</template>
                                                        <template v-else>Se calcula al aceptar</template>
                                                    </span>
                                                </li>
                                            </template>
                                        </ul>
                                    </div>

                                    <div class="bg-white dark:bg-zinc-900 rounded-2xl p-6 border border-gray-200 dark:border-zinc-800">
                                        <h5 class="text-xs font-bold text-gray-400 uppercase tracking-wider mb-4">Equipo</h5>
                                         <div class="flex flex-wrap gap-2">
                                            <div v-for="member in project.members" :key="member.id" class="flex items-center gap-2 bg-gray-50 dark:bg-zinc-800 p-1.5 pr-3 rounded-full border border-gray-100 dark:border-zinc-700">
                                                <Avatar :image="member.profile_photo_url" shape="circle" size="small" />
                                                <span class="text-xs font-medium text-gray-700 dark:text-gray-200">{{ member.name.split(' ')[0] }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </TabPanel>
                    </TabView>
                </div>
            </div>
        </div>

        <!-- Crear / editar tarea (mismo lenguaje visual que el asistente) -->
        <TaskFormDialog
            v-model:visible="isCreateTaskModalVisible"
            mode="create"
            :form="createTaskForm"
            :users="allUsers"
            :project-name="project?.name"
            task-status="Pendiente"
            @submit="submitCreateTask"
        />

        <TaskFormDialog
            v-model:visible="isEditTaskModalVisible"
            mode="edit"
            :form="editTaskForm"
            :users="allUsers"
            :project-name="project?.name"
            :task-status="editTaskStatus"
            :format-date-time="formatDateTime"
            :get-ongoing-duration="getOngoingDuration"
            @submit="submitUpdateTask"
            @delete="askDeleteTask"
        />

        <!-- Confirmación antes de eliminar la tarea -->
        <Dialog v-model:visible="isDeleteTaskConfirmVisible" modal :showHeader="false" :style="{ width: '26rem' }"
            :pt="{
                mask: { class: '!z-[9999]' },
                root: { class: 'dark:bg-zinc-900 rounded-[2rem] shadow-2xl border-0' },
                content: { class: 'p-8 bg-transparent rounded-[2rem]' }
            }">
            <div class="flex flex-col items-center text-center">
                <div class="w-16 h-16 rounded-full bg-red-50 dark:bg-red-500/10 flex items-center justify-center mb-4 shadow-inner">
                    <i class="pi pi-exclamation-triangle text-3xl text-red-500"></i>
                </div>
                <span class="font-bold text-xl block mb-2 text-gray-800 dark:text-white">¿Eliminar tarea?</span>
                <p class="mb-6 text-gray-600 dark:text-gray-400 leading-relaxed text-sm">
                    ¿Seguro que quieres eliminar la tarea
                    <span class="font-semibold text-gray-700 dark:text-gray-200">"{{ selectedTask?.title }}"</span>?
                    Esta acción no se puede deshacer.
                </p>
                <div
                    v-if="selectedTaskTimeWarning"
                    class="mb-6 flex w-full items-start gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-left text-xs font-medium leading-relaxed text-amber-700 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300"
                >
                    <i class="pi pi-clock mt-0.5 text-[11px]"></i>
                    <span>{{ selectedTaskTimeWarning }}</span>
                </div>
                <div class="flex items-center gap-3 w-full">
                    <Button label="Cancelar" outlined severity="secondary" @click="cancelDeleteTask" class="w-full !rounded-xl font-semibold" />
                    <Button label="Sí, eliminar" severity="danger" @click="confirmDeleteTask" :loading="deletingTask" class="w-full !rounded-xl bg-red-500 border-red-500 hover:bg-red-600 font-semibold shadow-lg shadow-red-500/30" />
                </div>
            </div>
        </Dialog>

    </AppLayout>
</template>

<style scoped>
:deep(.p-tabview-nav-content) { background: transparent !important; }
:deep(.p-tabview-nav) { background: transparent !important; border-bottom: 1px solid theme('colors.gray.100') !important; padding: 0 0.5rem !important; }
.dark :deep(.p-tabview-nav) { border-bottom-color: theme('colors.zinc.800') !important; }

:deep(.p-tabview-nav-link) {
    background: transparent !important; border: none !important; border-bottom: 2px solid transparent !important;
    color: theme('colors.gray.500') !important; font-weight: 600; font-size: 0.95rem; padding: 1rem 1rem !important; transition: all 0.2s;
}

/* Modales diseño limpio/Apple */
:deep(.p-dialog-header) { color: theme('colors.gray.800') !important; }
.dark :deep(.p-dialog-header) { color: theme('colors.white') !important; }
:deep(.p-dialog-content) { color: theme('colors.gray.600') !important; }
.dark :deep(.p-dialog-content) { color: theme('colors.gray.300') !important; }

/* Descripción de la cotización (editor enriquecido o texto plano):
   conserva el acomodo original —enters, negritas, listas— sin desbordar. */
.quote-details-html {
    width: 100%;
    max-width: 100%;
    white-space: pre-wrap;
    overflow-wrap: break-word;
    word-break: normal;
}
.quote-details-html :deep(*) {
    max-width: 100%;
    word-break: normal !important;
    overflow-wrap: break-word !important;
    hyphens: none !important;
    text-align: left !important;
}
.quote-details-html :deep(p) { margin-bottom: 0.6em !important; }
.quote-details-html :deep(p:last-child) { margin-bottom: 0 !important; }
.quote-details-html :deep(ul) { list-style-type: disc !important; padding-left: 1.5em !important; margin-bottom: 0.6em !important; }
.quote-details-html :deep(ol) { list-style-type: decimal !important; padding-left: 1.5em !important; margin-bottom: 0.6em !important; }
.quote-details-html :deep(li) { margin-bottom: 0.25em !important; }
.quote-details-html :deep(strong),
.quote-details-html :deep(b) { font-weight: 700 !important; }
.quote-details-html :deep(em),
.quote-details-html :deep(i) { font-style: italic !important; }
.quote-details-html :deep(u) { text-decoration: underline !important; }
.quote-details-html :deep(h1) { font-size: 1.25rem !important; font-weight: 700 !important; margin-bottom: 0.4em !important; }
.quote-details-html :deep(h2) { font-size: 1.1rem !important; font-weight: 700 !important; margin-bottom: 0.4em !important; }
.quote-details-html :deep(h3) { font-size: 1rem !important; font-weight: 700 !important; margin-bottom: 0.4em !important; }
.quote-details-html :deep(blockquote) {
    border-left: 3px solid theme('colors.gray.300');
    padding-left: 0.75em;
    color: theme('colors.gray.500');
}
.quote-details-html :deep(img) { max-width: 100%; height: auto; }
</style>

<style>
.custom-scrollbar {
    scrollbar-width: thin; /* Firefox */
    scrollbar-color: rgba(156, 163, 175, 0.5) transparent; /* Firefox */
}

/* Webkit (Chrome, Safari, Edge) */
.custom-scrollbar::-webkit-scrollbar {
    width: 6px;
    height: 6px;
}

.custom-scrollbar::-webkit-scrollbar-track {
    background: transparent;
}

.custom-scrollbar::-webkit-scrollbar-thumb {
    background-color: rgba(156, 163, 175, 0.5);
    border-radius: 20px;
    border: 2px solid transparent; /* Crea un efecto de margen */
    background-clip: content-box;
    transition: background-color 0.3s;
}

.custom-scrollbar::-webkit-scrollbar-thumb:hover {
    background-color: rgba(156, 163, 175, 0.8);
}

/* Modo oscuro para el scrollbar */
.dark .custom-scrollbar::-webkit-scrollbar-thumb {
    background-color: rgba(82, 82, 91, 0.5); /* zinc-600 con opacidad */
}

.dark .custom-scrollbar::-webkit-scrollbar-thumb:hover {
    background-color: rgba(82, 82, 91, 0.8);
}
/* Ocultar flechas explícitamente */
.custom-scrollbar::-webkit-scrollbar-button {
    display: none;
    width: 0;
    height: 0;
}
</style>