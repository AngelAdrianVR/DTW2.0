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
 * se estira a pastilla y se enciende con un degradado rojizo-naranja de tono
 * profundo (nada de neón), con un brillo interior tenue y una sombra cálida:
 * el look "tecnológico" pero discreto. En pausa el degradado se vuelve gris
 * oscuro para que se note que está detenido. Todo el color vive aquí para que
 * las clases de Tailwind no se pisen entre sí.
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

    return {
        label: 'Descanso',
        dot: 'bg-white',
        classes: 'w-[6.25rem] border-transparent bg-gradient-to-r from-orange-700 via-orange-600 to-amber-500 text-white shadow-[0_8px_22px_-8px_rgba(234,88,12,0.8)] ring-1 ring-inset ring-white/15 sm:w-[10.9rem]',
    };
});

const navigationMenu = computed(() => [
    {
        name: 'Dashboard',
        route: 'dashboard',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h7.5" /></svg>`,
        active: route().current('dashboard'),
        show: true,
    },
    {
        name: 'CRM',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 0 0 6 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0 1 18 16.5h-2.25m-7.5 0h7.5m-7.5 0-1 3m8.5-3 1 3m0 0 .5 1.5m-.5-1.5h-9.5m0 0-.5 1.5m.75-9 3-3 2.148 2.148A12.061 12.061 0 0 1 16.5 7.605" /></svg>`,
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
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 14.15v4.25c0 1.094-.787 2.036-1.872 2.18-2.087.277-4.216.42-6.378.42s-4.291-.143-6.378-.42c-1.085-.144-1.872-1.086-1.872-2.18v-4.25m16.5 0a2.18 2.18 0 0 0 .75-1.661V8.706c0-1.081-.768-2.015-1.837-2.175a48.114 48.114 0 0 0-3.413-.387m4.5 8.006c-.194.165-.42.295-.673.38A23.978 23.978 0 0 1 12 15.75c-2.648 0-5.195-.429-7.577-1.22a2.016 2.016 0 0 1-.673-.38m0 0A2.18 2.18 0 0 1 3 12.489V8.706c0-1.081.768-2.015 1.837-2.175a48.111 48.111 0 0 1 3.413-.387m7.5 0V5.25A2.25 2.25 0 0 0 13.5 3h-3a2.25 2.25 0 0 0-2.25 2.25v.894m7.5 0a48.667 48.667 0 0 0-7.5 0M12 12.75h.008v.008H12v-.008Z" /></svg>`,
        active: route().current('projects.*'),
        show: true,
    },
    {
        name: 'Usuarios',
        route: 'users.index',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M18 18.72a9.094 9.094 0 0 0 3.741-.479 3 3 0 0 0-4.682-2.72m.94 3.198.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0 1 12 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 0 1 6 18.719m12 0a5.971 5.971 0 0 0-.941-3.197m0 0A5.995 5.995 0 0 0 12 12.75a5.995 5.995 0 0 0-5.058 2.772m0 0a3 3 0 0 0-4.681 2.72 8.986 8.986 0 0 0 3.74.477m.94-3.197a5.971 5.971 0 0 0-.94 3.197M15 6.75a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm6 3a2.25 2.25 0 1 1-4.5 0 2.25 2.25 0 0 1 4.5 0Zm-13.5 0a2.25 2.25 0 1 1-4.5 0 2.25 2.25 0 0 1 4.5 0Z" /></svg>`,
        active: route().current('users.*'),
        show: isAdmin.value,
    },
    {
        name: 'Hostings',
        route: 'hosting-clients.index',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9.004 9.004 0 0 0 8.716-6.747M12 21a9.004 9.004 0 0 1-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 0 1 7.843 4.582M12 3a8.997 8.997 0 0 0-7.843 4.582m15.686 0A11.953 11.953 0 0 1 12 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0 1 21 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0 1 12 16.5c-3.162 0-6.133-.815-8.716-2.247m0 0A9.015 9.015 0 0 1 3 12c0-1.605.42-3.113 1.157-4.418" /></svg>`,
        active: route().current('hosting-clients.*'),
        show: true,
    },
    {
        name: 'Recursos Web',
        route: 'admin.webcontents.index',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg>`,
        active: route().current('admin.webcontents.*'),
        show: isAdmin.value,
    },
    {
        name: 'Eventos',
        route: 'admin.events.index',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5m-9-6h.008v.008H12v-.008ZM12 15h.008v.008H12V15Zm0 2.25h.008v.008H12v-.008ZM9.75 15h.008v.008H9.75V15Zm0 2.25h.008v.008H9.75v-.008ZM7.5 15h.008v.008H7.5V15Zm0 2.25h.008v.008H7.5v-.008Zm6.75-4.5h.008v.008h-.008v-.008Zm0 2.25h.008v.008h-.008V15Zm0 2.25h.008v.008h-.008v-.008Zm2.25-4.5h.008v.008H16.5v-.008Zm0 2.25h.008v.008H16.5V15Z" /></svg>`,
        active: route().current('admin.events.*'),
        show: isAdmin.value,
    },
    {
        name: 'Métricas de Visitas',
        route: 'admin.visits.index',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" /></svg>`,
        active: route().current('admin.visits.*'),
        show: isAdmin.value,
    },
    {
        name: 'Configuraciones',
        route: 'admin.settings.index',
        icon: `<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 0 1 0 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 0 1 0-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>`,
        active: route().current('admin.settings.*'),
        show: isAdmin.value,
    },
    {
        name: 'TPSP',
        route: 'tpsp.index',
        icon: `<svg width="20" height="22" viewBox="0 0 16 18" fill="currentColor" xmlns="http://www.w3.org/2000/svg"><path d="M10.728 10.2621C9.7486 7.23884 8.36383 5.12753 6.21435 2.68263C8.90193 4.24298 10.728 5.94849 11.4394 9.83631C11.8393 12.0218 12.5625 14.1849 13.4958 15.8403C12.1757 15.7125 11.0921 11.3862 10.728 10.2621Z" /><path d="M14.6569 16.4626C14.5139 16.3991 14.3387 16.3465 14.1345 16.3087C15.4545 16.3513 15.7526 16.9474 14.9435 17.6287C14.4642 18.0324 13.5356 18.1124 12.3035 17.8416C10.5151 17.4485 8.89698 16.0958 7.19372 13.6261C6.81049 13.0704 5.49046 11.5822 4.38334 11.5822C3.61688 11.5822 2.25415 11.497 1.82846 11.497C0.465917 11.4281 -0.598782 9.87889 0.380688 7.92015C1.10464 6.47238 1.50008 5.56644 1.87094 4.08782C2.18066 2.85296 1.62883 1.46312 0.380688 0H0.891549H1.20634C2.08346 1.06514 2.44628 1.81102 2.66226 3.662C2.66226 4.74215 2.33264 5.24898 1.20634 8.02838C0.784917 9.06833 0.95675 10.2812 1.82846 10.8154C2.09997 10.9818 3.15725 11.0722 4.38334 10.9818C5.60943 10.8915 8.30065 12.3537 11.1538 16.14C12.3495 17.1771 13.0402 17.4159 14.2622 17.3463C14.9378 17.2185 15.0698 16.7223 14.6569 16.4626Z" /></svg>`,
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

                                    <svg
                                        class="h-[18px] w-[18px] shrink-0"
                                        :class="state.isRunning && !state.isPaused ? 'animate-pulse' : ''"
                                        xmlns="http://www.w3.org/2000/svg"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke-width="1.7"
                                        stroke="currentColor"
                                    >
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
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