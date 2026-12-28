<script setup>
import { onBeforeUnmount, onMounted, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';

/**
 * Latido de sesión.
 *
 * Mientras haya un usuario autenticado, envía una petición ligera cada
 * INTERVAL_MS para que Laravel renueve `last_activity` de la sesión (y la
 * cookie XSRF-TOKEN). Así la sesión no caduca por inactividad con la pestaña
 * abierta y no aparece el error 419 al guardar cambios. No muestra interfaz.
 */
const INTERVAL_MS = 5 * 60 * 1000; // 5 minutos

const page = usePage();
let timer = null;
let inFlight = false;

const isAuthenticated = () => Boolean(page.props.auth?.user);

const ping = async () => {
    if (! isAuthenticated() || inFlight) {
        return;
    }

    inFlight = true;

    try {
        await axios.get(route('session.keep-alive'));
    } catch {
        // Silencioso a propósito: si la red falla o la sesión se cerró en otra
        // pestaña, el latido no debe interrumpir ni mostrar errores.
    } finally {
        inFlight = false;
    }
};

const start = () => {
    if (timer !== null || ! isAuthenticated()) {
        return;
    }

    timer = window.setInterval(ping, INTERVAL_MS);
};

const stop = () => {
    if (timer !== null) {
        window.clearInterval(timer);
        timer = null;
    }
};

// Al volver a la pestaña o recuperar conexión se renueva de inmediato.
const onVisibilityChange = () => {
    if (document.visibilityState === 'visible') {
        ping();
    }
};

const onOnline = () => ping();

const stopWatch = watch(
    () => isAuthenticated(),
    (authenticated) => {
        if (authenticated) {
            start();
            ping();
        } else {
            stop();
        }
    },
    { immediate: true },
);

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange);
    window.addEventListener('online', onOnline);
});

onBeforeUnmount(() => {
    stopWatch();
    stop();
    document.removeEventListener('visibilitychange', onVisibilityChange);
    window.removeEventListener('online', onOnline);
});
</script>

<template>
    <span v-if="false" aria-hidden="true"></span>
</template>
