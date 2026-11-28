/**
 * Compartir una cotización por WhatsApp.
 *
 * El link público es la única vía de envío: no se manda correo. El mensaje ya
 * viene redactado para que el cliente sólo tenga que dar "enviar" y, si no hay
 * teléfono guardado, WhatsApp abre el selector de contactos en vez de fallar.
 */

import { formatCurrency, quoteFolio } from './quoteMoney';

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
 * Mensaje listo para el cliente, con folio, título y total.
 */
export function quoteShareMessage(quote, url) {
    const clientName = quote?.client?.name || quote?.client_name || '';
    const folio = quoteFolio(quote);
    const total = formatCurrency(quote?.final_amount ?? quote?.amount ?? 0);
    const title = quote?.title ? ` · ${quote.title}` : '';

    return [
        `Hola${clientName ? ` ${clientName}` : ''}, te comparto la cotización ${folio}${title}.`,
        `Total: ${total} MXN`,
        'Puedes revisarla y aceptar los servicios que necesites aquí:',
        url,
    ].join('\n');
}

/**
 * URL final lista para `window.open`.
 */
export function quoteShareUrl(quote, url, phone = null) {
    const target = phone ?? quote?.whatsapp_phone ?? '';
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
