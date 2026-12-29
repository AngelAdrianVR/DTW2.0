<template>
    <!--
        ============================================================
        PANTALLA DE CARGA TEMÁTICA (San Valentín) — DTW
        ============================================================
        Escena en capas (z-index dentro de .sv-scene):
          1) .sv-halo      → dos halos rojos a la deriva
          2) .sv-floor     → resplandor carmesí del suelo
          3) .sv-heart     → corazones flotando a tres profundidades
          4) .sv-spark     → destellos rosa-dorados
          5) .sv-vignette  → viñeta
          6) .sv-content   → corazón-caja con bombones, felicitación,
                             progreso y estado

        Interacción: al tocar la pantalla el corazón late con más fuerza;
        el emblema usa `:key="beatRound"`, así que Vue lo remonta y las
        animaciones (latido, anillos y corazón pequeño) arrancan de nuevo.

        Rendimiento: todo lo animado usa `transform` y `opacity` (GPU); no
        hay imágenes de fondo, así que la portada pinta al instante.

        Contrato (igual que el resto de loaders):
          - `duration` indica cuánto tarda en emitir `finished`.
          - El padre decide cuándo desmontar el componente.
    -->
    <Teleport to="body">
        <div
            v-if="isVisible"
            class="sv-loader"
            :style="{ '--sv-duration': `${duration}ms` }"
            role="status"
            aria-live="polite"
            :aria-label="status"
            @pointerdown="beat"
        >
            <!-- ==================== ESCENARIO ==================== -->
            <div class="sv-scene" aria-hidden="true">
                <span class="sv-halo sv-halo--a"></span>
                <span class="sv-halo sv-halo--b"></span>
                <span class="sv-floor"></span>

                <!-- Corazones flotando -->
                <span
                    v-for="(heart, index) in hearts"
                    :key="`heart-${index}`"
                    class="sv-heart"
                    :style="heartStyle(heart)"
                >
                    <svg viewBox="0 0 32 30" focusable="false">
                        <path
                            d="M16 29 C7.4 22.6 1.6 17.8 1.6 11.4 C1.6 5.8 5.8 1.4 11 1.4 C13.4 1.4 15.2 2.6 16 4.8 C16.8 2.6 18.6 1.4 21 1.4 C26.2 1.4 30.4 5.8 30.4 11.4 C30.4 17.8 24.6 22.6 16 29 Z"
                            fill="currentColor"
                        />
                    </svg>
                </span>

                <!-- Destellos -->
                <span
                    v-for="(spark, index) in sparks"
                    :key="`spark-${index}`"
                    class="sv-spark"
                    :style="sparkStyle(spark)"
                ></span>

                <div class="sv-vignette"></div>
            </div>

            <!-- ==================== CONTENIDO ==================== -->
            <div class="sv-content">
                <!-- Corazón-caja con bombones (se remonta en cada latido) -->
                <div class="sv-emblem" :key="beatRound">
                    <span class="sv-emblem__ring"></span>
                    <span class="sv-emblem__ring sv-emblem__ring--late"></span>

                    <svg class="sv-box" viewBox="0 0 300 280" aria-hidden="true">
                        <defs>
                            <linearGradient id="svShell" x1="0" y1="0" x2="0.2" y2="1">
                                <stop offset="0" stop-color="#e8203f" />
                                <stop offset="52%" stop-color="#b80f2b" />
                                <stop offset="100%" stop-color="#7c0517" />
                            </linearGradient>
                            <linearGradient id="svRim" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0" stop-color="#ffe7b0" />
                                <stop offset="46%" stop-color="#e8b75c" />
                                <stop offset="100%" stop-color="#b47f24" />
                            </linearGradient>
                            <radialGradient id="svInner" cx="50%" cy="32%" r="74%">
                                <stop offset="0" stop-color="#900e24" />
                                <stop offset="100%" stop-color="#520310" />
                            </radialGradient>
                            <path
                                id="svHeartPath"
                                d="M150 250 C60 190 20 150 20 96 C20 52 56 24 92 24 C120 24 140 40 150 62 C160 40 180 24 208 24 C244 24 280 52 280 96 C280 150 240 190 150 250 Z"
                            />
                        </defs>

                        <!-- Caja en forma de corazón -->
                        <use href="#svHeartPath" fill="url(#svShell)" />
                        <use
                            href="#svHeartPath"
                            transform="translate(150 150) scale(0.8) translate(-150 -150)"
                            fill="url(#svInner)"
                        />
                        <use
                            href="#svHeartPath"
                            fill="none"
                            stroke="url(#svRim)"
                            stroke-width="7"
                            stroke-linejoin="round"
                        />

                        <!-- Bombones -->
                        <g v-for="(bonbon, index) in bonbons" :key="`bonbon-${index}`">
                            <circle :cx="bonbon.cx" :cy="bonbon.cy" :r="bonbon.r" :fill="bonbon.color" />
                            <circle
                                :cx="bonbon.cx"
                                :cy="bonbon.cy"
                                :r="bonbon.r"
                                fill="none"
                                stroke="#000000"
                                stroke-opacity=".3"
                                stroke-width="1.6"
                            />
                            <circle :cx="bonbon.cx" :cy="bonbon.cy" :r="bonbon.r * 0.44" :fill="bonbon.swirl" />
                            <circle
                                :cx="bonbon.cx - bonbon.r * 0.34"
                                :cy="bonbon.cy - bonbon.r * 0.38"
                                :r="bonbon.r * 0.17"
                                fill="#ffffff"
                                opacity=".42"
                            />
                        </g>
                    </svg>

                    <!-- Corazoncitos que saltan al tocar -->
                    <span
                        v-for="(burst, index) in bursts"
                        :key="`burst-${index}`"
                        class="sv-burst"
                        :style="burstStyle(burst)"
                    >
                        <svg viewBox="0 0 32 30" focusable="false">
                            <path
                                d="M16 29 C7.4 22.6 1.6 17.8 1.6 11.4 C1.6 5.8 5.8 1.4 11 1.4 C13.4 1.4 15.2 2.6 16 4.8 C16.8 2.6 18.6 1.4 21 1.4 C26.2 1.4 30.4 5.8 30.4 11.4 C30.4 17.8 24.6 22.6 16 29 Z"
                                fill="currentColor"
                            />
                        </svg>
                    </span>
                </div>

                <p class="sv-kicker">14 de febrero</p>
                <h1 class="sv-title">Feliz San Valentín</h1>

                <div class="sv-progress" aria-hidden="true">
                    <span class="sv-progress__bar"></span>
                </div>

                <p class="sv-status">
                    {{ status }}
                    <span class="sv-dots" aria-hidden="true"><i>.</i><i>.</i><i>.</i></span>
                </p>

                <p class="sv-hint">Toca la pantalla</p>
            </div>
        </div>
    </Teleport>
</template>


<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    /** Tiempo visible antes de emitir `finished` (4 s por defecto). */
    duration: { type: Number, default: 4000 },
    /** Texto inferior de estado. */
    status: { type: String, default: 'Endulzando la espera' },
});

const emit = defineEmits(['finished']);

const isVisible = ref(true);

/**
 * Ronda del latido: cada toque la incrementa. Como el emblema usa
 * `:key="beatRound"`, Vue lo vuelve a montar y el corazón late de nuevo.
 */
const beatRound = ref(0);

const beat = () => {
    beatRound.value += 1;
};

/**
 * Bombones dentro de la caja. Posturas fijas (se probaron contra el hueco
 * del corazón) para que el acomodo sea idéntico en cada carga.
 */
const bonbons = [
    { cx: 104, cy: 88, r: 19, color: '#4a2214', swirl: '#6b3a22' },
    { cx: 150, cy: 88, r: 20, color: '#f1ddc0', swirl: '#cfae82' },
    { cx: 196, cy: 88, r: 19, color: '#8d5027', swirl: '#b06f37' },
    { cx: 80, cy: 132, r: 18, color: '#d9a441', swirl: '#f0c877' },
    { cx: 124, cy: 132, r: 19, color: '#a3122c', swirl: '#c93a56' },
    { cx: 168, cy: 132, r: 19, color: '#4a2214', swirl: '#6b3a22' },
    { cx: 210, cy: 130, r: 18, color: '#f1ddc0', swirl: '#cfae82' },
    { cx: 100, cy: 176, r: 18, color: '#8d5027', swirl: '#b06f37' },
    { cx: 144, cy: 174, r: 19, color: '#d9a441', swirl: '#f0c877' },
    { cx: 188, cy: 176, r: 18, color: '#a3122c', swirl: '#c93a56' },
    { cx: 150, cy: 212, r: 17, color: '#4a2214', swirl: '#6b3a22' },
];

/* Corazoncitos que saltan del emblema al tocar la pantalla. */
const bursts = [
    { left: '24%', top: '30%', size: '13px', x: '-12px', y: '-52px', tone: '#ff8098', delay: '0s' },
    { left: '70%', top: '24%', size: '11px', x: '14px', y: '-60px', tone: '#ffd0da', delay: '-0.12s' },
    { left: '50%', top: '16%', size: '15px', x: '2px', y: '-72px', tone: '#ff2d55', delay: '-0.06s' },
];

const burstStyle = (burst) => ({
    left: burst.left,
    top: burst.top,
    '--sv-burst-size': burst.size,
    '--sv-burst-x': burst.x,
    '--sv-burst-y': burst.y,
    '--sv-burst-delay': burst.delay,
    color: burst.tone,
});

/* Reparto determinista: la escena es igual en cada carga, sin Math.random. */
const HEART_TONES = ['#ff4d6d', '#ff8098', '#d90b32', '#ffb3c1', '#ff2d55', '#e01b3f'];

const hearts = Array.from({ length: 11 }, (_, index) => {
    const depth = index % 3; // 0 = lejos, 1 = medio, 2 = cerca

    return {
        left: `${((index * 43.7 + 4) % 96).toFixed(2)}%`,
        size: `${(11 + (index % 5) * 4 + depth * 2).toFixed(0)}px`,
        duration: `${16 + (index % 5) * 3}s`,
        delay: `-${((index * 2.3) % 18).toFixed(2)}s`,
        drift: `${(((index * 9) % 11) - 5).toFixed(1)}vw`,
        tilt: `${(((index * 17) % 30) - 15).toFixed(0)}deg`,
        tone: HEART_TONES[index % HEART_TONES.length],
        opacity: (0.16 + ((index * 5) % 22) / 100).toFixed(2),
        blur: depth === 0 ? '1.4px' : depth === 1 ? '0.5px' : '0',
    };
});

const heartStyle = (heart) => ({
    left: heart.left,
    '--sv-heart-size': heart.size,
    '--sv-heart-duration': heart.duration,
    '--sv-heart-delay': heart.delay,
    '--sv-heart-drift': heart.drift,
    '--sv-heart-tilt': heart.tilt,
    '--sv-heart-opacity': heart.opacity,
    '--sv-heart-blur': heart.blur,
    color: heart.tone,
});

const sparks = Array.from({ length: 12 }, (_, index) => ({
    left: `${((index * 73.3 + 9) % 92).toFixed(2)}%`,
    top: `${((index * 31.7 + 8) % 84).toFixed(2)}%`,
    size: `${(2 + (index % 3) * 1.2).toFixed(1)}px`,
    duration: `${(2.6 + (index % 4) * 0.9).toFixed(1)}s`,
    delay: `-${((index * 0.8) % 4).toFixed(1)}s`,
}));

const sparkStyle = (spark) => ({
    left: spark.left,
    top: spark.top,
    '--sv-spark-size': spark.size,
    '--sv-spark-duration': spark.duration,
    '--sv-spark-delay': spark.delay,
});

const timers = [];
let previousBodyOverflow = '';

const lockScroll = () => {
    previousBodyOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
};

const unlockScroll = () => {
    document.body.style.overflow = previousBodyOverflow;
};

onMounted(() => {
    lockScroll();
    timers.push(setTimeout(() => emit('finished'), props.duration));
});

onBeforeUnmount(() => {
    timers.forEach(clearTimeout);
    timers.length = 0;
    unlockScroll();
});
</script>


<style scoped>
/* ============================================================
   1. CONTENEDOR Y ESCENA
   ============================================================ */
.sv-loader {
    position: fixed;
    inset: 0;
    z-index: 9999;
    overflow: hidden;
    background: radial-gradient(120% 94% at 50% 108%, #7d0a18 0%, #45030e 40%, #1e0108 74%, #0c0004 100%);
    font-family: 'Manrope', 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif;
    -webkit-tap-highlight-color: transparent;
    touch-action: manipulation;
    cursor: pointer;
}

.sv-scene {
    position: absolute;
    inset: 0;
    overflow: hidden;
    isolation: isolate;
}

.sv-halo {
    position: absolute;
    border-radius: 50%;
    filter: blur(74px);
    mix-blend-mode: screen;
    will-change: transform, opacity;
}

.sv-halo--a {
    top: -20vmax;
    left: -16vmax;
    width: 66vmax;
    height: 66vmax;
    background: radial-gradient(circle, rgba(255, 62, 96, 0.34) 0%, rgba(190, 20, 54, 0.1) 46%, transparent 70%);
    animation: svDriftA 19s ease-in-out infinite;
}

.sv-halo--b {
    right: -18vmax;
    bottom: -22vmax;
    width: 60vmax;
    height: 60vmax;
    background: radial-gradient(circle, rgba(255, 120, 96, 0.24) 0%, rgba(150, 12, 40, 0.08) 48%, transparent 72%);
    animation: svDriftB 23s ease-in-out infinite;
}

/* Resplandor carmesí del suelo. */
.sv-floor {
    position: absolute;
    left: 50%;
    bottom: -24vh;
    width: 130vw;
    height: 62vh;
    transform: translateX(-50%);
    background: radial-gradient(60% 100% at 50% 100%, rgba(255, 58, 92, 0.4) 0%, rgba(196, 16, 52, 0.12) 48%, transparent 72%);
    pointer-events: none;
}

/* Corazones flotando. */
.sv-heart {
    position: absolute;
    left: var(--sv-heart-left, 50%);
    bottom: -8vh;
    width: var(--sv-heart-size, 18px);
    opacity: 0;
    filter: blur(var(--sv-heart-blur, 0));
    animation: svFloat var(--sv-heart-duration, 18s) linear var(--sv-heart-delay, 0s) infinite;
    will-change: transform, opacity;
}

.sv-heart svg {
    display: block;
    width: 100%;
    height: auto;
    filter: drop-shadow(0 0 8px currentColor);
}

.sv-spark {
    position: absolute;
    left: var(--sv-spark-left, 50%);
    top: var(--sv-spark-top, 40%);
    width: var(--sv-spark-size, 3px);
    height: var(--sv-spark-size, 3px);
    border-radius: 50%;
    background: radial-gradient(circle, #fff2f6 0%, #ff9fb6 60%, rgba(255, 150, 180, 0) 100%);
    box-shadow: 0 0 10px rgba(255, 150, 180, 0.75);
    opacity: 0;
    animation: svTwinkle var(--sv-spark-duration, 3.4s) ease-in-out var(--sv-spark-delay, 0s) infinite;
    will-change: transform, opacity;
}

.sv-vignette {
    position: absolute;
    inset: 0;
    background: radial-gradient(ellipse at 50% 48%, transparent 38%, rgba(24, 1, 7, 0.42) 78%, rgba(10, 0, 3, 0.86) 100%);
}


/* ============================================================
   2. CONTENIDO (CORAZÓN-CAJA, PROGRESO Y ESTADO)
   ============================================================ */
.sv-content {
    position: absolute;
    inset: 0;
    z-index: 2;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(10px, 2vmin, 20px);
    padding: 24px;
    text-align: center;
}

.sv-emblem {
    position: relative;
    display: grid;
    place-items: center;
    width: clamp(150px, 30vmin, 240px);
    height: clamp(150px, 30vmin, 240px);
    animation: svRise 0.8s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

/* Anillos que se expanden con cada latido. */
.sv-emblem__ring {
    position: absolute;
    inset: 6%;
    border-radius: 50%;
    border: 1px solid rgba(255, 150, 178, 0.4);
    opacity: 0;
    animation: svRing 3s cubic-bezier(0.22, 0.7, 0.2, 1) infinite;
    will-change: transform, opacity;
}

.sv-emblem__ring--late {
    animation-delay: 1.5s;
}

.sv-box {
    position: relative;
    width: 100%;
    height: auto;
    overflow: visible;
    filter: drop-shadow(0 18px 34px rgba(70, 2, 14, 0.72)) drop-shadow(0 0 32px rgba(255, 70, 106, 0.28));
    animation: svBeat 3s cubic-bezier(0.36, 0.2, 0.28, 1) infinite;
    will-change: transform;
}

/* Corazoncitos que saltan al tocar. */
.sv-burst {
    position: absolute;
    width: var(--sv-burst-size, 13px);
    opacity: 0;
    animation: svBurst 1.4s cubic-bezier(0.2, 0.7, 0.3, 1) var(--sv-burst-delay, 0s) both;
    will-change: transform, opacity;
}

.sv-burst svg {
    display: block;
    width: 100%;
    height: auto;
}

.sv-kicker {
    margin: 0;
    font-size: clamp(11px, 2.3vmin, 17px);
    font-weight: 600;
    letter-spacing: 0.4em;
    text-indent: 0.4em;
    text-transform: uppercase;
    color: #ffc2cf;
    text-shadow: 0 0 22px rgba(255, 90, 122, 0.5);
    animation: svRise 0.8s 0.12s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

.sv-title {
    margin: 0;
    font-size: clamp(26px, 6.6vmin, 58px);
    font-weight: 800;
    line-height: 1.06;
    letter-spacing: -0.01em;
    background: linear-gradient(180deg, #fff6f8 0%, #ffd7e0 40%, #ff9ab2 72%, #f26286 100%);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    -webkit-text-fill-color: transparent;
    animation:
        svRise 0.9s 0.2s cubic-bezier(0.22, 0.7, 0.2, 1) both,
        svTitleGlow 3.4s 1s ease-in-out infinite;
}

.sv-progress {
    position: relative;
    width: clamp(180px, 42vw, 300px);
    height: 2px;
    border-radius: 999px;
    background: rgba(255, 160, 186, 0.18);
    box-shadow: inset 0 0 0 1px rgba(255, 190, 208, 0.14);
    overflow: hidden;
    animation: svRise 0.8s 0.5s both;
}

.sv-progress__bar {
    position: absolute;
    inset: 0 auto 0 0;
    width: 0;
    border-radius: inherit;
    background: linear-gradient(90deg, rgba(255, 140, 172, 0.32), #ff9ab2 55%, #fff1f5);
    box-shadow: 0 0 14px rgba(255, 90, 122, 0.6);
    animation: svProgressFill var(--sv-duration, 4000ms) linear forwards;
}

.sv-status {
    margin: 0;
    font-size: clamp(11px, 2vmin, 15px);
    letter-spacing: 0.06em;
    color: rgba(255, 206, 218, 0.8);
    animation: svRise 0.8s 0.58s both;
}

.sv-dots i {
    display: inline-block;
    animation: svDot 1.6s ease-in-out infinite;
}

.sv-dots i:nth-child(2) {
    animation-delay: 0.2s;
}

.sv-dots i:nth-child(3) {
    animation-delay: 0.4s;
}

.sv-hint {
    margin: 0;
    font-size: clamp(9px, 1.6vmin, 12px);
    letter-spacing: 0.26em;
    text-indent: 0.26em;
    text-transform: uppercase;
    color: rgba(255, 184, 202, 0.42);
    animation: svRise 0.8s 0.72s both;
}


/* ============================================================
   3. ANIMACIONES
   ============================================================ */
@keyframes svDriftA {
    0%,
    100% {
        transform: translate3d(0, 0, 0) scale(1);
        opacity: 0.86;
    }
    50% {
        transform: translate3d(4vw, 3vh, 0) scale(1.08);
        opacity: 1;
    }
}

@keyframes svDriftB {
    0%,
    100% {
        transform: translate3d(0, 0, 0) scale(1.04);
        opacity: 0.92;
    }
    50% {
        transform: translate3d(-3vw, -4vh, 0) scale(1);
        opacity: 0.68;
    }
}

@keyframes svFloat {
    0% {
        transform: translate3d(0, 0, 0) rotate(var(--sv-heart-tilt, 0deg)) scale(0.7);
        opacity: 0;
    }
    14% {
        opacity: var(--sv-heart-opacity, 0.3);
    }
    80% {
        opacity: var(--sv-heart-opacity, 0.3);
    }
    100% {
        transform: translate3d(var(--sv-heart-drift, 0), -112vh, 0) rotate(var(--sv-heart-tilt, 0deg)) scale(1);
        opacity: 0;
    }
}

@keyframes svTwinkle {
    0%,
    100% {
        transform: scale(0.6);
        opacity: 0.18;
    }
    50% {
        transform: scale(1.3);
        opacity: 1;
    }
}

/* Latido doble: dos pulsos seguidos y descanso hasta el siguiente. */
@keyframes svBeat {
    0%,
    100% {
        transform: scale(1);
    }
    8% {
        transform: scale(1.07);
    }
    16% {
        transform: scale(1.01);
    }
    24% {
        transform: scale(1.05);
    }
    36% {
        transform: scale(1);
    }
}

@keyframes svRing {
    0% {
        transform: scale(0.72);
        opacity: 0;
    }
    16% {
        opacity: 0.55;
    }
    100% {
        transform: scale(1.34);
        opacity: 0;
    }
}

@keyframes svBurst {
    0% {
        transform: translate(0, 0) scale(0.4);
        opacity: 0;
    }
    22% {
        opacity: 1;
    }
    100% {
        transform: translate(var(--sv-burst-x, 0px), var(--sv-burst-y, -50px)) scale(1.15);
        opacity: 0;
    }
}

@keyframes svRise {
    from {
        opacity: 0;
        transform: translateY(14px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}

@keyframes svProgressFill {
    from {
        width: 0;
    }
    to {
        width: 100%;
    }
}

@keyframes svDot {
    0%,
    100% {
        opacity: 0.25;
    }
    50% {
        opacity: 1;
    }
}

@keyframes svTitleGlow {
    0%,
    100% {
        filter: drop-shadow(0 6px 20px rgba(255, 70, 106, 0.32));
    }
    50% {
        filter: drop-shadow(0 8px 30px rgba(255, 120, 148, 0.6));
    }
}


/* ============================================================
   4. RESPONSIVE
   ============================================================ */
@media (max-width: 768px) {
    .sv-heart:nth-child(2n),
    .sv-spark:nth-child(2n) {
        display: none;
    }

    .sv-kicker {
        letter-spacing: 0.32em;
        text-indent: 0.32em;
    }
}

@media (max-height: 560px) and (orientation: landscape) {
    .sv-content {
        gap: 5px;
        padding: 10px 12px 18px;
    }

    .sv-emblem {
        width: clamp(104px, 24vmin, 150px);
        height: clamp(104px, 24vmin, 150px);
    }

    .sv-title {
        font-size: clamp(20px, 6vmin, 34px);
    }

    .sv-progress {
        width: clamp(150px, 34vw, 240px);
    }

    .sv-hint {
        display: none;
    }
}

/* Accesibilidad: respeta la preferencia de movimiento reducido. */
@media (prefers-reduced-motion: reduce) {
    .sv-heart,
    .sv-spark,
    .sv-burst,
    .sv-emblem__ring {
        display: none;
    }

    .sv-halo,
    .sv-box,
    .sv-progress__bar,
    .sv-dots i,
    .sv-emblem,
    .sv-kicker,
    .sv-title,
    .sv-status,
    .sv-hint {
        animation: none !important;
    }

    .sv-progress__bar {
        width: 100%;
    }
}
</style>
