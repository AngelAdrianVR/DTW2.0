/**
 * Compartir una cotización por WhatsApp.
 *
 * El link público es la única vía de envío: no se manda correo. El mensaje ya
 * viene redactado para que el cliente sólo tenga que dar "enviar" y, si no hay
 * teléfono guardado, WhatsApp abre el selector de contactos en vez de fallar.
 */

import { quoteFolio } from './quoteMoney';

/**
 * Normaliza un teléfono mexicano al formato que espera wa.me (sólo dígitos,
 * con lada de país). México: 10 dígitos -> 52 + 10; los números viejos de
 * celular traen un 1 extra después del 52.
 */
export function normalizeWhatsAppPhone(phone) {
    const digits = String(phone ?? '').replace(/\D/g, '');

    if (!digits) {
        return '';
    }

    if (digits.length === 10) {
        return `52${digits}`;
    }

    if (digits.length === 12 && digits.startsWith('52')) {
        return digits;
    }

    if (digits.length === 13 && digits.startsWith('521')) {
        return digits;
    }

    return digits;
}

/**
 * URL de WhatsApp. Sin teléfono devuelve el selector de contactos para que el
 * vendedor elija a quién mandarla.
 */
export function whatsappUrl(phone, message = '') {
    const target = normalizeWhatsAppPhone(phone);
    const text = encodeURIComponent(message);

    return target ? `https://wa.me/${target}?text=${text}` : `https://wa.me/?text=${text}`;
}

/**
 * Nombre de la persona de contacto del cliente.
 *
 * Se prefiere el contacto que tenga teléfono (es al que se le manda el link),
 * luego cualquier contacto con nombre y, si la cotización viene de un prospecto
 * antiguo, el nombre capturado en la propia cotización.
 */
export function quoteContactName(quote) {
    const contacts = Array.isArray(quote?.client?.contacts) ? quote.client.contacts : [];
    const namedContacts = contacts.filter((contact) => String(contact?.name ?? '').trim() !== '');
    const contact = namedContacts.find((item) => String(item?.phone ?? '').trim() !== '')
        || namedContacts[0];

    return String(contact?.name ?? quote?.client_name ?? '').trim();
}

/**
 * Teléfono al que se manda el link: primero el de la cotización/prospecto y,
 * si no hay, el del primer contacto que tenga uno.
 */
export function quoteWhatsappPhone(quote) {
    const direct = String(quote?.client_phone ?? '').trim();

    if (direct !== '') {
        return direct;
    }

    const contacts = Array.isArray(quote?.client?.contacts) ? quote.client.contacts : [];
    const contact = contacts.find((item) => String(item?.phone ?? '').trim() !== '');

    return String(contact?.phone ?? '').trim();
}

/**
 * ¿La cotización se cobra por conceptos? En ese caso el cliente puede elegir
 * qué servicios aceptar; en monto global sólo acepta o rechaza el paquete.
 */
export function quoteHasItemPricing(quote) {
    if (Number(quote?.items_count ?? 0) > 0) {
        return true;
    }

    return Array.isArray(quote?.items) && quote.items.length > 0;
}

/**
 * Mensaje listo para el cliente: saludo al contacto, folio, título y la acción
 * que puede realizar según el tipo de cotización. Sin total ni datos internos.
 */
export function quoteShareMessage(quote, url) {
    const contactName = quoteContactName(quote);
    const folio = quoteFolio(quote);
    const title = String(quote?.title ?? '').replace(/\s+/g, ' ').trim();
    const titlePart = title ? ` “${title}”` : '';
    const action = quoteHasItemPricing(quote)
        ? 'Puedes revisarla y aceptar los servicios que necesites aquí:'
        : 'Puedes revisarla y aceptarla desde aquí:';

    return [
        `Hola${contactName ? ` ${contactName}` : ''}, te comparto la cotización ${folio}${titlePart}.`,
        action,
        url,
        'Puedes dejarnos tus comentarios y cualquier duda que tengas. ¡Con gusto te atenderemos!',
    ].join('\n');
}

/**
 * URL final lista para `window.open`.
 */
export function quoteShareUrl(quote, url, phone = null) {
    const target = phone || quoteWhatsappPhone(quote);
    const message = quoteShareMessage(quote, url);

    return whatsappUrl(target, message);
}

/**
 * Copia al portapapeles con respaldo para navegadores viejos o contextos sin
 * permisos de clipboard.
 */
export async function copyToClipboard(text) {
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);

            return true;
        }
    } catch {
        // Sigue el respaldo.
    }

    try {
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        const copied = document.execCommand('copy');
        document.body.removeChild(area);

        return copied;
    } catch {
        return false;
    }
}
