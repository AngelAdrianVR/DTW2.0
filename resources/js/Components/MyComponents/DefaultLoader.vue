<template>
    <!--
        ============================================================
        PANTALLA DE CARGA INICIAL (Normal) — DTW
        ============================================================
        Portada tecnológica para los días sin festividad, con la
        paleta de marca (violeta #A855F7 / #6215C0 y cian #17EDF4
        sobre azul profundo #050510).

        Escena:
          1) .df-scene   → rejilla técnica, pistas de circuito con
                           pulsos viajando, línea de escaneo y foco
                           de luz que sigue al cursor
          2) .df-hud     → esquinas y etiquetas del marco
          3) .df-content → emblema hexagonal con retículo HUD
                           alrededor del logotipo, barra segmentada,
                           estado y lectura de sincronización

        Interacción:
          - Mover el cursor → el emblema se inclina en 3D y el
            circuito se desplaza en parallax.
          - Tocar / clic → el emblema lanza un pulso y estalla una
            onda en el punto exacto del toque.

        Contrato (igual que el resto de loaders):
          - `duration` indica cuánto tarda en emitir `finished`.
          - El padre decide cuándo desmontar el componente.
    -->
    <Teleport to="body">
        <div
            v-if="isVisible"
            class="df-loader"
            :style="rootStyle"
            role="status"
            aria-live="polite"
            :aria-label="status"
            @pointermove="aim"
            @pointerleave="resetAim"
            @pointerdown="pulse"
        >
            <!-- ==================== ESCENARIO ==================== -->
            <div class="df-scene" aria-hidden="true">
                <span class="df-glow df-glow--violet"></span>
                <span class="df-glow df-glow--cyan"></span>
                <div class="df-grid"></div>

                <!-- Pistas de circuito: base tenue + pulso que las recorre -->
                <svg class="df-circuit" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice">
                    <g class="df-circuit__base">
                        <path v-for="trace in traces" :key="`base-${trace.d}`" :d="trace.d" />
                    </g>

                    <g class="df-circuit__flow">
                        <path
                            v-for="trace in traces"
                            :key="`flow-${trace.d}`"
                            :d="trace.d"
                            :style="traceStyle(trace)"
                        />
                    </g>

                    <g class="df-circuit__nodes">
                        <rect
                            v-for="node in nodes"
                            :key="`node-${node.x}-${node.y}`"
                            :x="node.x - node.size / 2"
                            :y="node.y - node.size / 2"
                            :width="node.size"
                            :height="node.size"
                            :transform="`rotate(45 ${node.x} ${node.y})`"
                        />
                    </g>
                </svg>

                <span class="df-scan"></span>
                <span class="df-spot"></span>
                <div class="df-vignette"></div>
            </div>

            <!-- ==================== MARCO HUD ==================== -->
            <div class="df-hud" aria-hidden="true">
                <span class="df-hud__corner df-hud__corner--tl"></span>
                <span class="df-hud__corner df-hud__corner--tr"></span>
                <span class="df-hud__corner df-hud__corner--bl"></span>
                <span class="df-hud__corner df-hud__corner--br"></span>
                <span class="df-hud__tag df-hud__tag--tl">DTW // CORE</span>
                <span class="df-hud__tag df-hud__tag--tr">v2.0</span>
            </div>

            <!-- ==================== CONTENIDO ==================== -->
            <div class="df-content">
                <div class="df-emblem">
                    <span class="df-emblem__halo"></span>

                    <!-- Retículo HUD alrededor del logotipo -->
                    <svg class="df-ring" viewBox="0 0 240 240" aria-hidden="true">
                        <defs>
                            <linearGradient id="dfRingStroke" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0" stop-color="#17EDF4" />
                                <stop offset="0.5" stop-color="#A855F7" />
                                <stop offset="1" stop-color="#6215C0" />
                            </linearGradient>
                        </defs>

                        <!-- Círculo discontinuo exterior -->
                        <circle class="df-ring__dash" cx="120" cy="120" r="118" />

                        <!-- Arcos del retículo -->
                        <g class="df-ring__reticle" fill="none" stroke="#17EDF4" stroke-width="1.6" stroke-linecap="round" stroke-opacity=".75">
                            <path d="M120 12 A108 108 0 0 1 228 120" />
                            <path d="M120 228 A108 108 0 0 1 12 120" />
                        </g>

                        <!-- Hexágono principal con marcas en los vértices -->
                        <g class="df-ring__hex-group">
                            <path
                                d="M120 24 L203.1 72 L203.1 168 L120 216 L36.9 168 L36.9 72 Z"
                                fill="none"
                                stroke="url(#dfRingStroke)"
                                stroke-width="2"
                                stroke-linejoin="round"
                            />
                            <rect
                                v-for="vertex in hexVertices"
                                :key="`vertex-${vertex.x}-${vertex.y}`"
                                class="df-ring__mark"
                                :x="vertex.x - 3.5"
                                :y="vertex.y - 3.5"
                                width="7"
                                height="7"
                                :transform="`rotate(45 ${vertex.x} ${vertex.y})`"
                            />
                        </g>

                        <!-- Hexágono interior discontinuo -->
                        <path
                            class="df-ring__hex-inner"
                            d="M120 40 L189.3 80 L189.3 160 L120 200 L50.7 160 L50.7 80 Z"
                            fill="none"
                            stroke="#A855F7"
                            stroke-width="1.3"
                            stroke-dasharray="7 9"
                        />

                        <!-- Satélites en órbita -->
                        <g class="df-ring__orbit">
                            <circle cx="120" cy="16" r="3.4" fill="#17EDF4" />
                            <circle cx="120" cy="224" r="2.2" fill="#C084FC" />
                        </g>
                    </svg>

                    <img
                        v-if="!logoFailed"
                        class="df-logo"
                        src="/images/white_logo.png"
                        alt=""
                        decoding="async"
                        fetchpriority="high"
                        @error="logoFailed = true"
                    />

                    <!-- Pulso del emblema: se remonta en cada toque -->
                    <span :key="pulseRound" class="df-pulse"></span>
                </div>

                <div class="df-progress" aria-hidden="true">
                    <span class="df-progress__bar"><i class="df-progress__spark"></i></span>
                </div>

                <p class="df-status">
                    {{ status }}
                    <span class="df-dots" aria-hidden="true"><i>.</i><i>.</i><i>.</i></span>
                </p>

                <p class="df-percent" aria-hidden="true">
                    <span class="df-percent__key">SYS</span>{{ percentLabel }}
                </p>

                <p class="df-hint df-hint--mouse">Mueve el cursor · toca para pulsar</p>
                <p class="df-hint df-hint--tap">Toca la pantalla</p>
            </div>

            <!-- Ondas del toque -->
            <span
                v-for="tap in taps"
                :key="tap.id"
                class="df-tap"
                :style="tapStyle(tap)"
                aria-hidden="true"
            ></span>
        </div>
    </Teleport>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    /** Tiempo visible antes de emitir `finished` (4 s por defecto). */
    duration: { type: Number, default: 4000 },
    /** Texto inferior de estado. */
    status: { type: String, default: 'Preparando el sitio' },
});

const emit = defineEmits(['finished']);

const isVisible = ref(true);
const logoFailed = ref(false);

/* Temporizadores y frames pendientes: se cancelan al desmontar. */
const timers = [];
let elapsedFrame = 0;
let aimFrame = 0;

/* ------------------------------------------------------------
   Lectura de sincronización (000 % → 100 %) — solo informativa
   ------------------------------------------------------------ */
const percent = ref(0);
const percentLabel = computed(() => `${String(percent.value).padStart(3, '0')}%`);
let startedAt = 0;

const advance = (now) => {
    if (!startedAt) {
        startedAt = now;
    }

    const ratio = Math.min(1, (now - startedAt) / props.duration);
    percent.value = Math.round(ratio * 100);

    if (ratio < 1) {
        elapsedFrame = requestAnimationFrame(advance);
    }
};

/* ------------------------------------------------------------
   Reacción al cursor: inclinación del emblema + parallax
   ------------------------------------------------------------ */
const NEUTRAL_AIM = {
    rx: '0deg',
    ry: '0deg',
    parX: '0px',
    parY: '0px',
    spotX: '50%',
    spotY: '50%',
};

const aimState = ref({ ...NEUTRAL_AIM });

const rootStyle = computed(() => ({
    '--df-duration': `${props.duration}ms`,
    '--df-tilt-x': aimState.value.rx,
    '--df-tilt-y': aimState.value.ry,
    '--df-par-x': aimState.value.parX,
    '--df-par-y': aimState.value.parY,
    '--df-spot-x': aimState.value.spotX,
    '--df-spot-y': aimState.value.spotY,
}));

let pendingAim = null;
let motionAllowed = true;

/** Guarda la posición del cursor y la aplica una sola vez por frame. */
const aim = (event) => {
    if (!motionAllowed) {
        return;
    }

    const ratioX = event.clientX / window.innerWidth - 0.5;
    const ratioY = event.clientY / window.innerHeight - 0.5;

    pendingAim = {
        rx: `${(ratioY * -2 * 7).toFixed(2)}deg`,
        ry: `${(ratioX * 2 * 7).toFixed(2)}deg`,
        parX: `${(ratioX * -24).toFixed(1)}px`,
        parY: `${(ratioY * -24).toFixed(1)}px`,
        spotX: `${((ratioX + 0.5) * 100).toFixed(1)}%`,
        spotY: `${((ratioY + 0.5) * 100).toFixed(1)}%`,
    };

    if (aimFrame) {
        return;
    }

    aimFrame = requestAnimationFrame(() => {
        aimFrame = 0;
        aimState.value = pendingAim ?? { ...NEUTRAL_AIM };
    });
};

const resetAim = () => {
    pendingAim = { ...NEUTRAL_AIM };
    aimState.value = { ...NEUTRAL_AIM };
};


/* ------------------------------------------------------------
   Toque / clic: pulso del emblema + onda en el punto pulsado
   ------------------------------------------------------------ */
const pulseRound = ref(0);
const taps = ref([]);
let tapId = 0;

const pulse = (event) => {
    pulseRound.value += 1;

    const x = event?.clientX;
    const y = event?.clientY;

    if (typeof x !== 'number' || typeof y !== 'number') {
        return;
    }

    const id = ++tapId;
    taps.value = [...taps.value.slice(-2), { id, x: `${x}px`, y: `${y}px` }];

    timers.push(
        setTimeout(() => {
            taps.value = taps.value.filter((tap) => tap.id !== id);
        }, 820),
    );
};

const tapStyle = (tap) => ({ '--df-tap-x': tap.x, '--df-tap-y': tap.y });

/* ------------------------------------------------------------
   Datos deterministas (sin Math.random): la escena es idéntica
   en cada carga.
   ------------------------------------------------------------ */
const traces = [
    { d: 'M-20 168 H300 L372 240 H600', duration: '3.6s', delay: '-0.3s' },
    { d: 'M-20 300 H196 L268 372 H452 L520 304', duration: '4.4s', delay: '-1.6s' },
    { d: 'M1460 152 H1148 L1076 224 H840', duration: '3.9s', delay: '-0.9s' },
    { d: 'M1460 268 H1204 L1132 340 H948', duration: '4.7s', delay: '-2.4s' },
    { d: 'M-20 748 H248 L320 676 H520', duration: '4.1s', delay: '-2.9s' },
    { d: 'M1460 792 H1184 L1112 720 H900', duration: '3.7s', delay: '-1.2s' },
];

const traceStyle = (trace) => ({
    '--df-trace-duration': trace.duration,
    '--df-trace-delay': trace.delay,
});

/* Terminales de cada pista (rombos cian). */
const nodes = [
    { x: 600, y: 240, size: 12 },
    { x: 520, y: 304, size: 10 },
    { x: 840, y: 224, size: 12 },
    { x: 948, y: 340, size: 10 },
    { x: 520, y: 676, size: 12 },
    { x: 900, y: 720, size: 10 },
];

/* Vértices del hexágono (radio 96 sobre un lienzo de 240). */
const hexVertices = [
    { x: 120, y: 24 },
    { x: 203.1, y: 72 },
    { x: 203.1, y: 168 },
    { x: 120, y: 216 },
    { x: 36.9, y: 168 },
    { x: 36.9, y: 72 },
];

/* ------------------------------------------------------------
   Ciclo de vida
   ------------------------------------------------------------ */
let previousBodyOverflow = '';

onMounted(() => {
    motionAllowed = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    previousBodyOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    elapsedFrame = requestAnimationFrame(advance);
    timers.push(setTimeout(() => emit('finished'), props.duration));
});

onBeforeUnmount(() => {
    timers.forEach(clearTimeout);
    timers.length = 0;

    if (elapsedFrame) {
        cancelAnimationFrame(elapsedFrame);
    }

    if (aimFrame) {
        cancelAnimationFrame(aimFrame);
    }

    document.body.style.overflow = previousBodyOverflow;
});
</script>


<style scoped>
/* ============================================================
   1. CONTENEDOR Y ESCENARIO
   ============================================================ */
.df-loader {
    position: fixed;
    inset: 0;
    z-index: 9999;
    overflow: hidden;
    background: radial-gradient(120% 90% at 50% 106%, #12121f 0%, #0a0a14 46%, #050510 100%);
    font-family: 'Manrope', 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif;
    -webkit-tap-highlight-color: transparent;
    touch-action: none;
    cursor: pointer;
}

.df-scene {
    position: absolute;
    inset: 0;
    overflow: hidden;
    isolation: isolate;
}

/* Halos de marca: violeta arriba y cian abajo. */
.df-glow {
    position: absolute;
    border-radius: 50%;
    filter: blur(80px);
    mix-blend-mode: screen;
    will-change: transform, opacity;
}

.df-glow--violet {
    top: -24vmax;
    left: 50%;
    width: 72vmax;
    height: 72vmax;
    margin-left: -36vmax;
    background: radial-gradient(circle, rgba(168, 85, 247, 0.26) 0%, rgba(98, 21, 192, 0.14) 44%, transparent 70%);
    animation: dfBreathe 13s ease-in-out infinite;
}

.df-glow--cyan {
    right: -18vmax;
    bottom: -26vmax;
    width: 58vmax;
    height: 58vmax;
    background: radial-gradient(circle, rgba(23, 237, 244, 0.18) 0%, rgba(59, 130, 246, 0.1) 46%, transparent 72%);
    animation: dfBreathe 17s ease-in-out -6s infinite;
}

/* Rejilla técnica con caída infinita y máscara radial. */
.df-grid {
    position: absolute;
    inset: -25%;
    background-image:
        linear-gradient(to right, rgba(168, 85, 247, 0.24) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(168, 85, 247, 0.24) 1px, transparent 1px);
    background-size: 68px 68px;
    -webkit-mask-image: radial-gradient(ellipse 62% 60% at 50% 46%, #000 0%, rgba(0, 0, 0, 0.5) 52%, transparent 80%);
    mask-image: radial-gradient(ellipse 62% 60% at 50% 46%, #000 0%, rgba(0, 0, 0, 0.5) 52%, transparent 80%);
    animation: dfGridFlow 16s linear infinite;
    will-change: transform;
}

/* Pistas de circuito (parallax con el cursor). */
.df-circuit {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    transform: translate3d(var(--df-par-x, 0px), var(--df-par-y, 0px), 0);
    transition: transform 0.6s cubic-bezier(0.22, 0.7, 0.2, 1);
    pointer-events: none;
}

.df-circuit__base path {
    fill: none;
    stroke: rgba(168, 85, 247, 0.28);
    stroke-width: 1.2;
    stroke-linecap: round;
    stroke-linejoin: round;
    vector-effect: non-scaling-stroke;
}

.df-circuit__flow path {
    fill: none;
    stroke: #17edf4;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
    stroke-dasharray: 86 2200;
    filter: drop-shadow(0 0 7px rgba(23, 237, 244, 0.8));
    animation: dfTraceRun var(--df-trace-duration, 4s) linear var(--df-trace-delay, 0s) infinite;
}

.df-circuit__nodes rect {
    fill: rgba(23, 237, 244, 0.9);
    filter: drop-shadow(0 0 8px rgba(23, 237, 244, 0.85));
    animation: dfNodePulse 2.8s ease-in-out infinite;
}

.df-circuit__nodes rect:nth-child(2n) {
    animation-delay: -1.1s;
}

.df-circuit__nodes rect:nth-child(3n) {
    animation-delay: -1.9s;
}

/* Línea de escaneo que baja una vez por ciclo. */
.df-scan {
    position: absolute;
    top: -10%;
    left: -10%;
    right: -10%;
    height: 1px;
    background: linear-gradient(90deg, transparent, rgba(23, 237, 244, 0.5) 28%, rgba(192, 132, 252, 0.5) 72%, transparent);
    box-shadow: 0 0 28px 6px rgba(23, 237, 244, 0.12);
    animation: dfScan 7s cubic-bezier(0.4, 0, 0.6, 1) 0.7s infinite;
    pointer-events: none;
}

/* Foco de luz que sigue al cursor. */
.df-spot {
    position: absolute;
    inset: 0;
    background: radial-gradient(340px circle at var(--df-spot-x, 50%) var(--df-spot-y, 50%), rgba(23, 237, 244, 0.15) 0%, rgba(168, 85, 247, 0.12) 38%, transparent 68%);
    mix-blend-mode: screen;
    opacity: 0;
    transition: opacity 0.5s ease;
    pointer-events: none;
}

.df-loader:hover .df-spot {
    opacity: 1;
}

.df-vignette {
    position: absolute;
    inset: 0;
    background: radial-gradient(ellipse at 50% 46%, transparent 34%, rgba(5, 5, 16, 0.55) 78%, rgba(5, 5, 16, 0.92) 100%);
}

/* ============================================================
   2. MARCO HUD (ESQUINAS Y ETIQUETAS)
   ============================================================ */
.df-hud {
    position: absolute;
    inset: 0;
    z-index: 1;
    pointer-events: none;
}

.df-hud__corner {
    position: absolute;
    width: 32px;
    height: 32px;
    border: 1px solid rgba(168, 85, 247, 0.4);
}

.df-hud__corner--tl {
    top: 20px;
    left: 20px;
    border-right: 0;
    border-bottom: 0;
}

.df-hud__corner--tr {
    top: 20px;
    right: 20px;
    border-left: 0;
    border-bottom: 0;
}

.df-hud__corner--bl {
    bottom: 20px;
    left: 20px;
    border-right: 0;
    border-top: 0;
}

.df-hud__corner--br {
    bottom: 20px;
    right: 20px;
    border-left: 0;
    border-top: 0;
}

.df-hud__tag {
    position: absolute;
    font-size: 9px;
    font-weight: 700;
    letter-spacing: 0.28em;
    text-transform: uppercase;
    color: rgba(192, 132, 252, 0.5);
    font-variant-numeric: tabular-nums;
}

.df-hud__tag--tl {
    top: 31px;
    left: 62px;
}

.df-hud__tag--tr {
    top: 31px;
    right: 62px;
}


/* ============================================================
   3. CONTENIDO (EMBLEMA, PROGRESO, ESTADO Y LECTURA)
   ============================================================ */
.df-content {
    position: absolute;
    inset: 0;
    z-index: 2;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(12px, 2vmin, 22px);
    padding: 24px;
    text-align: center;
}

/* El emblema se inclina en 3D con el cursor. */
.df-emblem {
    position: relative;
    display: grid;
    place-items: center;
    width: clamp(180px, 33vmin, 290px);
    height: clamp(180px, 33vmin, 290px);
    transform: perspective(900px) rotateX(var(--df-tilt-x, 0deg)) rotateY(var(--df-tilt-y, 0deg));
    transition: transform 0.5s cubic-bezier(0.22, 0.7, 0.2, 1);
    will-change: transform;
}

.df-emblem__halo {
    position: absolute;
    inset: 14%;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(168, 85, 247, 0.45) 0%, rgba(98, 21, 192, 0.26) 46%, transparent 72%);
    filter: blur(26px);
    animation: dfHaloPulse 4.4s ease-in-out infinite;
}

.df-ring {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    overflow: visible;
}

.df-ring__dash {
    fill: none;
    stroke: rgba(192, 132, 252, 0.55);
    stroke-width: 1.2;
    stroke-dasharray: 2 11;
    stroke-linecap: round;
    transform-box: view-box;
    transform-origin: 50% 50%;
    animation: dfSpin 20s linear infinite reverse;
}

.df-ring__reticle {
    transform-box: view-box;
    transform-origin: 50% 50%;
    animation: dfSpin 64s linear infinite;
}

.df-ring__hex-group {
    transform-box: view-box;
    transform-origin: 50% 50%;
    animation: dfSpin 28s linear infinite;
}

.df-ring__hex-inner {
    transform-box: view-box;
    transform-origin: 50% 50%;
    animation: dfSpin 46s linear infinite reverse;
}

.df-ring__mark {
    fill: #17edf4;
    opacity: 0.85;
    filter: drop-shadow(0 0 5px rgba(23, 237, 244, 0.8));
}

.df-ring__orbit {
    transform-box: view-box;
    transform-origin: 50% 50%;
    animation: dfSpin 7.5s linear infinite;
}

.df-logo {
    position: relative;
    width: 48%;
    height: 26%;
    object-fit: contain;
    filter: drop-shadow(0 0 18px rgba(168, 85, 247, 0.55));
    animation: dfLogoIn 0.9s cubic-bezier(0.22, 0.7, 0.2, 1) both, dfLogoGlow 3.8s ease-in-out 0.9s infinite;
    will-change: transform, opacity, filter;
}

/* Anillo de pulso: se remonta en cada toque. */
.df-pulse {
    position: absolute;
    inset: 7%;
    border-radius: 50%;
    border: 1px solid rgba(23, 237, 244, 0.85);
    box-shadow: 0 0 26px rgba(23, 237, 244, 0.35), inset 0 0 26px rgba(168, 85, 247, 0.4);
    pointer-events: none;
    animation: dfPulse 1s cubic-bezier(0.2, 0.7, 0.2, 1) both;
}

/* Barra de progreso segmentada. */
.df-progress {
    position: relative;
    width: clamp(200px, 46vw, 320px);
    height: 4px;
    border-radius: 999px;
    background: rgba(168, 85, 247, 0.16);
    box-shadow: inset 0 0 0 1px rgba(168, 85, 247, 0.22);
    animation: dfRise 0.8s 0.25s both;
}

.df-progress__bar {
    position: absolute;
    inset: 0 auto 0 0;
    width: 0;
    border-radius: inherit;
    background-image:
        repeating-linear-gradient(90deg, rgba(5, 5, 16, 0) 0 10px, rgba(5, 5, 16, 0.85) 10px 12px),
        linear-gradient(90deg, #6215c0 0%, #a855f7 48%, #17edf4 100%);
    box-shadow: 0 0 14px rgba(23, 237, 244, 0.45);
    animation: dfProgressFill var(--df-duration, 4000ms) linear forwards;
}

.df-progress__spark {
    position: absolute;
    top: 50%;
    right: -3px;
    width: 7px;
    height: 7px;
    margin-top: -3.5px;
    border-radius: 50%;
    background: #eafeff;
    box-shadow: 0 0 12px 3px rgba(23, 237, 244, 0.85), 0 0 26px 8px rgba(168, 85, 247, 0.45);
}

.df-status {
    margin: 0;
    font-size: clamp(10px, 1.5vmin, 13px);
    font-weight: 600;
    letter-spacing: 0.3em;
    text-transform: uppercase;
    color: rgba(226, 232, 240, 0.72);
    animation: dfRise 0.8s 0.4s both;
}

.df-dots i {
    display: inline-block;
    font-style: normal;
    animation: dfDotPulse 1.6s ease-in-out infinite;
}

.df-dots i:nth-child(2) {
    animation-delay: 0.2s;
}

.df-dots i:nth-child(3) {
    animation-delay: 0.4s;
}

.df-percent {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    font-family: 'Inter', 'Manrope', system-ui, sans-serif;
    font-size: clamp(9px, 1.3vmin, 11px);
    font-weight: 700;
    letter-spacing: 0.24em;
    color: rgba(23, 237, 244, 0.9);
    font-variant-numeric: tabular-nums;
    animation: dfRise 0.8s 0.5s both;
}

.df-percent__key {
    padding: 2px 6px;
    border: 1px solid rgba(168, 85, 247, 0.45);
    border-radius: 3px;
    font-size: 0.9em;
    letter-spacing: 0.18em;
    color: rgba(192, 132, 252, 0.9);
}

.df-hint {
    margin: 0;
    font-size: clamp(9px, 1.25vmin, 11px);
    font-weight: 600;
    letter-spacing: 0.22em;
    text-transform: uppercase;
    color: rgba(148, 163, 184, 0.5);
    animation: dfRise 0.8s 0.62s both;
}

.df-hint--tap {
    display: none;
}

/* Onda que estalla en el punto exacto del toque. */
.df-tap {
    position: absolute;
    z-index: 3;
    left: var(--df-tap-x, 50%);
    top: var(--df-tap-y, 50%);
    width: 24px;
    height: 24px;
    margin: -12px 0 0 -12px;
    border: 1px solid rgba(23, 237, 244, 0.9);
    border-radius: 50%;
    box-shadow: 0 0 22px rgba(23, 237, 244, 0.5);
    pointer-events: none;
    animation: dfTap 0.8s cubic-bezier(0.2, 0.7, 0.2, 1) forwards;
}


/* ============================================================
   4. ANIMACIONES
   ============================================================ */
@keyframes dfBreathe {
    0%,
    100% {
        transform: scale(1);
        opacity: 0.9;
    }
    50% {
        transform: scale(1.08);
        opacity: 1;
    }
}

@keyframes dfGridFlow {
    from {
        transform: translate3d(0, 0, 0);
    }
    to {
        transform: translate3d(0, 68px, 0);
    }
}

@keyframes dfTraceRun {
    from {
        stroke-dashoffset: 340;
    }
    to {
        stroke-dashoffset: -1500;
    }
}

@keyframes dfNodePulse {
    0%,
    100% {
        opacity: 0.35;
    }
    50% {
        opacity: 1;
    }
}

@keyframes dfScan {
    0% {
        transform: translate3d(0, -12vh, 0);
        opacity: 0;
    }
    12% {
        opacity: 0.6;
    }
    88% {
        opacity: 0.6;
    }
    100% {
        transform: translate3d(0, 132vh, 0);
        opacity: 0;
    }
}

@keyframes dfSpin {
    from {
        transform: rotate(0deg);
    }
    to {
        transform: rotate(360deg);
    }
}

@keyframes dfHaloPulse {
    0%,
    100% {
        transform: scale(1);
        opacity: 0.75;
    }
    50% {
        transform: scale(1.08);
        opacity: 1;
    }
}

@keyframes dfLogoIn {
    from {
        opacity: 0;
        transform: scale(0.86);
    }
    to {
        opacity: 1;
        transform: scale(1);
    }
}

@keyframes dfLogoGlow {
    0%,
    100% {
        filter: drop-shadow(0 0 16px rgba(168, 85, 247, 0.45));
    }
    50% {
        filter: drop-shadow(0 0 28px rgba(23, 237, 244, 0.5));
    }
}

@keyframes dfPulse {
    from {
        transform: scale(0.62);
        opacity: 0.9;
    }
    to {
        transform: scale(1.32);
        opacity: 0;
    }
}

@keyframes dfTap {
    from {
        transform: scale(0.3);
        opacity: 0.95;
    }
    to {
        transform: scale(6.2);
        opacity: 0;
    }
}

@keyframes dfRise {
    from {
        opacity: 0;
        transform: translateY(16px) scale(0.98);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

@keyframes dfProgressFill {
    from {
        width: 0;
    }
    to {
        width: 100%;
    }
}

@keyframes dfDotPulse {
    0%,
    100% {
        opacity: 0.25;
    }
    50% {
        opacity: 1;
    }
}

/* ============================================================
   5. RESPONSIVE
   ============================================================ */
@media (max-width: 768px) {
    .df-glow--violet {
        width: 88vmax;
        height: 88vmax;
        margin-left: -44vmax;
    }

    .df-glow--cyan {
        width: 76vmax;
        height: 76vmax;
    }

    .df-hud__corner {
        width: 22px;
        height: 22px;
    }

    .df-hud__corner--tl {
        top: 14px;
        left: 14px;
    }

    .df-hud__corner--tr {
        top: 14px;
        right: 14px;
    }

    .df-hud__corner--bl {
        bottom: 14px;
        left: 14px;
    }

    .df-hud__corner--br {
        bottom: 14px;
        right: 14px;
    }

    .df-hud__tag {
        display: none;
    }
}

/* En pantallas táctiles no hay cursor: se invita a tocar. */
@media (hover: none) and (pointer: coarse) {
    .df-hint--mouse {
        display: none;
    }

    .df-hint--tap {
        display: block;
    }

    .df-loader {
        cursor: default;
    }
}

@media (max-height: 560px) and (orientation: landscape) {
    .df-content {
        gap: 8px;
        padding: 12px;
    }

    .df-emblem {
        width: clamp(104px, 26vmin, 168px);
        height: clamp(104px, 26vmin, 168px);
    }

    .df-progress {
        width: clamp(170px, 38vw, 250px);
    }

    .df-hint {
        display: none;
    }
}

/* Accesibilidad: respeta la preferencia de movimiento reducido. */
@media (prefers-reduced-motion: reduce) {
    .df-glow,
    .df-grid,
    .df-scan,
    .df-circuit__flow path,
    .df-circuit__nodes rect,
    .df-ring__dash,
    .df-ring__reticle,
    .df-ring__hex-group,
    .df-ring__hex-inner,
    .df-ring__orbit,
    .df-emblem__halo,
    .df-logo,
    .df-pulse,
    .df-progress__bar,
    .df-dots i,
    .df-tap {
        animation: none !important;
    }

    .df-scan,
    .df-tap {
        display: none;
    }

    .df-pulse {
        opacity: 0;
    }

    .df-progress__bar {
        width: 100%;
    }

    .df-emblem {
        transform: none;
        transition: none;
    }

    .df-circuit {
        transform: none;
        transition: none;
    }
}
</style>

