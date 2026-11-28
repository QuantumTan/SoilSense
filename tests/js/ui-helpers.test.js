import { describe, it, expect, vi, beforeEach } from 'vitest';
import {
    validateSameOriginPath,
    sanitizeMoistureTrendSeries,
    showToast,
    copyTextToClipboard,
    registerSubmitLock,
} from '../../resources/js/ui-helpers';

describe('ui-helpers', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="globalToastContainer"></div>';
    });

    it('validates only safe same-origin paths without query/hash/external hosts', () => {
        expect(validateSameOriginPath('/report/SS-2025-018', 'http://localhost:8000')).toBe('/report/SS-2025-018');
        expect(validateSameOriginPath('http://localhost:8000/report/SS_01-a', 'http://localhost:8000')).toBe('/report/SS_01-a');
        expect(validateSameOriginPath('javascript:alert(1)', 'http://localhost:8000')).toBeNull();
        expect(validateSameOriginPath('//evil.com/report/1', 'http://localhost:8000')).toBeNull();
        expect(validateSameOriginPath('https://evil.com/report/1', 'http://localhost:8000')).toBeNull();
        expect(validateSameOriginPath('/report/SS-1?x=<script>', 'http://localhost:8000')).toBeNull();
        expect(validateSameOriginPath('/report/SS-1#hash', 'http://localhost:8000')).toBeNull();
        expect(validateSameOriginPath('', 'http://localhost:8000')).toBeNull();
    });

    it('excludes raw ADC moisture values from % trend series', () => {
        const result = sanitizeMoistureTrendSeries({
            labels: ['S1', 'S2', 'S3', 'S4'],
            moisture: [420, 58.5, 105, 62.0],
            moisture_units: ['raw index', '% VWC', '% VWC', '%'],
        });

        expect(result.moisture).toEqual([null, 58.5, null, 62.0]);
    });

    it('renders toast messages as inert textContent without XSS', () => {
        showToast('<img src=x onerror=alert(1)> saved', 'error');
        const container = document.getElementById('globalToastContainer');
        expect(container.querySelectorAll('img').length).toBe(0);
        expect(container.textContent).toContain('<img src=x onerror=alert(1)> saved');
    });

    it('handles awaited clipboard copy success and rejection cleanly', async () => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: {
                writeText: vi.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('Denied')),
            },
        });

        await expect(copyTextToClipboard('https://example.test/api/v1/readings')).resolves.toBe(true);
        await expect(copyTextToClipboard('https://example.test/api/v1/readings')).resolves.toBe(false);
    });

    it('unlocks disabled submit buttons on pageshow bfcache restore', () => {
        document.body.innerHTML = `
            <form id="testForm">
                <button type="submit" id="testBtn"><span>Save sample</span></button>
            </form>
        `;
        const form = document.getElementById('testForm');
        const btn = document.getElementById('testBtn');
        registerSubmitLock(form, btn, 'Saving...');

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(btn.disabled).toBe(true);
        expect(btn.textContent).toBe('Saving...');

        window.dispatchEvent(new Event('pageshow'));
        expect(btn.disabled).toBe(false);
        expect(btn.textContent).toBe('Save sample');
    });
});
