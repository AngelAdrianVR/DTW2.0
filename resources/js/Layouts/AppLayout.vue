<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import Banner from '@/Components/Banner.vue';
import Sidebar from '@/Components/MyComponents/SideBar.vue';
import MobileSideBar from '@/Components/MyComponents/MobileSideBar.vue';
import DarkModeSwitch from '@/Components/MyComponents/DarkModeSwitch.vue';
import NotificationBell from '@/Components/MyComponents/NotificationBell.vue';
import PomodoroTimer from '@/Components/MyComponents/PomodoroTimer.vue';
import ActiveTaskAssistant from '@/Components/MyComponents/ActiveTaskAssistant.vue';
import { usePomodoro } from '@/Composables/usePomodoro';

const props = defineProps({
    title: String,
});

const { state, displayTime, toggleModal } = usePomodoro();

// Sesión de descanso (corta o larga): el botón usa la taza de café.
const isBreakSession = computed(() => !state.isWorkSession);
// El descanso largo se pinta en verde con amarillo; el corto en azules.
const isLongBreak = computed(() => state.sessionType === 'long');

const isMobileMenuOpen = ref(false);

// El rol viaja en los props compartidos (HandleInertiaRequests). El backend
// vuelve a validar cada ruta: esto solo evita mostrar opciones que darían 403.
const page = usePage();
const isAdmin = computed(() => page.props.auth?.user?.is_admin === true);

const pageTitle = computed(() => {
    if (state.isRunning) {
        return `${displayTime.value} - ${state.isWorkSession ? 'Enfoque' : 'Descanso'}`;
    }
    return props.title;
});

/**
 * Apariencia del botón del Pomodoro en el navbar.
 *
 * Apagado es un círculo del tamaño de la campana (solo el icono). Al iniciar
 * se estira a pastilla y se enciende con un degradado de tono profundo (nada
 * de neón), con un brillo interior tenue y una sombra del mismo color:
 *  - Enfoque:        rojizo-naranja cálido.
 *  - Descanso corto:  azules.
 *  - Descanso largo:  verde con amarillo.
 * En pausa el degradado se apaga (azul/verde apagado o gris en enfoque) para
 * que se note detenido. Todo el color vive aquí para que las clases de
 * Tailwind no se pisen entre sí.
 */
const pomodoroPill = computed(() => {
    if (!state.isRunning) {
        return {
            label: '',
            dot: 'bg-white',
            classes: 'w-10 border-gray-200/80 bg-white text-gray-500 shadow-sm hover:border-[#6c5b7b]/40 hover:text-[#6c5b7b] dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:border-purple-400/40 dark:hover:text-purple-300',
        };
    }

    if (state.isPaused) {
        if (isBreakSession.value) {
            if (isLongBreak.value) {
                return {
                    label: 'En pausa',
                    dot: 'bg-yellow-300',
                    classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-green-900 via-green-800 to-yellow-800 text-white/90 shadow-md shadow-green-950/30 ring-1 ring-inset ring-yellow-300/15 sm:w-[10.9rem]',
                };
            }

            return {
                label: 'En pausa',
                dot: 'bg-sky-300',
                classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-blue-900 via-blue-800 to-slate-800 text-white/90 shadow-md shadow-blue-950/30 ring-1 ring-inset ring-sky-300/15 sm:w-[10.9rem]',
            };
        }

        return {
            label: 'En pausa',
            dot: 'bg-amber-400',
            classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-zinc-700 via-zinc-800 to-zinc-900 text-white/90 shadow-md shadow-zinc-900/20 ring-1 ring-inset ring-white/10 sm:w-[10.9rem]',
        };
    }

    if (state.isWorkSession) {
        return {
            label: 'Enfoque',
            dot: 'bg-white',
            classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-rose-700 via-red-600 to-orange-500 text-white shadow-[0_8px_22px_-8px_rgba(225,29,72,0.85)] ring-1 ring-inset ring-white/15 sm:w-[10.9rem]',
        };
    }

    if (isLongBreak.value) {
        return {
            label: 'Descanso',
            dot: 'bg-white',
            classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-green-700 via-lime-600 to-yellow-500 text-white shadow-[0_8px_22px_-8px_rgba(132,204,22,0.85)] ring-1 ring-inset ring-white/15 sm:w-[10.9rem]',
        };
    }

    return {
        label: 'Descanso',
        dot: 'bg-white',
        classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-blue-700 via-blue-600 to-sky-500 text-white shadow-[0_8px_22px_-8px_rgba(37,99,235,0.85)] ring-1 ring-inset ring-white/15 sm:w-[10.9rem]',
    };
});

const navigationMenu = computed(() => [
    {
        name: 'Dashboard',
        route: 'dashboard',
        icon: 'dashboard',
        active: route().current('dashboard'),
        show: true,
    },
    {
        name: 'CRM',
        icon: 'crm',
        active: route().current('dashboard'),
        show: true,
        children: [
            {
                name: 'Clientes',
                route: 'clients.index',
                active: route().current('clients.*'),
            },
            {
                name: 'Cotizaciones',
                route: 'quotes.index',
                active: route().current('quotes.*'),
            }
        ]
    },
    {
        name: 'PMS',
        route: 'projects.index',
        icon: 'pms',
        active: route().current('projects.*'),
        show: true,
    },
    {
        name: 'Usuarios',
        route: 'users.index',
        icon: 'users',
        active: route().current('users.*'),
        show: isAdmin.value,
    },
    {
        name: 'Hostings',
        route: 'hosting-clients.index',
        icon: 'hostings',
        active: route().current('hosting-clients.*'),
        show: true,
    },
    {
        name: 'Recursos Web',
        route: 'admin.webcontents.index',
        icon: 'web',
        active: route().current('admin.webcontents.*'),
        show: isAdmin.value,
    },
    {
        name: 'Eventos',
        route: 'admin.events.index',
        icon: 'events',
        active: route().current('admin.events.*'),
        show: isAdmin.value,
    },
    {
        name: 'Configuraciones',
        route: 'admin.settings.index',
        icon: 'settings',
        active: route().current('admin.settings.*'),
        show: isAdmin.value,
    },
    {
        name: 'TPSP',
        route: 'tpsp.index',
        icon: 'tpsp',
        active: route().current('tpsp.*'),
        show: true,
    },
]);

// --- Lógica para el Modo Oscuro ---
const isDarkMode = ref(false);

onMounted(() => {
    if (typeof window !== 'undefined') {
        if (localStorage.getItem('darkMode') === 'true' ||
           (!('darkMode' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            isDarkMode.value = true;
        }
    }
});

watch(isDarkMode, (newValue) => {
    if (typeof window !== 'undefined') {
        if (newValue) {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }
        localStorage.setItem('darkMode', newValue);
    }
});

const switchToTeam = (team) => {
    router.put(route('current-team.update'), {
        team_id: team.id,
    }, {
        preserveState: false,
    });
};
</script>

<template>
    <div>
        <Head :title="pageTitle" />
        <Banner />
        
        <PomodoroTimer />

        <!-- Asistente de tareas: dock flotante + drawer, presente en todos los módulos -->
        <ActiveTaskAssistant />

        <div class="flex min-h-screen bg-[#ececec] dark:bg-zinc-950">
            <Sidebar :navigation="navigationMenu" />
            <MobileSideBar v-model:isOpen="isMobileMenuOpen" :navigation="navigationMenu" />

            <!-- Contenedor Principal Ajustado -->
            <div class="flex-1 flex flex-col w-full px-3 md:px-6 transition-all duration-300">
                
                <!-- Navbar "Flotante" y Redondeado -->
                <!-- 
                    Cambios en clases de Navbar:
                    - 'px-4 sm:px-6 lg:px-8' reemplazado por 'pl-4 sm:pl-6 lg:pl-8 pr-2'
                    - Esto da más padding a la izquierda (título/botón) y reduce el de la derecha para el Switch.
                    - El Switch mide 50px de alto. Navbar 64px (h-16). Diferencia vertical: 14px total (7px arriba/abajo).
                    - 'pr-2' añade 0.5rem (8px) a la derecha, equilibrando visualmente los 7px verticales.
                -->
                <nav class="bg-white/90 dark:bg-zinc-900/90 backdrop-blur-md shadow-sm border border-gray-100 dark:border-zinc-800 max-w-7xl mx-auto pl-4 sm:pl-6 lg:pl-8 pr-2 mt-1 rounded-[2rem] w-full z-20 sticky top-4">
                    <div class="w-full">
                        <div class="flex justify-between items-center h-14">
                           <!-- Lado Izquierdo: Botón Menú, Título del Proyecto y Timer -->
                            <div class="flex items-center gap-x-4">
                                <!-- Botón de Menú Móvil -->
                                <button @click="isMobileMenuOpen = true" class="lg:hidden p-2 rounded-full text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-zinc-800 focus:outline-none transition-colors">
                                    <span class="sr-only">Open main menu</span>
                                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" /></svg>
                                </button>

                                <!-- TÍTULO DEL PROYECTO (Si se proporciona) -->
                                <div v-if="title" class="hidden md:flex flex-col border-l border-gray-200 dark:border-zinc-700 pl-4 h-10 justify-center">
                                    <h1 class="text-lg font-bold text-gray-800 dark:text-white leading-tight">
                                        {{ title }}
                                    </h1>
                                </div>
                            </div>

                            <!-- Lado Derecho: Notificaciones + Pomodoro + Switch de Modo Oscuro -->
                            <!-- El gap-3 se mantiene, pero al estar pegado a la derecha por 'justify-between' y el 'pr-2' del nav, queda alineado -->
                            <div class="flex items-center gap-3">
                                <NotificationBell />

                                <!-- Pomodoro: círculo con el icono cuando está apagado; pastilla con el tiempo cuando corre -->
                                <button
                                    type="button"
                                    class="group relative flex h-10 items-center justify-center gap-2 whitespace-nowrap rounded-full border transition-all duration-300 hover:brightness-105 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#6c5b7b]/40 dark:focus-visible:ring-purple-400/40"
                                    :class="pomodoroPill.classes"
                                    :aria-label="state.isRunning ? `Pomodoro: ${pomodoroPill.label.toLowerCase()}, quedan ${displayTime}` : 'Abrir el temporizador Pomodoro'"
                                    v-tooltip.bottom="state.isRunning ? 'Abrir el temporizador Pomodoro' : 'Pomodoro'"
                                    @click="toggleModal(true)"
                                >
                                    <!-- Luz "en vivo" mientras hay sesión -->
                                    <span v-if="state.isRunning" class="relative flex h-2 w-2 shrink-0">
                                        <span class="absolute inline-flex h-full w-full rounded-full opacity-70" :class="[pomodoroPill.dot, state.isPaused ? '' : 'animate-ping']"></span>
                                        <span class="relative inline-flex h-2 w-2 rounded-full" :class="pomodoroPill.dot"></span>
                                    </span>

                                    <!-- Icono: taza de café cuando es descanso; reloj en enfoque -->
                                    <svg
                                        class="h-[18px] w-[18px] shrink-0"
                                        :class="state.isRunning && !state.isPaused ? 'animate-pulse' : ''"
                                        xmlns="http://www.w3.org/2000/svg"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke-width="1.7"
                                        stroke="currentColor"
                                    >
                                        <g v-if="isBreakSession" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M8.5 3.25c.7.8.7 1.75 0 2.55M12 3.25c.7.8.7 1.75 0 2.55" />
                                            <path d="M4.5 8.5h11v5.25a4.75 4.75 0 0 1-4.75 4.75h-1.5A4.75 4.75 0 0 1 4.5 13.75V8.5Z" />
                                            <path d="M15.5 9.75h1.75a2.5 2.5 0 0 1 0 5H15.5" />
                                            <path d="M4 21h11" />
                                        </g>
                                        <g v-else stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </g>
                                    </svg>

                                    <!-- El tiempo y la etiqueta solo aparecen cuando hay sesión -->
                                    <template v-if="state.isRunning">
                                        <span class="font-mono text-[0.82rem] font-bold leading-none tracking-wider tabular-nums">
                                            {{ displayTime }}
                                        </span>

                                        <span class="hidden text-[0.6rem] font-semibold uppercase leading-none tracking-[0.14em] opacity-85 sm:inline">
                                            {{ pomodoroPill.label }}
                                        </span>
                                    </template>
                                </button>

                                <DarkModeSwitch v-model="isDarkMode" />
                            </div>
                        </div>
                    </div>
                </nav>

                <!-- Contenido de la Página -->
                <main class="mt-6 lg:mx-auto h-[calc(100vh-8rem)] overflow-y-auto w-full custom-scrollbar pb-10">
                    <slot />
                </main>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Scrollbar moderno, delgado y sin flechas */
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