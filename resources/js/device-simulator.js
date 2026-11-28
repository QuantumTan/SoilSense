import { attachPageshowReset, createSvgIcon, safeText } from './ui-helpers';

const SIMULATE_TIMEOUT_MS = 15000;

export function renderSimulatorFeedback(feedbackBanner, { ok, sampleId, statusText, errorText }) {
    if (!feedbackBanner) return;
    feedbackBanner.replaceChildren();

    if (ok) {
        feedbackBanner.className = 'sim-feedback-toast success';
        feedbackBanner.setAttribute('role', 'status');
        feedbackBanner.appendChild(createSvgIcon('checkCircle', 18, 2));

        const span = document.createElement('span');
        span.appendChild(document.createTextNode('Telemetry Ingested! Sample '));
        const bSample = document.createElement('b');
        bSample.textContent = safeText(sampleId, 'Unknown');
        span.appendChild(bSample);
        span.appendChild(document.createTextNode(' updated to '));
        const bStatus = document.createElement('b');
        bStatus.textContent = safeText(statusText, 'reviewed');
        span.appendChild(bStatus);
        span.appendChild(document.createTextNode('.'));
        feedbackBanner.appendChild(span);
    } else {
        feedbackBanner.className = 'sim-feedback-toast error';
        feedbackBanner.setAttribute('role', 'alert');
        feedbackBanner.appendChild(createSvgIcon('errorCircle', 18, 2));

        const span = document.createElement('span');
        span.textContent = `Transmission Rejected: ${safeText(errorText, 'Validation error')}`;
        feedbackBanner.appendChild(span);
    }

    feedbackBanner.hidden = false;
}

export function initDeviceSimulator(root = document) {
    const getById = (id) => (root.getElementById ? root.getElementById(id) : root.querySelector(`#${id}`));

    const simulatorCard = root.querySelector('[data-device-simulator]');
    if (!simulatorCard || simulatorCard.dataset.simulatorBound === '1') return;
    simulatorCard.dataset.simulatorBound = '1';

    const switcher = getById('stateSwitcher');
    const heroCard = getById('deviceHeroCard');
    const badge = getById('deviceHeroBadge');
    const text = getById('deviceHeroText');
    const actionBtn = getById('deviceHeroActionBtn');
    const apiPanel = getById('apiStatusPanel');
    const logList = getById('transmissionLogList');

    const states = {
        online: {
            className: 'device-hero card state-online',
            badgeClass: 'badge badge-green',
            badgeLabel: 'Online · preview',
            text: 'Previewing healthy online connection state.',
            btnText: 'View API details',
        },
        offline: {
            className: 'device-hero card state-offline',
            badgeClass: 'badge badge-gray',
            badgeLabel: 'Offline · preview',
            text: 'No recent communication. Last state is not assumed current.',
            btnText: 'Check API status',
        },
        error: {
            className: 'device-hero card state-error',
            badgeClass: 'badge badge-red',
            badgeLabel: 'Sensor error · preview',
            text: 'Moisture sensor returned an invalid raw value.',
            btnText: 'Inspect API panel',
        },
    };

    if (switcher && heroCard && badge && text && actionBtn) {
        switcher.querySelectorAll('button').forEach((btn) => {
            btn.addEventListener('click', function onStateSelect() {
                switcher.querySelectorAll('button').forEach((b) => {
                    b.classList.remove('active');
                    b.setAttribute('aria-pressed', 'false');
                });
                this.classList.add('active');
                this.setAttribute('aria-pressed', 'true');

                const state = this.getAttribute('data-state');
                const conf = states[state];
                if (!conf) return;

                heroCard.className = conf.className;
                badge.className = conf.badgeClass;
                const dot = document.createElement('span');
                dot.className = 'badge-dot';
                badge.replaceChildren(dot, document.createTextNode(conf.badgeLabel));
                text.textContent = conf.text;
                actionBtn.textContent = conf.btnText;
            });
        });

        actionBtn.addEventListener('click', () => {
            if (!apiPanel) return;
            if (typeof apiPanel.scrollIntoView === 'function') {
                apiPanel.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            apiPanel.classList.add('highlight-ring');
            window.setTimeout(() => apiPanel.classList.remove('highlight-ring'), 1600);
        });
    }

    const logFilter = getById('transmissionLogFilter');
    function applyLogFilter() {
        if (!logFilter || !logList) return;
        const val = logFilter.value;
        logList.querySelectorAll('.log-row').forEach((row) => {
            row.style.display = val === 'warnings' && row.getAttribute('data-type') !== 'warning' ? 'none' : 'grid';
        });
    }
    if (logFilter) logFilter.addEventListener('change', applyLogFilter);

    const phSlider = getById('simPhSlider');
    const phDisplay = getById('simPhDisplay');
    const moistureSlider = getById('simMoistureSlider');
    const moistureDisplay = getById('simMoistureDisplay');
    const tempSlider = getById('simTempSlider');
    const tempDisplay = getById('simTempDisplay');
    const ecSlider = getById('simEcSlider');
    const ecDisplay = getById('simEcDisplay');
    const sendBtn = getById('sendSimulatedPacketBtn');
    const responseBox = getById('simResponseBox');
    const jsonDrawer = getById('simJsonDrawer');
    const feedbackBanner = getById('simFeedbackBanner');
    const sampleCodeInput = getById('simSampleCode');

    function setSendButtonReady() {
        if (!sendBtn) return;
        sendBtn.disabled = false;
        sendBtn.removeAttribute('aria-busy');
        const span = document.createElement('span');
        span.textContent = 'Send ESP32 Telemetry';
        sendBtn.replaceChildren(createSvgIcon('wifi', 16, 2), span);
    }

    attachPageshowReset(setSendButtonReady);

    function updateDisplays() {
        if (phSlider && phDisplay) {
            const v = parseFloat(phSlider.value).toFixed(1);
            phDisplay.textContent = v;
            phSlider.setAttribute('aria-valuetext', `${v} pH`);
        }
        if (moistureSlider && moistureDisplay) {
            const v = `${parseFloat(moistureSlider.value).toFixed(1)}%`;
            moistureDisplay.textContent = v;
            moistureSlider.setAttribute('aria-valuetext', v);
        }
        if (tempSlider && tempDisplay) {
            const v = `${parseFloat(tempSlider.value).toFixed(1)}°C`;
            tempDisplay.textContent = v;
            tempSlider.setAttribute('aria-valuetext', v);
        }
        if (ecSlider && ecDisplay) {
            const v = `${parseFloat(ecSlider.value).toFixed(2)} mS/cm`;
            ecDisplay.textContent = v;
            ecSlider.setAttribute('aria-valuetext', v);
        }
    }

    function prependLogEntry(isError, label, detail) {
        if (!logList) return;
        const nowStr = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
        const row = document.createElement('div');
        row.className = 'log-row';
        row.setAttribute('data-type', isError ? 'warning' : 'info');

        const dot = document.createElement('span');
        dot.className = `log-dot ${isError ? 'amber' : ''}`.trim();
        dot.setAttribute('aria-hidden', 'true');

        const timeB = document.createElement('b');
        timeB.textContent = nowStr;

        const labelSpan = document.createElement('span');
        labelSpan.textContent = safeText(label, '');

        const detailSmall = document.createElement('small');
        detailSmall.textContent = safeText(detail, '');

        row.appendChild(dot);
        row.appendChild(timeB);
        row.appendChild(labelSpan);
        row.appendChild(detailSmall);

        logList.prepend(row);
        applyLogFilter();
    }

    if (phSlider && sendBtn) {
        phSlider.addEventListener('input', updateDisplays);
        if (moistureSlider) moistureSlider.addEventListener('input', updateDisplays);
        if (tempSlider) tempSlider.addEventListener('input', updateDisplays);
        if (ecSlider) ecSlider.addEventListener('input', updateDisplays);

        simulatorCard.querySelectorAll('.sim-preset-btn').forEach((btn) => {
            btn.addEventListener('click', function onPreset() {
                phSlider.value = this.getAttribute('data-ph');
                if (moistureSlider) moistureSlider.value = this.getAttribute('data-moisture');
                if (tempSlider) tempSlider.value = this.getAttribute('data-temp');
                if (ecSlider) ecSlider.value = this.getAttribute('data-ec');
                updateDisplays();
            });
        });

        sendBtn.addEventListener('click', async () => {
            const simulateUrl = simulatorCard.dataset.simulateUrl || '/device/simulate';
            const deviceUid = simulatorCard.dataset.deviceUid || 'ESP32-01';
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            sendBtn.disabled = true;
            sendBtn.setAttribute('aria-busy', 'true');
            const busySpan = document.createElement('span');
            busySpan.textContent = 'Transmitting...';
            sendBtn.replaceChildren(busySpan);

            if (feedbackBanner) feedbackBanner.hidden = true;

            const payload = {
                device_uid: deviceUid,
                sample_id: (sampleCodeInput ? sampleCodeInput.value.trim() : '') || 'SS-2025-018',
                ph: parseFloat(phSlider.value),
                moisture: moistureSlider ? parseFloat(moistureSlider.value) : null,
                temperature_c: tempSlider ? parseFloat(tempSlider.value) : null,
                ec: ecSlider ? parseFloat(ecSlider.value) : null,
            };

            const controller = new AbortController();
            const timeoutId = window.setTimeout(() => controller.abort(), SIMULATE_TIMEOUT_MS);

            try {
                const res = await fetch(simulateUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify(payload),
                    signal: controller.signal,
                });

                const rawText = await res.text();
                let json = null;
                try {
                    json = rawText ? JSON.parse(rawText) : {};
                } catch {
                    json = {
                        error: `Unexpected non-JSON response (HTTP ${res.status})`,
                        raw_excerpt: rawText.slice(0, 300),
                    };
                }

                if (res.ok && json && json.success !== false) {
                    const statusLabel = json?.data?.assessment?.status ?? 'reviewed';
                    renderSimulatorFeedback(feedbackBanner, {
                        ok: true,
                        sampleId: payload.sample_id,
                        statusText: statusLabel,
                    });
                    prependLogEntry(
                        false,
                        `Simulated packet accepted (${payload.sample_id})`,
                        '4 of 4 calibrated channels stored'
                    );
                } else {
                    const errMsg = json?.error || json?.message || `HTTP ${res.status}`;
                    renderSimulatorFeedback(feedbackBanner, {
                        ok: false,
                        sampleId: payload.sample_id,
                        errorText: errMsg,
                    });
                    prependLogEntry(true, `Packet rejected (${payload.sample_id})`, errMsg);
                }

                if (jsonDrawer) {
                    jsonDrawer.hidden = false;
                    jsonDrawer.open = true;
                }
                if (responseBox) {
                    responseBox.textContent = `// HTTP ${res.status} Response\n` + JSON.stringify(json, null, 2);
                    responseBox.style.color = res.ok ? '#4ade80' : '#f87171';
                }
            } catch (err) {
                const msg =
                    err && err.name === 'AbortError'
                        ? 'Request timed out after 15 seconds. Please retry.'
                        : `Network Error: ${safeText(err?.message, 'Unable to reach server')}`;
                renderSimulatorFeedback(feedbackBanner, {
                    ok: false,
                    sampleId: payload.sample_id,
                    errorText: msg,
                });
                prependLogEntry(true, `Packet failed (${payload.sample_id})`, msg);
            } finally {
                window.clearTimeout(timeoutId);
                setSendButtonReady();
            }
        });
    }
}
