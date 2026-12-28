<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePomodoro } from '@/Composables/usePomodoro';

/**
 * Tarjeta del Pomodoro. Se abre desde el botón "Pomodoro" del navbar
 * (AppLayout) y vive como overlay a pantalla completa. Su z-index queda por
 * encima del sidebar (z-50) para que el fondo lo cubra por completo.
 *
 * Tres vistas dentro de la misma tarjeta:
 *  - timer:      anillo de progreso, tiempo, puntos de sesión y botones.
 *  - settings:   pestañas DURATION / NOTIFICATIONS.
 *  - detail:     ajuste con −/+ de una duración (o del ciclo de descanso).
 *
 * Cierra con clic fuera de la tarjeta o con ESC (ESC primero retrocede una vista).
 */
const {
    state,
    displayTime,
    progress,
    sessionLabel,
    startTimer,
    pauseTimer,
    resetTimer,
    toggleModal,
    saveSettings,
    syncIdleTimer,
    setPref,
} = usePomodoro();

const panel = ref('timer'); // 'timer' | 'settings' | 'detail'
const settingsTab = ref('duration'); // 'duration' | 'notifications'
const editingKey = ref('work_minutes');

// --- Anillo -------------------------------------------------------------------
const RING_RADIUS = 104;
const RING_LENGTH = 2 * Math.PI * RING_RADIUS;

// Enfoque en tonos cálidos; descanso corto en azules y descanso largo en verde
// con amarillo, para que cada tipo de sesión se distinga de un vistazo.
const PALETTES = {
    focus: { from: '#fef3c7', mid: '#fb923c', to: '#ef4444' },
    short: { from: '#e0f2fe', mid: '#38bdf8', to: '#0284c7' },
    long: { from: '#fef9c3', mid: '#a3e635', to: '#16a34a' },
};

const palette = computed(() => PALETTES[state.sessionType] ?? PALETTES.focus);

// Durante el descanso la tarjeta muestra una taza de café junto a la etiqueta.
const isBreak = computed(() => state.sessionType !== 'focus');

// El arco crece conforme avanza la sesión (0 % al inicio, 100 % al terminar).
const ringStyle = computed(() => ({
    strokeDashoffset: RING_LENGTH * (1 - progress.value),
    opacity: progress.value > 0 ? 1 : 0,
    transition: 'stroke-dashoffset 1s linear, opacity 400ms ease',
}));

// --- Duraciones ---------------------------------------------------------------
const durationFields = [
    { key: 'work_minutes', label: 'Sesión de enfoque', unit: 'min', min: 1, max: 180 },
    { key: 'break_minutes', label: 'Descanso corto', unit: 'min', min: 1, max: 60 },
    { key: 'long_break_minutes', label: 'Descanso largo', unit: 'min', min: 1, max: 120 },
    { key: 'sessions_before_long_break', label: 'Descanso largo cada', unit: 'ses.', min: 2, max: 10 },
];

const editingField = computed(
    () => durationFields.find((field) => field.key === editingKey.value) ?? durationFields[0]
);

const currentValue = computed(() => Number(state.settings[editingKey.value]) || editingField.value.min);

const formatValue = (field) => {
    const value = Number(state.settings[field.key]) || field.min;

    return field.unit === 'min' ? `${String(value).padStart(2, '0')} min` : `${value} ${field.unit}`;
};

// --- Preferencias locales -----------------------------------------------------
const prefFields = [
    { key: 'sound', label: 'Sonido de alarma', hint: 'Suena un aviso al terminar la sesión.' },
    { key: 'browserNotifications', label: 'Notificaciones del navegador', hint: 'Aviso del navegador al terminar la sesión.' },
    { key: 'autoStartNext', label: 'Iniciar siguiente sesión', hint: 'Arranca sola la siguiente sesión al terminar.' },
];

// --- Puntos de sesión ---------------------------------------------------------
const dotCount = computed(() => Math.max(1, Number(state.settings.sessions_before_long_break) || 4));

const dotsFilled = computed(() => {
    const done = state.completedSessions % dotCount.value;

    return done === 0 && state.completedSessions > 0 ? dotCount.value : done;
});

// --- Botón principal ----------------------------------------------------------
const primaryLabel = computed(() => {
    if (state.isRunning && !state.isPaused) {
        return 'PAUSAR';
    }

    return state.isPaused ? 'REANUDAR' : 'INICIAR';
});

const togglePrimary = () => {
    if (state.isRunning && !state.isPaused) {
        pauseTimer();
    } else {
        startTimer();
    }
};

// --- Guardado (con rebote) ----------------------------------------------------
let saveTimer = null;

const persist = () => {
    syncIdleTimer();
    clearTimeout(saveTimer);
    saveTimer = setTimeout(() => saveSettings(), 450);
};

const step = (direction) => {
    const field = editingField.value;
    const next = Number(state.settings[field.key]) + direction;

    state.settings[field.key] = Math.min(field.max, Math.max(field.min, next));
    persist();
};

// Mantener presionado acelera el ajuste (útil para pasar de 25 a 50 min).
let holdDelay = null;
let holdRepeat = null;
let didRepeat = false;

const stopHold = () => {
    clearTimeout(holdDelay);
    clearInterval(holdRepeat);
    holdDelay = null;
    holdRepeat = null;
};

const startHold = (direction) => {
    stopHold();
    didRepeat = false;
    holdDelay = setTimeout(() => {
        didRepeat = true;
        holdRepeat = setInterval(() => step(direction), 90);
    }, 420);
};

// Un clic suelto avanza un paso; si hubo repetición por mantener presionado se ignora.
const pressStep = (direction) => {
    if (didRepeat) {
        didRepeat = false;
        return;
    }

    step(direction);
};

// --- Navegación entre vistas --------------------------------------------------
const openSettings = () => {
    settingsTab.value = 'duration';
    panel.value = 'settings';
};

const openDetail = (key) => {
    editingKey.value = key;
    panel.value = 'detail';
};

const togglePref = (key) => setPref(key, !state.prefs[key]);

// ESC retrocede una vista antes de cerrar la tarjeta.
const onKeydown = (event) => {
    if (event.key !== 'Escape' || !state.isModalOpen) {
        return;
    }

    if (panel.value === 'detail') {
        panel.value = 'settings';
    } else if (panel.value === 'settings') {
        panel.value = 'timer';
    } else {
        toggleModal(false);
    }
};

watch(
    () => state.isModalOpen,
    (isOpen) => {
        stopHold();

        if (isOpen) {
            panel.value = 'timer';
            settingsTab.value = 'duration';
        }
    }
);

onMounted(() => window.addEventListener('keydown', onKeydown));

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    stopHold();
    clearTimeout(saveTimer);
});
</script>


<template>
    <transition
        enter-active-class="transition ease-out duration-300"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition ease-in duration-200"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div v-if="state.isModalOpen" class="fixed inset-0 z-[60] bg-black/60 backdrop-blur-md" @click="toggleModal(false)"></div>
    </transition>

    <transition
        enter-active-class="transition ease-out duration-300"
        enter-from-class="opacity-0 transform translate-y-4 sm:translate-y-0 sm:scale-95"
        enter-to-class="opacity-100 transform translate-y-0 sm:scale-100"
        leave-active-class="transition ease-in duration-200"
        leave-from-class="opacity-100 transform translate-y-0 sm:scale-100"
        leave-to-class="opacity-0 transform translate-y-4 sm:translate-y-0 sm:scale-95"
    >
        <div v-if="state.isModalOpen" class="fixed inset-0 z-[70] flex items-center justify-center p-4" @click.self="toggleModal(false)">
            <div class="relative w-full max-w-[372px] overflow-hidden rounded-[2.25rem] border border-white/[0.07] bg-[#0b0b0d] p-6 shadow-[0_45px_90px_-25px_rgba(0,0,0,0.95)]">
                <!-- Resplandor suave del color de la sesión -->
                <div class="pointer-events-none absolute -top-28 left-1/2 h-56 w-56 -translate-x-1/2 rounded-full opacity-20 blur-3xl" :style="{ backgroundColor: palette.to }"></div>

                <!-- ================= VISTA: TEMPORIZADOR ================= -->
                <template v-if="panel === 'timer'">
                    <div class="relative mx-auto mt-1 aspect-square w-full max-w-[262px]">
                        <svg viewBox="0 0 240 240" class="h-full w-full -rotate-90" aria-hidden="true">
                            <defs>
                                <linearGradient id="pomodoro-ring" x1="0%" y1="0%" x2="100%" y2="100%">
                                    <stop offset="0%" :stop-color="palette.from" />
                                    <stop offset="55%" :stop-color="palette.mid" />
                                    <stop offset="100%" :stop-color="palette.to" />
                                </linearGradient>
                            </defs>
                            <circle cx="120" cy="120" :r="RING_RADIUS" fill="none" stroke="#232327" stroke-width="11" />
                            <circle
                                cx="120"
                                cy="120"
                                :r="RING_RADIUS"
                                fill="none"
                                stroke="url(#pomodoro-ring)"
                                stroke-width="11"
                                stroke-linecap="round"
                                :stroke-dasharray="RING_LENGTH"
                                :style="ringStyle"
                            />
                        </svg>

                        <div class="absolute inset-0 flex flex-col items-center justify-center">
                            <span class="text-[3.3rem] font-semibold leading-none tracking-tight text-white tabular-nums" aria-live="polite">
                                {{ displayTime }}
                            </span>

                            <div class="mt-4 flex items-center gap-1.5">
                                <span
                                    v-for="n in dotCount"
                                    :key="n"
                                    class="h-3 w-1 rounded-full transition-colors duration-300"
                                    :class="n <= dotsFilled ? '' : 'bg-white/15'"
                                    :style="n <= dotsFilled ? { backgroundColor: palette.to } : null"
                                ></span>
                            </div>

                            <div class="mt-2.5 flex items-center gap-1.5">
                                <svg
                                    v-if="isBreak"
                                    class="h-3.5 w-3.5"
                                    :style="{ color: palette.to }"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="1.8"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M8.5 3.25c.7.8.7 1.75 0 2.55M12 3.25c.7.8.7 1.75 0 2.55" />
                                    <path d="M4.5 8.5h11v5.25a4.75 4.75 0 0 1-4.75 4.75h-1.5A4.75 4.75 0 0 1 4.5 13.75V8.5Z" />
                                    <path d="M15.5 9.75h1.75a2.5 2.5 0 0 1 0 5H15.5" />
                                    <path d="M4 21h11" />
                                </svg>
                                <span class="text-[0.62rem] font-semibold uppercase tracking-[0.28em] text-white/40">
                                    {{ sessionLabel }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="mt-7 grid grid-cols-3 items-center">
                        <button
                            type="button"
                            class="grid h-11 w-11 place-items-center justify-self-start rounded-full border border-white/10 text-white/60 transition hover:bg-white/[0.07] hover:text-white"
                            title="Reiniciar sesión"
                            @click="resetTimer(false)"
                        >
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3.75 12a8.25 8.25 0 1 0 2.42-5.84" />
                                <path d="M3.75 4.6v4.2h4.2" />
                            </svg>
                        </button>

                        <button
                            type="button"
                            class="mx-auto h-11 min-w-[132px] rounded-full bg-white/[0.14] px-6 text-[0.7rem] font-semibold uppercase tracking-[0.18em] text-white transition hover:bg-white/[0.2] active:scale-95"
                            @click="togglePrimary"
                        >
                            {{ primaryLabel }}
                        </button>

                        <button
                            type="button"
                            class="grid h-11 w-11 place-items-center justify-self-end rounded-full border border-white/10 text-white/60 transition hover:bg-white/[0.07] hover:text-white"
                            title="Configuración"
                            @click="openSettings"
                        >
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.431l-1.003.827c-.293.241-.438.613-.43.992a7.723 7.723 0 0 1 0 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.955.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.47 6.47 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.431l1.004-.827c.292-.24.437-.613.43-.991a6.932 6.932 0 0 1 0-.255c.007-.38-.138-.751-.43-.992l-1.004-.827a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.086.22-.128.332-.183.582-.495.644-.869l.214-1.28Z" />
                                <path d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                            </svg>
                        </button>
                    </div>
                </template>


                <!-- ================= VISTA: SETTINGS ================= -->
                <div v-else-if="panel === 'settings'">
                    <div class="relative flex items-center justify-center">
                        <h2 class="text-[0.95rem] font-medium text-white">Configuración</h2>
                        <button
                            type="button"
                            class="absolute right-0 grid h-9 w-9 place-items-center rounded-full border border-white/10 text-white/60 transition hover:bg-white/[0.07] hover:text-white"
                            title="Volver al temporizador"
                            @click="panel = 'timer'"
                        >
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M6 18 18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <div class="mt-6 flex justify-center">
                        <div class="flex rounded-full bg-white/[0.06] p-1">
                            <button
                                type="button"
                                class="rounded-full px-5 py-2 text-[0.6rem] font-semibold uppercase tracking-[0.14em] transition"
                                :class="settingsTab === 'duration' ? 'bg-white/[0.16] text-white' : 'text-white/40 hover:text-white/70'"
                                @click="settingsTab = 'duration'"
                            >
                                Duración
                            </button>
                            <button
                                type="button"
                                class="rounded-full px-5 py-2 text-[0.6rem] font-semibold uppercase tracking-[0.14em] transition"
                                :class="settingsTab === 'notifications' ? 'bg-white/[0.16] text-white' : 'text-white/40 hover:text-white/70'"
                                @click="settingsTab = 'notifications'"
                            >
                                Notificaciones
                            </button>
                        </div>
                    </div>

                    <!-- Duraciones -->
                    <div v-if="settingsTab === 'duration'" class="mt-5 space-y-0.5">
                        <button
                            v-for="field in durationFields"
                            :key="field.key"
                            type="button"
                            class="flex w-full items-center justify-between rounded-2xl px-4 py-3.5 text-left transition hover:bg-white/[0.06]"
                            @click="openDetail(field.key)"
                        >
                            <span class="text-[0.85rem] text-white/80">{{ field.label }}</span>
                            <span class="flex items-center gap-2 text-[0.85rem] text-white/45">
                                {{ formatValue(field) }}
                                <svg class="h-4 w-4 text-white/25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m8.25 4.5 7.5 7.5-7.5 7.5" />
                                </svg>
                            </span>
                        </button>
                    </div>

                    <!-- Preferencias locales -->
                    <div v-else class="mt-5 space-y-0.5">
                        <button
                            v-for="pref in prefFields"
                            :key="pref.key"
                            type="button"
                            class="flex w-full items-center justify-between gap-4 rounded-2xl px-4 py-3.5 text-left transition hover:bg-white/[0.06]"
                            @click="togglePref(pref.key)"
                        >
                            <span class="text-left">
                                <span class="block text-[0.85rem] text-white/80">{{ pref.label }}</span>
                                <span class="mt-0.5 block text-[0.7rem] leading-snug text-white/35">{{ pref.hint }}</span>
                            </span>
                            <span
                                class="relative h-6 w-11 shrink-0 rounded-full transition-colors duration-200"
                                :class="state.prefs[pref.key] ? 'bg-white/70' : 'bg-white/10'"
                            >
                                <span
                                    class="absolute top-0.5 h-5 w-5 rounded-full bg-[#0b0b0d] transition-all duration-200"
                                    :class="state.prefs[pref.key] ? 'left-[1.375rem]' : 'left-0.5'"
                                ></span>
                            </span>
                        </button>
                    </div>
                </div>


                <!-- ================= VISTA: DETALLE DE DURACIÓN ================= -->
                <div v-else class="pb-1">
                    <div class="flex items-center">
                        <button
                            type="button"
                            class="grid h-10 w-10 place-items-center rounded-full border border-white/10 text-white/60 transition hover:bg-white/[0.07] hover:text-white"
                            title="Volver a configuración"
                            @click="panel = 'settings'"
                        >
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M15.75 19.5 8.25 12l7.5-7.5" />
                            </svg>
                        </button>
                        <h2 class="flex-1 text-center text-[0.95rem] font-medium text-white">{{ editingField.label }}</h2>
                        <span class="h-10 w-10" aria-hidden="true"></span>
                    </div>

                    <div class="mb-4 mt-10 flex items-center justify-center gap-7">
                        <button
                            type="button"
                            class="grid h-12 w-12 place-items-center rounded-2xl border border-white/10 text-white/70 transition hover:bg-white/[0.07] hover:text-white active:scale-95 disabled:cursor-not-allowed disabled:opacity-25 disabled:hover:bg-transparent"
                            :disabled="currentValue <= editingField.min"
                            title="Restar"
                            @pointerdown="startHold(-1)"
                            @pointerup="stopHold"
                            @pointerleave="stopHold"
                            @pointercancel="stopHold"
                            @click="pressStep(-1)"
                        >
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M5 12h14" />
                            </svg>
                        </button>

                        <div class="min-w-[92px] text-center">
                            <span class="block text-[3rem] font-semibold leading-none text-white tabular-nums">{{ currentValue }}</span>
                            <span class="mt-3 block text-[0.6rem] font-semibold uppercase tracking-[0.22em] text-white/40">{{ editingField.unit }}</span>
                        </div>

                        <button
                            type="button"
                            class="grid h-12 w-12 place-items-center rounded-2xl border border-white/10 text-white/70 transition hover:bg-white/[0.07] hover:text-white active:scale-95 disabled:cursor-not-allowed disabled:opacity-25 disabled:hover:bg-transparent"
                            :disabled="currentValue >= editingField.max"
                            title="Sumar"
                            @pointerdown="startHold(1)"
                            @pointerup="stopHold"
                            @pointerleave="stopHold"
                            @pointercancel="stopHold"
                            @click="pressStep(1)"
                        >
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </transition>
</template>

