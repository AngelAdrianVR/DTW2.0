<script setup>
import { ref, computed, nextTick, onMounted, onUnmounted } from 'vue';
import { Head, usePage, useForm, router, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

// Import PrimeVue components
import TabView from 'primevue/tabview';
import TabPanel from 'primevue/tabpanel';
import Avatar from 'primevue/avatar';
import Tag from 'primevue/tag';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import Checkbox from 'primevue/checkbox';
import Calendar from 'primevue/calendar';
import Dropdown from 'primevue/dropdown';
import InputSwitch from 'primevue/inputswitch';
import InputNumber from 'primevue/inputnumber';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';
import { formatCurrency, quoteFolio } from '@/utils/quoteMoney';

const page = usePage();

const toast = useToast();

const project = computed(() => page.props.project);
const totalTimeInvested = computed(() => page.props.totalTimeInvested);
const allUsers = computed(() => page.props.users || []);

// --- Detalles de la cotización (pestaña «Detalles») ---
const quote = computed(() => project.value?.quote || null);
const quoteServices = computed(() => quote.value?.items || []);
const quoteCurrency = computed(() => quote.value?.currency || 'MXN');
const formatQuoteMoney = (value) => formatCurrency(value, quoteCurrency.value);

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

onMounted(() => {
    timerInterval = setInterval(() => {
        currentTime.value = new Date();
    }, 60000); 
});

onUnmounted(() => {
    if (timerInterval) clearInterval(timerInterval);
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

// --- State para Modales ---
const isCreateTaskModalVisible = ref(false);
const isEditTaskModalVisible = ref(false);
const isDeleteTaskConfirmVisible = ref(false);
const deletingTask = ref(false);
const selectedTask = ref(null);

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
let activityKeySeed = 0;
const makeActivityKey = () => `activity-${++activityKeySeed}`;

// Las pendientes van arriba y las terminadas al final (sort estable).
const orderedActivities = (activities = []) =>
    [...activities].sort((a, b) => Number(Boolean(a.is_done)) - Number(Boolean(b.is_done)));

const sortFormActivities = (form) => {
    form.activities = orderedActivities(form.activities);
};

// Inserta una actividad: si se pasa `afterIndex` va justo después; si no,
// se coloca antes de las terminadas para que las pendientes queden arriba.
const addActivityRow = (form, afterIndex = null) => {
    const row = { id: null, title: '', is_done: false, _key: makeActivityKey() };
    const activities = [...form.activities];
    let insertAt;

    if (afterIndex === null) {
        const firstDone = activities.findIndex((activity) => activity.is_done);
        insertAt = firstDone === -1 ? activities.length : firstDone;
    } else {
        insertAt = Math.min(Math.max(afterIndex + 1, 0), activities.length);
    }

    activities.splice(insertAt, 0, row);
    form.activities = activities;

    return row;
};

const focusActivityField = async (prefix, index) => {
    await nextTick();
    const field = document.getElementById(`${prefix}-activity-title-${index}`);
    if (field) {
        field.focus();
        field.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
};

const addActivityAndFocus = (form, prefix, afterIndex = null) => {
    const row = addActivityRow(form, afterIndex);
    // Reacomoda las pendientes arriba antes de calcular el índice al que hay que llevar el foco.
    sortFormActivities(form);
    const index = form.activities.findIndex((activity) => activity._key === row._key);
    if (index !== -1) {
        focusActivityField(prefix, index);
    }
};

const removeActivityRow = (form, index) => {
    form.activities = form.activities.filter((_, i) => i !== index);
};

// Enter en una actividad crea la siguiente y lleva el foco a ella.
const handleActivityEnter = (event, form, prefix, index) => {
    if (event.isComposing) return;
    event.preventDefault();
    addActivityAndFocus(form, prefix, index);
};

// Al marcar una actividad se reordena: las terminadas bajan al final.
const handleActivityDoneChange = (form, activity, value) => {
    activity.is_done = Boolean(value);
    sortFormActivities(form);
};

// Ctrl/⌘+Enter agrega una actividad nueva; Ctrl/⌘+S guarda la tarea.
const handleTaskFormKeydown = (event, form, prefix) => {
    if (!(event.ctrlKey || event.metaKey)) return;

    if (event.key === 'Enter') {
        event.preventDefault();
        addActivityAndFocus(form, prefix);
    } else if (event.key.toLowerCase() === 's') {
        event.preventDefault();
        if (prefix === 'edit') {
            submitUpdateTask();
        } else {
            submitCreateTask();
        }
    }
};

const activityProgress = (task) => {
    const activities = task.activities || [];

    return {
        done: activities.filter((activity) => activity.is_done).length,
        total: activities.length,
    };
};

// En la tarjeta del kanban sólo se muestran las primeras actividades (máx. 2 renglones).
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
    if (project.value && project.value.tasks) {
        project.value.tasks.forEach(task => {
            if (groupedTasks[task.status]) {
                groupedTasks[task.status].push(task);
            }
        });
    }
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
            container: 'bg-gray-100 border-gray-200', 
            square: 'bg-gray-500', 
            text: 'text-gray-700'
        };
        case 'En proceso': return {
            container: 'bg-blue-50 border-blue-100', 
            square: 'bg-blue-500', 
            text: 'text-blue-800'
        };
        case 'Completada': return {
            container: 'bg-emerald-50 border-emerald-100', 
            square: 'bg-emerald-500', 
            text: 'text-emerald-800'
        };
        default: return {
            container: 'bg-gray-50 border-gray-200',
            square: 'bg-gray-400',
            text: 'text-gray-600'
        };
    }
}
</script>

<template>
    <AppLayout :title="project.name">
        <Head :title="'Proyecto: ' + project.name" />

        <div class="py-1">
             <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 mb-4">
                 <Link :href="route('projects.index')" class="inline-flex items-center justify-center w-10 h-10 rounded-full bg-white dark:bg-zinc-800 border border-gray-200 dark:border-zinc-700 shadow-sm hover:shadow-md hover:bg-gray-50 dark:hover:bg-zinc-700 transition-all duration-300">
                    <i class="pi pi-arrow-left text-gray-500 dark:text-gray-300"></i>
                </Link>
             </div>

            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <Toast />

                <div class="bg-white dark:bg-zinc-900 shadow-sm rounded-[2rem] p-6 md:p-8 border border-gray-100 dark:border-zinc-800">

                    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
                        <div>
                            <div class="flex flex-wrap items-center gap-4">
                                <Tag :value="project.status" :severity="getStatusSeverity(project.status)"/>
                                
                                <div class="flex items-center gap-2 text-cyan-600 dark:text-cyan-400 bg-cyan-50 dark:bg-cyan-900/20 px-3 py-1 rounded-full border border-cyan-100 dark:border-cyan-800 shadow-sm">
                                    <i class="pi pi-clock" style="font-size: 1rem"></i>
                                    <span class="font-bold text-base">{{ totalTimeInvested }}</span>
                                    
                                    <template v-if="project.budgeted_hours">
                                        <span class="w-px h-4 bg-cyan-200 dark:bg-cyan-800 mx-1"></span>
                                        <span class="text-sm font-semibold opacity-90" v-tooltip.top="'Horas Presupuestadas'">{{ project.budgeted_hours }}h presup.</span>
                                        
                                        <span class="w-px h-4 bg-cyan-200 dark:bg-cyan-800 mx-1"></span>
                                        <span v-if="timeDifference" 
                                              class="text-xs font-bold flex items-center gap-1 px-1.5 py-0.5 rounded-md"
                                              :class="timeDifference.isOverBudget ? 'bg-red-100 text-red-600 dark:bg-red-900/40 dark:text-red-400' : 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-400'"
                                              v-tooltip.top="timeDifference.isOverBudget ? 'Tiempo excedido' : 'Tiempo restante'">
                                            <i class="pi" :class="timeDifference.isOverBudget ? 'pi-arrow-up' : 'pi-arrow-down'" style="font-size: 0.65rem"></i>
                                            {{ timeDifference.text }}
                                        </span>
                                    </template>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 mt-4">
                                <div v-for="item in timeInvestedByUser" :key="item.user.id" class="flex items-center gap-2 bg-gray-50 dark:bg-zinc-800/50 rounded-full pl-1 pr-3 py-1 border border-gray-100 dark:border-zinc-700 shadow-sm">
                                    <Avatar :image="item.user.profile_photo_url" shape="circle" size="normal" v-tooltip.top="item.user.name" />
                                    <span class="text-xs font-semibold text-gray-600 dark:text-gray-300">{{ item.formattedTime }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-3 w-full md:w-auto">
                            <Button icon="pi pi-pencil" class="p-button-outlined p-button-secondary p-button-rounded" v-tooltip.top="'Editar Detalles'" @click="$inertia.visit(route('projects.edit', project.id))" />
                            <Button label="Nueva tarea" icon="pi pi-plus" class="p-button-rounded p-button-primary !text-[var(--primary-text-color)] flex-1 md:flex-none" @click="openCreateTaskModal" />
                        </div>
                    </div>

                    <TabView class="custom-tabview">
                        <TabPanel header="Tareas">
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mt-6">
                                <!-- Clase kanban-column y data-status agregados para detectar el drop en móviles -->
                                <div v-for="status in statuses" :key="status" 
                                     class="flex flex-col bg-gray-50/50 dark:bg-zinc-800/30 rounded-3xl border border-gray-100 dark:border-zinc-800/50 h-full kanban-column" 
                                     :data-status="status"
                                     @dragover.prevent @drop="onDrop(status)">
                                    
                                    <div class="p-4 sticky top-0 bg-transparent z-10 flex justify-center pointer-events-none">
                                        <div class="flex items-center gap-3 px-4 py-2 rounded-xl border shadow-sm transition-all bg-white dark:bg-zinc-900 border-gray-200 dark:border-zinc-800" :class="getKanbanHeaderStyle(status).container">
                                            <div class="w-3.5 h-3.5 rounded-md shadow-sm" :class="getKanbanHeaderStyle(status).square"></div>
                                            <span class="text-lg font-bold font-mono tracking-tight" :class="getKanbanHeaderStyle(status).text">
                                                {{ tasksByStatus[status].length }}
                                            </span>
                                            <span class="text-[10px] font-bold uppercase tracking-wider opacity-60 ml-1 translate-y-[1px]" :class="getKanbanHeaderStyle(status).text">
                                                {{ status }}
                                            </span>
                                        </div>
                                    </div>

                                    <div class="px-3 pb-3 space-y-3 overflow-y-auto max-h-[55vh] custom-scrollbar overflow-x-hidden">
                                        <div v-for="task in tasksByStatus[status]" :key="task.id"
                                             draggable="true"
                                             @dragstart="onDragStart(task)"
                                             @touchstart="onTouchStart($event, task)"
                                             @touchmove="onTouchMove($event)"
                                             @touchend="onTouchEnd($event)"
                                             @click="openEditTaskModal(task)"
                                             class="group flex flex-col h-52 bg-white dark:bg-zinc-900 p-4 rounded-2xl border border-gray-200/50 dark:border-zinc-800 shadow-sm cursor-grab active:cursor-grabbing hover:shadow-md hover:-translate-y-0.5 transition-all duration-300 relative select-none touch-manipulation overflow-hidden">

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
                                                        <i class="pi pi-clock" style="font-size: 0.7rem"></i>
                                                        <span>{{ task.total_hours_invested || '00:00' }} hrs</span>
                                                    </div>
                                                    
                                                    <Avatar v-if="task.assignee" :image="task.assignee.profile_photo_url" shape="circle" size="small" class="border-2 border-white dark:border-zinc-800 shadow-sm" v-tooltip.left="task.assignee.name" />
                                                    <div v-else class="w-6 h-6 rounded-full bg-gray-100 dark:bg-zinc-800 flex items-center justify-center text-gray-400 border border-gray-200 dark:border-zinc-700">
                                                        <i class="pi pi-user text-[10px]"></i>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div v-if="tasksByStatus[status].length === 0" class="flex flex-col items-center justify-center py-12 opacity-40">
                                            <i class="pi pi-inbox text-3xl text-gray-300 dark:text-gray-600 mb-2"></i>
                                            <p class="text-xs font-medium text-gray-400 dark:text-gray-500">Vacío</p>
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
                                                <p v-if="quote?.description" class="mt-1 text-xs text-gray-500 dark:text-gray-400 leading-relaxed whitespace-pre-wrap break-words">{{ cleanText(quote.description) }}</p>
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
                                                <p v-else class="rounded-xl bg-gray-50/70 dark:bg-zinc-800/30 px-4 py-5 text-center text-xs italic text-gray-400 dark:text-gray-500">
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

        <Dialog v-model:visible="isCreateTaskModalVisible" modal header=" " :style="{ width: '34rem' }" 
            :pt="{ 
                root: { class: 'dark:bg-zinc-900 rounded-[2rem] shadow-2xl border-0' },
                header: { class: 'pt-6 px-8 pb-0 bg-transparent rounded-t-[2rem]' },
                content: { class: 'px-8 pb-8 pt-2 bg-transparent rounded-b-[2rem] max-h-[80vh] overflow-y-auto custom-scrollbar' }
            }">
            <template #header>
                <div class="flex items-center gap-3 w-full mb-1">
                    <div class="w-10 h-10 rounded-full bg-cyan-100 dark:bg-cyan-900/50 flex items-center justify-center">
                        <i class="pi pi-plus text-cyan-600 dark:text-cyan-400 text-lg font-bold"></i>
                    </div>
                    <span class="text-2xl font-bold text-gray-800 dark:text-white tracking-tight">Nueva tarea</span>
                </div>
            </template>
            <form @submit.prevent="submitCreateTask" @keydown="handleTaskFormKeydown($event, createTaskForm, 'create')" class="flex flex-col gap-1.5 mt-1">
                <div class="flex flex-col gap-1">
                    <label for="title" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Título <span class="text-red-500">*</span></label>
                    <InputText id="title" v-model="createTaskForm.title" class="w-full !rounded-xl" :class="{'p-invalid': createTaskForm.errors.title }" placeholder="Ej: Diseñar mockup" required />
                </div>
                <div class="flex flex-col gap-1">
                    <div class="flex items-center justify-between">
                        <label class="text-sm font-semibold text-gray-700 dark:text-gray-300">Actividades</label>
                        <Button type="button" label="Agregar" icon="pi pi-plus" text size="small"
                                class="!rounded-lg text-xs font-semibold" @click="addActivityAndFocus(createTaskForm, 'create')" />
                    </div>
                    <div v-if="createTaskForm.activities.length" class="flex flex-col gap-1.5">
                        <div v-for="(activity, index) in createTaskForm.activities" :key="activity._key" class="flex items-start gap-2">
                            <Checkbox :modelValue="activity.is_done" :binary="true" :inputId="`create-activity-done-${index}`"
                                      class="mt-2 shrink-0"
                                      @update:modelValue="handleActivityDoneChange(createTaskForm, activity, $event)" />
                            <Textarea v-model="activity.title" :id="`create-activity-title-${index}`" rows="1" autoResize
                                      class="flex-1 !rounded-xl !py-1.5 !text-sm"
                                      :class="{ 'line-through text-gray-400 dark:text-gray-500': activity.is_done }"
                                      placeholder="Ej: Maquetar la portada"
                                      @keydown.enter.exact="handleActivityEnter($event, createTaskForm, 'create', index)" />
                            <Button type="button" icon="pi pi-trash" text severity="danger"
                                    class="!rounded-lg !p-2" @click="removeActivityRow(createTaskForm, index)" />
                        </div>
                        <p class="text-[11px] text-gray-400 dark:text-gray-500">
                            Enter en una actividad crea la siguiente · Ctrl+Enter agrega una nueva · Shift+Enter salto de línea · Ctrl+S guarda
                        </p>
                    </div>
                    <p v-else class="rounded-xl border border-dashed border-gray-200 dark:border-zinc-700 px-3 py-2 text-xs italic text-gray-400 dark:text-gray-500">
                        Agrega las actividades que hay que realizar en esta tarea.
                    </p>
                </div>
                <div class="flex flex-col gap-1">
                    <label for="assignee" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Asignar a <span class="text-red-500">*</span></label>
                    <Dropdown id="assignee" v-model="createTaskForm.assigned_to" :options="allUsers" optionLabel="name" optionValue="id" placeholder="Seleccionar" class="w-full !rounded-xl" :class="{'p-invalid': createTaskForm.errors.assigned_to }" filter required />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div class="flex flex-col gap-1">
                        <label for="start_date" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Inicio</label>
                        <Calendar id="start_date" v-model="createTaskForm.start_date" dateFormat="yy-mm-dd" class="w-full !rounded-xl" />
                    </div>
                    <div class="flex flex-col gap-1">
                        <label for="end_date" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Término</label>
                        <Calendar id="end_date" v-model="createTaskForm.end_date" dateFormat="yy-mm-dd" class="w-full !rounded-xl" />
                    </div>
                </div>
                 <div class="flex items-center justify-between bg-gray-50 dark:bg-zinc-800/50 px-4 py-3 rounded-2xl border border-gray-100 dark:border-zinc-700 mt-0.5">
                     <div class="flex items-center gap-2">
                         <i class="pi pi-flag-fill" :class="createTaskForm.is_high_priority ? 'text-red-500 drop-shadow-sm' : 'text-gray-300 dark:text-gray-600'"></i>
                         <span class="text-sm font-semibold text-gray-700 dark:text-gray-300">Marcar como Alta Prioridad</span>
                     </div>
                     <InputSwitch v-model="createTaskForm.is_high_priority" />
                </div>
                <div class="flex justify-end gap-3 mt-2">
                    <Button label="Cancelar" text severity="secondary" class="!rounded-xl font-medium" @click="isCreateTaskModalVisible = false" />
                    <Button label="Crear tarea" icon="pi pi-check" type="submit" :loading="createTaskForm.processing" class="!rounded-xl font-medium !text-[var(--primary-text-color)]" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="isEditTaskModalVisible" modal header=" " :style="{ width: '50rem' }" 
            :pt="{ 
                root: { class: 'dark:bg-zinc-900 rounded-[2rem] shadow-2xl border-0' },
                header: { class: 'pt-6 px-8 pb-0 bg-transparent rounded-t-[2rem]' },
                content: { class: 'px-8 pb-8 pt-2 bg-transparent rounded-b-[2rem] max-h-[80vh] overflow-y-auto custom-scrollbar' }
            }">
             <template #header>
                <div class="flex items-center gap-3 w-full mb-1">
                    <div class="w-10 h-10 rounded-full bg-gray-100 dark:bg-gray-500/20 flex items-center justify-center">
                        <i class="pi pi-pencil text-gray-600 dark:text-gray-400 text-lg font-bold"></i>
                    </div>
                    <span class="text-2xl font-bold text-gray-800 dark:text-white tracking-tight">Editar Tarea</span>
                </div>
            </template>
            <form @submit.prevent="submitUpdateTask" @keydown="handleTaskFormKeydown($event, editTaskForm, 'edit')" class="flex flex-col gap-1.5 mt-0">
                <div class="flex flex-col gap-1">
                    <label for="edit-title" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Título <span class="text-red-500">*</span></label>
                    <InputText id="edit-title" v-model="editTaskForm.title" class="w-full !rounded-xl" :class="{'p-invalid': editTaskForm.errors.title }" required />
                </div>
                <div class="flex flex-col gap-1">
                    <div class="flex items-center justify-between">
                        <label class="text-sm font-semibold text-gray-700 dark:text-gray-300">Actividades</label>
                        <Button type="button" label="Agregar" icon="pi pi-plus" text size="small"
                                class="!rounded-lg text-xs font-semibold" @click="addActivityAndFocus(editTaskForm, 'edit')" />
                    </div>
                    <div v-if="editTaskForm.activities.length" class="flex flex-col gap-1.5">
                        <div v-for="(activity, index) in editTaskForm.activities" :key="activity._key" class="flex items-start gap-2">
                            <Checkbox :modelValue="activity.is_done" :binary="true" :inputId="`edit-activity-done-${index}`"
                                      class="mt-2 shrink-0"
                                      @update:modelValue="handleActivityDoneChange(editTaskForm, activity, $event)" />
                            <Textarea v-model="activity.title" :id="`edit-activity-title-${index}`" rows="1" autoResize
                                      class="flex-1 !rounded-xl !py-1.5 !text-sm"
                                      :class="{ 'line-through text-gray-400 dark:text-gray-500': activity.is_done }"
                                      placeholder="Actividad de la tarea"
                                      @keydown.enter.exact="handleActivityEnter($event, editTaskForm, 'edit', index)" />
                            <Button type="button" icon="pi pi-trash" text severity="danger"
                                    class="!rounded-lg !p-2" @click="removeActivityRow(editTaskForm, index)" />
                        </div>
                        <p class="text-[11px] text-gray-400 dark:text-gray-500">
                            Enter en una actividad crea la siguiente · Ctrl+Enter agrega una nueva · Shift+Enter salto de línea · Ctrl+S guarda
                        </p>
                    </div>
                    <p v-else class="rounded-xl border border-dashed border-gray-200 dark:border-zinc-700 px-3 py-2 text-xs italic text-gray-400 dark:text-gray-500">
                        Agrega las actividades que hay que realizar en esta tarea.
                    </p>
                </div>
                <div class="flex flex-col gap-1">
                    <label for="edit-assignee" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Asignar a <span class="text-red-500">*</span></label>
                    <Dropdown id="edit-assignee" v-model="editTaskForm.assigned_to" :options="allUsers" optionLabel="name" optionValue="id" placeholder="Seleccionar" class="w-full !rounded-xl" :class="{'p-invalid': editTaskForm.errors.assigned_to }" filter required />
                </div>
                
                <div class="grid grid-cols-2 gap-3">
                    <div class="flex flex-col gap-1">
                        <label for="edit-start_date" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Inicio</label>
                        <Calendar id="edit-start_date" v-model="editTaskForm.start_date" dateFormat="yy-mm-dd" class="w-full !rounded-xl" />
                    </div>
                    <div class="flex flex-col gap-1">
                        <label for="edit-end_date" class="text-sm font-semibold text-gray-700 dark:text-gray-300">Término</label>
                        <Calendar id="edit-end_date" v-model="editTaskForm.end_date" dateFormat="yy-mm-dd" class="w-full !rounded-xl" />
                    </div>
                </div>

                <!-- Sección: Edición de Tiempos Registrados -->
                <div v-if="editTaskForm.time_logs && editTaskForm.time_logs.length > 0" class="flex flex-col gap-2 pt-2 border-t border-gray-100 dark:border-zinc-800">
                    <div class="flex justify-between items-center mb-1">
                        <label class="text-sm font-semibold text-gray-700 dark:text-gray-300">Tiempos Registrados</label>
                        <span class="text-[10px] bg-gray-100 dark:bg-zinc-800 text-gray-500 px-2 py-1 rounded-full font-bold uppercase">{{ editTaskForm.time_logs.length }} sesiones</span>
                    </div>
                    
                    <div class="max-h-44 overflow-y-auto overflow-x-hidden pr-2 custom-scrollbar flex flex-col gap-2">
                        <div v-for="(log, index) in editTaskForm.time_logs" :key="log.id" class="flex items-center justify-between bg-gray-50/50 dark:bg-zinc-800/30 px-3 py-2 rounded-2xl border border-gray-200/60 dark:border-zinc-700 shadow-sm transition-all hover:bg-gray-50">
                            <div class="flex flex-col">
                                <span class="text-xs text-gray-600 dark:text-gray-300 font-semibold"><i class="pi pi-calendar mr-1.5 text-gray-400"></i>{{ formatDateTime(log.start_time) }}</span>
                                <span class="text-[11px] font-medium text-gray-500 dark:text-gray-500 ml-4.5 mt-0.5" v-if="log.end_time">Terminó a las {{ formatDateTime(log.end_time).split(',')[1] }}</span>
                                <span class="text-[11px] font-bold text-cyan-600 dark:text-cyan-400 ml-4 mt-0.5 animate-pulse" v-else>
                                    En progreso ({{ getOngoingDuration(log.start_time) }})...
                                </span>
                            </div>
                            <div class="flex items-center gap-2">
                                <InputNumber fluid v-model="editTaskForm.time_logs[index].duration_minutes" :min="0" suffix=" min" class="w-24 !rounded-lg" inputClass="!text-sm !py-1.5 font-bold text-center bg-white dark:bg-zinc-900 border-gray-200" :disabled="!log.end_time" />
                            </div>
                        </div>
                    </div>
                    <small class="text-gray-400 text-[11px] mt-0"><i class="pi pi-info-circle mr-1"></i>Puedes ajustar los minutos de las sesiones terminadas.</small>
                </div>

                <div class="flex items-center justify-between bg-gray-50 dark:bg-zinc-800/50 px-4 py-3 rounded-2xl border border-gray-100 dark:border-zinc-700 mt-0.5">
                     <div class="flex items-center gap-2">
                         <i class="pi pi-flag-fill" :class="editTaskForm.is_high_priority ? 'text-red-500 drop-shadow-sm' : 'text-gray-300 dark:text-gray-600'"></i>
                         <span class="text-sm font-semibold text-gray-700 dark:text-gray-300">Marcar como Alta Prioridad</span>
                     </div>
                     <InputSwitch v-model="editTaskForm.is_high_priority" />
                </div>
                
                <div class="flex justify-between mt-3 bg-gray-50 dark:bg-zinc-900/50 -mx-8 -mb-8 px-6 py-4 rounded-b-[2rem] border-t border-gray-100 dark:border-zinc-800">
                    <Button label="Eliminar" icon="pi pi-trash" severity="danger" text @click="askDeleteTask" class="!rounded-xl hover:bg-red-50 dark:hover:bg-red-900/20 font-semibold px-4" />
                    <div class="flex gap-3">
                        <Button label="Cancelar" text severity="secondary" class="!rounded-xl font-medium" @click="isEditTaskModalVisible = false" />
                        <Button label="Guardar" icon="pi pi-check" type="submit" :loading="editTaskForm.processing" class="!text-[var(--primary-text-color)] !rounded-xl" />
                    </div>
                </div>
            </form>
        </Dialog>

        <!-- Confirmación antes de eliminar la tarea -->
        <Dialog v-model:visible="isDeleteTaskConfirmVisible" modal :showHeader="false" :style="{ width: '26rem' }"
            :pt="{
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
                    El tiempo invertido se descontará automáticamente del proyecto. Esta acción no se puede deshacer.
                </p>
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