<script setup>
/**
 * Portada temática de la raíz `/`.
 *
 * Muestra el loader de la temporada y, al terminar, entra a la landing real
 * (`/inicio`). Los loaders viven en `Components/MyComponents` y comparten el
 * mismo contrato (`duration` + evento `finished`).
 *
 * El tema activo ya no se edita aquí: se elige desde el back-office
 * (Recursos Web → Estado de carga inicial) y llega como prop desde la ruta.
 */
import { defineAsyncComponent, onBeforeUnmount } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import DefaultLoader from '@/Components/MyComponents/DefaultLoader.vue';
import DayOfTheDeadLoader from '@/Components/MyComponents/DayOfTheDeadLoader.vue';
import { playCempasuchilTransition } from '@/Components/Landing/cempasuchilTransition';
import { playSnowTransition } from '@/Components/Landing/snowTransition';

const THEMES = {
    // Portada neutra: se usa cuando no hay festividad activa.
    default: {
        component: DefaultLoader,
        title: 'Cargando',
        status: 'Preparando el sitio',
        flowerTransition: false,
    },
    'day-of-the-dead': {
        component: DayOfTheDeadLoader,
        title: 'Día de Muertos',
        status: 'Preparando la ofrenda',
        flowerTransition: true,
    },
    'buen-fin': {
        component: defineAsyncComponent(() => import('@/Components/MyComponents/BuenFinLoader.vue')),
        title: 'Buen Fin',
        status: 'Aplicando los descuentos',
        flowerTransition: false,
    },
    christmas: {
        component: defineAsyncComponent(() => import('@/Components/MyComponents/ChristmasLoader.vue')),
        title: 'Navidad',
        status: 'Preparando la magia navideña',
        flowerTransition: false,
        snowTransition: true,
    },
    'new-year': {
        component: defineAsyncComponent(() => import('@/Components/MyComponents/NewYearLoader.vue')),
        title: 'Año Nuevo',
        status: 'Sirviendo la primera copa',
        flowerTransition: false,
    },
    'reyes-magos': {
        component: defineAsyncComponent(() => import('@/Components/MyComponents/ReyesMagosLoader.vue')),
        title: 'Día de Reyes',
        status: 'Partiendo la rosca',
        flowerTransition: false,
    },
    'san-valentin': {
        component: defineAsyncComponent(() => import('@/Components/MyComponents/SanValentinLoader.vue')),
        title: 'San Valentín',
        status: 'Endulzando la espera',
        flowerTransition: false,
    },
    // Se carga sólo si se usa: la portada de Día de Muertos no arrastra el
    // componente de Halloween en su bundle inicial.
    halloween: {
        component: defineAsyncComponent(() => import('@/Components/MyComponents/HalloweenLoader.vue')),
        title: 'Halloween',
        status: 'Invocando la magia',
        flowerTransition: false,
    },
};

const props = defineProps({
    /**
     * `default` (por defecto), `halloween`, `day-of-the-dead`, `buen-fin`,
     * `christmas`, `new-year`, `reyes-magos` o `san-valentin`.
     */
    theme: { type: String, default: 'default' },
});

const activeTheme = THEMES[props.theme] ?? THEMES.default;

const goHome = () => {
    const enter = () => router.visit('/inicio');

    if (activeTheme.snowTransition) {
        playSnowTransition(enter);
        return;
    }

    if (activeTheme.flowerTransition) {
        playCempasuchilTransition(enter);
        return;
    }

    enter();
};

onBeforeUnmount(() => {
    // El fondo oscuro lo pone Blade sólo en esta vista; se retira al salir.
    document.body.style.backgroundColor = '';
});
</script>

<template>
    <Head :title="activeTheme.title">
        <meta name="robots" content="noindex, follow" />
    </Head>

    <component
        :is="activeTheme.component"
        :duration="4000"
        :status="activeTheme.status"
        @finished="goHome"
    />
</template>
