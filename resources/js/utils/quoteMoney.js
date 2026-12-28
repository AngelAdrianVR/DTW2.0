/**
 * Aritmética de una cotización en el navegador.
 *
 * Refleja exactamente lo que hace `App\Services\QuoteTotalsService`: el monto
 * sale de los conceptos con precio, los conceptos sin precio ("incluido") no
 * suman y, si el cliente ya aceptó, la base contractual es lo aceptado.
 *
 * Son funciones puras para poder usarlas en la vista previa, en el formulario
 * y en la página pública sin duplicar fórmulas.
 */

export const IVA_RATE = 0.16;
export const ISR_RATE = 0.0125;

/** Convierte cualquier entrada (null, '', '1,500.50') en número seguro. */
export function toNumber(value) {
    if (value === null || value === undefined || value === '') {
        return 0;
    }

    if (typeof value === 'string') {
        const cleaned = value.replace(/[^0-9.-]/g, '');
        const parsed = Number.parseFloat(cleaned);

        return Number.isFinite(parsed) ? parsed : 0;
    }

    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : 0;
}

export function round2(value) {
    return Math.round((toNumber(value) + Number.EPSILON) * 100) / 100;
}

/**
 * Un concepto está "incluido" (sin costo) cuando se marcó el interruptor.
 *
 * El editor maneja una bandera explícita (`is_included`) para que un renglón
 * nuevo pueda empezar desmarcado y con el precio vacío, sin ceros que borrar.
 * Los conceptos ya guardados no traen esa bandera: para ellos la regla de
 * siempre es que un precio nulo significa «incluido».
 */
export function isIncluded(item) {
    if (!item) {
        return false;
    }

    if (typeof item.is_included === 'boolean') {
        return item.is_included;
    }

    return item.unit_price === null || item.unit_price === undefined || item.unit_price === '';
}

/** Importe de un renglón; los incluidos suman cero. */
export function itemSubtotal(item) {
    if (isIncluded(item)) {
        return 0;
    }

    return round2(toNumber(item.quantity) * toNumber(item.unit_price));
}

/** Suma de los conceptos. Con `onlySelected` cuenta sólo los marcados. */
export function itemsTotal(items, { onlySelected = false } = {}) {
    return round2(
        (items || []).reduce((sum, item) => {
            if (onlySelected && !item?.is_selected) {
                return sum;
            }

            return sum + itemSubtotal(item);
        }, 0),
    );
}

/** ¿La cotización se cotizó por conceptos con precio? */
export function hasItemPricing(items) {
    return (items || []).some((item) => !isIncluded(item));
}

/** Subtotal después del descuento porcentual. */
export function subtotalFor(base, discount = 0) {
    const amount = toNumber(base);
    const percent = toNumber(discount);

    if (percent <= 0 || percent > 100) {
        return round2(amount);
    }

    return round2(amount - (amount * percent) / 100);
}

/**
 * Retención RESICO estimada (1.25% del subtotal con descuento).
 * El servidor además exige persona moral + factura; aquí sólo se proyecta.
 */
export function isrRetentionFor(base, discount = 0) {
    return round2(subtotalFor(base, discount) * ISR_RATE);
}

/** Total final: base con descuento, IVA y retención. */
export function finalAmountFor({
    base = 0,
    discount = 0,
    needsInvoice = false,
    isrRetention = 0,
    appliesRetention = false,
} = {}) {
    let amount = subtotalFor(base, discount);

    if (needsInvoice) {
        amount *= 1 + IVA_RATE;
    }

    if (appliesRetention) {
        amount -= toNumber(isrRetention);
    }

    return round2(Math.max(0, amount));
}

export function formatCurrency(value, currency = 'MXN') {
    const locale = currency === 'USD' ? 'en-US' : 'es-MX';

    return new Intl.NumberFormat(locale, {
        style: 'currency',
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(toNumber(value));
}

/** Folio visible: COT-0001. */
export function quoteFolio(quote) {
    return `COT-${String(quote?.id ?? '0000').padStart(4, '0')}`;
}
