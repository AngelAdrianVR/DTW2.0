<script setup>
/**
 * Documento de la cotización (la hoja que se imprime y la que ve el cliente).
 *
 * Cuando la página pasa `selectedIds` la hoja se vuelve interactiva: el cliente
 * suelta o retoma servicios y los totales se recalculan aquí mismo con la misma
 * aritmética de `@/utils/quoteMoney` que usa el servidor.
 *
 * Todo lo interactivo vive detrás de `print:hidden` (checkbox, contadores,
 * botones y el bloque de comentarios), así el PDF sale limpio.
 */
import { computed } from 'vue';
import {
    finalAmountFor,
    formatCurrency as formatMoney,
    hasItemPricing,
    isIncluded,
    isrRetentionFor,
    itemSubtotal,
    itemsTotal,
    round2,
    subtotalFor,
    toNumber,
} from '@/utils/quoteMoney';

const props = defineProps({
    data: { type: Object, required: true }, // Recibe tanto el form como la quote
    client: { type: Object, default: () => ({}) },
    quoteId: { type: [String, Number], default: 'XXXX' },
    createdAt: { type: [String, Date], required: true },
    currency: { type: String, default: 'MXN' },
    // null = se deduce de data.accepted_at
    accepted: { type: Boolean, default: null },
    // La vista previa de edición la oculta para no descuadrar el encabezado.
    showAcceptedLabel: { type: Boolean, default: true },
    // Activa la selección de servicios dentro del documento (link público).
    selectable: { type: Boolean, default: false },
    // Ids elegidos. `null` = la hoja sólo refleja lo ya guardado.
    selectedIds: { type: Array, default: null },
    // Esconde los servicios que el cliente dejó fuera: el documento se puede
    // imprimir y mandar limpio, sólo con lo que autorizó.
    hideExcluded: { type: Boolean, default: false },
    // Panel de vista previa del formulario (crear/editar): la hoja es angosta,
    // así que el pie apila sus bloques en un solo renglón. «Condiciones de pago»
    // queda arriba, a lo ancho, y ya no se desfasa junto a «Tiempo estimado» y
    // los totales. El documento público y el PDF conservan el pie en columnas.
    preview: { type: Boolean, default: false },
});

const emit = defineEmits(['update:selectedIds']);

// --- CONCEPTOS ---
// En el formulario puede haber un renglón vacío; la vista previa no lo pinta.
const items = computed(() =>
    (Array.isArray(props.data.items) ? props.data.items : []).filter(
        (item) => String(item?.name ?? '').trim() !== '',
    ),
);

const usesItems = computed(() => hasItemPricing(items.value));
// El documento puede imprimir un solo precio por servicio (sin cantidad ni
// precio unitario). Las cotizaciones anteriores no traen el campo: se asume
// encendido.
const showQuantities = computed(() => props.data.show_item_quantities !== false);
const isAccepted = computed(() =>
    props.accepted === null ? Boolean(props.data.accepted_at) : props.accepted,
);

/**
 * Nombre del servicio que incluye a `item`. El servidor manda
 * `included_in_name`; en el borrador del formulario se enriquece con
 * `rowsWithIncludedNames()` y, si falta, se busca por id.
 */
const includedInName = (item) => {
    if (!item) return null;

    const direct = String(item.included_in_name || '').trim();

    if (direct !== '') {
        return direct;
    }

    if (!item.included_in_item_id) {
        return null;
    }

    const parent = items.value.find((row) => String(row.id) === String(item.included_in_item_id));
    const name = String(parent?.name || '').trim();

    return name !== '' ? name : null;
};

/** Servicio que incluye a `item` si sigue en la lista. */
const includedParentOf = (item) => {
    if (!item?.included_in_item_id) return null;

    return items.value.find((row) => String(row.id) === String(item.included_in_item_id)) || null;
};

/** Servicios «incluidos en» `item`. */
const includedChildrenOf = (item) =>
    items.value.filter((row) => row.included_in_item_id && String(row.included_in_item_id) === String(item.id));

// --- SELECCIÓN ---
// `selectedIds` es la selección que hay que pintar y cobrar: la manda el link
// público (viva). Si llega `null`, la hoja sólo refleja lo que ya quedó
// guardado en la cotización.
const hasExplicitSelection = computed(() => Array.isArray(props.selectedIds));
const chosenIds = computed(() => new Set((props.selectedIds || []).map((id) => String(id))));
// Los checkbox sólo se dibujan cuando la hoja se puede editar (link público).
const selectionEditable = computed(() => props.selectable && hasExplicitSelection.value);

const isChosen = (item) => {
    if (!item) return false;
    if (item.is_required) return true;
    if (hasExplicitSelection.value) return chosenIds.value.has(String(item.id));

    return isAccepted.value ? Boolean(item.is_selected) : true;
};

const optionalItems = computed(() => items.value.filter((item) => !item.is_required));
const selectedCount = computed(() => items.value.filter((item) => isChosen(item)).length);
const excludedCount = computed(() => items.value.length - selectedCount.value);
const allChosen = computed(
    () => optionalItems.value.length > 0 && optionalItems.value.every((item) => isChosen(item)),
);

/**
 * Filas que se pintan en la tabla. Con `hideExcluded` el pliego muestra sólo lo
 * autorizado (documento limpio para enviarlo). Nunca se queda vacío: si no hay
 * nada elegido se listan todas, porque el cliente tiene que poder volver a
 * marcar lo que se le olvidó.
 */
const visibleRows = computed(() => {
    if (!props.hideExcluded || selectedCount.value === 0) return items.value;

    return items.value.filter((item) => isChosen(item));
});

/** Cuántas filas quedaron fuera del documento. */
const hiddenCount = computed(() => items.value.length - visibleRows.value.length);

/**
 * Nota de la cabecera de la tabla. Al esconder servicios no se dice "de 3":
 * el documento se lee como si sólo existieran los autorizados.
 */
const selectionNote = computed(() => {
    const count = selectedCount.value;

    if (hiddenCount.value > 0) {
        return `${count} ${count === 1 ? 'servicio autorizado' : 'servicios autorizados'}`;
    }

    return `${count} de ${items.value.length} servicios autorizados`;
});

/**
 * Marca o suelta un servicio. Un incluido no puede ir sin el servicio que lo
 * incluye: al soltar al padre se van sus incluidos (salvo los obligatorios),
 * al llevar un incluido el padre entra con él y, al volver a marcar al padre,
 * sus incluidos regresan seleccionados por defecto.
 */
const toggleItem = (item) => {
    if (!selectionEditable.value || item?.is_required) return;

    const current = props.selectedIds || [];
    const next = new Set(current.map((id) => String(id)));
    const itemKey = String(item.id);

    if (isChosen(item)) {
        // Si un servicio obligatorio va incluido en este, el padre no se suelta.
        if (includedChildrenOf(item).some((child) => child.is_required)) {
            return;
        }

        next.delete(itemKey);
        includedChildrenOf(item).forEach((child) => next.delete(String(child.id)));

        // Si este servicio es a su vez incluido y ya nadie más lo usa, el padre
        // sale con él para no cobrar un servicio sin su incluido.
        const parent = includedParentOf(item);

        if (parent) {
            const parentStillNeeded = includedChildrenOf(parent).some(
                (child) => String(child.id) !== itemKey && isChosen(child) && next.has(String(child.id)),
            );

            if (!parentStillNeeded) {
                next.delete(String(parent.id));
            }
        }
    } else {
        next.add(itemKey);

        // Volver a marcar al padre trae de vuelta a sus incluidos.
        includedChildrenOf(item).forEach((child) => next.add(String(child.id)));

        const parent = includedParentOf(item);

        if (parent) {
            next.add(String(parent.id));
        }
    }

    // Devolver los ids con su tipo original (el link público compara con ===).
    emit(
        'update:selectedIds',
        [...next].map((id) => items.value.find((row) => String(row.id) === id)?.id ?? id),
    );
};

/** Seleccionar todo / quitar todo. Los obligatorios nunca se sueltan. */
const toggleAll = () => {
    if (!selectionEditable.value) return;

    if (!allChosen.value) {
        emit('update:selectedIds', items.value.map((item) => item.id));
        return;
    }

    const keep = new Set(
        items.value.filter((item) => item.is_required).map((item) => String(item.id)),
    );

    // Un obligatorio que va incluido en otro servicio arrastra a su padre.
    items.value.forEach((item) => {
        if (!item.is_required) return;

        const parent = includedParentOf(item);

        if (parent) {
            keep.add(String(parent.id));
        }
    });

    emit(
        'update:selectedIds',
        items.value.filter((item) => keep.has(String(item.id))).map((item) => item.id),
    );
};

/**
 * Base del documento: lo elegido en vivo, lo aceptado si el cliente ya decidió,
 * o todo lo cotizado. Es la misma regla que usa el servidor para cobrar.
 */
const activeBase = computed(() => {
    if (usesItems.value) {
        if (hasExplicitSelection.value) {
            return itemsTotal(items.value.filter((item) => isChosen(item)));
        }

        return isAccepted.value
            ? itemsTotal(items.value, { onlySelected: true })
            : itemsTotal(items.value);
    }

    if (props.currency === 'USD' && props.data.amount_usd) {
        return toNumber(props.data.amount_usd);
    }

    return toNumber(props.data.amount);
});

const quotedTotal = computed(() =>
    usesItems.value ? itemsTotal(items.value) : toNumber(props.data.amount),
);
const excludedTotal = computed(() =>
    isAccepted.value || hasExplicitSelection.value
        ? Math.max(0, round2(quotedTotal.value - activeBase.value))
        : 0,
);

// --- IMPUESTOS ---
const discount = computed(() => toNumber(props.data.percentage_discount));
const activeSubtotal = computed(() => subtotalFor(activeBase.value, discount.value));

// ISR Retention (RESICO): 1.25% on subtotal, only for Persona Moral + needs_invoice
const isrRetention = computed(() => {
    if (!props.data.needs_invoice) return 0;
    if (!props.client || props.client.regimen_fiscal !== 'persona_moral') return 0;

    return isrRetentionFor(activeBase.value, discount.value);
});

const ivaAmount = computed(() => {
    if (!props.data.needs_invoice) return 0;

    return round2(activeSubtotal.value * 0.16);
});

const grandTotal = computed(() =>
    finalAmountFor({
        base: activeBase.value,
        discount: discount.value,
        needsInvoice: Boolean(props.data.needs_invoice),
        isrRetention: isrRetention.value,
        appliesRetention: isrRetention.value > 0,
    }),
);

const formatCurrency = (value) => formatMoney(value, props.currency);

// El detalle de cada servicio se pinta con un bullet propio; si la descripción
// capturada ya empieza con uno, se quita para no duplicarlo.
const itemDescription = (item) => String(item?.description ?? '').trim().replace(/^[\s•·\-–—*]+/u, '').trim();

// Cuenta elegida para imprimir. Las cotizaciones anteriores se asignaron a la
// cuenta que ya estaba fija en la migración, así que aquí no hay valores
// escondidos: si no hay cuenta, el bloque simplemente no se pinta.
const bankAccount = computed(() => props.data.bank_account || null);

// --- TEXTOS DEL ENCABEZADO ---
const folio = computed(() => `COT-${String(props.quoteId).padStart(4, '0')}`);
const currencyLabel = computed(() => (props.currency === 'USD' ? 'USD' : 'MXN'));

const clientInitials = computed(() =>
    String(props.client?.name || 'DTW')
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part.charAt(0))
        .join('')
        .toUpperCase(),
);

const shortDate = (value) => {
    if (!value) return '';

    const date = new Date(value);

    return isNaN(date)
        ? ''
        : date.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
};

const formattedCreatedAt = computed(() => shortDate(props.createdAt || Date.now()) || '---');

const validUntilFormatted = computed(() => shortDate(props.data.valid_until) || '---');

// Fecha en que el cliente autorizó (sólo aparece cuando ya hay decisión).
const acceptedAtFormatted = computed(() => shortDate(props.data.accepted_at));

// Sanitizador reforzado: evita palabras cortadas y fuerza texto a la izquierda.
const cleanDescription = computed(() => {
    if (!props.data.description) {
        return '<p class="text-gray-400 italic">Descripción de los servicios...</p>';
    }

    let html = props.data.description;

    html = html.replace(/word-break:\s*[^;]+;?/gi, '');
    html = html.replace(/word-wrap:\s*[^;]+;?/gi, '');
    html = html.replace(/overflow-wrap:\s*[^;]+;?/gi, '');
    html = html.replace(/text-align:\s*justify;?/gi, '');
    html = html.replace(/white-space:\s*[^;]+;?/gi, '');

    return html;
});
</script>
<template>
    <div class="quote-sheet relative w-full overflow-hidden bg-white font-sans text-[#1a1a1a]">
        <!-- Banda de marca: se imprime, da el acento moderno -->
        <div class="h-1 w-full bg-gradient-to-r from-[#6c5b7b] via-[#9f7aea] to-[#2dd4bf]"></div>

        <!-- ENCABEZADO -->
        <!-- Fila 1: logo + título, siempre en la misma línea. El logo es más
             chico en hojas angostas (móvil, impresión desde móvil y vista
             previa) para que «Propuesta de servicios» y «Cotización» quepan a
             su lado. Fila 2: folio, emisión, vigencia y autorización, abajo. -->
        <header class="doc-header relative overflow-hidden px-5 py-5 text-white sm:px-8 sm:py-6">
            <div class="relative flex items-center justify-between gap-3">
                <img
                    src="/images/white_logo.png"
                    alt="DTW"
                    class="w-auto shrink-0 object-contain"
                    :class="preview ? 'h-10' : 'h-10 sm:h-14'"
                />

                <div class="min-w-0 text-right">
                    <p
                        class="text-[7.5px] font-bold uppercase tracking-[0.18em] text-white/60 sm:text-[8px] sm:tracking-[0.22em]"
                    >
                        Propuesta de servicios
                    </p>
                    <h1
                        class="mt-0.5 font-black uppercase leading-none tracking-tight text-white"
                        :class="preview ? 'text-[22px]' : 'text-[20px] sm:text-[30px]'"
                    >
                        Cotización
                    </h1>
                </div>
            </div>

            <div class="relative mt-2.5 flex flex-wrap items-center justify-end gap-1.5 sm:mt-3">
                <span class="doc-chip doc-chip--on-dark-brand font-mono">{{ folio }}</span>
                <span class="doc-chip doc-chip--on-dark">Emitida {{ formattedCreatedAt }}</span>
                <span class="doc-chip doc-chip--on-dark">Vence {{ validUntilFormatted }}</span>
                <span v-if="isAccepted && showAcceptedLabel" class="doc-chip doc-chip--on-dark-ok">
                    <i class="pi pi-check text-[7px]"></i>
                    Autorizada {{ acceptedAtFormatted }}
                </span>
            </div>
        </header>

        <div class="px-4 py-5 sm:px-8 sm:py-7">
            <!-- CLIENTE + PROYECTO -->
            <section class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="rounded-2xl border border-[#e6ddf3] bg-[#f7f4fb] p-4">
                    <p class="doc-label doc-label--purple">Preparado para</p>
                    <div class="mt-3 flex items-start gap-3">
                        <span
                            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-[#7b5aa5] to-[#4e316e] text-[12px] font-black text-white shadow-sm"
                        >
                            {{ clientInitials }}
                        </span>
                        <div class="min-w-0">
                            <p class="truncate text-[14px] font-extrabold leading-tight text-[#1f1a2e]">
                                {{ client?.name || 'Cliente Mostrador' }}
                            </p>
                            <p v-if="client?.address" class="mt-1 text-[9.5px] leading-snug text-[#6e677c]">
                                {{ client.address }}
                            </p>
                            <p
                                v-if="client?.tax_id"
                                class="mt-1.5 inline-block rounded-md border border-[#e1d8ee] bg-white px-1.5 py-0.5 font-mono text-[8.5px] uppercase tracking-wide text-[#6c5b7b]"
                            >
                                RFC: {{ client.tax_id }}
                            </p>
                        </div>
                    </div>
                </div>

                <div class="rounded-2xl border border-[#cfeae3] bg-[#f2fbf8] p-4">
                    <p class="doc-label doc-label--mint">Proyecto</p>
                    <p class="mt-1.5 text-[14px] font-extrabold leading-snug text-[#1f1a2e]">
                        {{ data.title || 'Título del proyecto...' }}
                    </p>
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        <span v-if="items.length" class="doc-chip doc-chip--soft">
                            <i class="pi pi-th-large text-[7px]"></i>
                            {{ items.length }} {{ items.length === 1 ? 'servicio' : 'servicios' }}
                        </span>
                        <span class="doc-chip doc-chip--soft">
                            <i class="pi pi-clock text-[7px]"></i>
                            {{ data.work_days || 0 }} días
                        </span>
                        <span class="doc-chip doc-chip--soft">{{ currencyLabel }}</span>
                    </div>
                </div>
            </section>
            <!-- SERVICIOS -->
            <section v-if="items.length" class="mt-6">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[#e8e5ef] pb-2">
                    <h3 class="flex items-center gap-1.5 text-[11px] font-extrabold uppercase tracking-[0.16em] text-[#2b2340]">
                        <i class="pi pi-briefcase text-[10px] text-[#6c5b7b]"></i>
                        Servicios
                    </h3>
                    <!-- En el PDF no hay controles: se deja constancia escrita de lo autorizado -->
                    <span
                        v-if="!selectionEditable && excludedTotal > 0"
                        class="text-[8.5px] font-bold uppercase tracking-wider text-gray-500"
                    >
                        {{ selectionNote }}
                    </span>
                    <div v-if="selectionEditable" class="flex items-center gap-2 print:hidden">
                        <span class="text-[9px] font-semibold tabular-nums text-gray-400">
                            {{ selectedCount }} de {{ items.length }}
                        </span>
                        <button
                            v-if="optionalItems.length"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-full border border-[#d9d2e4] bg-[#faf9fc] px-2 py-1 text-[9px] font-bold text-[#6c5b7b] transition-colors hover:bg-[#6c5b7b] hover:text-white"
                            @click="toggleAll"
                        >
                            <i :class="allChosen ? 'pi pi-times-circle' : 'pi pi-check-circle'" class="text-[8px]"></i>
                            {{ allChosen ? 'Quitar todos' : 'Seleccionar todos' }}
                        </button>
                    </div>
                </div>

                <div v-if="items.length" class="mt-3 overflow-hidden rounded-2xl border border-[#e7e4ee]">
                    <table class="w-full border-collapse text-left">
                        <thead>
                            <tr class="bg-[#faf9fc]">
                                <th v-if="selectionEditable" class="w-8 px-2 py-2 print:hidden"></th>
                                <th class="w-8 px-2 py-2 text-[8px] font-extrabold uppercase tracking-[0.12em] text-[#9b94a8]">#</th>
                                <th class="px-3 py-2 text-[8px] font-extrabold uppercase tracking-[0.12em] text-[#9b94a8]">Servicio</th>
                                <th v-if="showQuantities" class="w-10 px-1 py-2 text-center text-[8px] font-extrabold uppercase tracking-[0.12em] text-[#9b94a8]">Cant.</th>
                                <th v-if="showQuantities" class="w-16 px-2 py-2 text-right text-[8px] font-extrabold uppercase tracking-[0.12em] text-[#9b94a8]">P. Unit.</th>
                                <th class="w-24 px-3 py-2 text-right text-[8px] font-extrabold uppercase tracking-[0.12em] text-[#9b94a8]">Importe</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(item, index) in visibleRows"
                                :key="item.id || index"
                                class="border-t border-[#efecf4] align-top transition-colors"
                                :class="[
                                    isChosen(item) ? 'bg-white' : 'bg-[#fbfafc]',
                                    selectionEditable && !item.is_required ? 'cursor-pointer hover:bg-[#f6f3fa]' : '',
                                ]"
                                @click="selectionEditable && !item.is_required ? toggleItem(item) : null"
                            >
                                <td v-if="selectionEditable" class="px-2 py-2.5 print:hidden">
                                    <button
                                        type="button"
                                        :aria-pressed="isChosen(item)"
                                        :aria-label="'Incluir ' + (item.name || 'servicio')"
                                        :disabled="item.is_required"
                                        class="flex h-4 w-4 items-center justify-center rounded-[5px] border transition-all"
                                        :class="
                                            isChosen(item)
                                                ? 'border-[#6c5b7b] bg-[#6c5b7b] text-white'
                                                : 'border-gray-300 bg-white text-transparent hover:border-[#6c5b7b]'
                                        "
                                        @click.stop="toggleItem(item)"
                                    >
                                        <i class="pi pi-check text-[8px] leading-none"></i>
                                    </button>
                                </td>
                                <td class="px-2 py-2.5 text-[9px] font-bold tabular-nums text-[#a79dbb]">
                                    {{ String(index + 1).padStart(2, '0') }}
                                </td>
                                <td class="px-3 py-2.5">
                                    <p
                                        class="text-[11px] font-extrabold leading-snug"
                                        :class="isChosen(item) ? 'text-[#1f1a2e]' : 'text-gray-400 line-through'"
                                    >
                                        {{ item.name }}
                                    </p>
                                    <p v-if="itemDescription(item)" class="mt-0.5 flex gap-1 text-[9.5px] leading-snug text-[#7d7688]">
                                        <span class="text-[#b9afc9]">•</span>
                                        <span>{{ itemDescription(item) }}</span>
                                    </p>
                                    <div class="mt-1 flex flex-wrap gap-1">
                                        <span v-if="isIncluded(item)" class="doc-badge doc-badge--brand">
                                            {{ includedInName(item) ? `Incluido en: ${includedInName(item)}` : 'Incluido' }}
                                        </span>
                                        <span v-if="item.is_required" class="doc-badge">Obligatorio</span>
                                        <span v-if="!isChosen(item)" class="doc-badge doc-badge--off">
                                            {{ selectionEditable ? 'Fuera del total' : 'No autorizado' }}
                                        </span>
                                        <span v-else-if="isAccepted && !item.is_selected" class="doc-badge doc-badge--off">
                                            No aceptado
                                        </span>
                                    </div>
                                </td>
                                <td v-if="showQuantities" class="px-1 py-2.5 text-center text-[10px] tabular-nums text-[#6e677c]">
                                    {{ item.quantity ?? 1 }}
                                </td>
                                <td v-if="showQuantities" class="px-2 py-2.5 text-right text-[10px] tabular-nums text-[#6e677c]">
                                    <template v-if="isIncluded(item)">—</template>
                                    <template v-else>{{ formatCurrency(item.unit_price) }}</template>
                                </td>
                                <td class="px-3 py-2.5 text-right">
                                    <template v-if="isIncluded(item)">
                                        <span class="doc-badge doc-badge--brand">Incluido</span>
                                    </template>
                                    <span v-else class="doc-price" :class="{ 'doc-price--off': !isChosen(item) }">
                                        {{ formatCurrency(itemSubtotal(item)) }}
                                    </span>
                                </td>
                            </tr>

                        </tbody>
                    </table>
                </div>

                <p v-if="selectionEditable && optionalItems.length" class="mt-1.5 text-[8.5px] leading-snug text-gray-400 print:hidden">
                    <template v-if="hiddenCount">
                        {{ hiddenCount }} {{ hiddenCount === 1 ? 'servicio oculto' : 'servicios ocultos' }}.
                        Usa "Mostrar" en la barra para volver a verlos y poder retomarlos.
                    </template>
                    <template v-else>
                        Toca un servicio para quitarlo o volver a incluirlo: el total se recalcula al instante.
                        Puedes imprimir o guardar el PDF con lo que lleves seleccionado.
                    </template>
                </p>
            </section>
            <!-- ALCANCES Y NOTAS / DESCRIPCIÓN -->
            <section v-if="!items.length || data.description" class="mt-6 break-inside-avoid">
                <h3 class="flex items-center gap-1.5 border-b border-[#e8e5ef] pb-2 text-[11px] font-extrabold uppercase tracking-[0.16em] text-[#2b2340]">
                    <i class="pi pi-file-edit text-[10px] text-[#6c5b7b]"></i>
                    {{ items.length ? 'Alcances y Notas' : 'Servicios' }}
                </h3>
                <div
                    class="contenido-html mt-3 rounded-2xl border border-[#e7e2ef] bg-[#f8f7fb] p-4 text-[11px] leading-relaxed text-[#3b3548]"
                    v-html="cleanDescription"
                ></div>
            </section>

            <!-- METODOLOGÍA Y BENEFICIOS -->
            <section
                v-if="data.show_process || data.show_benefits"
                class="mt-6 grid grid-cols-1 gap-3 break-inside-avoid sm:grid-cols-2 sm:gap-4"
            >
                <div v-if="data.show_process" class="rounded-2xl border border-[#e7e2ef] bg-[#f8f7fb] p-4">
                    <h4 class="flex items-center gap-1.5 text-[9px] font-extrabold uppercase tracking-[0.14em] text-[#6c5b7b]">
                        <i class="pi pi-sitemap text-[9px]"></i> Metodología
                    </h4>
                    <p class="mt-2 text-[10.5px] leading-relaxed text-[#615a6e]">
                        El proyecto inicia con el diseño de vistas para aprobación. Una vez validado, procedemos
                        al desarrollo y programación. Finalmente, realizamos el despliegue en producción y pruebas
                        de calidad, incluyendo capacitación y soporte.
                    </p>
                </div>
                <div v-if="data.show_benefits" :class="!data.show_process ? 'sm:col-span-2' : ''" class="rounded-2xl border border-[#e7e2ef] bg-[#f8f7fb] p-4">
                    <h4 class="flex items-center gap-1.5 text-[9px] font-extrabold uppercase tracking-[0.14em] text-[#6c5b7b]">
                        <i class="pi pi-star text-[9px]"></i> Beneficios incluidos
                    </h4>
                    <ul class="mt-2.5 grid grid-cols-2 gap-x-2 gap-y-1.5 text-[10.5px] text-[#615a6e]">
                        <li class="flex items-start gap-1.5">
                            <i class="pi pi-check mt-[3px] text-[7px] text-[#6c5b7b]"></i>
                            Diseño Adaptable (Móvil)
                        </li>
                        <li class="flex items-start gap-1.5">
                            <i class="pi pi-check mt-[3px] text-[7px] text-[#6c5b7b]"></i>
                            Respaldos Automáticos
                        </li>
                        <li class="flex items-start gap-1.5">
                            <i class="pi pi-check mt-[3px] text-[7px] text-[#6c5b7b]"></i>
                            Acceso Remoto Seguro
                        </li>
                        <li class="flex items-start gap-1.5">
                            <i class="pi pi-check mt-[3px] text-[7px] text-[#6c5b7b]"></i>
                            Escalabilidad Garantizada
                        </li>
                    </ul>
                </div>
            </section>

            <!-- CONDICIONES, BANCO Y TOTALES -->
            <!-- En la vista previa (hoja angosta) se apilan: condiciones de pago arriba
                 a lo ancho, luego banco, tiempo estimado y totales. -->
            <footer
                class="mt-6 grid grid-cols-1 items-start gap-3 break-inside-avoid sm:gap-4"
                :class="preview ? '' : 'sm:grid-cols-[1fr_1fr_260px]'"
            >
                <div class="space-y-3">
                    <div class="rounded-2xl border border-[#cfeae3] bg-[#f2fbf8] p-4">
                        <h4 class="text-[8.5px] font-extrabold uppercase tracking-[0.16em] text-[#2b8a7b]">Condiciones de pago</h4>
                        <p class="mt-2 text-[11.5px] font-bold leading-snug text-[#1f1a2e]">
                            {{ data.payment_type || data.Payment_type || 'No especificado' }}
                        </p>
                    </div>

                    <div v-if="data.show_bank_info && bankAccount" class="rounded-2xl border border-[#e7e2ef] bg-[#f8f7fb] p-4">
                        <h4 class="flex items-center gap-1.5 text-[8.5px] font-extrabold uppercase tracking-[0.16em] text-[#6c5b7b]">
                            <i class="pi pi-credit-card text-[9px]"></i> Datos bancarios
                        </h4>
                        <div class="mt-2.5 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-[10px] text-[#615a6e]">
                            <span class="text-[#9b93a6]">Banco:</span>
                            <span class="font-bold text-[#1f1a2e]">{{ bankAccount.bank_name }}</span>
                            <span class="text-[#9b93a6]">Beneficiario:</span>
                            <span>{{ bankAccount.account_holder }}</span>
                            <template v-if="bankAccount.account_number">
                                <span class="text-[#9b93a6]">Cuenta:</span>
                                <span>{{ bankAccount.account_number }}</span>
                            </template>
                            <template v-if="bankAccount.clabe">
                                <span class="text-[#9b93a6]">CLABE:</span>
                                <span class="font-bold text-[#1f1a2e]">{{ bankAccount.clabe }}</span>
                            </template>
                        </div>
                    </div>
                </div>

                <div class="rounded-2xl border border-[#f3dcd6] bg-[#fdf4f2] p-4">
                    <h4 class="text-[8.5px] font-extrabold uppercase tracking-[0.16em] text-[#b6735f]">Tiempo estimado</h4>
                    <p class="mt-2 text-[11.5px] font-bold leading-snug text-[#1f1a2e]">{{ data.work_days || 0 }} días hábiles</p>
                </div>

                <!-- Totales estilo factura -->
                <div class="w-full rounded-2xl border border-[#e3dcf0] bg-[#f5f2fa] p-4">
                    <div class="space-y-2">
                        <div class="flex justify-between text-[11px] text-[#6b6478]">
                            <span>{{ excludedTotal > 0 ? (isAccepted ? 'Autorizado:' : 'Seleccionado:') : 'Subtotal:' }}</span>
                            <span class="font-semibold tabular-nums text-[#2b2340]">{{ formatCurrency(activeBase) }}</span>
                        </div>
                        <div v-if="discount > 0" class="flex justify-between text-[11px] text-[#6b6478]">
                            <span>Descuento ({{ discount }}%):</span>
                            <span class="font-semibold tabular-nums text-[#c26a4a]">- {{ formatCurrency((activeBase * discount) / 100) }}</span>
                        </div>
                        <div v-if="data.show_tax_breakdown && data.needs_invoice" class="flex justify-between text-[11px] text-[#6b6478]">
                            <span>IVA (16%):</span>
                            <span class="font-semibold tabular-nums text-[#12967a]">+ {{ formatCurrency(ivaAmount) }}</span>
                        </div>
                        <div v-if="data.show_tax_breakdown && isrRetention > 0" class="flex justify-between text-[11px] text-[#6b6478]">
                            <span>Retención ISR (1.25%):</span>
                            <span class="font-semibold tabular-nums text-[#b45309]">- {{ formatCurrency(isrRetention) }}</span>
                        </div>
                    </div>

                    <!-- Lo que el cliente dejó fuera: se dice, pero no se suma. -->
                    <p
                        v-if="excludedTotal > 0 && !hiddenCount"
                        class="mt-2 text-right text-[8.5px] font-semibold leading-snug text-[#8b8399]"
                    >
                        Sin incluir {{ excludedCount }}
                        {{ excludedCount === 1 ? 'servicio' : 'servicios' }}
                        ({{ formatCurrency(excludedTotal) }}).
                    </p>

                    <div class="mt-3 rounded-xl bg-gradient-to-br from-[#3b2259] via-[#2f1b4d] to-[#241238] px-3.5 py-3 text-white shadow-[0_12px_24px_-16px_rgba(47,27,77,0.9)]">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-[9px] font-extrabold uppercase tracking-[0.14em] text-white/75">
                                {{ excludedTotal > 0 ? (isAccepted ? 'Total autorizado' : 'Total seleccionado') : 'Total final' }}
                            </span>
                            <span class="text-[20px] font-black leading-none tabular-nums text-white">{{ formatCurrency(grandTotal) }}</span>
                        </div>
                        <p class="mt-1.5 text-right text-[7.5px] font-semibold uppercase tracking-[0.14em] text-white/55">
                            <span v-if="data.show_tax_breakdown && isrRetention > 0">
                                IVA incluido · ISR RESICO aplicado · {{ currencyLabel }}
                            </span>
                            <span v-else-if="data.needs_invoice">
                                IVA incluido · {{ currencyLabel }}
                            </span>
                            <span v-else>Más IVA · {{ currencyLabel }}</span>
                        </p>
                    </div>
                </div>
            </footer>

            <!-- COMENTARIOS: viven dentro de la hoja, pero nunca en el PDF -->
            <section v-if="$slots.comments" class="mt-6 break-inside-avoid print:hidden">
                <div class="rounded-2xl border border-[#e7e2ef] bg-[#f8f7fb] p-4">
                    <slot name="comments" />
                </div>
            </section>

            <!-- PIE -->
            <div class="mt-5 break-inside-avoid border-t border-[#ece8f1] pt-3 text-center text-[8px] font-semibold uppercase tracking-widest text-[#a8a2b1]">
                <p class="mb-1">Esta cotización no incluye costos adicionales por cambios en el alcance original.</p>
                <p>dtw.com.mx • contacto@dtw.com.mx • Zapopan, Jalisco, MX</p>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Encabezado oscuro de marca */
.doc-header {
    background: linear-gradient(135deg, #2b1846 0%, #3a2159 55%, #2a163f 100%);
}

.doc-header::before {
    content: '';
    position: absolute;
    inset: 0;
    background:
        radial-gradient(circle at 85% -20%, rgba(167, 139, 250, 0.22), transparent 45%),
        radial-gradient(circle at 0% 120%, rgba(45, 212, 191, 0.12), transparent 40%);
    pointer-events: none;
}

/* Chips y etiquetas del documento */
.doc-label {
    font-size: 8px;
    font-weight: 700;
    letter-spacing: 0.22em;
    text-transform: uppercase;
    color: #9b93a6;
}

.doc-label--purple {
    color: #7f6a9c;
}

.doc-label--mint {
    color: #2b8a7b;
}

.doc-chip {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    border-radius: 9999px;
    border: 1px solid #e7e2ee;
    background-color: #fbfafc;
    padding: 1px 7px;
    font-size: 8.5px;
    font-weight: 600;
    line-height: 1.5;
    color: #6b6474;
    white-space: nowrap;
}

.doc-chip--brand {
    border-color: rgba(108, 91, 123, 0.25);
    background-color: rgba(108, 91, 123, 0.1);
    color: #6c5b7b;
    font-weight: 800;
    letter-spacing: 0.06em;
}

.doc-chip--soft {
    border-color: #d9eae5;
    background-color: #ffffff;
    color: #5d6f77;
}

.doc-chip--on-dark {
    border-color: rgba(255, 255, 255, 0.14);
    background-color: rgba(255, 255, 255, 0.08);
    color: rgba(255, 255, 255, 0.78);
}

.doc-chip--on-dark-brand {
    border-color: rgba(255, 255, 255, 0.22);
    background-color: rgba(255, 255, 255, 0.14);
    color: #ffffff;
    font-weight: 800;
    letter-spacing: 0.06em;
}

.doc-chip--on-dark-ok {
    border-color: rgba(52, 211, 153, 0.35);
    background-color: rgba(52, 211, 153, 0.16);
    color: #6ee7b7;
    font-weight: 800;
}

/* Pastilla de importe por servicio */
.doc-price {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 7px;
    border: 1px solid #bfe8dc;
    background-color: #e7f8f3;
    padding: 2px 8px;
    font-size: 10px;
    font-weight: 800;
    line-height: 1.5;
    color: #125b4e;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.doc-price--off {
    border-color: #e5e1ea;
    background-color: #f6f5f8;
    color: #a8a2b1;
    text-decoration: line-through;
}

/* Cotización ya autorizada por el cliente */
.doc-chip--ok {
    border-color: rgba(22, 163, 106, 0.28);
    background-color: rgba(22, 163, 106, 0.1);
    color: #16a36a;
    font-weight: 800;
}

.doc-badge {
    display: inline-block;
    border-radius: 4px;
    background-color: #f1f0f3;
    padding: 1px 5px;
    font-size: 7.5px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #7a7484;
}

.doc-badge--brand {
    background-color: rgba(108, 91, 123, 0.12);
    color: #6c5b7b;
}

.doc-badge--off {
    background-color: #f6f5f8;
    color: #a8a2b1;
}

/* Corrección estricta para el desbordamiento de textos y forzar alineación a la izquierda */
.contenido-html {
    width: 100%;
    max-width: 100%;
    text-align: left !important;
}
.contenido-html :deep(*) {
    /* word-break: normal asegura que las palabras no se corten a la mitad */
    word-break: normal !important;
    /* overflow-wrap: break-word permite pasar la palabra ABAJO si es muy larga */
    overflow-wrap: break-word !important;
    word-wrap: break-word !important;
    white-space: normal !important;
    max-width: 100%;
    /* Obligamos siempre a alineación izquierda */
    text-align: left !important;
    hyphens: none !important;
}
.contenido-html :deep(img) { max-width: 100%; height: auto; }
.contenido-html :deep(p) { margin-bottom: 0.6em !important; }
.contenido-html :deep(ul) { list-style-type: disc !important; padding-left: 1.5em !important; margin-bottom: 0.6em !important; }
.contenido-html :deep(ol) { list-style-type: decimal !important; padding-left: 1.5em !important; margin-bottom: 0.6em !important; }
.contenido-html :deep(li) { margin-bottom: 0.25em !important; }
.contenido-html :deep(strong) { font-weight: 700 !important; color: #1a1a1a; }
.contenido-html :deep(em) { font-style: italic !important; }

/* El PDF conserva los colores de marca incluso si el navegador no imprime fondos */
@media print {
    .quote-sheet,
    .quote-sheet * {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
}
</style>





