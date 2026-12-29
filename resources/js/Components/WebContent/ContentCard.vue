<script setup>
import { computed, ref } from 'vue';

// Menú de acciones de la tarjeta (PrimeVue)
import Button from 'primevue/button';
import Menu from 'primevue/menu';

/**
 * Tarjeta de un recurso web (portafolio, proyecto propio, logo o publicidad).
 *
 * Es deliberadamente compacta: portada, estado de publicación, vigencia,
 * cantidad de imágenes y como máximo dos líneas de descripción. Las acciones
 * (ver detalle, editar, eliminar) viven en el menú "⋮" de la esquina superior
 * derecha de la portada, en lugar de ocupar un pie con botones.
 *
 * Al pulsar la portada o la cantidad de imágenes se emite `view` y el padre
 * abre el visor con el carrusel completo y la descripción sin recortar.
 */
const props = defineProps({
    content: { type: Object, required: true },
});

const emit = defineEmits(['view', 'edit', 'delete']);

/* -------------------------------------------------------------------------
 * Menú de acciones ("⋮")
 * ---------------------------------------------------------------------- */
const menu = ref(null);

// Id único por tarjeta: el menú de PrimeVue se monta en <body> (appendTo).
const menuId = computed(() => `webcontent-card-menu-${props.content.id}`);

const toggleMenu = (event) => {
    menu.value?.toggle(event);
};

const menuItems = computed(() => [
    { label: 'Ver detalle', icon: 'pi pi-eye', command: () => emit('view', props.content) },
    { label: 'Editar', icon: 'pi pi-pencil', command: () => emit('edit', props.content) },
    { separator: true },
    { label: 'Eliminar', icon: 'pi pi-trash', command: () => emit('delete', props.content.id) },
]);

/* -------------------------------------------------------------------------
 * Medios
 * ---------------------------------------------------------------------- */
const media = computed(() => props.content.media || []);

/** Portada elegida en el back-office (colección `cover`). */
const cover = computed(() => media.value.find((item) => item.collection_name === 'cover') || null);

/** Imágenes de la galería: todo menos la portada. */
const gallery = computed(() => media.value.filter((item) => item.collection_name !== 'cover'));

/** Imágenes del carrusel: la portada manda y después la galería. */
const images = computed(() =>
    [...(cover.value ? [cover.value] : []), ...gallery.value].map((item) => item.original_url).filter(Boolean),
);

/** Miniatura: la portada manda y, si no hay, la primera imagen de la galería. */
const preview = computed(() => images.value[0] || null);

/** Total de imágenes que se pueden ver en el carrusel. */
const photoCount = computed(() => images.value.length);

/* -------------------------------------------------------------------------
 * Textos y estado
 * ---------------------------------------------------------------------- */
const isPublished = computed(() => props.content.is_published === true || props.content.is_published === 1);

const title = computed(
    () => (props.content.spanish_title || '').trim() || (props.content.english_title || '').trim() || 'Sin título',
);

/** Título en inglés, solo si aporta algo distinto al principal. */
const englishTitle = computed(() => {
    const value = (props.content.english_title || '').trim();

    return value && value !== title.value ? value : '';
});

const description = computed(
    () => (props.content.spanish_content || '').trim() || (props.content.english_content || '').trim(),
);

/** Dominio legible del enlace externo. */
const linkHost = computed(() => {
    if (!props.content.link_url) {
        return '';
    }

    try {
        return new URL(props.content.link_url).hostname.replace(/^www\./, '');
    } catch {
        return props.content.link_url;
    }
});

/** Fecha de expiración: marca si ya venció o si sigue vigente. */
const expires = computed(() => {
    if (!props.content.end_date) {
        return null;
    }

    const date = new Date(props.content.end_date);

    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return {
        label: date.toLocaleDateString('es-MX', { day: 'numeric', month: 'short', year: 'numeric' }),
        past: date.getTime() < Date.now(),
    };
});
</script>

<template>
    <article
        class="group relative flex flex-col overflow-hidden rounded-2xl border border-zinc-200/80 bg-white shadow-sm transition-all duration-300 hover:-translate-y-0.5 hover:border-dtw-primary/40 hover:shadow-[0_26px_50px_-30px_rgba(98,21,192,0.55)] dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-dtw-primary/40"
    >
        <!-- Portada (abre el visor con el carrusel) -->
        <div class="relative h-40 w-full overflow-hidden bg-zinc-100 dark:bg-zinc-950">
            <button
                type="button"
                class="block h-full w-full cursor-pointer"
                :aria-label="`Ver detalle de ${title}`"
                @click="emit('view', content)"
            >
                <img
                    v-if="preview"
                    :src="preview"
                    :alt="title"
                    loading="lazy"
                    class="h-full w-full object-cover transition-transform duration-500 group-hover:scale-[1.06]"
                />
                <span
                    v-else
                    class="flex h-full w-full items-center justify-center bg-gradient-to-br from-zinc-100 to-zinc-200 text-zinc-400 dark:from-zinc-900 dark:to-zinc-950 dark:text-zinc-700"
                >
                    <i class="pi pi-image text-3xl"></i>
                </span>
            </button>

            <div class="pointer-events-none absolute inset-0 bg-gradient-to-t from-zinc-950/75 via-zinc-950/5 to-transparent"></div>

            <!-- Estado de publicación (tono suave tipo Tag de PrimeVue) -->
            <span
                class="pointer-events-none absolute left-3 top-3 inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold backdrop-blur-md ring-1 ring-inset"
                :class="
                    isPublished
                        ? 'bg-emerald-50/95 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-950/70 dark:text-emerald-300 dark:ring-emerald-400/25'
                        : 'bg-amber-50/95 text-amber-700 ring-amber-600/20 dark:bg-amber-950/70 dark:text-amber-300 dark:ring-amber-400/25'
                "
            >
                <i class="pi text-[10px]" :class="isPublished ? 'pi-check-circle' : 'pi-eye-slash'"></i>
                {{ isPublished ? 'Publicado' : 'Borrador' }}
            </span>

            <!-- Menú de acciones (esquina superior derecha) -->
            <div class="absolute right-2.5 top-2.5">
                <Button
                    icon="pi pi-ellipsis-v"
                    text
                    rounded
                    aria-haspopup="true"
                    :aria-controls="menuId"
                    :aria-label="`Acciones de ${title}`"
                    class="!h-8 !w-8 !p-0 bg-white/90 text-zinc-700 shadow-sm backdrop-blur-md hover:bg-white hover:text-dtw-primary dark:bg-zinc-900/85 dark:text-zinc-200 dark:hover:bg-zinc-900 dark:hover:text-dtw-primary-soft"
                    @click.stop="toggleMenu"
                />
                <Menu ref="menu" :id="menuId" :model="menuItems" :popup="true" />
            </div>

            <!-- Vigencia: sólo se muestra si el contenido tiene fecha de expiración -->
            <span
                v-if="expires"
                class="pointer-events-none absolute bottom-3 left-3 inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[10px] font-semibold backdrop-blur-md ring-1 ring-inset"
                :class="
                    expires.past
                        ? 'bg-red-50/95 text-red-700 ring-red-600/20 dark:bg-red-950/70 dark:text-red-300 dark:ring-red-400/25'
                        : 'bg-amber-50/95 text-amber-700 ring-amber-600/20 dark:bg-amber-950/70 dark:text-amber-300 dark:ring-amber-400/25'
                "
            >
                <i class="pi pi-calendar-times text-[10px]"></i>
                {{ expires.past ? 'Expiró' : 'Expira' }} {{ expires.label }}
            </span>

            <!-- Cantidad de imágenes (esquina inferior derecha): abre el carrusel -->
            <button
                v-if="photoCount"
                type="button"
                class="absolute bottom-3 right-3 inline-flex items-center gap-1.5 rounded-full bg-zinc-950/70 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur-md transition-colors hover:bg-dtw-primary"
                :aria-label="`Ver las ${photoCount} imágenes de ${title}`"
                @click.stop="emit('view', content)"
            >
                <i class="pi pi-images text-[10px]"></i>
                {{ photoCount }}
            </button>
        </div>

        <!-- Información -->
        <div class="flex flex-col gap-1.5 p-4">
            <h4 class="line-clamp-2 text-[15px] font-bold leading-snug text-zinc-900 dark:text-zinc-100">{{ title }}</h4>
            <p v-if="englishTitle" class="line-clamp-1 text-xs text-zinc-500 dark:text-zinc-400">{{ englishTitle }}</p>

            <!-- Sólo dos líneas; si no hay descripción no se reserva espacio -->
            <p v-if="description" class="line-clamp-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                {{ description }}
            </p>

            <a
                v-if="content.link_url"
                :href="content.link_url"
                target="_blank"
                rel="noopener noreferrer"
                class="mt-0.5 inline-flex max-w-full items-center gap-1.5 text-xs font-semibold text-dtw-brand hover:text-dtw-primary dark:text-dtw-primary-soft"
            >
                <i class="pi pi-link text-[11px]"></i>
                <span class="truncate">{{ linkHost }}</span>
                <i class="pi pi-arrow-up-right text-[10px]"></i>
            </a>
        </div>
    </article>
</template>
