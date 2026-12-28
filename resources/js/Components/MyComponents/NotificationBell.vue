<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import axios from 'axios';

/**
 * Campana de notificaciones del navbar (vive junto al modo oscuro).
 *
 * No es una vista: es un panel que se abre encima del navbar. Muestra lo que
 * hizo el cliente con las cotizaciones (aceptó, rechazó o comentó) y las
 * renovaciones de hosting que están por vencer o ya vencieron; al dar clic en
 * un aviso lleva a la cotización o al hosting. Se refresca sola cada 45
 * segundos y también en cada navegación del panel.
 */
const page = usePage();

const root = ref(null);
const isOpen = ref(false);
const loading = ref(false);
const busy = ref(false);
const items = ref([]);
const unread = ref(0);
const confirmingClear = ref(false);

let poller = null;
let confirmTimer = null;

const hasUnread = computed(() => unread.value > 0);
const badge = computed(() => (unread.value > 9 ? '9+' : String(unread.value)));

// --- Datos --------------------------------------------------------------------
const fetchFeed = async () => {
    loading.value = true;

    try {
        const { data } = await axios.get(route('notifications.feed'));
        items.value = data.items ?? [];
        unread.value = data.unread ?? 0;
    } catch (error) {
        console.error('No se pudieron cargar las notificaciones:', error);
    } finally {
        loading.value = false;
    }
};

const toggle = () => {
    isOpen.value = !isOpen.value;

    if (isOpen.value) {
        fetchFeed();
    } else {
        confirmingClear.value = false;
    }
};

const close = () => {
    isOpen.value = false;
    confirmingClear.value = false;
};

// --- Acciones -----------------------------------------------------------------
const openItem = async (item) => {
    if (busy.value) return;

    busy.value = true;

    try {
        if (!item.read) {
            const { data } = await axios.patch(route('notifications.read', item.id));
            item.read = true;
            unread.value = data.unread ?? Math.max(0, unread.value - 1);
        }
    } catch (error) {
        console.error('No se pudo marcar el aviso como leído:', error);
    }

    close();

    if (item.url) {
        router.visit(item.url);
    }

    busy.value = false;
};

const removeItem = async (item) => {
    items.value = items.value.filter((row) => row.id !== item.id);

    if (!item.read && unread.value > 0) {
        unread.value -= 1;
    }

    try {
        await axios.delete(route('notifications.destroy', item.id));
    } catch (error) {
        console.error('No se pudo borrar el aviso:', error);
        fetchFeed();
    }
};

const markAllRead = async () => {
    items.value = items.value.map((row) => ({ ...row, read: true }));
    unread.value = 0;

    try {
        await axios.post(route('notifications.read-all'));
    } catch (error) {
        console.error('No se pudieron marcar como leídas:', error);
        fetchFeed();
    }
};

/**
 * Vaciar la campana: el primer clic pide confirmación (sin ventanas del
 * navegador), el segundo borra de verdad.
 */
const clearAll = async () => {
    if (!confirmingClear.value) {
        confirmingClear.value = true;
        clearTimeout(confirmTimer);
        confirmTimer = setTimeout(() => (confirmingClear.value = false), 4000);

        return;
    }

    clearTimeout(confirmTimer);
    confirmingClear.value = false;
    items.value = [];
    unread.value = 0;

    try {
        await axios.delete(route('notifications.clear'));
    } catch (error) {
        console.error('No se pudieron vaciar las notificaciones:', error);
        fetchFeed();
    }
};

// --- Presentación -------------------------------------------------------------
const kindIcon = (kind) =>
    ({
        accepted: 'pi pi-check',
        rejected: 'pi pi-times',
        comment: 'pi pi-comment',
        hosting_due_soon: 'pi pi-clock',
        hosting_overdue: 'pi pi-exclamation-triangle',
    })[kind] ?? 'pi pi-bell';

const kindTone = (kind) =>
    ({
        accepted: 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-300',
        rejected: 'bg-rose-50 text-rose-600 dark:bg-rose-500/10 dark:text-rose-300',
        comment: 'bg-sky-50 text-sky-600 dark:bg-sky-500/10 dark:text-sky-300',
        hosting_due_soon: 'bg-amber-50 text-amber-600 dark:bg-amber-500/10 dark:text-amber-300',
        hosting_overdue: 'bg-rose-50 text-rose-600 dark:bg-rose-500/10 dark:text-rose-300',
    })[kind] ?? 'bg-gray-100 text-gray-500 dark:bg-zinc-800 dark:text-zinc-400';

const timeAgo = (iso) => {
    if (!iso) return '';

    const diff = Date.now() - new Date(iso).getTime();
    const minutes = Math.round(diff / 60000);

    if (minutes < 1) return 'ahora mismo';
    if (minutes < 60) return `hace ${minutes} min`;

    const hours = Math.round(minutes / 60);

    if (hours < 24) return `hace ${hours} h`;

    const days = Math.round(hours / 24);

    if (days < 7) return `hace ${days} d`;

    return new Date(iso).toLocaleDateString('es-MX', { day: '2-digit', month: 'short' });
};

// --- Ciclo de vida ------------------------------------------------------------
const onPointerDown = (event) => {
    if (!isOpen.value) return;

    if (root.value && !root.value.contains(event.target)) {
        close();
    }
};

const onKeydown = (event) => {
    if (event.key === 'Escape') close();
};

const onVisibilityChange = () => {
    if (!document.hidden) fetchFeed();
};

onMounted(() => {
    fetchFeed();
    poller = setInterval(() => {
        if (!document.hidden) fetchFeed();
    }, 45000);
    document.addEventListener('pointerdown', onPointerDown);
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('visibilitychange', onVisibilityChange);
});

onBeforeUnmount(() => {
    clearInterval(poller);
    clearTimeout(confirmTimer);
    document.removeEventListener('pointerdown', onPointerDown);
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('visibilitychange', onVisibilityChange);
});

// Cada visita de Inertia puede traer novedades: refrescamos la campana.
watch(() => page.url, () => fetchFeed());
</script>


<template>
    <div ref="root" class="relative">
        <!-- Botón de la campana (mismo tamaño y tono que el resto del navbar) -->
        <button
            type="button"
            class="group relative flex h-10 w-10 items-center justify-center rounded-full border border-gray-200/80 bg-white text-gray-500 shadow-sm transition-all duration-200 hover:border-[#6c5b7b]/40 hover:text-[#6c5b7b] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#6c5b7b]/40 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:border-purple-400/40 dark:hover:text-purple-300"
            :class="isOpen ? 'border-[#6c5b7b]/40 text-[#6c5b7b] ring-2 ring-[#6c5b7b]/15 dark:border-purple-400/40 dark:text-purple-300' : ''"
            :aria-expanded="isOpen"
            aria-haspopup="true"
            :aria-label="hasUnread ? `${unread} notificaciones sin leer` : 'Notificaciones'"
            v-tooltip.bottom="hasUnread ? `${unread} sin leer` : 'Notificaciones'"
            @click="toggle"
        >
            <svg
                class="bell-icon h-[18px] w-[18px]"
                xmlns="http://www.w3.org/2000/svg"
                fill="none"
                viewBox="0 0 24 24"
                stroke-width="1.7"
                stroke="currentColor"
            >
                <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0"
                />
            </svg>

            <!-- Cuántos avisos esperan -->
            <span
                v-if="hasUnread"
                class="absolute -right-1 -top-1 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-gradient-to-br from-rose-500 to-red-600 px-1 text-[10px] font-extrabold leading-none text-white shadow-[0_0_0_3px_rgba(255,255,255,0.95)] dark:shadow-[0_0_0_3px_rgba(24,24,27,0.95)]"
            >
                {{ badge }}
            </span>
        </button>

        <!-- Panel -->
        <Transition
            enter-active-class="transition duration-150 ease-out"
            enter-from-class="opacity-0 -translate-y-1 scale-95"
            enter-to-class="opacity-100 translate-y-0 scale-100"
            leave-active-class="transition duration-100 ease-in"
            leave-from-class="opacity-100 translate-y-0 scale-100"
            leave-to-class="opacity-0 -translate-y-1 scale-95"
        >
            <div
                v-if="isOpen"
                class="absolute right-0 top-[calc(100%+0.7rem)] z-50 w-[23rem] max-w-[calc(100vw-1.5rem)] origin-top-right overflow-hidden rounded-3xl border border-gray-100 bg-white/95 shadow-[0_24px_60px_-18px_rgba(24,24,27,0.3)] backdrop-blur-xl dark:border-zinc-800 dark:bg-zinc-900/95"
                role="dialog"
                aria-label="Notificaciones"
            >
                <!-- Encabezado -->
                <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 dark:border-zinc-800">
                    <div class="flex min-w-0 items-center gap-2">
                        <p class="truncate text-[13px] font-extrabold tracking-tight text-gray-900 dark:text-white">
                            Notificaciones
                        </p>
                        <span
                            v-if="hasUnread"
                            class="shrink-0 rounded-full bg-[#6c5b7b]/10 px-2 py-0.5 text-[10px] font-bold text-[#6c5b7b] dark:bg-purple-500/15 dark:text-purple-300"
                        >
                            {{ unread }} nueva{{ unread === 1 ? '' : 's' }}
                        </span>
                    </div>

                    <!-- Vaciar: pide confirmación en el mismo botón -->
                    <button
                        v-if="items.length"
                        type="button"
                        class="inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-1 text-[10px] font-bold transition-colors"
                        :class="confirmingClear
                            ? 'bg-rose-50 text-rose-600 dark:bg-rose-500/10 dark:text-rose-300'
                            : 'text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:text-zinc-500 dark:hover:bg-zinc-800 dark:hover:text-zinc-300'"
                        v-tooltip.bottom="confirmingClear ? 'Clic de nuevo para borrar todo' : 'Borrar todas las notificaciones'"
                        @click="clearAll"
                    >
                        <i :class="confirmingClear ? 'pi pi-exclamation-triangle' : 'pi pi-trash'" class="text-[10px]"></i>
                        <span v-if="confirmingClear">¿Borrar todo?</span>
                    </button>
                </div>

                <!-- Lista de avisos -->
                <div
                    v-if="items.length"
                    class="notif-scroll max-h-[21rem] divide-y divide-gray-50 overflow-y-auto dark:divide-zinc-800/70"
                >
                    <div
                        v-for="item in items"
                        :key="item.id"
                        role="button"
                        tabindex="0"
                        class="group/row relative flex cursor-pointer items-start gap-3 px-4 py-3 transition-colors focus:outline-none focus-visible:bg-gray-50 dark:focus-visible:bg-zinc-800/60"
                        :class="item.read
                            ? 'bg-white hover:bg-gray-50 dark:bg-zinc-900 dark:hover:bg-zinc-800/60'
                            : 'bg-[#6c5b7b]/[0.05] hover:bg-[#6c5b7b]/[0.09] dark:bg-purple-500/[0.07] dark:hover:bg-purple-500/10'"
                        @click="openItem(item)"
                        @keydown.enter.prevent="openItem(item)"
                        @keydown.space.prevent="openItem(item)"
                    >
                        <span
                            class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl"
                            :class="kindTone(item.kind)"
                        >
                            <i :class="kindIcon(item.kind)" class="text-[11px]"></i>
                        </span>

                        <span class="min-w-0 flex-1 pr-4">
                            <span class="flex items-center gap-1.5">
                                <span class="truncate text-[12.5px] font-bold text-gray-800 dark:text-zinc-100">
                                    {{ item.title }}
                                </span>
                                <span
                                    v-if="!item.read"
                                    class="h-1.5 w-1.5 shrink-0 rounded-full bg-[#6c5b7b] dark:bg-purple-400"
                                ></span>
                            </span>

                            <span class="mt-0.5 line-clamp-2 block text-[11.5px] leading-snug text-gray-500 dark:text-zinc-400">
                                {{ item.message }}
                            </span>

                            <span class="mt-1 flex items-center gap-1.5 text-[10px] font-semibold text-gray-400 dark:text-zinc-500">
                                <i class="pi pi-clock text-[8px]"></i>{{ timeAgo(item.created_at) }}
                                <template v-if="item.quote_code || item.provider">
                                    <span class="text-gray-300 dark:text-zinc-600">·</span>
                                    <span>{{ item.quote_code || item.provider }}</span>
                                </template>
                            </span>
                        </span>

                        <!-- Quitar sólo este aviso -->
                        <button
                            type="button"
                            class="absolute right-2 top-2 grid h-6 w-6 place-items-center rounded-full text-gray-300 opacity-0 transition focus:opacity-100 hover:bg-gray-100 hover:text-gray-500 group-hover/row:opacity-100 dark:hover:bg-zinc-700 dark:hover:text-zinc-300"
                            aria-label="Quitar este aviso"
                            @click.stop="removeItem(item)"
                        >
                            <i class="pi pi-times text-[9px]"></i>
                        </button>
                    </div>
                </div>

                <!-- Sin nada que contar -->
                <div v-else class="px-6 py-10 text-center">
                    <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-gray-50 text-gray-300 dark:bg-zinc-800 dark:text-zinc-600">
                        <svg class="h-6 w-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0"
                            />
                        </svg>
                    </span>
                    <p class="mt-3 text-[12.5px] font-bold text-gray-700 dark:text-zinc-200">
                        {{ loading ? 'Buscando novedades…' : 'Todo al día' }}
                    </p>
                    <p class="mx-auto mt-1 max-w-[17rem] text-[11.5px] leading-snug text-gray-400 dark:text-zinc-500">
                        Aquí verás cuando un cliente acepte, rechace o comente una cotización, y los hostings que están por vencer o ya vencieron.
                    </p>
                </div>


                <!-- Pie: marcar todas como leídas -->
                <div class="flex items-center justify-between gap-2 border-t border-gray-100 bg-gray-50/70 px-4 py-2 dark:border-zinc-800 dark:bg-zinc-800/40">
                    <p class="flex items-center gap-1 text-[10px] font-semibold text-gray-400 dark:text-zinc-500">
                        <i class="pi pi-bolt text-[8px]"></i>Se actualiza solo
                    </p>
                    <button
                        v-if="hasUnread"
                        type="button"
                        class="inline-flex items-center gap-1 text-[10px] font-bold text-[#6c5b7b] hover:underline dark:text-purple-300"
                        @click="markAllRead"
                    >
                        <i class="pi pi-check-square text-[9px]"></i>Marcar todas como leídas
                    </button>
                </div>
            </div>
        </Transition>
    </div>
</template>

<style scoped>
/* La campana se mueve al pasar el mouse: se siente viva sin ser molesta. */
@keyframes bell-ring {
    0%,
    100% {
        transform: rotate(0deg);
    }
    15% {
        transform: rotate(14deg);
    }
    30% {
        transform: rotate(-12deg);
    }
    45% {
        transform: rotate(8deg);
    }
    60% {
        transform: rotate(-6deg);
    }
    75% {
        transform: rotate(3deg);
    }
}

.group:hover .bell-icon {
    animation: bell-ring 0.9s ease-in-out;
    transform-origin: 50% 12%;
}

@media (prefers-reduced-motion: reduce) {
    .group:hover .bell-icon {
        animation: none;
    }
}

/* Scrollbar delgada dentro del panel */
.notif-scroll {
    scrollbar-width: thin;
    scrollbar-color: rgba(156, 163, 175, 0.5) transparent;
}

.notif-scroll::-webkit-scrollbar {
    width: 6px;
}

.notif-scroll::-webkit-scrollbar-thumb {
    background-color: rgba(156, 163, 175, 0.45);
    border-radius: 20px;
}
</style>

