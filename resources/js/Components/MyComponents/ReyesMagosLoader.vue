<template>
    <!--
        ============================================================
        PANTALLA DE CARGA TEMÁTICA (Reyes Magos) — DTW
        ============================================================
        Escena en capas (z-index dentro de .rm-scene):
          1) .rm-sky          → cielo nocturno azul profundo
          2) .rm-nebula       → dos resplandores azules a la deriva
          3) .rm-star         → estrellas titilando
          4) .rm-gleam        → tres destellos de cuatro picos
          5) .rm-mote         → polvo dorado flotando
          6) .rm-dune--back   → duna lejana con filo azul
          7) .rm-caravan      → Melchor, Gaspar y Baltasar a camello
          8) .rm-dune--front  → duna cercana (tapa las patas)
          9) .rm-horizon      → resplandor del horizonte
         10) .rm-content      → rosca con el logotipo, felicitación,
                                progreso y estado

        Interacción: el emblema (rosca + logotipo) se inclina unos grados
        siguiendo el cursor (`tilt`), con perspectiva 3D suave.

        Rendimiento: todo lo animado usa `transform` y `opacity` (GPU); no
        hay imágenes de fondo, así que la portada pinta al instante.

        Contrato (igual que el resto de loaders):
          - `duration` indica cuánto tarda en emitir `finished`.
          - El padre decide cuándo desmontar el componente.
    -->
    <Teleport to="body">
        <div
            v-if="isVisible"
            class="rm-loader"
            :style="rootStyle"
            role="status"
            aria-live="polite"
            :aria-label="status"
            @pointermove="tilt"
            @pointerleave="resetTilt"
        >
            <!-- ==================== ESCENARIO ==================== -->
            <div class="rm-scene" aria-hidden="true">
                <div class="rm-sky"></div>
                <span class="rm-nebula rm-nebula--a"></span>
                <span class="rm-nebula rm-nebula--b"></span>

                <!-- Estrellas titilando -->
                <span
                    v-for="(star, index) in stars"
                    :key="`star-${index}`"
                    class="rm-star"
                    :style="starStyle(star)"
                ></span>

                <!-- Destellos de cuatro picos -->
                <span
                    v-for="(gleam, index) in gleams"
                    :key="`gleam-${index}`"
                    class="rm-gleam"
                    :style="gleamStyle(gleam)"
                ></span>

                <!-- Polvo dorado -->
                <span
                    v-for="(mote, index) in motes"
                    :key="`mote-${index}`"
                    class="rm-mote"
                    :style="moteStyle(mote)"
                ></span>

                <!-- Duna lejana -->
                <svg class="rm-dune rm-dune--back" viewBox="0 0 100 20" preserveAspectRatio="none" focusable="false">
                    <path
                        d="M0 20 L0 11.4 C12 8.4 22 12.2 34 9.2 C48 5.8 60 11.2 74 8.2 C86 5.6 94 9 100 7.6 L100 20 Z"
                        fill="#0c2461"
                    />
                    <path
                        d="M0 11.4 C12 8.4 22 12.2 34 9.2 C48 5.8 60 11.2 74 8.2 C86 5.6 94 9 100 7.6"
                        fill="none"
                        stroke="#6ea0ff"
                        stroke-opacity=".55"
                        stroke-width="1.6"
                        vector-effect="non-scaling-stroke"
                    />
                </svg>

                <!-- Caravana: Melchor, Gaspar y Baltasar -->
                <svg class="rm-caravan" viewBox="0 0 300 120" preserveAspectRatio="xMidYMax meet" focusable="false">
                    <defs>
                        <g id="rm-camel">
                            <!-- Cuerpo y jorobas -->
                            <ellipse cx="38" cy="60" rx="20" ry="9" />
                            <ellipse cx="29" cy="52" rx="8" ry="9" />
                            <ellipse cx="45" cy="52" rx="8" ry="9" />
                            <!-- Cuello y cabeza -->
                            <path d="M54 64 C58 52 61 43 66 37 L73 39 C68 47 64 56 61 68 Z" />
                            <ellipse cx="74" cy="35" rx="5.6" ry="3.6" transform="rotate(-22 74 35)" />
                            <path d="M77 30 L82 33 L77.5 34.6 Z" />
                            <!-- Patas -->
                            <path
                                d="M24 68 L23 88 M33 69 L33 88 M45 69 L46 88 M55 68 L57 87"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.6"
                                stroke-linecap="round"
                            />
                            <!-- Cola -->
                            <path
                                d="M18 58 C12 60 11 68 13 74"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                            />
                            <!-- Rey: manto, cabeza y corona -->
                            <path d="M32 46 L47 46 L43 25 L37 25 Z" />
                            <circle cx="40" cy="20.5" r="4.2" />
                            <path d="M35.4 17 L36.6 11.4 L40 14.4 L43.4 11.4 L44.6 17 Z" />
                        </g>
                    </defs>

                    <g
                        v-for="(camel, index) in camels"
                        :key="`camel-${index}`"
                        class="rm-camel"
                        :style="{ '--rm-camel-delay': camel.delay }"
                    >
                        <use href="#rm-camel" :transform="`translate(${camel.x} ${camel.y}) scale(${camel.scale})`" />
                    </g>
                </svg>

                <!-- Duna cercana (tapa las patas de los camellos) -->
                <svg class="rm-dune rm-dune--front" viewBox="0 0 100 20" preserveAspectRatio="none" focusable="false">
                    <path
                        d="M0 20 L0 15.2 C14 12.6 26 16.2 40 13.6 C54 11 66 15.6 80 13 C90 11.2 96 13.4 100 12.6 L100 20 Z"
                        fill="#04081c"
                    />
                    <path
                        d="M0 15.2 C14 12.6 26 16.2 40 13.6 C54 11 66 15.6 80 13 C90 11.2 96 13.4 100 12.6"
                        fill="none"
                        stroke="#7ba8ff"
                        stroke-opacity=".45"
                        stroke-width="1.6"
                        vector-effect="non-scaling-stroke"
                    />
                </svg>

                <div class="rm-horizon"></div>
                <div class="rm-vignette"></div>
            </div>


            <!-- ==================== CONTENIDO ==================== -->
            <div class="rm-content">
                <div class="rm-emblem">
                    <span class="rm-emblem__glow"></span>

                    <!-- Estrella de Belén coronando la rosca -->
                    <svg class="rm-emblem__star" viewBox="0 0 80 80" aria-hidden="true">
                        <path d="M40 0 L47 33 L80 40 L47 47 L40 80 L33 47 L0 40 L33 33 Z" fill="#ffe9ab" opacity=".24" />
                        <path d="M40 14 L45 35 L66 40 L45 45 L40 66 L35 45 L14 40 L35 35 Z" fill="#fff7dc" />
                    </svg>

                    <!-- Rosca de Reyes alrededor del logotipo -->
                    <svg class="rm-rosca" viewBox="0 0 440 440" aria-hidden="true">
                        <defs>
                            <linearGradient id="rmBread" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0" stop-color="#f8d18b" />
                                <stop offset="34%" stop-color="#dda455" />
                                <stop offset="68%" stop-color="#bd7b2c" />
                                <stop offset="100%" stop-color="#8a5015" />
                            </linearGradient>
                            <g id="rmPearl">
                                <circle r="8.6" fill="#fff8e8" />
                                <circle r="8.6" fill="none" stroke="#e0b06a" stroke-opacity=".75" stroke-width="2" />
                                <circle cx="-2.6" cy="-3" r="2.5" fill="#ffffff" />
                            </g>
                            <g id="rmCandy">
                                <rect x="-14" y="-7.6" width="28" height="15.2" rx="7.6" />
                                <rect x="-9.5" y="-4.8" width="14" height="3.6" rx="1.8" fill="#ffffff" opacity=".34" />
                            </g>
                        </defs>

                        <!-- Aro de pan -->
                        <circle cx="220" cy="220" r="186" fill="none" stroke="url(#rmBread)" stroke-width="58" />
                        <circle cx="220" cy="220" r="211" fill="none" stroke="#ffe6b0" stroke-opacity=".45" stroke-width="4" />
                        <circle cx="220" cy="220" r="159" fill="none" stroke="#7d4611" stroke-opacity=".6" stroke-width="4" />

                        <!-- Frutas confitadas y perlitas de azúcar -->
                        <use
                            v-for="(piece, index) in toppings"
                            :key="`topping-${index}`"
                            :href="piece.href"
                            :fill="piece.fill"
                            :transform="`rotate(${piece.angle} 220 220) translate(220 34)`"
                        />
                    </svg>

                    <img
                        v-if="!logoFailed"
                        class="rm-logo"
                        :src="logoSrc"
                        alt=""
                        decoding="async"
                        fetchpriority="high"
                        @error="logoFailed = true"
                    />
                </div>

                <p class="rm-kicker">Feliz Día de Reyes</p>
                <h1 class="rm-title">Reyes Magos</h1>

                <div class="rm-progress" aria-hidden="true">
                    <span class="rm-progress__bar"></span>
                </div>

                <p class="rm-status">
                    {{ status }}
                    <span class="rm-dots" aria-hidden="true"><i>.</i><i>.</i><i>.</i></span>
                </p>
            </div>
        </div>
    </Teleport>
</template>


<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    /** Tiempo visible antes de emitir `finished` (4 s por defecto). */
    duration: { type: Number, default: 4000 },
    /** Logotipo que va dentro de la rosca. */
    logoSrc: { type: String, default: '/images/white_logo.png' },
    /** Texto inferior de estado. */
    status: { type: String, default: 'Partiendo la rosca' },
});

const emit = defineEmits(['finished']);

const isVisible = ref(true);
const logoFailed = ref(false);

/* Inclinación del emblema: -1 a 1 en cada eje, según la posición del cursor. */
const tiltX = ref('0');
const tiltY = ref('0');

const rootStyle = computed(() => ({
    '--rm-duration': `${props.duration}ms`,
    '--rm-tilt-x': tiltX.value,
    '--rm-tilt-y': tiltY.value,
}));

let tiltFrame = 0;
let pendingTilt = { x: '0', y: '0' };

/** Inclina el emblema hacia el cursor (una sola actualización por frame). */
const tilt = (event) => {
    pendingTilt = {
        x: ((event.clientX / window.innerWidth - 0.5) * 2).toFixed(3),
        y: ((event.clientY / window.innerHeight - 0.5) * 2).toFixed(3),
    };

    if (tiltFrame) {
        return;
    }

    tiltFrame = requestAnimationFrame(() => {
        tiltFrame = 0;
        tiltX.value = pendingTilt.x;
        tiltY.value = pendingTilt.y;
    });
};

const resetTilt = () => {
    pendingTilt = { x: '0', y: '0' };
    tiltX.value = '0';
    tiltY.value = '0';
};

/* Reparto determinista: la escena es igual en cada carga, sin Math.random. */
const stars = Array.from({ length: 30 }, (_, index) => ({
    left: `${((index * 41.7 + 5) % 97).toFixed(2)}%`,
    top: `${((index * 27.3 + 3) % 62).toFixed(2)}%`,
    size: `${(1.2 + (index % 4) * 0.75).toFixed(1)}px`,
    duration: `${(2.4 + (index % 5) * 0.8).toFixed(1)}s`,
    delay: `-${((index * 0.7) % 5).toFixed(1)}s`,
}));

const starStyle = (star) => ({
    '--rm-star-left': star.left,
    '--rm-star-top': star.top,
    '--rm-star-size': star.size,
    '--rm-star-duration': star.duration,
    '--rm-star-delay': star.delay,
});

const gleams = [
    { left: '16%', top: '18%', size: '17px', duration: '4.2s', delay: '-0.6s' },
    { left: '78%', top: '12%', size: '14px', duration: '5.1s', delay: '-2.1s' },
    { left: '64%', top: '34%', size: '10px', duration: '4.6s', delay: '-3.2s' },
];

const gleamStyle = (gleam) => ({
    '--rm-gleam-left': gleam.left,
    '--rm-gleam-top': gleam.top,
    '--rm-gleam-size': gleam.size,
    '--rm-gleam-duration': gleam.duration,
    '--rm-gleam-delay': gleam.delay,
});

const motes = Array.from({ length: 14 }, (_, index) => ({
    left: `${((index * 53.3 + 7) % 94).toFixed(2)}%`,
    top: `${((index * 17.9 + 22) % 68).toFixed(2)}%`,
    size: `${(2 + (index % 3) * 1.1).toFixed(1)}px`,
    duration: `${(12 + (index % 4) * 3).toFixed(1)}s`,
    delay: `-${((index * 1.7) % 15).toFixed(1)}s`,
    drift: `${(((index * 5) % 7) - 3).toFixed(1)}vw`,
}));

const moteStyle = (mote) => ({
    '--rm-mote-left': mote.left,
    '--rm-mote-top': mote.top,
    '--rm-mote-size': mote.size,
    '--rm-mote-duration': mote.duration,
    '--rm-mote-delay': mote.delay,
    '--rm-mote-drift': mote.drift,
});

/* Los tres reyes, con alturas y tamaños distintos para dar profundidad. */
const camels = [
    { x: 0, y: 62, scale: 0.82, delay: '-0.2s' },
    { x: 104, y: 54, scale: 0.95, delay: '-0.9s' },
    { x: 208, y: 64, scale: 0.78, delay: '-1.5s' },
];

/**
 * Adornos de la rosca: 24 posiciones (cada 15°). Se alternan perlitas de
 * azúcar con trozos de fruta confitada en rojo, verde y naranja.
 */
const CANDY_TONES = ['#c0392b', '#2e8b62', '#dd8a2b'];

const toppings = Array.from({ length: 24 }, (_, index) => {
    const slot = index % 6;

    if (slot % 2 === 1) {
        return { angle: index * 15, href: '#rmPearl', fill: undefined };
    }

    return { angle: index * 15, href: '#rmCandy', fill: CANDY_TONES[slot / 2] };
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

    if (tiltFrame) {
        cancelAnimationFrame(tiltFrame);
        tiltFrame = 0;
    }

    unlockScroll();
});
</script>


<style scoped>
/* ============================================================
   1. CONTENEDOR, CIELO Y ESTRELLAS
   ============================================================ */
.rm-loader {
    position: fixed;
    inset: 0;
    z-index: 9999;
    overflow: hidden;
    background: #02040d;
    font-family: 'Manrope', 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif;
    -webkit-tap-highlight-color: transparent;
}

.rm-scene {
    position: absolute;
    inset: 0;
    overflow: hidden;
    isolation: isolate;
}

/* Noche azul profunda, con el azul subiendo desde el horizonte. */
.rm-sky {
    position: absolute;
    inset: 0;
    background:
        radial-gradient(70% 46% at 50% -6%, rgba(58, 112, 255, 0.3) 0%, transparent 62%),
        radial-gradient(120% 96% at 50% 112%, #1546ab 0%, #0c2470 32%, #06103a 62%, #02040d 100%);
}

.rm-nebula {
    position: absolute;
    border-radius: 50%;
    filter: blur(78px);
    mix-blend-mode: screen;
    will-change: transform, opacity;
}

.rm-nebula--a {
    top: -20vmax;
    left: -12vmax;
    width: 62vmax;
    height: 62vmax;
    background: radial-gradient(circle, rgba(56, 116, 255, 0.34) 0%, rgba(30, 70, 200, 0.1) 46%, transparent 70%);
    animation: rmDriftA 21s ease-in-out infinite;
}

.rm-nebula--b {
    right: -16vmax;
    bottom: -18vmax;
    width: 56vmax;
    height: 56vmax;
    background: radial-gradient(circle, rgba(88, 150, 255, 0.26) 0%, rgba(40, 90, 220, 0.08) 48%, transparent 72%);
    animation: rmDriftB 25s ease-in-out infinite;
}

.rm-star {
    position: absolute;
    top: var(--rm-star-top, 30%);
    left: var(--rm-star-left, 50%);
    z-index: 2;
    width: var(--rm-star-size, 2px);
    height: var(--rm-star-size, 2px);
    border-radius: 50%;
    background: #f2f7ff;
    box-shadow: 0 0 8px rgba(150, 194, 255, 0.95);
    opacity: 0.2;
    animation: rmTwinkle var(--rm-star-duration, 3s) ease-in-out var(--rm-star-delay, 0s) infinite;
    will-change: transform, opacity;
}

/* Destellos de cuatro picos. */
.rm-gleam {
    position: absolute;
    top: var(--rm-gleam-top, 20%);
    left: var(--rm-gleam-left, 20%);
    z-index: 2;
    width: var(--rm-gleam-size, 12px);
    height: var(--rm-gleam-size, 12px);
    background: linear-gradient(180deg, #ffffff 0%, #bcd6ff 100%);
    clip-path: polygon(50% 0%, 58% 42%, 100% 50%, 58% 58%, 50% 100%, 42% 58%, 0% 50%, 42% 42%);
    filter: drop-shadow(0 0 10px rgba(140, 186, 255, 0.9));
    opacity: 0;
    animation: rmGleam var(--rm-gleam-duration, 4.5s) ease-in-out var(--rm-gleam-delay, 0s) infinite;
    will-change: transform, opacity;
}

.rm-mote {
    position: absolute;
    left: var(--rm-mote-left, 50%);
    top: var(--rm-mote-top, 50%);
    z-index: 2;
    width: var(--rm-mote-size, 3px);
    height: var(--rm-mote-size, 3px);
    border-radius: 50%;
    background: radial-gradient(circle, #fff6d8 0%, #ffd06a 55%, rgba(255, 190, 80, 0) 100%);
    box-shadow: 0 0 10px rgba(255, 200, 110, 0.7);
    opacity: 0;
    animation: rmMote var(--rm-mote-duration, 14s) linear var(--rm-mote-delay, 0s) infinite;
    will-change: transform, opacity;
}

/* ============================================================
   2. DESIERTO Y CARAVANA
   ============================================================ */
.rm-dune {
    position: absolute;
    left: 0;
    width: 100%;
    z-index: 3;
}

.rm-dune--back {
    bottom: 4vh;
    height: 16vh;
    animation: rmRise 1.1s 0.1s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

.rm-dune--front {
    bottom: 0;
    height: 11vh;
    z-index: 5;
    animation: rmRise 1.1s 0.24s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

.rm-caravan {
    position: absolute;
    left: clamp(8px, 5vw, 96px);
    bottom: 9vh;
    z-index: 4;
    width: clamp(210px, 34vw, 430px);
    height: auto;
    fill: #020617;
    color: #020617;
    opacity: 0.62;
    animation: rmRise 1s 0.18s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

.rm-camel {
    animation: rmWalk 2.4s ease-in-out var(--rm-camel-delay, 0s) infinite;
    will-change: transform;
}

.rm-horizon {
    position: absolute;
    left: 50%;
    bottom: 0;
    z-index: 6;
    width: 130vw;
    height: 34vh;
    transform: translateX(-50%);
    background: radial-gradient(58% 100% at 50% 100%, rgba(70, 130, 255, 0.34) 0%, rgba(30, 80, 200, 0.1) 48%, transparent 72%);
    pointer-events: none;
}

.rm-vignette {
    position: absolute;
    inset: 0;
    z-index: 7;
    background: radial-gradient(ellipse at 50% 46%, transparent 36%, rgba(2, 5, 18, 0.42) 78%, rgba(1, 2, 8, 0.86) 100%);
}


/* ============================================================
   3. CONTENIDO (ROSCA CON LOGOTIPO, PROGRESO Y ESTADO)
   ============================================================ */
.rm-content {
    position: absolute;
    inset: 0;
    z-index: 8;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(10px, 2vmin, 20px);
    padding: 24px;
    text-align: center;
}

/* El emblema se inclina con el cursor (perspectiva 3D muy suave). */
.rm-emblem {
    position: relative;
    display: grid;
    place-items: center;
    width: clamp(210px, 44vmin, 330px);
    height: clamp(210px, 44vmin, 330px);
    transform: perspective(1100px) rotateX(calc(var(--rm-tilt-y, 0) * -5deg)) rotateY(calc(var(--rm-tilt-x, 0) * 5deg));
    transition: transform 0.35s ease-out;
    /* Sólo opacidad: la animación no debe pisar la inclinación 3D. */
    animation: rmFadeIn 0.9s cubic-bezier(0.22, 0.7, 0.2, 1) both;
    will-change: transform;
}

/* Halo azul que separa el logotipo del cielo. */
.rm-emblem__glow {
    position: absolute;
    inset: 14%;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(86, 146, 255, 0.34) 0%, rgba(30, 70, 190, 0.12) 52%, transparent 74%);
    filter: blur(6px);
    animation: rmGlow 4.2s ease-in-out infinite;
}

/* Estrella de Belén sobre la rosca. */
.rm-emblem__star {
    position: absolute;
    top: -4%;
    left: 50%;
    z-index: 3;
    width: 17%;
    height: auto;
    transform: translate(-50%, -50%);
    filter: drop-shadow(0 0 16px rgba(255, 232, 176, 0.85));
    animation: rmStarPulse 3.2s ease-in-out infinite;
    will-change: transform, opacity;
}

/* Rosca de Reyes: gira muy despacio mientras el logotipo queda fijo. */
.rm-rosca {
    position: relative;
    width: 100%;
    height: auto;
    filter: drop-shadow(0 16px 30px rgba(0, 0, 0, 0.55));
    animation: rmSpin 70s linear infinite;
    will-change: transform;
}

.rm-logo {
    position: absolute;
    top: 50%;
    left: 50%;
    width: clamp(112px, 25vmin, 188px);
    height: auto;
    transform: translate(-50%, -50%);
    filter: drop-shadow(0 6px 20px rgba(120, 170, 255, 0.45));
    animation: rmLogoIn 0.9s 0.2s cubic-bezier(0.22, 0.7, 0.2, 1) both;
    will-change: transform, opacity;
}

.rm-kicker {
    margin: 0;
    font-size: clamp(11px, 2.3vmin, 17px);
    font-weight: 600;
    letter-spacing: 0.4em;
    text-indent: 0.4em;
    text-transform: uppercase;
    color: #bfd6ff;
    text-shadow: 0 0 22px rgba(90, 146, 255, 0.55);
    animation: rmRise 0.8s 0.28s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

.rm-title {
    margin: 0;
    font-size: clamp(30px, 7.4vmin, 66px);
    font-weight: 800;
    line-height: 1.05;
    letter-spacing: -0.01em;
    background: linear-gradient(180deg, #ffffff 0%, #d8e8ff 34%, #8fb8ff 68%, #5a8cff 100%);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    -webkit-text-fill-color: transparent;
    animation:
        rmRise 0.9s 0.36s cubic-bezier(0.22, 0.7, 0.2, 1) both,
        rmTitleGlow 3.4s 1.2s ease-in-out infinite;
}

.rm-progress {
    position: relative;
    width: clamp(180px, 42vw, 300px);
    height: 2px;
    border-radius: 999px;
    background: rgba(150, 190, 255, 0.18);
    box-shadow: inset 0 0 0 1px rgba(180, 212, 255, 0.14);
    overflow: hidden;
    animation: rmRise 0.8s 0.6s both;
}

.rm-progress__bar {
    position: absolute;
    inset: 0 auto 0 0;
    width: 0;
    border-radius: inherit;
    background: linear-gradient(90deg, rgba(130, 178, 255, 0.32), #9fc4ff 55%, #fff6dd);
    box-shadow: 0 0 14px rgba(96, 150, 255, 0.6);
    animation: rmProgressFill var(--rm-duration, 4000ms) linear forwards;
}

.rm-status {
    margin: 0;
    font-size: clamp(11px, 2vmin, 15px);
    letter-spacing: 0.06em;
    color: rgba(198, 220, 255, 0.8);
    animation: rmRise 0.8s 0.68s both;
}

.rm-dots i {
    display: inline-block;
    animation: rmDot 1.6s ease-in-out infinite;
}

.rm-dots i:nth-child(2) {
    animation-delay: 0.2s;
}

.rm-dots i:nth-child(3) {
    animation-delay: 0.4s;
}


/* ============================================================
   4. ANIMACIONES
   ============================================================ */
@keyframes rmDriftA {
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

@keyframes rmDriftB {
    0%,
    100% {
        transform: translate3d(0, 0, 0) scale(1.04);
        opacity: 0.9;
    }
    50% {
        transform: translate3d(-3vw, -4vh, 0) scale(1);
        opacity: 0.66;
    }
}

@keyframes rmTwinkle {
    0%,
    100% {
        opacity: 0.22;
        transform: scale(0.85);
    }
    50% {
        opacity: 1;
        transform: scale(1.15);
    }
}

@keyframes rmGleam {
    0%,
    100% {
        opacity: 0;
        transform: scale(0.4) rotate(0deg);
    }
    46% {
        opacity: 0.95;
        transform: scale(1) rotate(8deg);
    }
    72% {
        opacity: 0.2;
        transform: scale(0.9) rotate(14deg);
    }
}

@keyframes rmMote {
    0% {
        transform: translate3d(0, 0, 0) scale(0.6);
        opacity: 0;
    }
    14% {
        opacity: 0.85;
    }
    76% {
        opacity: 0.45;
    }
    100% {
        transform: translate3d(var(--rm-mote-drift, 0), -30vh, 0) scale(1);
        opacity: 0;
    }
}

/* Balanceo corto de los camellos al caminar. */
@keyframes rmWalk {
    0%,
    100% {
        transform: translateY(0);
    }
    50% {
        transform: translateY(-1.4px);
    }
}

@keyframes rmSpin {
    to {
        transform: rotate(360deg);
    }
}

@keyframes rmGlow {
    0%,
    100% {
        opacity: 0.7;
    }
    50% {
        opacity: 1;
    }
}

@keyframes rmStarPulse {
    0%,
    100% {
        transform: translate(-50%, -50%) scale(0.92);
        opacity: 0.86;
    }
    50% {
        transform: translate(-50%, -50%) scale(1.08);
        opacity: 1;
    }
}

@keyframes rmLogoIn {
    from {
        opacity: 0;
        transform: translate(-50%, -50%) scale(0.86);
    }
    to {
        opacity: 1;
        transform: translate(-50%, -50%) scale(1);
    }
}

@keyframes rmRise {
    from {
        opacity: 0;
        transform: translateY(16px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}

@keyframes rmProgressFill {
    from {
        width: 0;
    }
    to {
        width: 100%;
    }
}

@keyframes rmDot {
    0%,
    100% {
        opacity: 0.25;
    }
    50% {
        opacity: 1;
    }
}

@keyframes rmFadeIn {
    from {
        opacity: 0;
    }
    to {
        opacity: 1;
    }
}

@keyframes rmTitleGlow {
    0%,
    100% {
        filter: drop-shadow(0 6px 20px rgba(80, 136, 255, 0.34));
    }
    50% {
        filter: drop-shadow(0 8px 30px rgba(130, 176, 255, 0.62));
    }
}

/* ============================================================
   5. RESPONSIVE
   ============================================================ */
@media (max-width: 768px) {
    .rm-star:nth-child(2n),
    .rm-mote:nth-child(2n) {
        display: none;
    }

    /* La caravana se centra sin `transform` para no chocar con rmRise. */
    .rm-caravan {
        left: 0;
        right: 0;
        width: clamp(180px, 52vw, 300px);
        margin-inline: auto;
        opacity: 0.5;
    }

    .rm-kicker {
        letter-spacing: 0.32em;
        text-indent: 0.32em;
    }
}

@media (max-height: 560px) and (orientation: landscape) {
    .rm-content {
        gap: 5px;
        padding: 10px 12px 18px;
    }

    .rm-emblem {
        width: clamp(118px, 26vmin, 168px);
        height: clamp(118px, 26vmin, 168px);
    }

    .rm-title {
        font-size: clamp(20px, 6vmin, 34px);
    }

    .rm-progress {
        width: clamp(150px, 34vw, 240px);
    }

    .rm-dune--back {
        height: 12vh;
    }

    .rm-caravan {
        width: clamp(150px, 30vw, 240px);
    }
}

/* Accesibilidad: respeta la preferencia de movimiento reducido. */
@media (prefers-reduced-motion: reduce) {
    .rm-gleam,
    .rm-mote,
    .rm-camel {
        display: none;
    }

    .rm-nebula,
    .rm-star,
    .rm-rosca,
    .rm-emblem__glow,
    .rm-emblem__star,
    .rm-progress__bar,
    .rm-dots i,
    .rm-emblem,
    .rm-logo,
    .rm-kicker,
    .rm-title,
    .rm-status,
    .rm-dune,
    .rm-caravan {
        animation: none !important;
    }

    .rm-emblem {
        transform: none;
        transition: none;
    }

    .rm-progress__bar {
        width: 100%;
    }
}
</style>
