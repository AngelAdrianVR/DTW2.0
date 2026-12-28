<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: null },
});

const emit = defineEmits(['update:modelValue']);

const canvas = ref(null);
const hasInk = ref(false);

let ctx = null;
let dpr = 1;
let strokes = [];
let currentStroke = null;
let drawing = false;
let resizeObserver = null;
let frame = null;

const redraw = () => {
    const el = canvas.value;

    if (!el || !ctx) return;

    const width = el.clientWidth;
    const height = el.clientHeight;

    if (!width || !height) return;

    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, width, height);
    ctx.lineWidth = 2.4;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = '#1e293b';

    for (const stroke of strokes) {
        if (!stroke.length) continue;

        ctx.beginPath();
        ctx.moveTo(stroke[0].x * width, stroke[0].y * height);

        if (stroke.length === 1) {
            ctx.lineTo(stroke[0].x * width + 0.1, stroke[0].y * height + 0.1);
        }

        for (let index = 1; index < stroke.length; index += 1) {
            const previous = stroke[index - 1];
            const point = stroke[index];
            const midX = ((previous.x + point.x) / 2) * width;
            const midY = ((previous.y + point.y) / 2) * height;

            ctx.quadraticCurveTo(previous.x * width, previous.y * height, midX, midY);
        }

        if (stroke.length > 1) {
            const last = stroke[stroke.length - 1];
            ctx.lineTo(last.x * width, last.y * height);
        }

        ctx.stroke();
    }
};

const scheduleRedraw = () => {
    if (frame) return;

    frame = requestAnimationFrame(() => {
        frame = null;
        redraw();
    });
};

const setupCanvas = () => {
    const el = canvas.value;

    if (!el) return;

    const width = el.clientWidth;
    const height = el.clientHeight;

    if (!width || !height) return;

    dpr = Math.min(window.devicePixelRatio || 1, 2);
    el.width = Math.round(width * dpr);
    el.height = Math.round(height * dpr);
    ctx = el.getContext('2d');
    redraw();
};

const pointFromEvent = (event) => {
    const rect = canvas.value.getBoundingClientRect();

    return {
        x: Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width)),
        y: Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height)),
    };
};

const emitSignature = () => {
    if (!canvas.value || !strokes.length) {
        emit('update:modelValue', null);

        return;
    }

    emit('update:modelValue', canvas.value.toDataURL('image/png'));
};

const start = (event) => {
    if (event.pointerType === 'mouse' && event.button !== 0) return;

    event.preventDefault();
    canvas.value?.setPointerCapture?.(event.pointerId);

    drawing = true;
    currentStroke = [pointFromEvent(event)];
    strokes.push(currentStroke);
    hasInk.value = true;
    scheduleRedraw();
};

const move = (event) => {
    if (!drawing || !currentStroke) return;

    event.preventDefault();

    const last = currentStroke[currentStroke.length - 1];
    const point = pointFromEvent(event);

    if (Math.hypot(point.x - last.x, point.y - last.y) < 0.002) return;

    currentStroke.push(point);
    scheduleRedraw();
};

const end = () => {
    if (!drawing) return;

    drawing = false;
    currentStroke = null;
    emitSignature();
};

const clear = () => {
    strokes = [];
    currentStroke = null;
    drawing = false;
    hasInk.value = false;
    emit('update:modelValue', null);
    redraw();
};

watch(
    () => props.modelValue,
    (value) => {
        if (!value && hasInk.value) {
            strokes = [];
            currentStroke = null;
            drawing = false;
            hasInk.value = false;
            redraw();
        }
    },
);

onMounted(() => {
    nextTick(() => {
        setupCanvas();

        if (typeof ResizeObserver !== 'undefined' && canvas.value) {
            resizeObserver = new ResizeObserver(() => setupCanvas());
            resizeObserver.observe(canvas.value);
        }
    });
});

onBeforeUnmount(() => {
    resizeObserver?.disconnect();

    if (frame) cancelAnimationFrame(frame);
});
</script>

<template>
    <div>
        <div class="relative overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-zinc-700">
            <canvas
                ref="canvas"
                class="block h-32 w-full cursor-crosshair touch-none select-none"
                aria-label="Área para firma digital"
                @pointerdown="start"
                @pointermove="move"
                @pointerup="end"
                @pointercancel="end"
            ></canvas>
            <span
                v-if="!hasInk"
                class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center gap-1 text-slate-400"
            >
                <i class="pi pi-pen-to-square text-lg"></i>
                <span class="text-[11px] font-medium">Firma aquí con el mouse o el dedo</span>
            </span>
            <span class="pointer-events-none absolute bottom-1.5 right-2.5 text-[8px] font-bold uppercase tracking-[0.18em] text-slate-300">
                Firma
            </span>
        </div>
        <div class="mt-1.5 flex items-center justify-between gap-2">
            <p class="text-[10px] text-slate-400">Opcional: puedes aceptar sin firmar.</p>
            <button
                v-if="hasInk"
                type="button"
                class="text-[10.5px] font-semibold text-slate-500 transition-colors hover:text-rose-500"
                @click="clear"
            >
                Limpiar firma
            </button>
        </div>
    </div>
</template>
