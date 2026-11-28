const ICON_SHAPES = {
    check: [{ tag: 'path', d: 'm5 12 4 4L19 6' }],
    checkCircle: [
        { tag: 'path', d: 'M22 11.08V12a10 10 0 1 1-5.93-9.14' },
        { tag: 'polyline', points: '22 4 12 14.01 9 11.01' },
    ],
    errorCircle: [
        { tag: 'circle', cx: '12', cy: '12', r: '10' },
        { tag: 'line', x1: '12', y1: '8', x2: '12', y2: '12' },
        { tag: 'line', x1: '12', y1: '16', x2: '12.01', y2: '16' },
    ],
    warningTriangle: [
        { tag: 'path', d: 'M10.3 3.9 1.8 18.2A2 2 0 0 0 3.5 21h17a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0Z' },
        { tag: 'path', d: 'M12 9v4' },
        { tag: 'path', d: 'M12 17h.01' },
    ],
    infoCircle: [
        { tag: 'circle', cx: '12', cy: '12', r: '10' },
        { tag: 'path', d: 'M12 16v-4' },
        { tag: 'path', d: 'M12 8h.01' },
    ],
    wifi: [
        { tag: 'path', d: 'M5 12.5a10 10 0 0 1 14 0' },
        { tag: 'path', d: 'M8.5 16a5 5 0 0 1 7 0' },
        { tag: 'circle', cx: '12', cy: '20', r: '1' },
    ],
};

const SAFE_SAME_ORIGIN_PATH_RE = /^\/[a-zA-Z0-9\-/_]+$/;
const bfcacheResetCallbacks = new Set();
let pageshowListenerAttached = false;

export function createSvgIcon(iconName, size = 18, strokeWidth = 1.8) {
    const svgNS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(svgNS, 'svg');
    svg.setAttribute('width', String(size));
    svg.setAttribute('height', String(size));
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', String(strokeWidth));
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');

    const shapes = ICON_SHAPES[iconName] || ICON_SHAPES.infoCircle;
    shapes.forEach((shapeDef) => {
        const el = document.createElementNS(svgNS, shapeDef.tag);
        Object.entries(shapeDef).forEach(([key, val]) => {
            if (key !== 'tag') {
                el.setAttribute(key, String(val));
            }
        });
        svg.appendChild(el);
    });

    return svg;
}

export function safeText(value, fallback = 'N/A') {
    if (value === null || value === undefined || value === '') {
        return fallback;
    }
    return String(value);
}

export function validateSameOriginPath(rawUrl, baseOrigin = window.location.origin) {
    if (typeof rawUrl !== 'string') return null;
    const trimmed = rawUrl.trim();
    if (!trimmed || trimmed.startsWith('//')) return null;

    try {
        const parsed = new URL(trimmed, baseOrigin);
        if (parsed.origin !== baseOrigin) return null;
        if (parsed.search || parsed.hash) return null;
        if (!SAFE_SAME_ORIGIN_PATH_RE.test(parsed.pathname)) return null;
        return parsed.pathname;
    } catch {
        return null;
    }
}

export function showToast(message, type = 'info') {
    const container = document.getElementById('globalToastContainer');
    if (!container) return;

    const toneMap = {
        success: { cls: 'success', icon: 'check' },
        error: { cls: 'error', icon: 'errorCircle' },
        warning: { cls: 'demo', icon: 'warningTriangle' },
        info: { cls: 'evidence', icon: 'infoCircle' },
    };
    const cfg = toneMap[type] || toneMap.info;

    const banner = document.createElement('div');
    banner.className = `notice ${cfg.cls} toast-banner`;
    banner.setAttribute('role', type === 'error' ? 'alert' : 'status');

    const svg = createSvgIcon(cfg.icon, 18, 1.8);

    const textWrap = document.createElement('div');
    const msgSpan = document.createElement('span');
    msgSpan.textContent = safeText(message, '');
    textWrap.appendChild(msgSpan);

    const dismissBtn = document.createElement('button');
    dismissBtn.type = 'button';
    dismissBtn.className = 'toast-dismiss';
    dismissBtn.setAttribute('aria-label', 'Dismiss notice');
    dismissBtn.textContent = 'Dismiss';
    dismissBtn.addEventListener('click', () => banner.remove());

    banner.appendChild(svg);
    banner.appendChild(textWrap);
    banner.appendChild(dismissBtn);

    container.replaceChildren(banner);
    if (typeof banner.scrollIntoView === 'function') {
        banner.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    window.setTimeout(() => {
        if (banner.parentNode) banner.remove();
    }, 6500);
}

export async function copyTextToClipboard(text, fallbackInput = null) {
    if (typeof text !== 'string' || !text.length) return false;

    if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            return false;
        }
    }

    if (fallbackInput && typeof document.execCommand === 'function') {
        try {
            fallbackInput.focus();
            fallbackInput.select();
            if (typeof fallbackInput.setSelectionRange === 'function') {
                fallbackInput.setSelectionRange(0, text.length);
            }
            return Boolean(document.execCommand('copy'));
        } catch {
            return false;
        }
    }

    return false;
}

export function attachPageshowReset(resetFn) {
    if (typeof resetFn !== 'function') return;
    bfcacheResetCallbacks.add(resetFn);
    if (!pageshowListenerAttached && typeof window !== 'undefined') {
        pageshowListenerAttached = true;
        window.addEventListener('pageshow', () => {
            bfcacheResetCallbacks.forEach((cb) => {
                try {
                    cb();
                } catch {
                    // Ignore detached DOM callbacks
                }
            });
        });
    }
}

export function registerSubmitLock(form, button, busyLabel = 'Submitting...') {
    if (!form || !button) return;

    const initialDisabled = button.disabled;
    const initialNodes = Array.from(button.childNodes).map((node) => node.cloneNode(true));

    const restore = () => {
        button.disabled = initialDisabled;
        button.removeAttribute('aria-busy');
        if (initialNodes.length > 0) {
            button.replaceChildren(...initialNodes.map((node) => node.cloneNode(true)));
        }
    };

    form.addEventListener('submit', () => {
        if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
            return;
        }
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.textContent = busyLabel;
    });

    attachPageshowReset(restore);
    return restore;
}

export function initAuthForms(root = document) {
    root.querySelectorAll('form[data-submit-lock]').forEach((form) => {
        if (form.dataset.submitLockBound === '1') return;
        form.dataset.submitLockBound = '1';
        const btn = form.querySelector('button[type="submit"]');
        const busyText = form.dataset.submitLock || 'Submitting...';
        registerSubmitLock(form, btn, busyText);
    });
}

export function isCalibratedMoistureUnit(unit) {
    if (typeof unit !== 'string') return false;
    const normalized = unit.trim().toLowerCase();
    return normalized === '% vwc' || normalized === '%' || normalized === 'percent';
}

export function sanitizeMoistureTrendSeries(trend) {
    if (!trend || typeof trend !== 'object') return trend;
    const rawValues = Array.isArray(trend.moisture) ? trend.moisture : [];
    const units = Array.isArray(trend.moisture_units) ? trend.moisture_units : null;

    const sanitizedMoisture = rawValues.map((val, idx) => {
        if (val === null || val === undefined) return null;
        const num = Number(val);
        if (!Number.isFinite(num)) return null;
        if (units) {
            if (!isCalibratedMoistureUnit(units[idx])) {
                return null;
            }
        }
        if (num < 0 || num > 100) {
            return null;
        }
        return num;
    });

    return {
        ...trend,
        moisture: sanitizedMoisture,
    };
}
