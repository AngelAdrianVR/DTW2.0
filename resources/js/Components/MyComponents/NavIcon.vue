<script setup>
/**
 * Iconos del menú lateral (escritorio y móvil).
 *
 * Cada módulo tiene su propio icono, sin repetir, para que la barra se lea de
 * un vistazo:
 *  · dashboard → tablero de widgets      (Dashboard)
 *  · crm       → apretón de manos        (CRM: relación con el cliente)
 *  · pms       → tablero kanban          (PMS: proyectos)
 *  · users     → personas                (Usuarios)
 *  · hostings  → servidores              (Hostings)
 *  · web       → plantilla de página     (Recursos Web)
 *  · events    → calendario              (Eventos)
 *  · settings  → controles deslizantes   (Configuraciones; el engrane queda
 *                                         reservado a "Ajustes de interfaz")
 *  · tpsp      → marca de la empresa     (logotipo, se conserva tal cual)
 *
 * Los trazos son de Lucide (https://lucide.dev, licencia ISC) con grosor 1.75:
 * se ven finos y modernos al tamaño de 24 px de la barra. El color lo hereda de
 * `currentColor`, así que los estados activo/hover los sigue marcando el menú.
 */
defineProps({
    name: { type: String, required: true },
});
</script>

<template>
    <svg
        v-if="name === 'tpsp'"
        xmlns="http://www.w3.org/2000/svg"
        width="20"
        height="22"
        viewBox="0 0 16 18"
        fill="currentColor"
        aria-hidden="true"
        style="width: 20px; height: 22px"
    >
        <path d="M10.728 10.2621C9.7486 7.23884 8.36383 5.12753 6.21435 2.68263C8.90193 4.24298 10.728 5.94849 11.4394 9.83631C11.8393 12.0218 12.5625 14.1849 13.4958 15.8403C12.1757 15.7125 11.0921 11.3862 10.728 10.2621Z" />
        <path d="M14.6569 16.4626C14.5139 16.3991 14.3387 16.3465 14.1345 16.3087C15.4545 16.3513 15.7526 16.9474 14.9435 17.6287C14.4642 18.0324 13.5356 18.1124 12.3035 17.8416C10.5151 17.4485 8.89698 16.0958 7.19372 13.6261C6.81049 13.0704 5.49046 11.5822 4.38334 11.5822C3.61688 11.5822 2.25415 11.497 1.82846 11.497C0.465917 11.4281 -0.598782 9.87889 0.380688 7.92015C1.10464 6.47238 1.50008 5.56644 1.87094 4.08782C2.18066 2.85296 1.62883 1.46312 0.380688 0H0.891549H1.20634C2.08346 1.06514 2.44628 1.81102 2.66226 3.662C2.66226 4.74215 2.33264 5.24898 1.20634 8.02838C0.784917 9.06833 0.95675 10.2812 1.82846 10.8154C2.09997 10.9818 3.15725 11.0722 4.38334 10.9818C5.60943 10.8915 8.30065 12.3537 11.1538 16.14C12.3495 17.1771 13.0402 17.4159 14.2622 17.3463C14.9378 17.2185 15.0698 16.7223 14.6569 16.4626Z" />
    </svg>

    <svg
        v-else
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="1.75"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
    >
        <!-- Dashboard: tablero de widgets -->
        <template v-if="name === 'dashboard'">
            <rect width="7" height="9" x="3" y="3" rx="1" />
            <rect width="7" height="5" x="14" y="3" rx="1" />
            <rect width="7" height="9" x="14" y="12" rx="1" />
            <rect width="7" height="5" x="3" y="16" rx="1" />
        </template>

        <!-- CRM: relación con el cliente -->
        <template v-else-if="name === 'crm'">
            <path d="M19.414 14.414C21 12.828 22 11.5 22 9.5a5.5 5.5 0 0 0-9.591-3.676.6.6 0 0 1-.818.001A5.5 5.5 0 0 0 2 9.5c0 2.3 1.5 4 3 5.5l5.535 5.362a2 2 0 0 0 2.879.052 2.12 2.12 0 0 0-.004-3 2.124 2.124 0 1 0 3-3 2.124 2.124 0 0 0 3.004 0 2 2 0 0 0 0-2.828l-1.881-1.882a2.41 2.41 0 0 0-3.409 0l-1.71 1.71a2 2 0 0 1-2.828 0 2 2 0 0 1 0-2.828l2.823-2.762" />
        </template>

        <!-- PMS: proyectos (tablero kanban) -->
        <template v-else-if="name === 'pms'">
            <rect width="18" height="18" x="3" y="3" rx="2" />
            <path d="M8 7v7" />
            <path d="M12 7v4" />
            <path d="M16 7v9" />
        </template>

        <!-- Usuarios: personas -->
        <template v-else-if="name === 'users'">
            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
            <path d="M16 3.128a4 4 0 0 1 0 7.744" />
            <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
            <circle cx="9" cy="7" r="4" />
        </template>

        <!-- Hostings: servidores -->
        <template v-else-if="name === 'hostings'">
            <rect width="20" height="8" x="2" y="2" rx="2" ry="2" />
            <rect width="20" height="8" x="2" y="14" rx="2" ry="2" />
            <line x1="6" x2="6.01" y1="6" y2="6" />
            <line x1="6" x2="6.01" y1="18" y2="18" />
        </template>

        <!-- Recursos Web: plantilla de página -->
        <template v-else-if="name === 'web'">
            <rect width="18" height="18" x="3" y="3" rx="2" />
            <path d="M3 9h18" />
            <path d="M9 21V9" />
        </template>

        <!-- Eventos: calendario -->
        <template v-else-if="name === 'events'">
            <path d="M8 2v3" />
            <path d="M16 2v3" />
            <rect x="3" y="3" width="18" height="18" rx="2" />
            <path d="M3 9h18" />
            <path d="M8 13h.01" />
            <path d="M12 13h.01" />
            <path d="M16 13h.01" />
            <path d="M8 17h.01" />
            <path d="M12 17h.01" />
            <path d="M16 17h.01" />
        </template>

        <!-- Configuraciones: controles deslizantes -->
        <template v-else-if="name === 'settings'">
            <path d="M14 17H5" />
            <path d="M19 7h-9" />
            <circle cx="17" cy="17" r="3" />
            <circle cx="7" cy="7" r="3" />
        </template>
    </svg>
</template>
