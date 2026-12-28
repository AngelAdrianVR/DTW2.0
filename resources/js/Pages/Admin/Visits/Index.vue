<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import VisitMetrics from '@/Components/VisitMetrics.vue';

// La vista completa vive en `VisitMetrics.vue` para poder reutilizarla desde
// la pestaña del dashboard. Esta página conserva la ruta /admin/visits
// (enlaces directos e historial) con su propio encabezado y márgenes.
defineProps({
    initial: { type: Object, required: true },
    filters: { type: Object, required: true },
});
</script>

<template>
    <AppLayout title="Métricas de Visitas">
        <div class="p-4 sm:p-6 lg:p-8">
            <div class="max-w-7xl mx-auto">
                <VisitMetrics :initial="initial" :filters="filters" />
            </div>
        </div>
    </AppLayout>
</template>
