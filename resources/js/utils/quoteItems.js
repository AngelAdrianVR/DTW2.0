/**
 * Utilidades de los conceptos de una cotización en el navegador.
 *
 * El formulario trabaja con renglones «de interfaz»: cada uno lleva un `uid`
 * local para que la relación «Incluido en» sobreviva a renombres, altas y
 * bajas antes de guardar. El servidor, en cambio, recibe `included_in` como el
 * índice (base 0) del servicio padre dentro de la lista enviada.
 */

let uidCounter = 0;

/** Identidad local de un renglón del formulario. */
export function newRowUid() {
    uidCounter += 1;

    return `row-${uidCounter}`;
}

/** Renglón vacío con la forma que espera `QuoteItemsEditor`. */
export function newQuoteItemRow(overrides = {}) {
    return {
        uid: newRowUid(),
        name: '',
        description: '',
        quantity: 1,
        unit_price: null,
        is_included: false,
        included_in_uid: null,
        is_selected: true,
        is_required: false,
        ...overrides,
    };
}

/** Convierte un concepto guardado (API) en renglón editable. */
export function quoteItemToRow(item = {}) {
    const hasPrice = item.unit_price !== null && item.unit_price !== undefined && item.unit_price !== '';

    return newQuoteItemRow({
        uid: `item-${item.id ?? newRowUid()}`,
        name: item.name || '',
        description: item.description || '',
        quantity: Number(item.quantity) || 1,
        unit_price: hasPrice ? Number(item.unit_price) : null,
        is_included: !hasPrice,
        included_in_uid: item.included_in_item_id ? `item-${item.included_in_item_id}` : null,
        is_selected: Boolean(item.is_selected),
        is_required: Boolean(item.is_required),
    });
}

/**
 * Convierte los renglones del formulario al payload que espera el servidor:
 * filas sin nombre fuera, `included_in_uid` → índice del padre en `items` y
 * «Sin costo» como precio nulo.
 */
export function rowsToItemsPayload(rows) {
    const filled = (rows || []).filter((item) => String(item.name || '').trim() !== '');
    const indexByUid = new Map(filled.map((item, index) => [item.uid, index]));

    return filled.map((row, index) => {
        const { uid, is_included, included_in_uid, ...item } = row;
        const included = typeof is_included === 'boolean'
            ? is_included
            : item.unit_price === null || item.unit_price === undefined || item.unit_price === '';
        const parentIndex = included && included_in_uid ? indexByUid.get(included_in_uid) : undefined;

        return {
            ...item,
            // «Sin costo» se guarda como precio nulo (incluido).
            unit_price: included ? null : item.unit_price,
            included_in: parentIndex !== undefined && parentIndex !== index ? parentIndex : null,
        };
    });
}

/**
 * Agrega `included_in_name` a los renglones para que la vista previa (que aún
 * no tiene ids de servidor) muestre «Incluido en: …» igual que el documento
 * final.
 */
export function rowsWithIncludedNames(rows) {
    const list = rows || [];
    const byUid = new Map(list.map((row) => [row.uid, row]));

    return list.map((row) => ({
        ...row,
        included_in_name: row.included_in_uid
            ? String(byUid.get(row.included_in_uid)?.name || '').trim() || null
            : null,
    }));
}
