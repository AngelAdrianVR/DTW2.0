import { reactive, computed, onMounted, onUnmounted } from 'vue';
import axios from 'axios';

/**
 * Pomodoro: estado global compartido + lógica del temporizador.
 *
 * Lo consumen el layout (título de la pestaña), el sidebar (botón para abrir),
 * y la tarjeta `PomodoroTimer.vue`. Las duraciones viven en `settings`
 * (tabla pomodoro_settings); las preferencias de sonido/avisos se guardan en
 * localStorage porque el backend no tiene columnas para ellas.
 */

const PREFS_KEY = 'dtw.pomodoro.prefs';

const DEFAULT_PREFS = {
    sound: true,
    browserNotifications: true,
    autoStartNext: true,
};

const loadPrefs = () => {
    try {
        const stored = JSON.parse(localStorage.getItem(PREFS_KEY));

        return { ...DEFAULT_PREFS, ...(stored && typeof stored === 'object' ? stored : {}) };
    } catch (error) {
        return { ...DEFAULT_PREFS };
    }
};

// Estado global reactivo para el temporizador
const state = reactive({
    isModalOpen: false,
    isRunning: false,
    isPaused: false,
    isWorkSession: true,
    // 'focus' | 'short' | 'long': define la etiqueta y la duración de la sesión en curso.
    sessionType: 'focus',
    secondsRemaining: 25 * 60,
    // Duración total de la sesión en curso; con ella se calcula el avance del anillo.
    sessionTotal: 25 * 60,
    completedSessions: 0,
    settings: {
        work_minutes: 25,
        break_minutes: 5,
        long_break_minutes: 15,
        sessions_before_long_break: 4
    },
    prefs: loadPrefs(),
    originalTitle: document.title,
    countdown: null,
    audioContext: null,
});

// Campo de `settings` que define la duración de cada tipo de sesión.
const DURATION_KEYS = {
    focus: 'work_minutes',
    short: 'break_minutes',
    long: 'long_break_minutes',
};

const durationSecondsFor = (type) => {
    const minutes = Number(state.settings[DURATION_KEYS[type] ?? 'work_minutes']);

    return (Number.isFinite(minutes) && minutes > 0 ? minutes : 25) * 60;
};

export function usePomodoro() {

    // --- COMPUTED PROPERTIES ---
    const displayTime = computed(() => {
        const minutes = Math.floor(state.secondsRemaining / 60);
        const seconds = state.secondsRemaining % 60;
        return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
    });

    // 0 = sesión recién iniciada, 1 = terminada. Alimenta el arco del anillo.
    const progress = computed(() => {
        const total = state.sessionTotal || durationSecondsFor(state.sessionType);

        if (total <= 0) {
            return 0;
        }

        return Math.min(1, Math.max(0, (total - state.secondsRemaining) / total));
    });

    const sessionLabel = computed(() => {
        if (state.sessionType === 'focus') {
            return 'ENFOQUE';
        }

        return state.sessionType === 'long' ? 'DESCANSO LARGO' : 'DESCANSO CORTO';
    });

    // --- API CALLS ---
    const fetchSettings = async () => {
        try {
            const response = await axios.get('/pomodoro/settings');
            const { data } = response;
            state.settings.work_minutes = data.work_minutes ?? 25;
            state.settings.break_minutes = data.break_minutes ?? 5;
            state.settings.long_break_minutes = data.long_break_minutes ?? 15;
            state.settings.sessions_before_long_break = data.sessions_before_long_break ?? 4;

            // Solo se sincroniza el reloj si está detenido: si ya corre o está en
            // pausa se respeta el tiempo en curso.
            if (!state.isRunning) {
                syncIdleTimer();
            }
        } catch (error) {
            console.error("Error fetching pomodoro settings:", error);
        }
    };

    const saveSettings = async () => {
        try {
            await axios.post('/pomodoro/settings', state.settings);
        } catch (error) {
            console.error("Error saving pomodoro settings:", error);
        }
    };

    /**
     * Ajusta el reloj a la duración configurada cuando no hay una sesión
     * corriendo ni en pausa. Se llama al cambiar duraciones desde Configuración.
     */
    const syncIdleTimer = () => {
        if (state.isRunning) {
            return;
        }

        state.sessionTotal = durationSecondsFor(state.sessionType);
        state.secondsRemaining = state.sessionTotal;
    };

    const pauseTasks = async () => {
        try {
            await axios.post('/pomodoro/pause-tasks');
            console.log('User tasks paused and time logged.');
        } catch (error) {
            console.error('Failed to pause tasks:', error);
        }
    };

    const resumeTasks = async () => {
        try {
            await axios.post('/pomodoro/resume-tasks');
            console.log('User tasks resumed.');
        } catch (error) {
            console.error('Failed to resume tasks:', error);
        }
    };

    /**
     * Registra una sesión completada en la base de datos.
     */
    const logSession = async () => {
        try {
            const sessionType = state.isWorkSession ? 'work' : 'break';
            await axios.post('/pomodoro/log-session', { type: sessionType });
            console.log(`Session of type '${sessionType}' logged successfully.`);
        } catch (error) {
            console.error('Failed to log pomodoro session:', error);
        }
    };

    // --- AUDIO & NOTIFICATIONS ---
    const playAlarm = () => {
        if (!state.prefs.sound) {
            return;
        }

        try {
            state.audioContext = state.audioContext || new(window.AudioContext || window.webkitAudioContext)();
            const now = state.audioContext.currentTime;

            for (let i = 0; i < 4; i++) {
                const oscillator = state.audioContext.createOscillator();
                const gainNode = state.audioContext.createGain();
                oscillator.connect(gainNode);
                gainNode.connect(state.audioContext.destination);

                oscillator.type = 'sine';
                oscillator.frequency.setValueAtTime(880, now + i * 0.5);

                gainNode.gain.setValueAtTime(1, now + i * 0.5);
                gainNode.gain.exponentialRampToValueAtTime(0.00001, now + i * 0.5 + 0.3);

                oscillator.start(now + i * 0.5);
                oscillator.stop(now + i * 0.5 + 0.3);
            }
        } catch (e) {
            console.error("Could not play alarm sound.", e);
        }
    };

    const requestNotificationPermission = async () => {
        if (!('Notification' in window)) {
            return 'unsupported';
        }

        if (Notification.permission === 'granted') {
            return 'granted';
        }

        try {
            return await Notification.requestPermission();
        } catch (error) {
            return Notification.permission;
        }
    };

    const showNotification = (body) => {
        if (!state.prefs.browserNotifications) {
            return;
        }

        if ('Notification' in window && Notification.permission === 'granted') {
            new Notification('Pomodoro Timer', { body });
        }
    };

    /**
     * Guarda una preferencia local (sonido, avisos del navegador, auto-inicio).
     */
    const setPref = (key, value) => {
        state.prefs[key] = value;

        try {
            localStorage.setItem(PREFS_KEY, JSON.stringify(state.prefs));
        } catch (error) {
            // Sin localStorage la preferencia solo vive en memoria.
        }

        if (key === 'browserNotifications' && value) {
            requestNotificationPermission();
        }
    };

    // --- BROWSER EVENT HANDLING ---
    const beforeUnloadListener = (event) => {
        if (state.isRunning && !state.isPaused) {
            event.preventDefault();
            event.returnValue = 'El temporizador está en marcha. ¿Seguro que quieres salir?';
            return 'El temporizador está en marcha. ¿Seguro que quieres salir?';
        }
    };

    onMounted(() => {
        if (state.prefs.browserNotifications) {
            requestNotificationPermission();
        }
        fetchSettings();
        window.addEventListener('beforeunload', beforeUnloadListener);
    });

    onUnmounted(() => {
        window.removeEventListener('beforeunload', beforeUnloadListener);

        // Solo se detiene el intervalo si no hay una sesión corriendo: el
        // composable se usa en varios componentes y el desmontaje de uno de
        // ellos no debe congelar el temporizador.
        if (!state.isRunning) {
            clearInterval(state.countdown);
        }
    });


    // --- TIMER LOGIC ---
    const startTimer = () => {
        if (state.isRunning && !state.isPaused) {
            return;
        }

        state.isRunning = true;
        state.isPaused = false;

        // Al reanudar desde pausa se conserva el total original para que el
        // anillo no salte de posición.
        if (!state.sessionTotal) {
            state.sessionTotal = state.secondsRemaining;
        }

        const endTime = Date.now() + state.secondsRemaining * 1000;

        clearInterval(state.countdown);
        state.countdown = setInterval(() => {
            const secondsLeft = Math.round((endTime - Date.now()) / 1000);

            if (secondsLeft <= 0) {
                clearInterval(state.countdown);
                state.secondsRemaining = 0;
                handleSessionEnd();
                return;
            }
            state.secondsRemaining = secondsLeft;
        }, 1000);
    };

    const pauseTimer = () => {
        state.isPaused = true;
        clearInterval(state.countdown);
    };

    /**
     * Reinicia el reloj. Con `isFullReset` vuelve a la sesión de enfoque y
     * borra el conteo de sesiones; sin él solo reinicia la sesión actual.
     */
    const resetTimer = (isFullReset = true) => {
        clearInterval(state.countdown);
        state.isRunning = false;
        state.isPaused = false;

        if (isFullReset) {
            state.sessionType = 'focus';
            state.isWorkSession = true;
            state.completedSessions = 0;
        }

        state.sessionTotal = durationSecondsFor(state.sessionType);
        state.secondsRemaining = state.sessionTotal;
        document.title = state.originalTitle;
    };

    /**
     * Prepara la siguiente sesión según el tipo que acaba de terminar y, si
     * el auto-inicio está activo, la arranca de inmediato.
     */
    const handleSessionEnd = () => {
        playAlarm();

        // Registra la sesión que acaba de terminar.
        logSession();

        if (state.sessionType === 'focus') {
            state.completedSessions++;

            const sessionsBeforeLongBreak = Math.max(1, Number(state.settings.sessions_before_long_break) || 4);
            const isLongBreak = state.completedSessions % sessionsBeforeLongBreak === 0;

            state.sessionType = isLongBreak ? 'long' : 'short';
            state.isWorkSession = false;

            showNotification(isLongBreak
                ? `¡Gran trabajo! Tómate un descanso largo de ${state.settings.long_break_minutes} minutos.`
                : `¡Tiempo de enfoque terminado! Toma un descanso corto de ${state.settings.break_minutes} minutos.`);
        } else {
            state.sessionType = 'focus';
            state.isWorkSession = true;

            showNotification('El descanso ha terminado. ¡A enfocarse de nuevo!');
        }

        state.sessionTotal = durationSecondsFor(state.sessionType);
        state.secondsRemaining = state.sessionTotal;
        state.isRunning = false;
        state.isPaused = false;

        if (state.prefs.autoStartNext) {
            startTimer();
        }
    };

    // --- MODAL CONTROL ---
    const toggleModal = (value = !state.isModalOpen) => {
        state.isModalOpen = value;
        if (value) {
            fetchSettings();
        }
    };

    return {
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
        requestNotificationPermission,
    };
}

