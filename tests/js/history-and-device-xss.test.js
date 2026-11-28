import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { initHistoryCompare, renderSampleCompareTable } from '../../resources/js/history-compare';
import { initDeviceSimulator, renderSimulatorFeedback } from '../../resources/js/device-simulator';

describe('history-compare XSS resistance (AUD-07)', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="globalToastContainer"></div>
            <button type="button" id="compareSamplesBtn" disabled>Compare samples (0/2)</button>
            <table>
                <tbody>
                    <tr data-sample='{"id":"SS-XSS-1","name":"<img src=x onerror=alert(1)>","date":"Nov 28","location":"<svg onload=alert(2)>","ph":"6.2","moisture":"45 % VWC","temperature":"28C","ec":"1.2 mS/cm","fertilizer":"Urea","valid_count":"4 of 4","assessment":"Reviewed","crops":"<b>Tomato</b>"}' data-report-url="/report/SS-XSS-1">
                        <td><input type="checkbox" class="sample-checkbox"></td>
                    </tr>
                    <tr data-sample='{"id":"SS-XSS-2","name":"Plot B","date":"Nov 28","location":"Laguna","ph":"6.4","moisture":"50 % VWC","temperature":"26C","ec":"1.0 mS/cm","fertilizer":null,"valid_count":"4 of 4","assessment":"Preliminary","crops":"Rice"}' data-report-url="javascript:alert(1)">
                        <td><input type="checkbox" class="sample-checkbox"></td>
                    </tr>
                </tbody>
            </table>
            <div id="sampleCompareModal" hidden>
                <button type="button" id="closeSampleCompareBtn">Close</button>
                <table id="sampleCompareTable"></table>
            </div>
        `;
        initHistoryCompare(document);
    });

    it('escapes untrusted sample metadata and blocks unsafe report URLs', () => {
        const boxes = document.querySelectorAll('.sample-checkbox');
        boxes[0].checked = true;
        boxes[0].dispatchEvent(new Event('change'));
        boxes[1].checked = true;
        boxes[1].dispatchEvent(new Event('change'));

        document.getElementById('compareSamplesBtn').click();

        const table = document.getElementById('sampleCompareTable');
        expect(table.querySelectorAll('img, svg, script, b').length).toBe(0);
        expect(table.textContent).toContain('<img src=x onerror=alert(1)>');
        expect(table.textContent).toContain('<svg onload=alert(2)>');

        const links = Array.from(table.querySelectorAll('a'));
        expect(links.length).toBe(1);
        expect(links[0].getAttribute('href')).toBe('/report/SS-XSS-1');
        expect(table.textContent).toContain('Invalid report URL');
    });
});

describe('device-simulator (AUD-02, AUD-30, AUD-52)', () => {
    beforeEach(() => {
        document.head.innerHTML = '<meta name="csrf-token" content="test-csrf-token">';
        document.body.innerHTML = `
            <section class="simulator-card" data-device-simulator data-simulate-url="/device/simulate" data-device-uid="ESP32-01">
                <input type="range" id="simPhSlider" value="6.4">
                <span id="simPhDisplay">6.4</span>
                <input type="range" id="simMoistureSlider" value="35">
                <span id="simMoistureDisplay">35.0%</span>
                <input type="range" id="simTempSlider" value="27">
                <span id="simTempDisplay">27.0C</span>
                <input type="range" id="simEcSlider" value="1.2">
                <span id="simEcDisplay">1.20 mS/cm</span>
                <input type="text" id="simSampleCode" value="<img src=x onerror=alert(1)>">
                <button type="button" id="sendSimulatedPacketBtn"><span>Send ESP32 Telemetry</span></button>
                <div id="simFeedbackBanner" hidden></div>
                <details id="simJsonDrawer" hidden><div id="simResponseBox"></div></details>
            </section>
            <div id="transmissionLogList"></div>
        `;
        initDeviceSimulator(document);
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('renders simulator feedback banners with textContent only', () => {
        const banner = document.getElementById('simFeedbackBanner');
        renderSimulatorFeedback(banner, {
            ok: false,
            sampleId: '<img src=x onerror=alert(1)>',
            errorText: '<img src=x onerror=alert(9)> invalid',
        });

        expect(banner.querySelectorAll('img').length).toBe(0);
        expect(banner.textContent).toContain('<img src=x onerror=alert(9)> invalid');
    });

    it('posts to /device/simulate with CSRF token, no Bearer header, and handles HTML 502 responses safely', async () => {
        global.fetch = vi.fn().mockResolvedValue({
            ok: false,
            status: 502,
            text: async () => '<html><body>502 Bad Gateway <script>alert(1)</script></body></html>',
        });

        const sendBtn = document.getElementById('sendSimulatedPacketBtn');
        sendBtn.click();

        await vi.waitFor(() => {
            expect(global.fetch).toHaveBeenCalledTimes(1);
            expect(sendBtn.disabled).toBe(false);
        });

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/device/simulate');
        expect(options.credentials).toBe('same-origin');
        expect(options.headers['X-CSRF-TOKEN']).toBe('test-csrf-token');
        expect(options.headers.Authorization).toBeUndefined();

        const sentBody = JSON.parse(options.body);
        expect(sentBody).toEqual({
            device_uid: 'ESP32-01',
            sample_id: '<img src=x onerror=alert(1)>',
            ph: 6.4,
            moisture: 35,
            temperature_c: 27,
            ec: 1.2,
        });

        const banner = document.getElementById('simFeedbackBanner');
        expect(banner.hidden).toBe(false);
        expect(banner.querySelectorAll('img, script').length).toBe(0);
        expect(banner.textContent).toContain('Unexpected non-JSON response (HTTP 502)');
    });
});
