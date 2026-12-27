<script setup>
import { computed, nextTick, ref } from 'vue';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import DatePicker from 'primevue/datepicker';
import Dropdown from 'primevue/dropdown';
import InputSwitch from 'primevue/inputswitch';
import InputNumber from 'primevue/inputnumber';
import ConfirmDialog from 'primevue/confirmdialog';
import { useConfirm } from 'primevue/useconfirm';

/**
 * Modal para crear o editar una tarea del proyecto (Project/Show).
 *
 * Comparte el lenguaje visual del asistente de tareas (ActiveTaskAssistant):
 * encabezado con gradiente azul, etiquetas micro en mayúsculas, tarjetas
 * redondeadas y un pie fijo con las acciones. La lógica del checklist (agregar,
 * ordenar pendientes arriba, Enter para crear la siguiente, Ctrl+S para
 * guardar) vive aquí y opera sobre el `useForm` que recibe como prop.
 */
const props = defineProps({
    visible: { type: Boolean, default: false },
    mode: { type: String, default: 'create' }, // 'create' | 'edit'
    form: { type: Object, required: true },
    users: { type: Array, default: () => [] },
    projectName: { type: String, default: '' },
    taskStatus: { type: String, default: null },
    formatDateTime: {
        type: Function,
        default: (value) => (value ? new Date(value).toLocaleString('es-MX') : ''),
    },
    getOngoingDuration: { type: Function, default: () => '0 m' },
});

const emit = defineEmits(['update:visible', 'submit', 'delete']);

const confirm = useConfirm();

const isEdit = computed(() => props.mode === 'edit');
const prefix = computed(() => (isEdit.value ? 'edit' : 'create'));

// --- Actividades ---------------------------------------------------------------
// Las pendientes van arriba y las terminadas al final (sort estable).
const orderedActivities = (activities = []) =>
    [...activities].sort((a, b) => Number(Boolean(a.is_done)) - Number(Boolean(b.is_done)));

let activityKeySeed = 0;
// Prefijo distinto al de las actividades existentes (`activity-{id}`) para que
// nunca choquen las llaves de Vue al agregar filas nuevas en una tarea ya guardada.
const makeActivityKey = () => `new-activity-${++activityKeySeed}`;

const sortFormActivities = () => {
    props.form.activities = orderedActivities(props.form.activities);
};

const focusActivityField = async (index) => {
    await nextTick();
    const field = document.getElementById(`${prefix.value}-activity-title-${index}`);
    if (field) {
        field.focus();
        field.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
};

// Si se pasa `afterIndex` inserta justo después; si no, antes de las terminadas
// para que las pendientes sigan quedando arriba.
const addActivityAndFocus = (afterIndex = null) => {
    const activities = [...(props.form.activities || [])];
    const row = { id: null, title: '', is_done: false, _key: makeActivityKey() };
    let insertAt;

    if (afterIndex === null) {
        const firstDone = activities.findIndex((activity) => activity.is_done);
        insertAt = firstDone === -1 ? activities.length : firstDone;
    } else {
        insertAt = Math.min(Math.max(afterIndex + 1, 0), activities.length);
    }

    activities.splice(insertAt, 0, row);
    props.form.activities = activities;

    // Reacomoda las pendientes arriba antes de calcular el índice al que hay que llevar el foco.
    sortFormActivities();
    const index = props.form.activities.findIndex((activity) => activity._key === row._key);
    if (index !== -1) {
        focusActivityField(index);
    }
};

// Confirmación antes de quitar una actividad del checklist. Las filas nuevas
// desaparecen del formulario al instante; las ya guardadas se borran al guardar
// la tarea (TaskController::syncActivities elimina las que no se envían).
const removeActivityRow = (index) => {
    const activity = (props.form.activities || [])[index];
    if (!activity) return;

    const rawTitle = (activity.title || '').trim();
    const subject = rawTitle
        ? `la actividad "${rawTitle.length > 60 ? `${rawTitle.slice(0, 57).trimEnd()}…` : rawTitle}"`
        : 'esta actividad';

    confirm.require({
        header: 'Eliminar actividad',
        message: activity.id
            ? `¿Eliminar ${subject}? Se borrará al guardar los cambios.`
            : `¿Eliminar ${subject}?`,
        icon: 'pi pi-exclamation-triangle',
        rejectProps: { label: 'Cancelar', severity: 'secondary', outlined: true },
        acceptProps: { label: 'Eliminar', severity: 'danger' },
        accept: () => {
            props.form.activities = props.form.activities.filter((item) => item !== activity);
        },
    });
};

// Enter en una actividad crea la siguiente y lleva el foco a ella.
const handleActivityEnter = (event, index) => {
    if (event.isComposing) return;
    event.preventDefault();
    addActivityAndFocus(index);
};

// Al marcar una actividad se reordena: las terminadas bajan al final.
const handleActivityDoneChange = (activity, value) => {
    activity.is_done = Boolean(value);
    sortFormActivities();
};

// Ctrl/⌘+Enter agrega una actividad nueva; Ctrl/⌘+S guarda la tarea.
const handleFormKeydown = (event) => {
    if (!(event.ctrlKey || event.metaKey)) return;

    if (event.key === 'Enter') {
        event.preventDefault();
        addActivityAndFocus();
    } else if (event.key.toLowerCase() === 's') {
        event.preventDefault();
        emit('submit');
    }
};
// Las completadas se ocultan por defecto para no saturar la lista editable.
const showDoneActivities = ref(false);

const activityRows = computed(() => {
    const rows = (props.form.activities || []).map((activity, index) => ({ activity, index }));

    return showDoneActivities.value ? rows : rows.filter((row) => !row.activity.is_done);
});

const doneActivitiesCount = computed(
    () => (props.form.activities || []).filter((activity) => activity.is_done).length,
);

// Sólo se muestra la sesión en curso; las sesiones cerradas quedan ocultas
// detrás de un botón para no saturar el modal de edición.
const showPreviousTimeLogs = ref(false);

const ongoingTimeLog = computed(() => {
    const logs = props.form.time_logs || [];
    const index = logs.findIndex((log) => !log.end_time);

    return index === -1 ? null : { log: logs[index], index };
});

const previousTimeLogs = computed(() =>
    (props.form.time_logs || []).filter((log) => log.end_time),
);

// --- Derivados -----------------------------------------------------------------
const activityStats = computed(() => {
    const filled = (props.form.activities || []).filter(
        (activity) => (activity.title || '').trim() !== '',
    );
    const done = filled.filter((activity) => activity.is_done).length;

    return {
        done,
        total: filled.length,
        percent: filled.length ? Math.round((done / filled.length) * 100) : 0,
    };
});

// Ficha informativa del estado: cambiarlo se hace arrastrando la tarjeta en el
// kanban o desde el asistente de tareas.
const STATUS_META = {
    Pendiente: {
        icon: 'pi pi-clock',
        chipClass:
            'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-300',
    },
    'En proceso': {
        icon: 'pi pi-play',
        chipClass:
            'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-300',
    },
    Completada: {
        icon: 'pi pi-check-circle',
        chipClass:
            'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300',
    },
};

const statusMeta = computed(() => {
    const key = props.taskStatus;

    return key && STATUS_META[key] ? { label: key, ...STATUS_META[key] } : null;
});

const dialogPt = {
    root: {
        class: 'bg-white dark:bg-zinc-900 rounded-[2rem] shadow-2xl shadow-zinc-900/20 dark:shadow-black/50 border-0 overflow-hidden',
    },
    header: {
        class: 'px-5 pt-5 pb-4 border-b border-gray-100 dark:border-zinc-800 bg-gradient-to-br from-blue-50 via-white to-white dark:from-blue-950/30 dark:via-zinc-900 dark:to-zinc-900',
    },
    content: {
        // El pie vive fuera del scroll (#footer), por eso el alto disponible descuenta header + footer.
        class: 'px-5 py-5 bg-transparent max-h-[calc(100dvh-12.5rem)] overflow-y-auto custom-scrollbar',
    },
    footer: {
        // Fondo sólido y esquinas inferiores redondeadas para que el pie se vea continuo con la tarjeta.
        class: 'px-5 py-4 flex items-center justify-between gap-3 rounded-b-[2rem] border-t border-gray-100 dark:border-zinc-800 bg-white dark:bg-zinc-900',
    },
};

const close = () => emit('update:visible', false);
</script>

<template>
    <Dialog
        :visible="visible"
        modal
        :style="{ width: isEdit ? '52rem' : '36rem', maxWidth: 'calc(100vw - 1.5rem)' }"
        :pt="dialogPt"
        @update:visible="emit('update:visible', $event)"
    >
        <template #header>
            <div class="flex min-w-0 flex-1 flex-col gap-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="relative flex h-2.5 w-2.5">
                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-blue-400 opacity-75"></span>
                        <span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-blue-500"></span>
                    </span>
                    <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-blue-600 dark:text-blue-400">
                        {{ isEdit ? 'Editar tarea' : 'Nueva tarea' }}
                    </p>
                    <span
                        v-if="statusMeta"
                        :title="isEdit
                            ? 'El estado se cambia arrastrando la tarjeta en el kanban o desde el asistente de tareas'
                            : 'Las tareas nuevas inician como Pendiente'"
                        class="ml-auto mr-2 inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide"
                        :class="statusMeta.chipClass"
                    >
                        <i :class="statusMeta.icon" class="text-[10px]"></i>
                        {{ statusMeta.label }}
                    </span>
                </div>
                <h2 class="flex min-w-0 items-center gap-2 text-lg font-bold leading-snug text-gray-900 dark:text-white">
                    <i class="pi pi-folder-open shrink-0 text-sm text-gray-400 dark:text-zinc-500"></i>
                    <span class="truncate">{{ projectName || (isEdit ? 'Detalles de la tarea' : 'Agrega una nueva tarea') }}</span>
                </h2>
            </div>
        </template>

        <form
            :id="`${prefix}-task-form`"
            class="flex flex-col gap-5"
            @submit.prevent="emit('submit')"
            @keydown="handleFormKeydown"
        >
            <!-- Título -->
            <section>
                <label
                    :for="`${prefix}-title`"
                    class="mb-2 block text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500"
                >
                    Título <span class="text-red-400">*</span>
                </label>
                <InputText
                    :id="`${prefix}-title`"
                    v-model="form.title"
                    class="w-full !rounded-2xl !px-4 !py-3 !text-base !font-semibold"
                    :class="{ 'p-invalid': form.errors.title }"
                    placeholder="Ej: Diseñar mockup de la portada"
                    required
                />
                <small
                    v-if="form.errors.title"
                    class="mt-1.5 flex items-center gap-1.5 text-[11px] font-semibold text-red-500"
                >
                    <i class="pi pi-exclamation-circle text-[10px]"></i>
                    {{ form.errors.title }}
                </small>
            </section>

            <!-- Actividades -->
            <section>
                <div class="mb-2 flex items-center justify-between gap-2">
                    <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                        Actividades
                    </p>
                    <div class="flex items-center gap-1.5">
                        <span
                            v-if="form.activities.length"
                            class="text-[11px] font-bold tabular-nums text-gray-500 dark:text-zinc-400"
                        >
                            {{ activityStats.done }}/{{ activityStats.total }}
                        </span>
                        <Button
                            type="button"
                            label="Agregar"
                            icon="pi pi-plus"
                            text
                            size="small"
                            class="!rounded-full !px-3 !py-1 !text-[11px] !font-bold"
                            @click="addActivityAndFocus()"
                        />
                    </div>
                </div>

                <template v-if="form.activities.length">
                    <div class="mb-3 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-zinc-800">
                        <div
                            class="h-full rounded-full bg-blue-500 transition-all duration-500"
                            :style="{ width: `${activityStats.percent}%` }"
                        ></div>
                    </div>
                    <div class="flex flex-col gap-2">
                        <div
                            v-for="row in activityRows"
                            :key="row.activity._key"
                            class="flex items-start gap-2 rounded-2xl border px-3 py-2 transition-colors"
                            :class="row.activity.is_done
                                ? 'border-gray-100 bg-gray-50/70 dark:border-zinc-800 dark:bg-zinc-800/30'
                                : 'border-gray-100 bg-white dark:border-zinc-800 dark:bg-zinc-800/40'"
                        >
                            <button
                                type="button"
                                :aria-label="row.activity.is_done ? 'Marcar como pendiente' : 'Marcar como completada'"
                                :aria-pressed="row.activity.is_done"
                                class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full transition-colors hover:bg-gray-100 dark:hover:bg-zinc-700/60"
                                @click="handleActivityDoneChange(row.activity, !row.activity.is_done)"
                            >
                                <i
                                    class="text-lg"
                                    :class="row.activity.is_done
                                        ? 'pi pi-check-circle text-emerald-500'
                                        : 'pi pi-circle text-gray-300 dark:text-zinc-600'"
                                ></i>
                            </button>
                            <Textarea
                                v-model="row.activity.title"
                                :id="`${prefix}-activity-title-${row.index}`"
                                rows="1"
                                autoResize
                                class="flex-1 !rounded-xl !px-2.5 !py-1.5 !text-sm"
                                :class="{ 'line-through !text-gray-400 dark:!text-zinc-500': row.activity.is_done }"
                                placeholder="Ej: Maquetar la portada"
                                @keydown.enter.exact="handleActivityEnter($event, row.index)"
                            />
                            <button
                                type="button"
                                :aria-label="`Quitar actividad ${row.index + 1}`"
                                class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-gray-300 transition-colors hover:bg-red-50 hover:text-red-500 dark:text-zinc-600 dark:hover:bg-red-950/30 dark:hover:text-red-400"
                                @click="removeActivityRow(row.index)"
                            >
                                <i class="pi pi-trash text-xs"></i>
                            </button>
                        </div>

                        <p
                            v-if="!activityRows.length"
                            class="flex items-center justify-center gap-2 rounded-2xl border border-dashed border-emerald-200 bg-emerald-50/60 px-4 py-3 text-xs font-semibold text-emerald-600 dark:border-emerald-900/50 dark:bg-emerald-950/20 dark:text-emerald-400"
                        >
                            <i class="pi pi-check-circle"></i>
                            Todas las actividades están completadas
                        </p>

                        <button
                            v-if="doneActivitiesCount"
                            type="button"
                            :aria-expanded="showDoneActivities"
                            class="inline-flex items-center gap-1.5 self-start rounded-full px-1 py-0.5 text-[11px] font-bold text-blue-600 transition-colors hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300"
                            @click="showDoneActivities = !showDoneActivities"
                        >
                            <i class="pi text-[10px]" :class="showDoneActivities ? 'pi-eye-slash' : 'pi-eye'"></i>
                            {{ showDoneActivities ? 'Ocultar completadas' : `Mostrar completadas (${doneActivitiesCount})` }}
                        </button>

                        <p class="text-[11px] text-gray-400 dark:text-zinc-500">
                            Enter crea la siguiente actividad · Ctrl + Enter agrega una nueva · Ctrl + S guarda
                        </p>
                    </div>
                </template>
                <div
                    v-else
                    class="flex flex-col items-center justify-center gap-2 rounded-2xl border border-dashed border-gray-200 px-4 py-5 text-center dark:border-zinc-700"
                >
                    <i class="pi pi-list text-lg text-gray-300 dark:text-zinc-600"></i>
                    <p class="text-xs text-gray-400 dark:text-zinc-500">
                        Divide la tarea en pasos para medir tu avance.
                    </p>
                    <button
                        type="button"
                        class="mt-0.5 inline-flex items-center gap-1.5 rounded-full border border-blue-200 bg-blue-50 px-3 py-1.5 text-[11px] font-bold text-blue-700 transition-colors hover:bg-blue-100 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-300 dark:hover:bg-blue-950/50"
                        @click="addActivityAndFocus()"
                    >
                        <i class="pi pi-plus text-[10px]"></i>
                        Agregar actividad
                    </button>
                </div>
            </section>

            <!-- Detalles -->
            <section>
                <p class="mb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                    Detalles
                </p>
                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                        <label
                            :for="`${prefix}-assignee`"
                            class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500"
                        >
                            Responsable <span class="text-red-400">*</span>
                        </label>
                        <Dropdown
                            :inputId="`${prefix}-assignee`"
                            v-model="form.assigned_to"
                            :options="users"
                            optionLabel="name"
                            optionValue="id"
                            placeholder="Seleccionar"
                            filter
                            required
                            class="mt-1.5 w-full"
                            :class="{ 'p-invalid': form.errors.assigned_to }"
                        />
                        <small
                            v-if="form.errors.assigned_to"
                            class="mt-1.5 flex items-center gap-1.5 text-[11px] font-semibold text-red-500"
                        >
                            <i class="pi pi-exclamation-circle text-[10px]"></i>
                            {{ form.errors.assigned_to }}
                        </small>
                    </div>

                    <div class="flex items-center justify-between gap-3 rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                        <div>
                            <p class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500">
                                Prioridad
                            </p>
                            <p
                                class="mt-1 flex items-center gap-1.5 text-sm font-semibold"
                                :class="form.is_high_priority
                                    ? 'text-red-500 dark:text-red-400'
                                    : 'text-gray-700 dark:text-zinc-200'"
                            >
                                <i
                                    :class="form.is_high_priority ? 'pi pi-flag-fill' : 'pi pi-flag'"
                                    class="text-xs"
                                ></i>
                                {{ form.is_high_priority ? 'Alta' : 'Normal' }}
                            </p>
                        </div>
                        <InputSwitch v-model="form.is_high_priority" :inputId="`${prefix}-priority`" />
                    </div>

                    <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                        <label
                            :for="`${prefix}-start`"
                            class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500"
                        >
                            Inicio
                        </label>
                        <DatePicker
                            :inputId="`${prefix}-start`"
                            v-model="form.start_date"
                            dateFormat="yy-mm-dd"
                            showIcon
                            iconDisplay="input"
                            fluid
                            placeholder="aaaa-mm-dd"
                            class="mt-1.5"
                            inputClass="!rounded-xl !py-2 !text-sm"
                        />
                    </div>

                    <div class="rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-3 dark:border-zinc-800 dark:bg-zinc-800/40">
                        <label
                            :for="`${prefix}-end`"
                            class="text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-zinc-500"
                        >
                            Término
                        </label>
                        <DatePicker
                            :inputId="`${prefix}-end`"
                            v-model="form.end_date"
                            dateFormat="yy-mm-dd"
                            showIcon
                            iconDisplay="input"
                            fluid
                            placeholder="aaaa-mm-dd"
                            class="mt-1.5"
                            inputClass="!rounded-xl !py-2 !text-sm"
                        />
                    </div>
                </div>
            </section>

            <!-- Tiempo: sólo la sesión en curso; el historial se despliega a petición -->
            <section v-if="isEdit && (ongoingTimeLog || previousTimeLogs.length)">
                <p class="mb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-gray-400 dark:text-zinc-500">
                    Tiempo en progreso
                </p>

                <div
                    v-if="ongoingTimeLog"
                    class="flex items-center justify-between gap-3 rounded-2xl border border-blue-100 bg-blue-50/60 px-3.5 py-3 dark:border-blue-900/50 dark:bg-blue-950/20"
                >
                    <div class="min-w-0">
                        <p class="flex items-center gap-1.5 text-xs font-semibold text-gray-700 dark:text-zinc-200">
                            <i class="pi pi-calendar text-[10px] text-gray-400"></i>
                            {{ formatDateTime(ongoingTimeLog.log.start_time) }}
                        </p>
                        <p class="mt-1 flex items-center gap-1.5 text-[11px] font-bold text-blue-600 dark:text-blue-400">
                            <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-blue-500"></span>
                            En progreso · {{ getOngoingDuration(ongoingTimeLog.log.start_time) }}
                        </p>
                    </div>
                    <span
                        class="shrink-0 rounded-full border border-blue-200 bg-white px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-blue-600 dark:border-blue-900/60 dark:bg-zinc-900 dark:text-blue-300"
                    >
                        En curso
                    </span>
                </div>
                <div
                    v-else
                    class="flex items-center gap-2 rounded-2xl border border-dashed border-gray-200 px-3.5 py-3 text-xs text-gray-400 dark:border-zinc-700 dark:text-zinc-500"
                >
                    <i class="pi pi-clock text-[11px]"></i>
                    Sin tiempo en curso
                </div>

                <template v-if="previousTimeLogs.length">
                    <button
                        type="button"
                        :aria-expanded="showPreviousTimeLogs"
                        class="mt-2 inline-flex items-center gap-1.5 rounded-full px-1 py-0.5 text-[11px] font-bold text-blue-600 transition-colors hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300"
                        @click="showPreviousTimeLogs = !showPreviousTimeLogs"
                    >
                        <i class="pi text-[10px]" :class="showPreviousTimeLogs ? 'pi-eye-slash' : 'pi-eye'"></i>
                        {{ showPreviousTimeLogs
                            ? 'Ocultar tiempos anteriores'
                            : `Ver tiempos anteriores (${previousTimeLogs.length})` }}
                    </button>

                    <template v-if="showPreviousTimeLogs">
                        <div class="custom-scrollbar mt-2 flex max-h-44 flex-col gap-2 overflow-y-auto pr-1">
                            <div
                                v-for="log in previousTimeLogs"
                                :key="log.id"
                                class="flex items-center justify-between gap-3 rounded-2xl border border-gray-100 bg-gray-50/70 px-3.5 py-2.5 dark:border-zinc-800 dark:bg-zinc-800/40"
                            >
                                <div class="min-w-0">
                                    <p class="flex items-center gap-1.5 text-xs font-semibold text-gray-700 dark:text-zinc-200">
                                        <i class="pi pi-calendar text-[10px] text-gray-400"></i>
                                        {{ formatDateTime(log.start_time) }}
                                    </p>
                                    <p class="mt-0.5 text-[11px] text-gray-400 dark:text-zinc-500">
                                        Terminó: {{ formatDateTime(log.end_time) }}
                                    </p>
                                </div>
                                <!-- Los minutos de las sesiones cerradas siguen siendo editables. -->
                                <InputNumber
                                    v-model="log.duration_minutes"
                                    :min="0"
                                    suffix=" min"
                                    :use-grouping="false"
                                    :input-id="`${prefix}-log-minutes-${log.id}`"
                                    :aria-label="`Minutos de la sesión del ${formatDateTime(log.start_time)}`"
                                    class="w-28 shrink-0"
                                    input-class="!w-full !min-w-0 !rounded-xl !px-2 !py-1.5 !text-xs !font-bold !text-center"
                                />
                            </div>
                        </div>
                        <p class="mt-1.5 flex items-center gap-1 text-[11px] text-gray-400 dark:text-zinc-500">
                            <i class="pi pi-info-circle text-[10px]"></i>
                            Puedes ajustar los minutos de las sesiones terminadas.
                        </p>
                    </template>
                </template>
            </section>

        </form>

        <!-- Confirmación para quitar actividades (se teleporta a <body> y queda sobre el modal) -->
        <ConfirmDialog />

        <!-- Pie con acciones: slot nativo del Dialog, fuera del área con scroll -->
        <template #footer>
            <div>
                <Button
                    v-if="isEdit"
                    type="button"
                    label="Eliminar"
                    icon="pi pi-trash"
                    text
                    severity="danger"
                    class="!rounded-2xl !px-3 !text-xs !font-bold"
                    @click="emit('delete')"
                />
            </div>
            <div class="flex items-center gap-2">
                <Button
                    type="button"
                    label="Cancelar"
                    text
                    severity="secondary"
                    class="!rounded-2xl !px-4 !font-semibold"
                    @click="close"
                />
                <Button
                    type="submit"
                    :form="`${prefix}-task-form`"
                    :label="isEdit ? 'Guardar cambios' : 'Crear tarea'"
                    icon="pi pi-check"
                    :loading="form.processing"
                    class="!rounded-2xl !px-5 !font-bold !text-[var(--primary-text-color,#ffffff)] shadow-md"
                />
            </div>
        </template>
    </Dialog>
</template>
<style scoped>
/* Campos redondeados y a todo lo ancho dentro de las tarjetas de detalles.
   El diálogo se teleporta a <body>, por eso se usa :deep() sobre la raíz. */
:deep(.p-dropdown),
:deep(.p-select),
:deep(.p-datepicker) {
    width: 100%;
}

:deep(.p-dropdown),
:deep(.p-select),
:deep(.p-datepicker .p-datepicker-input),
:deep(.p-textarea) {
    border-radius: 0.75rem;
}

/* Scrollbar delgado para el contenido del diálogo (el de Show.vue es global;
   aquí se replica para el contenedor teleportado). */
:deep(.custom-scrollbar::-webkit-scrollbar) {
    width: 4px;
    height: 4px;
}

:deep(.custom-scrollbar::-webkit-scrollbar-track) {
    background: transparent;
}

:deep(.custom-scrollbar::-webkit-scrollbar-thumb) {
    background: #cbd5e1;
    border-radius: 2px;
}

:deep(.custom-scrollbar::-webkit-scrollbar-thumb:hover) {
    background: #94a3b8;
}

:global(.dark) :deep(.custom-scrollbar::-webkit-scrollbar-thumb) {
    background: #3f3f46;
}

:global(.dark) :deep(.custom-scrollbar::-webkit-scrollbar-thumb:hover) {
    background: #52525b;
}
</style>
