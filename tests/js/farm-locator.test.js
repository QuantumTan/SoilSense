import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { initFarmLocators, isValidCoordPair } from '../../resources/js/farm-locator';

function mountLocatorDom() {
    document.body.innerHTML = `
        <input type="text" id="locName" value="Old Farm Label">
        <input type="number" id="locLat" value="">
        <input type="number" id="locLon" value="">
        <div
            class="farm-locator"
            data-farm-locator
            data-lat-target="locLat"
            data-lon-target="locLon"
            data-location-target="locName"
            data-search-url="/locations/search"
            data-reverse-url="/locations/reverse"
        >
            <div class="locator-search-wrap">
                <input type="text" data-locator-search aria-expanded="false">
                <ul id="fl-listbox" class="locator-dropdown" data-locator-dropdown hidden></ul>
            </div>
            <button type="button" data-locator-gps>
                <span data-locator-gps-label>Use my GPS location</span>
            </button>
            <div class="locator-status" data-locator-status>
                <span data-locator-status-text>Default status</span>
            </div>
        </div>
        <div id="outsideEl">Outside</div>
    `;
    initFarmLocators(document);
}

describe('farm-locator (AUD-37)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        Object.defineProperty(window, 'isSecureContext', {
            configurable: true,
            value: true,
        });
        mountLocatorDom();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    it('validates coordinate ranges in helper and manual sync', () => {
        expect(isValidCoordPair(14.1699, 121.2441)).toBe(true);
        expect(isValidCoordPair(-90, 180)).toBe(true);
        expect(isValidCoordPair(91, 121)).toBe(false);
        expect(isValidCoordPair(14, -181)).toBe(false);

        const latInput = document.getElementById('locLat');
        const lonInput = document.getElementById('locLon');
        const statusBox = document.querySelector('[data-locator-status]');
        const statusText = document.querySelector('[data-locator-status-text]');

        latInput.value = '95';
        lonInput.value = '200';
        latInput.dispatchEvent(new Event('change'));
        expect(statusBox.classList.contains('is-error')).toBe(true);
        expect(statusText.textContent).toContain('-90 to 90');

        latInput.value = '14.1699';
        lonInput.value = '121.2441';
        lonInput.dispatchEvent(new Event('change'));
        expect(statusBox.classList.contains('is-locked')).toBe(true);
        expect(statusText.textContent).toContain('14.1699, 121.2441');

        latInput.value = '';
        lonInput.value = '';
        latInput.dispatchEvent(new Event('change'));
        expect(statusBox.classList.contains('is-locked')).toBe(false);
        expect(statusBox.classList.contains('is-error')).toBe(false);
    });

    it('displays inline warning/error state on HTTP 503 and degraded search payloads', async () => {
        const searchInput = document.querySelector('[data-locator-search]');
        const dropdown = document.querySelector('[data-locator-dropdown]');
        const statusBox = document.querySelector('[data-locator-status]');

        global.fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 503,
            json: async () => ({ results: [], degraded: true, message: 'Geocoding upstream down' }),
        });

        searchInput.value = 'Los Banos';
        searchInput.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);

        expect(dropdown.hidden).toBe(false);
        expect(dropdown.textContent).toContain('Geocoding upstream down');
        expect(statusBox.classList.contains('is-warning')).toBe(true);

        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({ results: [], degraded: true }),
        });

        searchInput.value = 'Bukidnon';
        searchInput.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);

        expect(dropdown.hidden).toBe(false);
        expect(dropdown.textContent.toLowerCase()).toContain('degraded');
        expect(statusBox.classList.contains('is-warning')).toBe(true);
    });

    it('cancels pending debounce timer and aborts active fetch on Escape and click-outside', async () => {
        const searchInput = document.querySelector('[data-locator-search]');
        const dropdown = document.querySelector('[data-locator-dropdown]');
        let capturedSignal = null;

        global.fetch = vi.fn().mockImplementation((_url, opts) => {
            capturedSignal = opts.signal;
            return new Promise((_resolve, reject) => {
                opts.signal.addEventListener('abort', () => {
                    const err = new Error('Aborted');
                    err.name = 'AbortError';
                    reject(err);
                });
            });
        });

        // Escape cancels pending debounce before fetch fires
        searchInput.value = 'Davao';
        searchInput.dispatchEvent(new Event('input'));
        searchInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await vi.advanceTimersByTimeAsync(350);
        expect(global.fetch).not.toHaveBeenCalled();

        // Click outside aborts in-flight fetch
        searchInput.value = 'Iloilo';
        searchInput.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(capturedSignal.aborted).toBe(false);

        document.getElementById('outsideEl').dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(capturedSignal.aborted).toBe(true);
        expect(dropdown.hidden).toBe(true);
    });

    it('warns cleanly when geolocation runs in an insecure context', () => {
        Object.defineProperty(window, 'isSecureContext', {
            configurable: true,
            value: false,
        });
        const gpsBtn = document.querySelector('[data-locator-gps]');
        const statusBox = document.querySelector('[data-locator-status]');
        const statusText = document.querySelector('[data-locator-status-text]');

        gpsBtn.click();
        expect(statusBox.classList.contains('is-warning')).toBe(true);
        expect(statusText.textContent).toContain('HTTPS or localhost');
    });

    it('resets stale locationInput to Field (lat, lon) when reverse lookup fails and guards stale tokens', async () => {
        const gpsBtn = document.querySelector('[data-locator-gps]');
        const searchInput = document.querySelector('[data-locator-search]');
        const latInput = document.getElementById('locLat');
        const lonInput = document.getElementById('locLon');
        const locInput = document.getElementById('locName');

        let geoSuccessCb = null;
        Object.defineProperty(navigator, 'geolocation', {
            configurable: true,
            value: {
                getCurrentPosition: vi.fn((success) => {
                    geoSuccessCb = success;
                }),
            },
        });

        global.fetch = vi.fn().mockRejectedValue(new Error('Network down'));

        gpsBtn.click();
        expect(gpsBtn.disabled).toBe(true);
        await geoSuccessCb({ coords: { latitude: 14.1699, longitude: 121.2441 } });

        expect(latInput.value).toBe('14.1699');
        expect(lonInput.value).toBe('121.2441');
        expect(locInput.value).toBe('Field (14.1699, 121.2441)');
        expect(gpsBtn.disabled).toBe(false);

        // Now test stale GPS callback ignored after user selects a search result
        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({
                results: [
                    { label: 'Baguio, Benguet, Philippines', latitude: 16.4023, longitude: 120.596, country_code: 'PH' },
                ],
            }),
        });

        gpsBtn.click();
        searchInput.value = 'Baguio';
        searchInput.dispatchEvent(new Event('input'));
        await vi.advanceTimersByTimeAsync(350);

        searchInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        expect(locInput.value).toBe('Baguio, Benguet, Philippines');
        expect(gpsBtn.disabled).toBe(false);

        // Stale GPS resolves late — must NOT overwrite Baguio
        await geoSuccessCb({ coords: { latitude: 8.0, longitude: 125.0 } });
        expect(locInput.value).toBe('Baguio, Benguet, Philippines');
        expect(latInput.value).toBe('16.4023');
    });
});
