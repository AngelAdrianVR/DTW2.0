<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ContentCard from '@/Components/WebContent/ContentCard.vue';

// Componentes de PrimeVue
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import FileUpload from 'primevue/fileupload';
import Dialog from 'primevue/dialog';
import Checkbox from 'primevue/checkbox';
import Calendar from 'primevue/calendar';
import ConfirmDialog from 'primevue/confirmdialog';
import Toast from 'primevue/toast';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from 'primevue/usetoast';

// Props que envía WebContentController@index
const props = defineProps({
    webcontents: { type: Object, default: () => ({}) },
    splashTheme: { type: String, default: 'default' },
    splashThemes: { type: Array, default: () => [] },
});

const page = usePage();
const confirm = useConfirm();
const toast = useToast();

/* -------------------------------------------------------------------------
 * Clases compartidas
 * ---------------------------------------------------------------------- */
// Botón principal: hereda el color primario y el color de texto configurados en
// los ajustes de la interfaz (--p-primary-color / --primary-text-color), igual
// que el resto de la aplicación. Se usa en todos los CTA y en los "Guardar".
const PRIMARY_BTN =
    '!rounded-2xl !border-0 !px-5 !py-3 !text-sm !font-bold !text-[var(--primary-text-color,#ffffff)] !shadow-md';
// Botón secundario (p. ej. "Cancelar"): sin fondo, como el del modal de tareas.
const SECONDARY_BTN = '!rounded-2xl !px-4 !py-2.5 !font-semibold';

// Apariencia de los Dialog de PrimeVue, basada en el modal de "Nueva tarea":
// tarjeta con esquinas muy redondeadas, encabezado con degradado suave y sin
// líneas que separen el encabezado, el contenido y el pie.
const dialogPt = {
    root: {
        // Nota: los colores van SIN `!`. En este proyecto las utilidades con
        // variante (`dark:*`, `sm:*`, `hover:*`) terminan fuera de la capa
        // `tailwind-utilities`, y una declaración `!important` sin capa pierde
        // contra una `!important` que sí está en la capa. Con `!bg-white` el
        // modal se quedaba blanco en modo oscuro aunque existiera
        // `dark:!bg-zinc-900`. Sin `!`, `dark:*` (sin capa) gana sobre
        // `bg-white` (capa) y el modal respeta el modo oscuro.
        class: '!overflow-hidden !rounded-[2rem] !border-0 bg-white shadow-2xl shadow-zinc-900/20 dark:bg-zinc-900 dark:shadow-black/50',
    },
    header: {
        class: '!border-0 !bg-gradient-to-br from-dtw-brand/10 via-white to-white !px-6 !pb-3 !pt-6 dark:from-dtw-brand/20 dark:via-zinc-900 dark:to-zinc-900 sm:!px-7',
    },
    content: {
        class: '!border-0 !bg-transparent !px-6 !py-5 !max-h-[calc(100dvh-13.5rem)] !overflow-y-auto sm:!px-7',
    },
    footer: {
        class: '!border-0 !bg-transparent !px-6 !pb-6 !pt-3 sm:!px-7',
    },
};

/* -------------------------------------------------------------------------
 * Notificaciones (flash de Laravel)
 * ---------------------------------------------------------------------- */
watch(() => page.props.flash.success, (newValue) => {
    if (newValue) {
        toast.add({ severity: 'success', summary: 'Éxito', detail: newValue, life: 3000 });
    }
});

watch(() => page.props.flash.error, (newValue) => {
    if (newValue) {
        toast.add({ severity: 'error', summary: 'Error', detail: newValue, life: 3000 });
    }
});

/* -------------------------------------------------------------------------
 * Secciones de contenido
 * ---------------------------------------------------------------------- */
const types = [
    {
        value: 'portfolio',
        label: 'Portafolio de Proyectos',
        short: 'Portafolio',
        icon: 'pi-briefcase',
        description: 'Casos y proyectos entregados a clientes.',
    },
    {
        value: 'own_projects',
        label: 'Proyectos Propios',
        short: 'Proyectos propios',
        icon: 'pi-lightbulb',
        description: 'Productos y experimentos creados por DTW.',
    },
    {
        value: 'client_logos',
        label: 'Logos de Clientes',
        short: 'Logos',
        icon: 'pi-building',
        description: 'Marcas que confían en nosotros.',
    },
    {
        value: 'advertising',
        label: 'Publicidad',
        short: 'Publicidad',
        icon: 'pi-megaphone',
        description: 'Banners y promociones vigentes.',
    },
];

const contentsByType = computed(() => props.webcontents || {});
const itemsOf = (type) => contentsByType.value[type] || [];

const counts = computed(() =>
    Object.fromEntries(types.map((type) => [type.value, itemsOf(type.value).length])),
);

const totalCount = computed(() => types.reduce((total, type) => total + counts.value[type.value], 0));

const publishedCount = computed(() =>
    types.reduce(
        (total, type) => total + itemsOf(type.value).filter((item) => item.is_published).length,
        0,
    ),
);

const draftCount = computed(() => totalCount.value - publishedCount.value);

// Nombre legible de la sección (se usa en los botones "Agregar en …").
const getSectionName = (key) => types.find((type) => type.value === key)?.label || key;

/* -------------------------------------------------------------------------
 * Filtros y búsqueda (sustituyen a las antiguas pestañas)
 * ---------------------------------------------------------------------- */
const activeFilter = ref('all');
const search = ref('');

const filterOptions = computed(() => [
    { value: 'all', label: 'Todo', icon: 'pi-th-large', count: totalCount.value },
    ...types.map((type) => ({
        value: type.value,
        label: type.short,
        icon: type.icon,
        count: counts.value[type.value],
    })),
]);

const matchesSearch = (content, term) => {
    if (!term) {
        return true;
    }

    return [
        content.spanish_title,
        content.english_title,
        content.spanish_content,
        content.english_content,
        content.link_url,
    ]
        .filter(Boolean)
        .some((value) => String(value).toLowerCase().includes(term));
};

// Secciones visibles: las del filtro activo, con sus elementos ya filtrados por
// la búsqueda. Con el filtro "Todo" se ocultan las secciones vacías.
const visibleGroups = computed(() => {
    const term = search.value.trim().toLowerCase();

    return types
        .filter((type) => activeFilter.value === 'all' || type.value === activeFilter.value)
        .map((type) => ({
            ...type,
            items: itemsOf(type.value).filter((content) => matchesSearch(content, term)),
        }))
        .filter((group) => activeFilter.value !== 'all' || group.items.length > 0);
});

const isSearching = computed(() => search.value.trim().length > 0);

/* -------------------------------------------------------------------------
 * Tarjetas visibles por sección (3 + "Ver más")
 * ---------------------------------------------------------------------- */
// Cada sección muestra sólo sus primeras tarjetas para no alargar la página.
const INITIAL_VISIBLE = 3;

// Secciones desplegadas manualmente con el botón "Ver más".
const expandedSections = ref([]);

const isSectionExpanded = (key) => expandedSections.value.includes(key);

const toggleSection = (key) => {
    expandedSections.value = isSectionExpanded(key)
        ? expandedSections.value.filter((item) => item !== key)
        : [...expandedSections.value, key];
};

/** Tarjetas que se pintan en la sección (3 como máximo mientras no se despliegue). */
const visibleItems = (group) =>
    isSectionExpanded(group.value) ? group.items : group.items.slice(0, INITIAL_VISIBLE);

/** Cuántas tarjetas quedan ocultas detrás de "Ver más". */
const hiddenCount = (group) => Math.max(group.items.length - INITIAL_VISIBLE, 0);

// Al cambiar de filtro o de búsqueda las secciones vuelven a su tamaño compacto.
watch([activeFilter, search], () => {
    expandedSections.value = [];
});

/* -------------------------------------------------------------------------
 * Portada de carga inicial (raíz `/`)
 * ---------------------------------------------------------------------- */
const splashThemeForm = useForm({ theme: props.splashTheme });
const isSplashModalVisible = ref(false);

const activeSplash = computed(
    () => props.splashThemes.find((option) => option.value === props.splashTheme) || null,
);

// Sólo se puede guardar cuando el admin elige una portada distinta a la activa.
const splashDirty = computed(() => splashThemeForm.theme !== props.splashTheme);

const openSplashModal = () => {
    splashThemeForm.theme = props.splashTheme;
    splashThemeForm.clearErrors();
    isSplashModalVisible.value = true;
};

const saveSplashTheme = () => {
    splashThemeForm.put(route('admin.webcontents.splashTheme'), {
        preserveScroll: true,
        onSuccess: () => {
            isSplashModalVisible.value = false;
        },
    });
};

/* -------------------------------------------------------------------------
 * Alta de contenido (modal)
 * ---------------------------------------------------------------------- */
const isCreateModalVisible = ref(false);
const fileUploadRef = ref(null); // Galería del alta
const coverUploadRef = ref(null); // Portada del alta
const coverPreview = ref(null); // Vista previa local de la portada
const pickedImages = ref([]); // Imágenes elegidas (sólo para listar sus nombres)

const form = useForm({
    type: 'portfolio',
    spanish_title: '',
    english_title: '',
    spanish_content: '',
    english_content: '',
    link_url: '',
    images: [],
    cover: null,
    is_published: true,
    end_date: null,
});

const openCreateModal = (type = null) => {
    form.clearErrors();

    if (type) {
        form.type = type;
    }

    isCreateModalVisible.value = true;
};

const submit = () => {
    form.images = fileUploadRef.value?.files || [];

    // Portada opcional: archivo único (null si el admin no eligió ninguna)
    form.cover = selectedCover(coverUploadRef.value);

    form.post(route('admin.webcontents.store'), {
        preserveScroll: true,
        onSuccess: () => {
            const { type } = form;

            isCreateModalVisible.value = false;
            form.reset();
            // Se conserva la sección elegida para poder capturar varios seguidos
            form.type = type;
            pickedImages.value = [];
            fileUploadRef.value?.clear();
            coverUploadRef.value?.clear();
            clearCoverPreview();
        },
    });
};

/* -------------------------------------------------------------------------
 * Edición de contenido (modal)
 * ---------------------------------------------------------------------- */
const isEditModalVisible = ref(false);
const editFileUploadRef = ref(null); // Galería nueva
const editCoverUploadRef = ref(null); // Portada nueva
const editCoverPreview = ref(null); // Vista previa local de la portada nueva

const editForm = useForm({
    id: null,
    spanish_title: '',
    english_title: '',
    spanish_content: '',
    english_content: '',
    link_url: '',
    is_published: true,
    end_date: null,
    media: [], // Imágenes existentes
    new_images: [], // Imágenes por subir
    cover: null, // Portada nueva (una sola)
    remove_cover: false, // Quitar la portada actual
    cover_url: null, // Portada actual guardada
    _method: 'put', // "Engaña" al método POST (multipart)
});

const editContent = (content) => {
    editForm.id = content.id;
    editForm.spanish_title = content.spanish_title;
    editForm.english_title = content.english_title;
    editForm.spanish_content = content.spanish_content;
    editForm.english_content = content.english_content;
    editForm.link_url = content.link_url;
    editForm.is_published = content.is_published;
    editForm.end_date = content.end_date ? new Date(content.end_date) : null;
    editForm.media = content.media;
    // Portada: estado limpio en cada apertura del modal
    editForm.cover = null;
    editForm.remove_cover = false;
    editForm.cover_url = content.cover_url || null;
    editForm.clearErrors();
    clearEditCoverPreview();
    editCoverUploadRef.value?.clear();
    isEditModalVisible.value = true;
};

const updateContent = () => {
    // Asignar los nuevos archivos antes de enviar
    editForm.new_images = editFileUploadRef.value?.files || [];

    // Portada: sólo el archivo nuevo (o null para no tocarla)
    editForm.cover = selectedCover(editCoverUploadRef.value);

    // Se usa POST porque PUT no soporta multipart/form-data de forma nativa
    editForm.post(route('admin.webcontents.update', editForm.id), {
        preserveScroll: true,
        onSuccess: () => {
            isEditModalVisible.value = false;
            editForm.reset();
            editFileUploadRef.value?.clear();
            clearEditCoverPreview();
        },
    });
};

/* -------------------------------------------------------------------------
 * Visor de detalle (carrusel de imágenes + descripción completa)
 * ---------------------------------------------------------------------- */
const isViewerVisible = ref(false);
const viewerContent = ref(null);
const viewerIndex = ref(0);

/** Imágenes del carrusel: la portada primero y después la galería. */
const viewerImages = computed(() => {
    const media = viewerContent.value?.media || [];
    const coverItem = media.find((item) => item.collection_name === 'cover');
    const galleryItems = media.filter((item) => item.collection_name !== 'cover');

    return [...(coverItem ? [coverItem] : []), ...galleryItems].map((item) => item.original_url).filter(Boolean);
});

const viewerImage = computed(() => viewerImages.value[viewerIndex.value] || null);
const viewerTotal = computed(() => viewerImages.value.length);

const viewerTitle = computed(
    () =>
        (viewerContent.value?.spanish_title || '').trim() ||
        (viewerContent.value?.english_title || '').trim() ||
        'Sin título',
);

/** Título en inglés, sólo si aporta algo distinto al principal. */
const viewerEnglishTitle = computed(() => {
    const value = (viewerContent.value?.english_title || '').trim();

    return value && value !== viewerTitle.value ? value : '';
});

const viewerDescription = computed(
    () => (viewerContent.value?.spanish_content || '').trim() || (viewerContent.value?.english_content || '').trim(),
);

const viewerIsPublished = computed(
    () => viewerContent.value?.is_published === true || viewerContent.value?.is_published === 1,
);

/** Enlace externo del contenido (url + dominio legible). */
const viewerLink = computed(() => {
    const url = viewerContent.value?.link_url;

    if (!url) {
        return null;
    }

    try {
        return { url, host: new URL(url).hostname.replace(/^www\./, '') };
    } catch {
        return { url, host: url };
    }
});

const openViewer = (content) => {
    viewerContent.value = content;
    viewerIndex.value = 0;
    isViewerVisible.value = true;
};

const goToImage = (index) => {
    if (!viewerTotal.value) {
        return;
    }

    // Se recorre en bucle para que las flechas nunca se deshabiliten.
    viewerIndex.value = (index + viewerTotal.value) % viewerTotal.value;
};

const nextImage = () => goToImage(viewerIndex.value + 1);
const prevImage = () => goToImage(viewerIndex.value - 1);

/* -------------------------------------------------------------------------
 * Portada de proyecto
 * Sólo portafolio y proyectos propios usan portada; los logos y la
 * publicidad siguen funcionando únicamente con su galería.
 * ---------------------------------------------------------------------- */
const canHaveCover = computed(() => ['portfolio', 'own_projects'].includes(form.type));

/** Imágenes de la galería: todo menos la portada. */
const galleryOf = (content) =>
    (content.media || []).filter((media) => media.collection_name !== 'cover');

/** Crea la vista previa local del archivo elegido y libera la anterior. */
function setPreview(target, file) {
    const current = target === 'edit' ? editCoverPreview : coverPreview;

    if (current.value) {
        URL.revokeObjectURL(current.value);
    }

    current.value = file ? URL.createObjectURL(file) : null;
}

/**
 * El FileUpload de PrimeVue acumula los archivos elegidos (aunque sea de uno en
 * uno), así que la portada válida es siempre la última que seleccionó el admin.
 */
function selectedCover(uploadRef) {
    const files = uploadRef?.files || [];

    return files.length ? files[files.length - 1] : null;
}

function clearCoverPreview() {
    setPreview('create', null);
}

function clearEditCoverPreview() {
    setPreview('edit', null);
}

function onCoverSelect(event, target = 'create') {
    const files = event?.files || [];

    setPreview(target, files.length ? files[files.length - 1] : null);
}

/** Lista de imágenes elegidas en el alta (sólo para mostrar sus nombres). */
function onImagesSelect(event) {
    pickedImages.value = event?.files || [];
}

onBeforeUnmount(() => {
    clearCoverPreview();
    clearEditCoverPreview();
});

/* -------------------------------------------------------------------------
 * Eliminar contenido e imágenes (con confirmación)
 * ---------------------------------------------------------------------- */
const confirmClasses = {
    // Los colores van sin `!` para que la variante `dark:*` (que se emite fuera
    // de la capa `tailwind-utilities`) pueda sobrescribirlos en modo oscuro.
    rejectClass: 'p-button-text text-zinc-600 dark:text-zinc-300 !rounded-xl !px-4 !py-2 hover:!bg-zinc-100 dark:hover:!bg-zinc-800',
    acceptClass: '!bg-red-600 hover:!bg-red-700 !border-0 !rounded-xl !px-4 !py-2 !text-white',
    rejectLabel: 'Cancelar',
    acceptLabel: 'Sí, eliminar',
};

const deleteContent = (id) => {
    confirm.require({
        message: '¿Quieres eliminar este elemento? Esta acción no se puede deshacer.',
        header: 'Eliminar contenido',
        icon: 'pi pi-exclamation-triangle',
        ...confirmClasses,
        accept: () => {
            useForm({}).delete(route('admin.webcontents.destroy', id), {
                preserveScroll: true,
            });
        },
    });
};

const confirmDeleteImage = (mediaId) => {
    confirm.require({
        message: '¿Quieres eliminar esta imagen de la galería?',
        header: 'Eliminar imagen',
        icon: 'pi pi-exclamation-triangle',
        ...confirmClasses,
        accept: () => {
            useForm({}).delete(route('admin.media.destroy', mediaId), {
                preserveScroll: true,
                onSuccess: () => {
                    // Se quita también de la lista local del modal
                    editForm.media = editForm.media.filter((img) => img.id !== mediaId);
                },
            });
        },
    });
};
</script>

<template>
    <AppLayout title="Recursos Web">
        <div class="p-4 sm:p-6 lg:p-8">
            <div class="max-w-7xl mx-auto">
                <Toast />
                <ConfirmDialog />

                <!-- ===================== Encabezado ===================== -->
                <header
                    class="relative mb-6 overflow-hidden rounded-3xl border border-zinc-200/70 bg-white p-5 shadow-sm dark:border-zinc-800 dark:bg-zinc-900 sm:p-7"
                >
                    <span class="pointer-events-none absolute -right-24 -top-28 h-64 w-64 rounded-full bg-dtw-primary/15 blur-3xl"></span>
                    <span class="pointer-events-none absolute -bottom-32 -left-20 h-60 w-60 rounded-full bg-dtw-cyan/10 blur-3xl"></span>

                    <div class="relative flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between">
                        <div class="flex items-start gap-4">
                            <span
                                class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-dtw-brand to-dtw-primary text-white shadow-[0_18px_34px_-18px_rgba(124,58,237,0.95)]"
                            >
                                <i class="pi pi-images text-xl"></i>
                            </span>
                            <div>
                                <h1 class="text-2xl font-bold text-zinc-900 dark:text-zinc-100 sm:text-3xl">Recursos Web</h1>
                                <p class="mt-1 max-w-2xl text-sm leading-relaxed text-zinc-500 dark:text-zinc-400">
                                    Administra el portafolio, los proyectos propios, los logos de clientes y la publicidad que se
                                    muestran en la landing.
                                </p>
                            </div>
                        </div>

                        <Button
                            label="Agregar nuevo contenido"
                            icon="pi pi-plus"
                            :class="PRIMARY_BTN"
                            class="w-full shrink-0 sm:w-auto"
                            @click="openCreateModal()"
                        />
                    </div>

                    <!-- Resumen rápido -->
                    <div
                        class="relative mt-6 grid grid-cols-2 gap-3 border-t border-zinc-100 pt-5 dark:border-zinc-800 lg:grid-cols-4"
                    >
                        <div class="rounded-2xl bg-zinc-50 px-4 py-3 dark:bg-zinc-950/60">
                            <p class="text-[11px] font-semibold uppercase tracking-widest text-zinc-400">Contenido</p>
                            <p class="mt-1 text-2xl font-bold text-zinc-900 dark:text-zinc-100">{{ totalCount }}</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">elementos en total</p>
                        </div>

                        <div class="rounded-2xl bg-zinc-50 px-4 py-3 dark:bg-zinc-950/60">
                            <p class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-widest text-zinc-400">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> Publicados
                            </p>
                            <p class="mt-1 text-2xl font-bold text-zinc-900 dark:text-zinc-100">{{ publishedCount }}</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">visibles en la landing</p>
                        </div>

                        <div class="rounded-2xl bg-zinc-50 px-4 py-3 dark:bg-zinc-950/60">
                            <p class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-widest text-zinc-400">
                                <span class="h-1.5 w-1.5 rounded-full bg-amber-400"></span> Borradores
                            </p>
                            <p class="mt-1 text-2xl font-bold text-zinc-900 dark:text-zinc-100">{{ draftCount }}</p>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">pendientes de publicar</p>
                        </div>

                        <!-- Portada activa: miniatura de la portada + acceso directo para cambiarla -->
                        <button
                            type="button"
                            class="group col-span-2 flex items-center gap-3 rounded-2xl bg-gradient-to-br from-dtw-brand/10 to-dtw-cyan/10 p-3 text-left ring-1 ring-inset ring-dtw-primary/20 transition-all hover:ring-dtw-primary/50 lg:col-span-1"
                            @click="openSplashModal"
                        >
                            <span
                                class="relative h-14 w-20 shrink-0 overflow-hidden rounded-xl bg-zinc-100 ring-1 ring-inset ring-zinc-900/10 dark:bg-zinc-950 dark:ring-white/10"
                            >
                                <img
                                    v-if="activeSplash?.preview"
                                    :src="activeSplash.preview"
                                    :alt="activeSplash.label"
                                    class="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                                />
                                <span
                                    v-else
                                    class="flex h-full w-full items-center justify-center bg-[radial-gradient(circle_at_50%_120%,#3d2b05_0%,#0c0710_70%)] text-amber-200/70"
                                >
                                    <i class="pi pi-image text-base"></i>
                                </span>
                            </span>

                            <span class="min-w-0 flex-1">
                                <span
                                    class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-widest text-dtw-primary"
                                >
                                    <i class="pi pi-desktop text-[10px]"></i> Portada activa
                                </span>
                                <span class="mt-0.5 block truncate text-sm font-bold text-zinc-900 dark:text-zinc-100">
                                    {{ activeSplash?.label || splashTheme }}
                                </span>
                                <span
                                    class="block text-xs font-semibold text-dtw-brand group-hover:text-dtw-primary dark:text-dtw-primary-soft"
                                >
                                    Cambiar portada →
                                </span>
                            </span>
                        </button>
                    </div>
                </header>

                <!-- ===================== Filtros y búsqueda ===================== -->
                <div class="mb-5 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="option in filterOptions"
                            :key="option.value"
                            type="button"
                            class="inline-flex items-center gap-2 rounded-xl border px-3 py-2 text-sm font-semibold transition-all"
                            :class="
                                activeFilter === option.value
                                    ? 'border-transparent bg-gradient-to-r from-dtw-brand to-dtw-primary text-white shadow-[0_14px_30px_-16px_rgba(124,58,237,0.95)]'
                                    : 'border-zinc-200 bg-white text-zinc-600 hover:border-dtw-primary/40 hover:text-dtw-brand dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400 dark:hover:text-dtw-primary-soft'
                            "
                            @click="activeFilter = option.value"
                        >
                            <i :class="['pi', option.icon, 'text-xs']"></i>
                            {{ option.label }}
                            <span
                                class="rounded-md px-1.5 py-0.5 text-[11px] font-bold"
                                :class="
                                    activeFilter === option.value
                                        ? 'bg-white/20 text-white'
                                        : 'bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400'
                                "
                            >
                                {{ option.count }}
                            </span>
                        </button>
                    </div>

                    <IconField class="w-full lg:w-72">
                        <InputIcon class="pi pi-search" />
                        <InputText v-model="search" placeholder="Buscar por título, texto o enlace…" class="w-full" />
                    </IconField>
                </div>

                <!-- ===================== Contenido por sección ===================== -->
                <div v-if="visibleGroups.length" class="space-y-8">
                    <section v-for="group in visibleGroups" :key="group.value">
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-center gap-3">
                                <span
                                    class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-dtw-brand/10 to-dtw-cyan/10 text-dtw-brand ring-1 ring-inset ring-dtw-primary/15 dark:text-dtw-primary-soft"
                                >
                                    <i :class="['pi', group.icon]"></i>
                                </span>
                                <div>
                                    <h3 class="text-base font-bold text-zinc-900 dark:text-zinc-100">{{ group.label }}</h3>
                                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ group.description }} · {{ group.items.length }}
                                        {{ group.items.length === 1 ? 'elemento' : 'elementos' }}
                                    </p>
                                </div>
                            </div>

                            <Button
                                v-if="activeFilter !== 'all'"
                                label="Agregar en esta sección"
                                icon="pi pi-plus"
                                text
                                class="!rounded-2xl !px-4 !py-2.5 !font-semibold"
                                @click="openCreateModal(group.value)"
                            />
                        </div>

                        <div v-if="group.items.length">
                            <div class="grid grid-cols-1 items-start gap-5 sm:grid-cols-2 xl:grid-cols-3">
                                <ContentCard
                                    v-for="content in visibleItems(group)"
                                    :key="content.id"
                                    :content="content"
                                    @view="openViewer"
                                    @edit="editContent"
                                    @delete="deleteContent"
                                />
                            </div>

                            <!-- Sólo se pintan 3 tarjetas por sección; el resto se despliega aquí -->
                            <div v-if="hiddenCount(group)" class="mt-5 flex justify-center">
                                <Button
                                    :label="isSectionExpanded(group.value) ? 'Ver menos' : `Ver más (${hiddenCount(group)})`"
                                    :icon="isSectionExpanded(group.value) ? 'pi pi-chevron-up' : 'pi pi-chevron-down'"
                                    icon-pos="right"
                                    text
                                    severity="secondary"
                                    :class="SECONDARY_BTN"
                                    @click="toggleSection(group.value)"
                                />
                            </div>
                        </div>

                        <!-- Sección vacía: sólo aparece cuando hay un filtro activo -->
                        <div
                            v-else
                            class="flex flex-col items-center justify-center gap-2 rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center dark:border-zinc-700 dark:bg-zinc-900"
                        >
                            <i class="pi pi-inbox text-3xl text-zinc-300 dark:text-zinc-700"></i>
                            <p class="text-sm font-semibold text-zinc-700 dark:text-zinc-300">
                                {{ isSearching ? 'Sin coincidencias' : 'Esta sección aún no tiene contenido' }}
                            </p>
                            <p class="max-w-md text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                                {{
                                    isSearching
                                        ? `Ningún elemento de la sección ${group.label} coincide con tu búsqueda.`
                                        : `Agrega el primer elemento de ${group.label} para que se muestre en la landing.`
                                }}
                            </p>
                            <Button
                                v-if="!isSearching"
                                label="Agregar contenido"
                                icon="pi pi-plus"
                                :class="PRIMARY_BTN"
                                class="mt-2"
                                @click="openCreateModal(group.value)"
                            />
                        </div>
                    </section>
                </div>

                <!-- Sin contenido o sin resultados de búsqueda -->
                <div
                    v-else
                    class="flex flex-col items-center justify-center gap-2 rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-16 text-center dark:border-zinc-700 dark:bg-zinc-900"
                >
                    <span
                        class="flex h-14 w-14 items-center justify-center rounded-2xl bg-gradient-to-br from-dtw-brand/10 to-dtw-cyan/10 text-dtw-primary"
                    >
                        <i :class="['pi', isSearching ? 'pi-search' : 'pi-inbox', 'text-2xl']"></i>
                    </span>
                    <h3 class="mt-2 text-base font-bold text-zinc-800 dark:text-zinc-100">
                        {{ isSearching ? 'Sin resultados' : 'Aún no hay contenido' }}
                    </h3>
                    <p class="max-w-md text-sm leading-relaxed text-zinc-500 dark:text-zinc-400">
                        {{
                            isSearching
                                ? `No encontramos contenido que coincida con "${search.trim()}".`
                                : 'Agrega tu primer proyecto, logo o banner publicitario para que se muestre en la landing.'
                        }}
                    </p>
                    <Button
                        v-if="!isSearching"
                        label="Agregar nuevo contenido"
                        icon="pi pi-plus"
                        :class="PRIMARY_BTN"
                        class="mt-3"
                        @click="openCreateModal()"
                    />
                    <Button
                        v-else
                        label="Limpiar búsqueda"
                        icon="pi pi-times"
                        text
                        severity="secondary"
                        class="mt-3"
                        :class="SECONDARY_BTN"
                        @click="search = ''"
                    />
                </div>

                <!-- ===================== Modal: ver detalle (carrusel + descripción) ===================== -->
                <Dialog
                    v-model:visible="isViewerVisible"
                    :modal="true"
                    :draggable="false"
                    :style="{ width: '68rem' }"
                    :breakpoints="{ '1200px': '92vw', '641px': '96vw' }"
                    :pt="dialogPt"
                >
                    <template #header>
                        <div class="flex min-w-0 items-center gap-3">
                            <span
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-dtw-brand to-dtw-primary text-white"
                            >
                                <i class="pi pi-images"></i>
                            </span>
                            <div class="min-w-0">
                                <h3 class="truncate text-base font-bold text-zinc-900 dark:text-zinc-100">
                                    {{ viewerTitle }}
                                </h3>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ viewerTotal }} {{ viewerTotal === 1 ? 'imagen' : 'imágenes' }} en la publicación
                                </p>
                            </div>
                        </div>
                    </template>

                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_19rem]">
                        <!-- Carrusel -->
                        <div class="flex min-w-0 flex-col gap-3">
                            <div
                                class="relative overflow-hidden rounded-2xl bg-zinc-950 outline-none focus-visible:ring-2 focus-visible:ring-dtw-primary"
                                tabindex="0"
                                @keydown.left.prevent="prevImage"
                                @keydown.right.prevent="nextImage"
                            >
                                <div class="flex h-60 w-full items-center justify-center sm:h-80 lg:h-[21rem]">
                                    <img
                                        v-if="viewerImage"
                                        :src="viewerImage"
                                        :alt="viewerTitle"
                                        class="max-h-full max-w-full object-contain"
                                    />
                                    <i v-else class="pi pi-image text-3xl text-zinc-600"></i>
                                </div>

                                <span
                                    v-if="viewerTotal"
                                    class="pointer-events-none absolute left-3 top-3 rounded-full bg-zinc-950/70 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur-md"
                                >
                                    {{ viewerIndex + 1 }} / {{ viewerTotal }}
                                </span>

                                <template v-if="viewerTotal > 1">
                                    <button
                                        type="button"
                                        aria-label="Imagen anterior"
                                        class="absolute left-2 top-1/2 inline-flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-full bg-zinc-950/60 text-white backdrop-blur-md transition-colors hover:bg-dtw-primary"
                                        @click="prevImage"
                                    >
                                        <i class="pi pi-chevron-left"></i>
                                    </button>
                                    <button
                                        type="button"
                                        aria-label="Imagen siguiente"
                                        class="absolute right-2 top-1/2 inline-flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-full bg-zinc-950/60 text-white backdrop-blur-md transition-colors hover:bg-dtw-primary"
                                        @click="nextImage"
                                    >
                                        <i class="pi pi-chevron-right"></i>
                                    </button>
                                </template>
                            </div>

                            <!-- Miniaturas -->
                            <div v-if="viewerTotal > 1" class="flex gap-2 overflow-x-auto pb-1">
                                <button
                                    v-for="(image, index) in viewerImages"
                                    :key="index"
                                    type="button"
                                    class="relative h-16 w-20 shrink-0 overflow-hidden rounded-xl ring-2 ring-inset transition-all"
                                    :class="
                                        index === viewerIndex
                                            ? 'ring-dtw-primary'
                                            : 'ring-transparent opacity-60 hover:opacity-100'
                                    "
                                    @click="goToImage(index)"
                                >
                                    <img
                                        :src="image"
                                        :alt="`Imagen ${index + 1}`"
                                        loading="lazy"
                                        class="h-full w-full object-cover"
                                    />
                                </button>
                            </div>
                        </div>

                        <!-- Detalle: estado, títulos, descripción completa y enlace -->
                        <div class="flex min-w-0 flex-col gap-3">
                            <span
                                class="inline-flex w-fit items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-inset"
                                :class="
                                    viewerIsPublished
                                        ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-950/50 dark:text-emerald-300 dark:ring-emerald-400/25'
                                        : 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-950/50 dark:text-amber-300 dark:ring-amber-400/25'
                                "
                            >
                                <i class="pi text-[10px]" :class="viewerIsPublished ? 'pi-check-circle' : 'pi-eye-slash'"></i>
                                {{ viewerIsPublished ? 'Publicado' : 'Borrador' }}
                            </span>

                            <div>
                                <h4 class="text-lg font-bold leading-snug text-zinc-900 dark:text-zinc-100">
                                    {{ viewerTitle }}
                                </h4>
                                <p v-if="viewerEnglishTitle" class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ viewerEnglishTitle }}
                                </p>
                            </div>

                            <p
                                v-if="viewerDescription"
                                class="whitespace-pre-line text-sm leading-relaxed text-zinc-600 dark:text-zinc-400"
                            >
                                {{ viewerDescription }}
                            </p>
                            <p v-else class="text-sm italic text-zinc-400 dark:text-zinc-600">Sin descripción.</p>

                            <a
                                v-if="viewerLink"
                                :href="viewerLink.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex max-w-full items-center gap-1.5 rounded-xl bg-zinc-50 px-3 py-2 text-xs font-semibold text-dtw-brand ring-1 ring-inset ring-zinc-200 transition-colors hover:ring-dtw-primary/40 dark:bg-zinc-950/60 dark:text-dtw-primary-soft dark:ring-zinc-800"
                            >
                                <i class="pi pi-link text-[11px]"></i>
                                <span class="truncate">{{ viewerLink.host }}</span>
                                <i class="pi pi-arrow-up-right text-[10px]"></i>
                            </a>
                        </div>
                    </div>

                    <template #footer>
                        <Button
                            label="Cerrar"
                            text
                            severity="secondary"
                            :class="SECONDARY_BTN"
                            @click="isViewerVisible = false"
                        />
                        <Button
                            label="Editar contenido"
                            icon="pi pi-pencil"
                            :class="PRIMARY_BTN"
                            @click="isViewerVisible = false; editContent(viewerContent)"
                        />
                    </template>
                </Dialog>

                <!-- ===================== Modal: elegir portada de carga ===================== -->
                <Dialog
                    v-model:visible="isSplashModalVisible"
                    :modal="true"
                    :draggable="false"
                    :style="{ width: '66rem' }"
                    :breakpoints="{ '1100px': '90vw', '641px': '96vw' }"
                    :pt="dialogPt"
                >
                    <template #header>
                        <div class="flex items-center gap-3">
                            <span
                                class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-dtw-brand to-dtw-primary text-white"
                            >
                                <i class="pi pi-palette"></i>
                            </span>
                            <div>
                                <h3 class="text-base font-bold text-zinc-900 dark:text-zinc-100">Elegir portada de carga</h3>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                    Selecciona la pantalla que verán los visitantes al entrar a la raíz del sitio y guarda el cambio.
                                </p>
                            </div>
                        </div>
                    </template>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <button
                            v-for="option in splashThemes"
                            :key="option.value"
                            type="button"
                            class="group flex flex-col overflow-hidden rounded-2xl border-2 text-left transition-all duration-200"
                            :class="
                                splashThemeForm.theme === option.value
                                    ? 'border-dtw-primary shadow-[0_22px_45px_-28px_rgba(124,58,237,0.95)]'
                                    : 'border-zinc-200 hover:border-dtw-primary/40 dark:border-zinc-800'
                            "
                            @click="splashThemeForm.theme = option.value"
                        >
                            <span class="relative block h-32 w-full overflow-hidden bg-zinc-100 dark:bg-zinc-950">
                                <img
                                    v-if="option.preview"
                                    :src="option.preview"
                                    :alt="option.label"
                                    class="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                                />
                                <span
                                    v-else
                                    class="flex h-full w-full items-center justify-center bg-[radial-gradient(circle_at_50%_120%,#3d2b05_0%,#0c0710_70%)] text-amber-200/70"
                                >
                                    <i class="pi pi-image text-2xl"></i>
                                </span>
                                <span
                                    v-if="option.value === splashTheme"
                                    class="absolute left-2 top-2 rounded-full bg-zinc-950/65 px-2 py-0.5 text-[10px] font-semibold text-white backdrop-blur-md"
                                >
                                    Activa ahora
                                </span>
                                <span
                                    v-if="splashThemeForm.theme === option.value"
                                    class="absolute right-2 top-2 flex h-6 w-6 items-center justify-center rounded-full bg-dtw-primary text-white shadow-md"
                                >
                                    <i class="pi pi-check text-[11px]"></i>
                                </span>
                            </span>
                            <span class="flex flex-1 flex-col gap-1 p-3">
                                <span class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">{{ option.label }}</span>
                                <span class="text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">{{ option.description }}</span>
                            </span>
                        </button>
                    </div>

                    <small v-if="splashThemeForm.errors.theme" class="p-error mt-3 block">
                        {{ splashThemeForm.errors.theme }}
                    </small>

                    <template #footer>
                        <Button
                            label="Cancelar"
                            text
                            severity="secondary"
                            :class="SECONDARY_BTN"
                            @click="isSplashModalVisible = false"
                        />
                        <Button
                            :label="splashDirty ? 'Guardar portada' : 'Portada guardada'"
                            icon="pi pi-check"
                            :disabled="!splashDirty"
                            :loading="splashThemeForm.processing"
                            :class="PRIMARY_BTN"
                            @click="saveSplashTheme"
                        />
                    </template>
                </Dialog>

                <!-- ===================== Modal: agregar contenido ===================== -->
                <Dialog
                    v-model:visible="isCreateModalVisible"
                    :modal="true"
                    :draggable="false"
                    :style="{ width: '56rem' }"
                    :breakpoints="{ '1024px': '90vw', '641px': '96vw' }"
                    :pt="dialogPt"
                >
                    <template #header>
                        <div class="flex items-center gap-3">
                            <span
                                class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-dtw-brand to-dtw-primary text-white"
                            >
                                <i class="pi pi-plus"></i>
                            </span>
                            <div>
                                <h3 class="text-base font-bold text-zinc-900 dark:text-zinc-100">Agregar nuevo contenido</h3>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                    Se guardará en
                                    <span class="font-semibold text-dtw-brand dark:text-dtw-primary-soft">{{ getSectionName(form.type) }}</span>
                                </p>
                            </div>
                        </div>
                    </template>

                    <form class="p-fluid flex flex-col gap-6" @submit.prevent="submit">
                        <!-- Sección -->
                        <div>
                            <p class="mb-1 text-sm font-semibold text-zinc-700 dark:text-zinc-200">¿Dónde se mostrará?</p>
                            <p class="mb-3 text-xs text-zinc-500 dark:text-zinc-400">
                                Elige la sección del sitio donde aparecerá este contenido.
                            </p>

                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <button
                                    v-for="option in types"
                                    :key="option.value"
                                    type="button"
                                    class="flex items-start gap-3 rounded-2xl border-2 p-3 text-left transition-all duration-200"
                                    :class="
                                        form.type === option.value
                                            ? 'border-dtw-primary bg-dtw-primary/5 shadow-[0_16px_34px_-24px_rgba(124,58,237,0.95)] dark:bg-dtw-primary/10'
                                            : 'border-zinc-200 hover:border-dtw-primary/40 dark:border-zinc-800'
                                    "
                                    @click="form.type = option.value"
                                >
                                    <span
                                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl transition-colors"
                                        :class="
                                            form.type === option.value
                                                ? 'bg-gradient-to-br from-dtw-brand to-dtw-primary text-white'
                                                : 'bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400'
                                        "
                                    >
                                        <i :class="['pi', option.icon, 'text-sm']"></i>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-semibold text-zinc-800 dark:text-zinc-100">{{ option.label }}</span>
                                        <span class="mt-0.5 block text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">{{ option.description }}</span>
                                    </span>
                                    <i v-if="form.type === option.value" class="pi pi-check-circle mt-0.5 text-dtw-primary"></i>
                                </button>
                            </div>
                            <small v-if="form.errors.type" class="p-error mt-2 block">{{ form.errors.type }}</small>
                        </div>

                        <!-- Títulos -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="spanish_title" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Título en español <span class="font-normal text-zinc-400">(opcional)</span>
                                </label>
                                <InputText id="spanish_title" v-model="form.spanish_title" class="w-full" placeholder="Ej. Rediseño de tienda en línea" />
                                <small v-if="form.errors.spanish_title" class="p-error">{{ form.errors.spanish_title }}</small>
                            </div>
                            <div>
                                <label for="english_title" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Título en inglés <span class="font-normal text-zinc-400">(opcional)</span>
                                </label>
                                <InputText id="english_title" v-model="form.english_title" class="w-full" placeholder="Ej. Online store redesign" />
                                <small v-if="form.errors.english_title" class="p-error">{{ form.errors.english_title }}</small>
                            </div>
                        </div>

                        <!-- Descripciones -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="spanish_content" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Descripción en español <span class="font-normal text-zinc-400">(opcional)</span>
                                </label>
                                <Textarea id="spanish_content" v-model="form.spanish_content" rows="4" class="w-full" placeholder="Describe el proyecto o la promoción…" />
                                <small v-if="form.errors.spanish_content" class="p-error">{{ form.errors.spanish_content }}</small>
                            </div>
                            <div>
                                <label for="english_content" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Descripción en inglés <span class="font-normal text-zinc-400">(opcional)</span>
                                </label>
                                <Textarea id="english_content" v-model="form.english_content" rows="4" class="w-full" placeholder="Describe the project or promotion…" />
                                <small v-if="form.errors.english_content" class="p-error">{{ form.errors.english_content }}</small>
                            </div>
                        </div>

                        <!-- Enlace y vigencia -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="link_url" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Enlace <span class="font-normal text-zinc-400">(opcional)</span>
                                </label>
                                <InputText id="link_url" type="url" v-model="form.link_url" class="w-full" placeholder="https://…" />
                                <small class="mt-1 block text-xs text-zinc-500 dark:text-zinc-400">Se abre en una pestaña nueva.</small>
                                <small v-if="form.errors.link_url" class="p-error">{{ form.errors.link_url }}</small>
                            </div>
                            <div>
                                <label for="end_date" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Fecha de finalización <span class="font-normal text-zinc-400">(opcional)</span>
                                </label>
                                <Calendar id="end_date" v-model="form.end_date" dateFormat="yy-mm-dd" class="w-full" showIcon />
                                <small class="mt-1 block text-xs text-zinc-500 dark:text-zinc-400">
                                    El contenido se oculta automáticamente después de esta fecha.
                                </small>
                            </div>
                        </div>

                        <!-- Portada: sólo para proyectos (portafolio / propios) -->
                        <div v-if="canHaveCover" class="rounded-2xl border border-zinc-100 p-4 dark:border-zinc-800">
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">
                                Imagen de portada <span class="font-normal text-zinc-400">(opcional)</span>
                            </p>
                            <p class="mt-1 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                                Es la miniatura del proyecto en la landing, el listado y la galería. Si no subes portada se usa la
                                primera imagen de la galería.
                            </p>
                            <div class="mt-3">
                                <FileUpload
                                    ref="coverUploadRef"
                                    name="cover"
                                    :multiple="false"
                                    :showUploadButton="false"
                                    :showCancelButton="true"
                                    accept="image/*"
                                    chooseLabel="Seleccionar portada"
                                    @select="onCoverSelect($event, 'create')"
                                    @clear="clearCoverPreview"
                                >
                                    <template #empty>
                                        <p class="text-sm text-zinc-500 dark:text-zinc-400">Arrastra y suelta la portada aquí.</p>
                                    </template>
                                </FileUpload>
                                <img
                                    v-if="coverPreview"
                                    :src="coverPreview"
                                    alt="Vista previa de la portada"
                                    class="mt-3 h-28 w-44 rounded-xl border border-zinc-200 object-cover shadow-sm dark:border-zinc-800"
                                />
                                <small v-if="form.errors.cover" class="p-error">{{ form.errors.cover }}</small>
                            </div>
                        </div>

                        <!-- Galería de imágenes -->
                        <div class="rounded-2xl border border-zinc-100 p-4 dark:border-zinc-800">
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">
                                Imágenes <span class="font-normal text-zinc-400">(opcional si hay portada)</span>
                            </p>
                            <p class="mt-1 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                                Puedes subir varias imágenes: se muestran en la galería del contenido. Máximo 2 MB por imagen.
                            </p>

                            <div class="mt-3">
                                <FileUpload
                                    ref="fileUploadRef"
                                    name="images[]"
                                    :multiple="true"
                                    :showUploadButton="false"
                                    :showCancelButton="false"
                                    accept="image/*"
                                    chooseLabel="Seleccionar imágenes"
                                    @select="onImagesSelect"
                                    @clear="pickedImages = []"
                                >
                                    <template #empty>
                                        <p class="text-sm text-zinc-500 dark:text-zinc-400">Arrastra y suelta las imágenes aquí.</p>
                                    </template>
                                </FileUpload>

                                <div v-if="pickedImages.length" class="mt-3 flex flex-wrap gap-2">
                                    <span
                                        v-for="(file, index) in pickedImages"
                                        :key="`${file.name}-${index}`"
                                        class="inline-flex max-w-full items-center gap-1.5 rounded-lg bg-zinc-100 px-2 py-1 text-xs font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300"
                                    >
                                        <i class="pi pi-image text-[10px]"></i>
                                        <span class="max-w-[11rem] truncate">{{ file.name }}</span>
                                    </span>
                                </div>

                                <div v-if="form.progress" class="mt-3">
                                    <div class="h-2 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                        <div
                                            class="h-full rounded-full bg-gradient-to-r from-dtw-brand to-dtw-cyan transition-all"
                                            :style="{ width: `${form.progress.percentage}%` }"
                                        ></div>
                                    </div>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Subiendo… {{ form.progress.percentage }}%</p>
                                </div>

                                <small v-if="form.errors.images" class="p-error mt-2 block">{{ form.errors.images }}</small>
                            </div>
                        </div>

                        <!-- Publicado -->
                        <div class="flex items-start gap-3 rounded-2xl bg-zinc-50 p-4 dark:bg-zinc-950/60">
                            <Checkbox inputId="is_published" v-model="form.is_published" :binary="true" />
                            <div>
                                <label for="is_published" class="block text-sm font-semibold text-zinc-800 dark:text-zinc-100">Publicado</label>
                                <p class="text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                                    Si lo desactivas, el contenido se guarda como borrador y no aparece en la landing.
                                </p>
                            </div>
                        </div>
                    </form>

                    <template #footer>
                        <Button
                            label="Cancelar"
                            text
                            severity="secondary"
                            :class="SECONDARY_BTN"
                            @click="isCreateModalVisible = false"
                        />
                        <Button
                            type="button"
                            label="Guardar contenido"
                            icon="pi pi-check"
                            :loading="form.processing"
                            :class="PRIMARY_BTN"
                            @click="submit"
                        />
                    </template>
                </Dialog>

                <!-- ===================== Modal: editar contenido ===================== -->
                <Dialog
                    v-model:visible="isEditModalVisible"
                    :modal="true"
                    :draggable="false"
                    :style="{ width: '56rem' }"
                    :breakpoints="{ '1024px': '90vw', '641px': '96vw' }"
                    :pt="dialogPt"
                >
                    <template #header>
                        <div class="flex items-center gap-3">
                            <span
                                class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-dtw-cyan to-dtw-blue text-white"
                            >
                                <i class="pi pi-pen-to-square"></i>
                            </span>
                            <div class="min-w-0">
                                <h3 class="text-base font-bold text-zinc-900 dark:text-zinc-100">Editar contenido</h3>
                                <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ editForm.spanish_title || editForm.english_title || 'Sin título' }}
                                </p>
                            </div>
                        </div>
                    </template>

                    <form class="p-fluid flex flex-col gap-6" @submit.prevent="updateContent">
                        <!-- Títulos -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="edit_spanish_title" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Título en español
                                </label>
                                <InputText id="edit_spanish_title" v-model="editForm.spanish_title" class="w-full" />
                                <small v-if="editForm.errors.spanish_title" class="p-error">{{ editForm.errors.spanish_title }}</small>
                            </div>
                            <div>
                                <label for="edit_english_title" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Título en inglés
                                </label>
                                <InputText id="edit_english_title" v-model="editForm.english_title" class="w-full" />
                                <small v-if="editForm.errors.english_title" class="p-error">{{ editForm.errors.english_title }}</small>
                            </div>
                        </div>

                        <!-- Descripciones -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="edit_spanish_content" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Descripción en español
                                </label>
                                <Textarea id="edit_spanish_content" v-model="editForm.spanish_content" rows="4" class="w-full" />
                                <small v-if="editForm.errors.spanish_content" class="p-error">{{ editForm.errors.spanish_content }}</small>
                            </div>
                            <div>
                                <label for="edit_english_content" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Descripción en inglés
                                </label>
                                <Textarea id="edit_english_content" v-model="editForm.english_content" rows="4" class="w-full" />
                                <small v-if="editForm.errors.english_content" class="p-error">{{ editForm.errors.english_content }}</small>
                            </div>
                        </div>

                        <!-- Enlace y vigencia -->
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="edit_link_url" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Enlace
                                </label>
                                <InputText id="edit_link_url" type="url" v-model="editForm.link_url" class="w-full" placeholder="https://…" />
                                <small v-if="editForm.errors.link_url" class="p-error">{{ editForm.errors.link_url }}</small>
                            </div>
                            <div>
                                <label for="edit_end_date" class="mb-2 block text-sm font-semibold text-zinc-700 dark:text-zinc-200">
                                    Fecha de finalización
                                </label>
                                <Calendar id="edit_end_date" v-model="editForm.end_date" dateFormat="yy-mm-dd" class="w-full" showIcon />
                                <small class="mt-1 block text-xs text-zinc-500 dark:text-zinc-400">
                                    El contenido se oculta automáticamente después de esta fecha.
                                </small>
                            </div>
                        </div>

                        <!-- Imagen de portada -->
                        <section class="rounded-2xl border border-zinc-100 p-4 dark:border-zinc-800">
                            <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Imagen de portada</p>
                            <p class="mt-1 text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                                Miniatura destacada del contenido. Sólo puede haber una: si subes otra, reemplaza a la actual.
                            </p>

                            <template v-if="editForm.cover_url && !editForm.remove_cover">
                                <div class="mt-3 flex flex-wrap items-center gap-4">
                                    <img
                                        :src="editForm.cover_url"
                                        alt="Portada actual"
                                        class="h-24 w-40 rounded-xl border border-zinc-200 object-cover shadow-sm dark:border-zinc-800"
                                    />
                                    <Button
                                        label="Quitar portada"
                                        icon="pi pi-times"
                                        text
                                        severity="danger"
                                        class="!rounded-xl"
                                        @click="editForm.remove_cover = true"
                                    />
                                </div>
                            </template>
                            <div
                                v-else-if="editForm.remove_cover"
                                class="mt-3 flex flex-wrap items-center gap-3 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-700 dark:bg-amber-950/30 dark:text-amber-400"
                            >
                                <i class="pi pi-exclamation-triangle"></i>
                                <span>La portada se eliminará al guardar los cambios.</span>
                                <button type="button" class="font-semibold underline" @click="editForm.remove_cover = false">Deshacer</button>
                            </div>
                            <p v-else class="mt-3 text-xs text-zinc-500 dark:text-zinc-400">Este contenido no tiene portada.</p>

                            <div class="mt-4">
                                <label class="mb-2 block text-xs font-semibold text-zinc-600 dark:text-zinc-300">
                                    Reemplazar portada (opcional)
                                </label>
                                <FileUpload
                                    ref="editCoverUploadRef"
                                    name="cover"
                                    :multiple="false"
                                    :showUploadButton="false"
                                    :showCancelButton="true"
                                    accept="image/*"
                                    chooseLabel="Seleccionar portada"
                                    @select="onCoverSelect($event, 'edit')"
                                    @clear="clearEditCoverPreview"
                                >
                                    <template #empty>
                                        <p class="text-sm text-zinc-500 dark:text-zinc-400">Arrastra y suelta la nueva portada aquí.</p>
                                    </template>
                                </FileUpload>
                                <img
                                    v-if="editCoverPreview"
                                    :src="editCoverPreview"
                                    alt="Vista previa de la nueva portada"
                                    class="mt-3 h-24 w-40 rounded-xl border border-zinc-200 object-cover shadow-sm dark:border-zinc-800"
                                />
                                <small v-if="editForm.errors.cover" class="p-error">{{ editForm.errors.cover }}</small>
                            </div>
                        </section>

                        <!-- Galería de imágenes -->
                        <section class="rounded-2xl border border-zinc-100 p-4 dark:border-zinc-800">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">Galería</p>
                                <span
                                    class="rounded-lg bg-zinc-100 px-2 py-0.5 text-[11px] font-semibold text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400"
                                >
                                    {{ galleryOf(editForm).length }}
                                    {{ galleryOf(editForm).length === 1 ? 'imagen' : 'imágenes' }}
                                </span>
                            </div>

                            <div v-if="galleryOf(editForm).length" class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4">
                                <div
                                    v-for="image in galleryOf(editForm)"
                                    :key="image.id"
                                    class="group relative overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-800"
                                >
                                    <img :src="image.original_url" :alt="image.name" class="h-24 w-full object-cover" />
                                    <button
                                        type="button"
                                        aria-label="Eliminar imagen"
                                        title="Eliminar imagen"
                                        class="absolute right-1.5 top-1.5 inline-flex h-7 w-7 items-center justify-center rounded-lg bg-zinc-950/70 text-white backdrop-blur transition-all hover:bg-red-600 sm:opacity-0 sm:group-hover:opacity-100 sm:focus:opacity-100"
                                        @click="confirmDeleteImage(image.id)"
                                    >
                                        <i class="pi pi-trash text-xs"></i>
                                    </button>
                                </div>
                            </div>
                            <p v-else class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">No hay imágenes en la galería.</p>

                            <div class="mt-4">
                                <label class="mb-2 block text-xs font-semibold text-zinc-600 dark:text-zinc-300">
                                    Agregar nuevas imágenes
                                </label>
                                <FileUpload
                                    ref="editFileUploadRef"
                                    name="new_images[]"
                                    :multiple="true"
                                    :showUploadButton="false"
                                    :showCancelButton="false"
                                    accept="image/*"
                                    chooseLabel="Seleccionar imágenes"
                                >
                                    <template #empty>
                                        <p class="text-sm text-zinc-500 dark:text-zinc-400">Arrastra y suelta las imágenes aquí.</p>
                                    </template>
                                </FileUpload>
                                <small v-if="editForm.errors.new_images" class="p-error">{{ editForm.errors.new_images }}</small>
                            </div>
                        </section>

                        <!-- Publicado -->
                        <div class="flex items-start gap-3 rounded-2xl bg-zinc-50 p-4 dark:bg-zinc-950/60">
                            <Checkbox inputId="edit_is_published" v-model="editForm.is_published" :binary="true" />
                            <div>
                                <label for="edit_is_published" class="block text-sm font-semibold text-zinc-800 dark:text-zinc-100">Publicado</label>
                                <p class="text-xs leading-relaxed text-zinc-500 dark:text-zinc-400">
                                    Si lo desactivas, el contenido se guarda como borrador y no aparece en la landing.
                                </p>
                            </div>
                        </div>
                    </form>

                    <template #footer>
                        <Button
                            label="Cancelar"
                            icon="pi pi-times"
                            text
                            severity="secondary"
                            :class="SECONDARY_BTN"
                            @click="isEditModalVisible = false"
                        />
                        <Button
                            type="button"
                            label="Guardar cambios"
                            icon="pi pi-check"
                            :loading="editForm.processing"
                            :class="PRIMARY_BTN"
                            @click="updateContent"
                        />
                    </template>
                </Dialog>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
/* Los campos de texto ocupan todo el ancho de su columna en los diálogos */
:deep(.p-inputtext),
:deep(.p-textarea) {
    width: 100%;
}
</style>
