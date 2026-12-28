/**
 * Datos legibles del dispositivo que acepta una cotización.
 *
 * Se guardan junto a la aceptación como evidencia (además de la IP y el
 * User-Agent que registra el servidor). Usa User-Agent Client Hints cuando el
 * navegador los expone y cae al User-Agent clásico cuando no.
 */

const LIMIT = 160;

const clean = (value) => {
    if (value === null || value === undefined) return null;

    const text = String(value).trim();

    return text === '' ? null : text.slice(0, LIMIT);
};

const parseUserAgent = (ua = '') => {
    const isIPad = /iPad/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
    const isIPhone = /iPhone|iPod/.test(ua);
    const isAndroid = /Android/.test(ua);
    const isMobile = /Mobi/.test(ua);

    let type = 'Escritorio';
    if (isIPad || (isAndroid && !isMobile)) type = 'Tablet';
    else if (isIPhone || isAndroid || isMobile) type = 'Móvil';

    let browser = null;
    const browserMatchers = [
        [/Edg(?:e|A|iOS)?\/([\d.]+)/, 'Edge'],
        [/OPR\/([\d.]+)/, 'Opera'],
        [/Firefox\/([\d.]+)/, 'Firefox'],
        [/Chrome\/([\d.]+)/, 'Chrome'],
        [/Version\/([\d.]+).*Safari\//, 'Safari'],
        [/Safari\/([\d.]+)/, 'Safari'],
    ];

    for (const [pattern, name] of browserMatchers) {
        const match = ua.match(pattern);

        if (match) {
            browser = `${name} ${match[1].split('.').slice(0, 2).join('.')}`;
            break;
        }
    }

    let os = null;
    if (/Windows NT/.test(ua)) os = 'Windows';
    else if (isIPad || isIPhone) os = 'iOS';
    else if (isAndroid) {
        const match = ua.match(/Android\s([\d.]+)/);
        os = match ? `Android ${match[1].split('.').slice(0, 2).join('.')}` : 'Android';
    } else if (/Mac OS X/.test(ua)) {
        const match = ua.match(/Mac OS X\s([\d_]+)/);
        os = match ? `macOS ${match[1].replace(/_/g, '.').split('.').slice(0, 2).join('.')}` : 'macOS';
    } else if (/CrOS/.test(ua)) os = 'ChromeOS';
    else if (/Linux/.test(ua)) os = 'Linux';

    let model = null;
    if (isIPad) model = 'iPad';
    else if (isIPhone) model = 'iPhone';
    else if (isAndroid) {
        const match = ua.match(/Android[^;]*;\s*([^;)]+?)(?:\s+Build|\))/);
        model = match ? match[1].trim() : null;
    }

    return { type, browser, os, model };
};

export const collectDeviceInfo = async () => {
    if (typeof window === 'undefined' || typeof navigator === 'undefined') {
        return null;
    }

    const parsed = parseUserAgent(navigator.userAgent || '');
    let hints = null;

    try {
        if (navigator.userAgentData?.getHighEntropyValues) {
            hints = await navigator.userAgentData.getHighEntropyValues([
                'model',
                'platform',
                'platformVersion',
                'fullVersionList',
            ]);
        }
    } catch {
        hints = null;
    }

    let os = parsed.os;

    if (hints?.platform) {
        const platform = hints.platform;
        const version = clean(hints.platformVersion);

        if (platform === 'Windows') {
            // Windows 11 reporta versión mayor >= 13; Windows 10 reporta 1-10.
            const major = parseInt(String(hints.platformVersion || '0').split('.')[0], 10);
            os = major >= 13 ? 'Windows 11' : 'Windows 10';
        } else if (platform === 'Android' && version) {
            os = `Android ${version.split('.').slice(0, 2).join('.')}`;
        } else if (platform === 'macOS' && version) {
            os = `macOS ${version.split('.').slice(0, 2).join('.')}`;
        } else if (platform === 'iOS' && version) {
            os = `iOS ${version}`;
        } else if (platform === 'Chrome OS') {
            os = 'ChromeOS';
        } else if (!os) {
            os = platform;
        }
    }

    let browser = parsed.browser;

    if (hints?.fullVersionList?.length) {
        const preferred = ['Microsoft Edge', 'Google Chrome', 'Opera', 'Chromium'];
        const full = preferred
            .map((brand) => hints.fullVersionList.find((entry) => entry.brand === brand))
            .find(Boolean);

        if (full) {
            browser = `${full.brand === 'Google Chrome' ? 'Chrome' : full.brand} ${String(full.version).split('.').slice(0, 2).join('.')}`;
        }
    }

    const screen = window.screen
        ? `${window.screen.width}×${window.screen.height}${window.devicePixelRatio ? ` @${window.devicePixelRatio}x` : ''}`
        : null;

    let timezone = null;

    try {
        timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || null;
    } catch {
        timezone = null;
    }

    return {
        type: parsed.type,
        os: clean(os),
        browser: clean(browser),
        model: clean(hints?.model || parsed.model),
        platform: clean(hints?.platform || navigator.platform),
        screen: clean(screen),
        language: clean(navigator.language),
        timezone: clean(timezone),
    };
};
