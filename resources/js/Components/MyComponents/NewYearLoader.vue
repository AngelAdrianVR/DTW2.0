<template>
    <!--
        ============================================================
        PANTALLA DE CARGA TEMÁTICA (Año Nuevo) — DTW
        ============================================================
        Escena en capas (z-index dentro de .ny-scene):
          1) .ny-rays      → abanico de luz dorada girando muy despacio
          2) .ny-halo      → dos halos dorados a la deriva
          3) .ny-floor     → resplandor dorado del suelo
          4) .ny-mote      → polvo de oro subiendo
          5) .ny-bottle    → botella de champán (esquina inferior izquierda)
          6) .ny-grapes    → racimo de 12 uvas (esquina inferior derecha)
          7) .ny-vignette  → viñeta
          8) .ny-content   → copas chocando, año, progreso y estado

        Interacción: al tocar la pantalla las copas vuelven a chocar; como el
        SVG usa `:key="clinkRound"`, Vue lo vuelve a montar y el "¡chin chín!"
        se repite al instante.

        Rendimiento: todo lo animado usa `transform` y `opacity` (GPU); no
        hay imágenes de fondo, así que la portada pinta al instante.

        Contrato (igual que el resto de loaders):
          - `duration` indica cuánto tarda en emitir `finished`.
          - El padre decide cuándo desmontar el componente.
    -->
    <Teleport to="body">
        <div
            v-if="isVisible"
            class="ny-loader"
            :style="{ '--ny-duration': `${duration}ms` }"
            role="status"
            aria-live="polite"
            :aria-label="status"
            @pointerdown="clink"
        >
            <!-- ==================== ESCENARIO ==================== -->
            <div class="ny-scene" aria-hidden="true">
                <span class="ny-rays"></span>
                <span class="ny-halo ny-halo--a"></span>
                <span class="ny-halo ny-halo--b"></span>
                <span class="ny-floor"></span>

                <!-- Polvo de oro -->
                <span
                    v-for="(mote, index) in motes"
                    :key="`mote-${index}`"
                    class="ny-mote"
                    :style="moteStyle(mote)"
                ></span>


                <!-- Botella de champán -->
                <svg class="ny-bottle" viewBox="0 0 110 300" focusable="false">
                    <defs>
                        <linearGradient id="nyBottle" x1="0" y1="0" x2="1" y2="0">
                            <stop offset="0" stop-color="#0b1a12" />
                            <stop offset="34%" stop-color="#17361f" />
                            <stop offset="62%" stop-color="#08110c" />
                            <stop offset="100%" stop-color="#040806" />
                        </linearGradient>
                        <linearGradient id="nyFoil" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0" stop-color="#ffe9b0" />
                            <stop offset="44%" stop-color="#e6b455" />
                            <stop offset="100%" stop-color="#a97a20" />
                        </linearGradient>
                        <linearGradient id="nyLabel" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0" stop-color="#fdf0cd" />
                            <stop offset="100%" stop-color="#e7cf9c" />
                        </linearGradient>
                    </defs>

                    <!-- Cuerpo -->
                    <path
                        d="M25 292 L25 142 C25 122 32 114 38 106 C43 99 44 94 44 84 L44 46 C44 36 49 30 55 30 C61 30 66 36 66 46 L66 84 C66 94 67 99 72 106 C78 114 85 122 85 142 L85 292 Z"
                        fill="url(#nyBottle)"
                    />
                    <!-- Brillos del vidrio -->
                    <path
                        d="M33 150 C35 138 37 128 39 118"
                        fill="none"
                        stroke="#ffffff"
                        stroke-opacity=".26"
                        stroke-width="3"
                        stroke-linecap="round"
                    />
                    <rect x="32" y="150" width="5" height="118" rx="2.5" fill="#ffffff" opacity=".08" />
                    <!-- Lámina dorada del cuello -->
                    <path
                        d="M44 88 L44 46 C44 36 49 30 55 30 C61 30 66 36 66 46 L66 88 Z"
                        fill="url(#nyFoil)"
                    />
                    <rect x="42" y="86" width="26" height="9" rx="3" fill="#c8901f" />
                    <!-- Etiqueta -->
                    <rect x="33" y="176" width="44" height="70" rx="5" fill="url(#nyLabel)" />
                    <rect x="33" y="176" width="44" height="70" rx="5" fill="none" stroke="#c99d4a" stroke-width="2" />
                    <rect x="39" y="196" width="32" height="7" rx="3.5" fill="#c8901f" />
                    <rect x="41" y="212" width="28" height="3" rx="1.5" fill="#b08a45" />
                    <rect x="41" y="222" width="20" height="3" rx="1.5" fill="#b08a45" />
                </svg>

                <!-- Racimo de 12 uvas -->
                <svg class="ny-grapes" viewBox="0 0 140 150" focusable="false">
                    <defs>
                        <radialGradient id="nyGrape" cx="34%" cy="28%" r="74%">
                            <stop offset="0" stop-color="#eef6b6" />
                            <stop offset="58%" stop-color="#b9cd62" />
                            <stop offset="100%" stop-color="#6d8224" />
                        </radialGradient>
                    </defs>
                    <path
                        d="M70 34 C69 24 73 16 81 9"
                        fill="none"
                        stroke="#c9a24a"
                        stroke-width="4"
                        stroke-linecap="round"
                    />
                    <path d="M70 34 C86 20 106 22 114 34 C102 46 82 48 70 40 Z" fill="#c8b34a" opacity=".9" />
                    <circle
                        v-for="(grape, index) in grapes"
                        :key="`grape-${index}`"
                        :cx="grape.cx"
                        :cy="grape.cy"
                        r="11"
                        fill="url(#nyGrape)"
                    />
                </svg>

                <div class="ny-vignette"></div>
            </div>

            <!-- ==================== CONTENIDO ==================== -->
            <div class="ny-content">
                <!-- Copas chocando (se remontan en cada brindis) -->
                <svg class="ny-clink" viewBox="0 0 260 200" :key="clinkRound" aria-hidden="true">
                    <defs>
                        <linearGradient id="nyChampagne" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0" stop-color="#fff2c2" />
                            <stop offset="52%" stop-color="#f0c05a" />
                            <stop offset="100%" stop-color="#c98d22" />
                        </linearGradient>
                        <linearGradient id="nyGlassBody" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0" stop-color="#ffffff" stop-opacity=".22" />
                            <stop offset="60%" stop-color="#ffe7b0" stop-opacity=".08" />
                            <stop offset="100%" stop-color="#ffffff" stop-opacity=".04" />
                        </linearGradient>
                        <radialGradient id="nyFlash" cx="50%" cy="50%" r="50%">
                            <stop offset="0" stop-color="#ffffff" stop-opacity=".95" />
                            <stop offset="46%" stop-color="#ffe6a8" stop-opacity=".55" />
                            <stop offset="100%" stop-color="#ffd270" stop-opacity="0" />
                        </radialGradient>
                        <clipPath id="nyLiquidClip">
                            <path d="M19.6 40 L21.4 80 C23.3 103 34 118 45 118 C56 118 66.7 103 68.6 80 L70.4 40 Z" />
                        </clipPath>

                        <!-- Una copa (flauta) reutilizable -->
                        <g id="nyGlass">
                            <path
                                d="M16 14 L21 80 C23 104 34 120 45 120 C56 120 67 104 69 80 L74 14 Z"
                                fill="url(#nyGlassBody)"
                                stroke="#ffe0a1"
                                stroke-opacity=".72"
                                stroke-width="2.4"
                                stroke-linejoin="round"
                            />
                            <path
                                d="M19.6 40 L21.4 80 C23.3 103 34 118 45 118 C56 118 66.7 103 68.6 80 L70.4 40 Z"
                                fill="url(#nyChampagne)"
                                opacity=".94"
                            />
                            <ellipse cx="45" cy="40" rx="25.4" ry="4.4" fill="#fff6d8" opacity=".7" />
                            <rect x="41.6" y="118" width="6.8" height="52" rx="3.4" fill="url(#nyChampagne)" opacity=".92" />
                            <ellipse cx="45" cy="176" rx="30" ry="7.5" fill="url(#nyChampagne)" opacity=".95" />
                            <ellipse cx="45" cy="173" rx="30" ry="7.5" fill="#fff2c2" opacity=".32" />
                            <ellipse cx="45" cy="14" rx="29" ry="5" fill="#fff8e4" opacity=".55" />
                            <ellipse cx="45" cy="14" rx="29" ry="5" fill="none" stroke="#ffe0a1" stroke-opacity=".85" stroke-width="1.6" />
                            <path
                                d="M28 30 L32 86"
                                fill="none"
                                stroke="#ffffff"
                                stroke-opacity=".45"
                                stroke-width="3.4"
                                stroke-linecap="round"
                            />
                        </g>
                    </defs>

                    <g class="ny-glass ny-glass--left"><use href="#nyGlass" x="43" y="6" /></g>
                    <g class="ny-glass ny-glass--right"><use href="#nyGlass" x="127" y="6" /></g>

                    <!-- Burbujas del champán: van fuera del <use> para que las
                         animaciones CSS las alcancen (el contenido de <defs> no
                         recibe los selectores de la página). -->
                    <g transform="translate(43 6)">
                        <g clip-path="url(#nyLiquidClip)">
                            <circle class="ny-bubble ny-bubble--a" cx="37" cy="108" r="2.6" fill="#fffdf2" />
                            <circle class="ny-bubble ny-bubble--b" cx="52" cy="96" r="2" fill="#fffdf2" />
                            <circle class="ny-bubble ny-bubble--c" cx="44" cy="74" r="1.7" fill="#fffdf2" />
                        </g>
                    </g>
                    <g transform="translate(127 6)">
                        <g clip-path="url(#nyLiquidClip)">
                            <circle class="ny-bubble ny-bubble--a" cx="37" cy="108" r="2.6" fill="#fffdf2" />
                            <circle class="ny-bubble ny-bubble--b" cx="52" cy="96" r="2" fill="#fffdf2" />
                            <circle class="ny-bubble ny-bubble--c" cx="44" cy="74" r="1.7" fill="#fffdf2" />
                        </g>
                    </g>


                    <!-- Destello y chispas del choque -->
                    <circle class="ny-clink__flash" cx="130" cy="20" r="42" fill="url(#nyFlash)" />
                    <circle class="ny-clink__spark" cx="130" cy="20" r="3.2" fill="#fff8e2" style="--ny-sx: -40px; --ny-sy: -30px" />
                    <circle class="ny-clink__spark" cx="130" cy="20" r="2.6" fill="#ffe9b4" style="--ny-sx: 38px; --ny-sy: -34px" />
                    <circle class="ny-clink__spark" cx="130" cy="20" r="3" fill="#fff8e2" style="--ny-sx: -22px; --ny-sy: 26px" />
                    <circle class="ny-clink__spark" cx="130" cy="20" r="2.4" fill="#ffe9b4" style="--ny-sx: 26px; --ny-sy: 22px" />
                    <circle class="ny-clink__spark" cx="130" cy="20" r="2.2" fill="#ffffff" style="--ny-sx: 4px; --ny-sy: -46px" />
                </svg>

                <p class="ny-kicker">Feliz Año Nuevo</p>
                <h1 class="ny-year">{{ NEW_YEAR }}</h1>

                <div class="ny-progress" aria-hidden="true">
                    <span class="ny-progress__bar"></span>
                </div>

                <p class="ny-status">
                    {{ status }}
                    <span class="ny-dots" aria-hidden="true"><i>.</i><i>.</i><i>.</i></span>
                </p>

                <p class="ny-hint">Toca la pantalla para brindar</p>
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
    status: { type: String, default: 'Sirviendo la primera copa' },
});

const emit = defineEmits(['finished']);

/** Año que se celebra: se cambia en esta línea cuando toque. */
const NEW_YEAR = 2027;

const isVisible = ref(true);

/**
 * Ronda del brindis: cada toque la incrementa. Como el SVG de las copas usa
 * `:key="clinkRound"`, Vue lo vuelve a montar y la animación arranca de cero.
 */
const clinkRound = ref(0);

const clink = () => {
    clinkRound.value += 1;
};

/* 12 uvas (una por campanada), repartidas en cuatro filas fijas. */
const grapes = [
    { cx: 26, cy: 42 },
    { cx: 48, cy: 42 },
    { cx: 70, cy: 42 },
    { cx: 92, cy: 42 },
    { cx: 114, cy: 42 },
    { cx: 37, cy: 62 },
    { cx: 59, cy: 62 },
    { cx: 81, cy: 62 },
    { cx: 103, cy: 62 },
    { cx: 58, cy: 82 },
    { cx: 82, cy: 82 },
    { cx: 70, cy: 100 },
];

/* Reparto determinista: la escena es igual en cada carga, sin Math.random. */
const motes = Array.from({ length: 16 }, (_, index) => ({
    left: `${((index * 37.6 + 6) % 94).toFixed(2)}%`,
    top: `${((index * 21.4 + 14) % 78).toFixed(2)}%`,
    size: `${(2 + (index % 4) * 1.1).toFixed(1)}px`,
    duration: `${(11 + (index % 5) * 3).toFixed(1)}s`,
    delay: `-${((index * 1.9) % 16).toFixed(1)}s`,
    drift: `${(((index * 7) % 9) - 4).toFixed(1)}vw`,
}));

const moteStyle = (mote) => ({
    '--ny-mote-left': mote.left,
    '--ny-mote-top': mote.top,
    '--ny-mote-size': mote.size,
    '--ny-mote-duration': mote.duration,
    '--ny-mote-delay': mote.delay,
    '--ny-mote-drift': mote.drift,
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
.ny-loader {
    position: fixed;
    inset: 0;
    z-index: 9999;
    overflow: hidden;
    background: radial-gradient(120% 92% at 50% 108%, #4a3208 0%, #211706 40%, #0b0805 74%, #040302 100%);
    font-family: 'Manrope', 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif;
    -webkit-tap-highlight-color: transparent;
    touch-action: manipulation;
    cursor: pointer;
}

.ny-scene {
    position: absolute;
    inset: 0;
    overflow: hidden;
    isolation: isolate;
}

/* Abanico de rayos dorados girando muy despacio. */
.ny-rays {
    position: absolute;
    left: 50%;
    top: 46%;
    width: 170vmax;
    height: 170vmax;
    margin: -85vmax 0 0 -85vmax;
    background: repeating-conic-gradient(
        from 0deg at 50% 50%,
        rgba(255, 206, 110, 0.075) 0deg 2.4deg,
        transparent 2.4deg 11deg
    );
    -webkit-mask-image: radial-gradient(circle at 50% 50%, rgba(0, 0, 0, 0.95) 0%, rgba(0, 0, 0, 0.35) 42%, transparent 68%);
    mask-image: radial-gradient(circle at 50% 50%, rgba(0, 0, 0, 0.95) 0%, rgba(0, 0, 0, 0.35) 42%, transparent 68%);
    animation: nySpin 150s linear infinite;
    will-change: transform;
}

.ny-halo {
    position: absolute;
    border-radius: 50%;
    filter: blur(72px);
    mix-blend-mode: screen;
    will-change: transform, opacity;
}

.ny-halo--a {
    top: -22vmax;
    left: -14vmax;
    width: 68vmax;
    height: 68vmax;
    background: radial-gradient(circle, rgba(255, 205, 105, 0.3) 0%, rgba(200, 140, 40, 0.08) 46%, transparent 70%);
    animation: nyDriftA 20s ease-in-out infinite;
}

.ny-halo--b {
    right: -18vmax;
    bottom: -24vmax;
    width: 62vmax;
    height: 62vmax;
    background: radial-gradient(circle, rgba(255, 176, 72, 0.24) 0%, rgba(170, 96, 20, 0.06) 48%, transparent 72%);
    animation: nyDriftB 24s ease-in-out infinite;
}

/* Resplandor dorado del suelo. */
.ny-floor {
    position: absolute;
    left: 50%;
    bottom: -22vh;
    width: 130vw;
    height: 60vh;
    transform: translateX(-50%);
    background: radial-gradient(60% 100% at 50% 100%, rgba(255, 198, 92, 0.34) 0%, rgba(255, 150, 40, 0.1) 48%, transparent 72%);
    pointer-events: none;
}

/* Polvo de oro flotando. */
.ny-mote {
    position: absolute;
    left: var(--ny-mote-left, 50%);
    top: var(--ny-mote-top, 50%);
    width: var(--ny-mote-size, 3px);
    height: var(--ny-mote-size, 3px);
    border-radius: 50%;
    background: radial-gradient(circle, #fff6d8 0%, #ffd06a 55%, rgba(255, 190, 80, 0) 100%);
    box-shadow: 0 0 10px rgba(255, 208, 106, 0.7);
    opacity: 0;
    animation: nyMote var(--ny-mote-duration, 14s) linear var(--ny-mote-delay, 0s) infinite;
    will-change: transform, opacity;
}

/* Botella y uvas: detalles en las esquinas, lejos del centro. */
.ny-bottle,
.ny-grapes {
    position: absolute;
    height: auto;
    filter: drop-shadow(0 18px 34px rgba(0, 0, 0, 0.55));
    animation: nyFloat 9s ease-in-out infinite;
    will-change: transform;
}

.ny-bottle {
    --ny-tilt: -11deg;
    left: clamp(10px, 4vw, 62px);
    bottom: clamp(6px, 3vh, 34px);
    width: clamp(52px, 8.5vmin, 86px);
}

.ny-grapes {
    --ny-tilt: 9deg;
    right: clamp(10px, 4vw, 62px);
    bottom: clamp(6px, 3vh, 34px);
    width: clamp(62px, 11vmin, 104px);
    animation-duration: 11s;
    animation-delay: -3s;
}

.ny-vignette {
    position: absolute;
    inset: 0;
    background: radial-gradient(ellipse at 50% 48%, transparent 38%, rgba(8, 5, 1, 0.4) 80%, rgba(4, 2, 0, 0.82) 100%);
}


/* ============================================================
   2. CONTENIDO (COPAS, AÑO, PROGRESO Y ESTADO)
   ============================================================ */
.ny-content {
    position: absolute;
    inset: 0;
    z-index: 2;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(8px, 1.6vmin, 18px);
    padding: 24px;
    text-align: center;
}

.ny-clink {
    width: clamp(168px, 30vmin, 260px);
    height: auto;
    overflow: visible;
    filter: drop-shadow(0 12px 26px rgba(0, 0, 0, 0.45));
    animation: nyRise 0.8s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

/* Cada copa gira sobre su propia base dentro del viewBox. */
.ny-glass {
    transform-box: view-box;
    will-change: transform;
}

.ny-glass--left {
    transform-origin: 88px 190px;
    animation: nyClinkLeft 3.8s cubic-bezier(0.34, 0.56, 0.3, 1) infinite;
}

.ny-glass--right {
    transform-origin: 172px 190px;
    animation: nyClinkRight 3.8s cubic-bezier(0.34, 0.56, 0.3, 1) infinite;
}

/* Burbujas del champán: suben dentro del líquido (recortadas por el clipPath). */
.ny-bubble {
    animation: nyBubble 2.6s linear infinite;
    will-change: transform, opacity;
}

.ny-bubble--b {
    animation-duration: 3.1s;
    animation-delay: -1.2s;
}

.ny-bubble--c {
    animation-duration: 2.2s;
    animation-delay: -0.6s;
}

/* Destello y chispas del choque. */
.ny-clink__flash {
    opacity: 0;
    transform-box: fill-box;
    transform-origin: center;
    animation: nyFlash 3.8s ease-out infinite;
    will-change: transform, opacity;
}

.ny-clink__spark {
    opacity: 0;
    animation: nySpark 3.8s ease-out infinite;
    will-change: transform, opacity;
}

.ny-kicker {
    margin: 0;
    font-size: clamp(11px, 2.3vmin, 17px);
    font-weight: 600;
    letter-spacing: 0.4em;
    text-indent: 0.4em;
    text-transform: uppercase;
    color: #ffe3ac;
    text-shadow: 0 0 22px rgba(255, 196, 96, 0.45);
    animation: nyRise 0.8s 0.1s cubic-bezier(0.22, 0.7, 0.2, 1) both;
}

.ny-year {
    margin: 0;
    font-size: clamp(62px, 15vmin, 150px);
    font-weight: 800;
    line-height: 0.94;
    letter-spacing: 0.03em;
    font-variant-numeric: tabular-nums;
    background: linear-gradient(180deg, #fffbe9 0%, #ffe6a8 28%, #f0bb4f 58%, #c98a1f 84%, #a06a12 100%);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    -webkit-text-fill-color: transparent;
    animation:
        nyRise 0.9s 0.2s cubic-bezier(0.22, 0.7, 0.2, 1) both,
        nyYearGlow 3.4s 1s ease-in-out infinite;
}

.ny-progress {
    position: relative;
    width: clamp(180px, 42vw, 300px);
    height: 2px;
    border-radius: 999px;
    background: rgba(255, 214, 130, 0.16);
    box-shadow: inset 0 0 0 1px rgba(255, 226, 166, 0.12);
    overflow: hidden;
    animation: nyRise 0.8s 0.5s both;
}

.ny-progress__bar {
    position: absolute;
    inset: 0 auto 0 0;
    width: 0;
    border-radius: inherit;
    background: linear-gradient(90deg, rgba(255, 214, 130, 0.3), #ffe6a8 55%, #fffbe9);
    box-shadow: 0 0 14px rgba(255, 198, 96, 0.55);
    animation: nyProgressFill var(--ny-duration, 4000ms) linear forwards;
}

.ny-status {
    margin: 0;
    font-size: clamp(11px, 2vmin, 15px);
    letter-spacing: 0.06em;
    color: rgba(255, 232, 186, 0.78);
    animation: nyRise 0.8s 0.58s both;
}

.ny-dots i {
    display: inline-block;
    animation: nyDot 1.6s ease-in-out infinite;
}

.ny-dots i:nth-child(2) {
    animation-delay: 0.2s;
}

.ny-dots i:nth-child(3) {
    animation-delay: 0.4s;
}

.ny-hint {
    margin: 0;
    font-size: clamp(9px, 1.6vmin, 12px);
    letter-spacing: 0.26em;
    text-indent: 0.26em;
    text-transform: uppercase;
    color: rgba(255, 226, 166, 0.4);
    animation: nyRise 0.8s 0.72s both;
}


/* ============================================================
   3. ANIMACIONES
   ============================================================ */
@keyframes nySpin {
    to {
        transform: rotate(360deg);
    }
}

@keyframes nyDriftA {
    0%,
    100% {
        transform: translate3d(0, 0, 0) scale(1);
        opacity: 0.82;
    }
    50% {
        transform: translate3d(4vw, 3vh, 0) scale(1.08);
        opacity: 1;
    }
}

@keyframes nyDriftB {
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

@keyframes nyMote {
    0% {
        transform: translate3d(0, 0, 0) scale(0.6);
        opacity: 0;
    }
    12% {
        opacity: 0.9;
    }
    78% {
        opacity: 0.5;
    }
    100% {
        transform: translate3d(var(--ny-mote-drift, 0), -34vh, 0) scale(1);
        opacity: 0;
    }
}

@keyframes nyFloat {
    0%,
    100% {
        transform: rotate(var(--ny-tilt, 0deg)) translateY(0);
    }
    50% {
        transform: rotate(var(--ny-tilt, 0deg)) translateY(-9px);
    }
}

/* Las copas se inclinan, chocan y rebotan dos veces (chin-chín). */
@keyframes nyClinkLeft {
    0%,
    11% {
        transform: rotate(-10deg);
    }
    19% {
        transform: rotate(5deg);
    }
    27% {
        transform: rotate(-7deg);
    }
    34% {
        transform: rotate(2deg);
    }
    46%,
    100% {
        transform: rotate(-10deg);
    }
}

@keyframes nyClinkRight {
    0%,
    11% {
        transform: rotate(10deg);
    }
    19% {
        transform: rotate(-5deg);
    }
    27% {
        transform: rotate(7deg);
    }
    34% {
        transform: rotate(-2deg);
    }
    46%,
    100% {
        transform: rotate(10deg);
    }
}

@keyframes nyFlash {
    0%,
    16% {
        opacity: 0;
        transform: scale(0.5);
    }
    19% {
        opacity: 0.95;
        transform: scale(1);
    }
    31% {
        opacity: 0;
        transform: scale(1.4);
    }
    100% {
        opacity: 0;
        transform: scale(1.4);
    }
}

@keyframes nySpark {
    0%,
    17% {
        transform: translate(0, 0);
        opacity: 0;
    }
    19% {
        opacity: 1;
    }
    34%,
    100% {
        transform: translate(var(--ny-sx, 0px), var(--ny-sy, -20px));
        opacity: 0;
    }
}

@keyframes nyBubble {
    0% {
        transform: translateY(0);
        opacity: 0;
    }
    18% {
        opacity: 0.95;
    }
    100% {
        transform: translateY(-54px);
        opacity: 0;
    }
}

@keyframes nyRise {
    from {
        opacity: 0;
        transform: translateY(14px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}

@keyframes nyProgressFill {
    from {
        width: 0;
    }
    to {
        width: 100%;
    }
}

@keyframes nyDot {
    0%,
    100% {
        opacity: 0.25;
    }
    50% {
        opacity: 1;
    }
}

@keyframes nyYearGlow {
    0%,
    100% {
        filter: drop-shadow(0 8px 22px rgba(255, 178, 56, 0.34));
    }
    50% {
        filter: drop-shadow(0 10px 34px rgba(255, 206, 110, 0.62));
    }
}


/* ============================================================
   4. RESPONSIVE
   ============================================================ */
@media (max-width: 768px) {
    .ny-mote:nth-child(2n) {
        display: none;
    }

    .ny-bottle,
    .ny-grapes {
        opacity: 0.78;
    }

    .ny-kicker {
        letter-spacing: 0.32em;
        text-indent: 0.32em;
    }
}

@media (max-height: 560px) and (orientation: landscape) {
    .ny-content {
        gap: 4px;
        padding: 10px 12px 18px;
    }

    .ny-clink {
        width: clamp(120px, 22vmin, 180px);
    }

    .ny-year {
        font-size: clamp(38px, 13vmin, 68px);
    }

    .ny-progress {
        width: clamp(150px, 34vw, 240px);
    }

    .ny-hint {
        display: none;
    }

    .ny-bottle {
        width: clamp(38px, 8vmin, 58px);
    }

    .ny-grapes {
        width: clamp(46px, 10vmin, 70px);
    }
}

/* Accesibilidad: respeta la preferencia de movimiento reducido. */
@media (prefers-reduced-motion: reduce) {
    .ny-mote,
    .ny-clink__flash,
    .ny-clink__spark {
        display: none;
    }

    .ny-rays,
    .ny-halo,
    .ny-bottle,
    .ny-grapes,
    .ny-bubble,
    .ny-glass--left,
    .ny-glass--right,
    .ny-progress__bar,
    .ny-dots i,
    .ny-clink,
    .ny-kicker,
    .ny-year,
    .ny-status,
    .ny-hint {
        animation: none !important;
    }

    .ny-glass--left {
        transform: rotate(-6deg);
    }

    .ny-glass--right {
        transform: rotate(6deg);
    }

    .ny-progress__bar {
        width: 100%;
    }
}
</style>
