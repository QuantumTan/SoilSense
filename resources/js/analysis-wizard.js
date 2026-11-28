import { createSvgIcon, isCalibratedMoistureUnit, registerSubmitLock } from './ui-helpers';

export const SENSOR_BOUNDS = {
    ph: { min: 0, max: 14 },
    moistureCalibrated: { min: 0, max: 100 },
    moistureRaw: { min: 0, max: 1000 },
    temperature: { min: -10, max: 60 },
    ec: { min: 0, max: 30 },
};

export function isWithinRange(rawValue, min, max) {
    if (rawValue === null || rawValue === undefined) return false;
    const trimmed = String(rawValue).trim();
    if (trimmed === '') return false;
    const num = Number(trimmed);
    return Number.isFinite(num) && num >= min && num <= max;
}

export function evaluateReadinessState({
    sampleName,
    collectionDate,
    ph,
    moisture,
    moistureUnit,
    temperature,
    ec,
    testingMethod,
    isTesting,
}) {
    const metaOk = String(sampleName || '').trim().length > 0 && String(collectionDate || '').trim().length > 0;
    const phOk = isWithinRange(ph, SENSOR_BOUNDS.ph.min, SENSOR_BOUNDS.ph.max);
    const calibratedUnit = isCalibratedMoistureUnit(moistureUnit);
    const moistCalibrated = calibratedUnit && isWithinRange(moisture, SENSOR_BOUNDS.moistureCalibrated.min, SENSOR_BOUNDS.moistureCalibrated.max);
    const moistAnyValid = calibratedUnit
        ? moistCalibrated
        : isWithinRange(moisture, SENSOR_BOUNDS.moistureRaw.min, SENSOR_BOUNDS.moistureRaw.max);
    const tempOk = isWithinRange(temperature, SENSOR_BOUNDS.temperature.min, SENSOR_BOUNDS.temperature.max);
    const ecOk = isWithinRange(ec, SENSOR_BOUNDS.ec.min, SENSOR_BOUNDS.ec.max);
    const allFour = phOk && moistAnyValid && tempOk && ecOk;
    const sourceVerified = testingMethod === 'manual_entry' || Boolean(isTesting);

    const score = [metaOk, phOk, moistCalibrated, allFour, sourceVerified].filter(Boolean).length;
    const pct = Math.round((score / 5) * 100);

    return {
        metaOk,
        phOk,
        moistCalibrated,
        allFour,
        sourceVerified,
        score,
        pct,
    };
}

export function initAnalysisWizard(root = document) {
    const getById = (id) => (root.getElementById ? root.getElementById(id) : root.querySelector(`#${id}`));

    const soilTestForm = getById('soilTestForm');
    if (!soilTestForm || soilTestForm.dataset.wizardBound === '1') return;
    soilTestForm.dataset.wizardBound = '1';

    const tabLive = getById('tabLiveBtn');
    const tabManual = getById('tabManualBtn');
    const liveSection = getById('liveTestSection');
    const manualSection = getById('manualTestSection');
    const testingMethodInput = getById('testingMethodInput');
    const isDemoCheckbox = getById('isDemoCheckbox');

    const sampleName = getById('sampleName');
    const collectionDate = getById('collectionDate');
    const formPh = getById('formPh');
    const formMoisture = getById('formMoisture');
    const formMoistureUnit = getById('formMoistureUnit');
    const formTemp = getById('formTemp');
    const formEc = getById('formEc');

    const manualPh = getById('manualPh');
    const manualMoisture = getById('manualMoisture');
    const manualMoistureUnit = getById('manualMoistureUnit');
    const manualTemp = getById('manualTemp');
    const manualEc = getById('manualEc');

    const qualityRing = getById('qualityRing');
    const qualityRatio = getById('qualityRatio');
    const qualityFeedback = getById('qualityFeedback');
    const checkMetadata = getById('checkMetadata');
    const checkPh = getById('checkPh');
    const checkMoisture = getById('checkMoisture');
    const checkReadings = getById('checkReadings');
    const checkStability = getById('checkStability');

    const toggleBtn = getById('toggleLiveTestBtn');
    const statusIcon = getById('deviceStatusIcon');
    const statusBadge = getById('deviceStatusBadge');
    const statusHeading = getById('deviceStatusHeading');
    const statusText = getById('deviceStatusText');
    const readingsGrid = getById('liveReadingsGrid');
    const saveBtn = getById('saveAndAssessBtn');

    let isTesting = false;

    function setCheckState(el, ok, label) {
        if (!el) return;
        const badgeSpan = document.createElement('span');
        badgeSpan.setAttribute('aria-hidden', 'true');
        if (ok) {
            badgeSpan.className = 'check-ok';
            badgeSpan.appendChild(createSvgIcon('check', 13, 2));
        } else {
            badgeSpan.className = 'check-miss';
            badgeSpan.textContent = '-';
        }
        const textSpan = document.createElement('span');
        textSpan.textContent = label;
        el.replaceChildren(badgeSpan, textSpan);
    }

    function setDeviceBadge(toneClass, text) {
        if (!statusBadge) return;
        statusBadge.className = `badge ${toneClass}`;
        const dot = document.createElement('span');
        dot.className = 'badge-dot';
        statusBadge.replaceChildren(dot, document.createTextNode(text));
    }

    function clearHiddenTelemetry() {
        if (formPh) formPh.value = '';
        if (formMoisture) formMoisture.value = '';
        if (formMoistureUnit) formMoistureUnit.value = 'raw index';
        if (formTemp) formTemp.value = '';
        if (formEc) formEc.value = '';
    }

    function resetLivePanel() {
        isTesting = false;
        if (statusIcon) statusIcon.classList.remove('connected');
        setDeviceBadge('badge-gray', 'Ready to connect');
        if (statusHeading) statusHeading.textContent = 'Connect to ESP32-01';
        if (statusText) statusText.textContent = 'Place probes correctly, then begin a simulated connection.';
        if (toggleBtn) {
            toggleBtn.textContent = 'Start live test';
            toggleBtn.className = 'btn btn-primary';
        }
        if (readingsGrid) readingsGrid.hidden = true;
    }

    function refreshChecklist() {
        const state = evaluateReadinessState({
            sampleName: sampleName ? sampleName.value : '',
            collectionDate: collectionDate ? collectionDate.value : '',
            ph: formPh ? formPh.value : '',
            moisture: formMoisture ? formMoisture.value : '',
            moistureUnit: formMoistureUnit ? formMoistureUnit.value : 'raw index',
            temperature: formTemp ? formTemp.value : '',
            ec: formEc ? formEc.value : '',
            testingMethod: testingMethodInput ? testingMethodInput.value : 'prototype_sensor',
            isTesting,
        });

        setCheckState(checkMetadata, state.metaOk, 'Sample metadata complete');
        setCheckState(checkPh, state.phOk, 'pH reading valid (0 to 14)');
        setCheckState(checkMoisture, state.moistCalibrated, 'Calibrated moisture (% VWC, 0 to 100)');
        setCheckState(checkReadings, state.allFour, 'All 4 sensor channels within physical bounds');
        setCheckState(
            checkStability,
            state.sourceVerified,
            testingMethodInput && testingMethodInput.value === 'manual_entry'
                ? 'Manual values ready to submit'
                : 'Live telemetry stream active'
        );

        if (qualityRatio) qualityRatio.textContent = `${state.score}/5`;
        if (qualityRing) qualityRing.style.setProperty('--pct', String(state.pct));

        if (qualityFeedback) {
            if (state.score >= 5) {
                qualityFeedback.textContent = 'All readiness checks satisfied for full assessment.';
            } else if (state.score >= 3) {
                qualityFeedback.textContent = 'Ready for preliminary assessment; remaining items will be flagged.';
            } else {
                qualityFeedback.textContent = 'Complete sample measurements or start live test before saving.';
            }
        }
    }

    function syncManualToForm() {
        if (formPh && manualPh) formPh.value = manualPh.value;
        if (formMoisture && manualMoisture) formMoisture.value = manualMoisture.value;
        if (formMoistureUnit && manualMoistureUnit) formMoistureUnit.value = manualMoistureUnit.value;
        if (formTemp && manualTemp) formTemp.value = manualTemp.value;
        if (formEc && manualEc) formEc.value = manualEc.value;
        refreshChecklist();
    }

    function switchMode(mode) {
        const isManual = mode === 'manual';
        if (tabLive) {
            tabLive.classList.toggle('active', !isManual);
            tabLive.setAttribute('aria-selected', isManual ? 'false' : 'true');
        }
        if (tabManual) {
            tabManual.classList.toggle('active', isManual);
            tabManual.setAttribute('aria-selected', isManual ? 'true' : 'false');
        }
        if (liveSection) liveSection.hidden = isManual;
        if (manualSection) manualSection.hidden = !isManual;
        if (testingMethodInput) testingMethodInput.value = isManual ? 'manual_entry' : 'prototype_sensor';

        if (isManual) {
            resetLivePanel();
            if (isDemoCheckbox) isDemoCheckbox.checked = false;
            syncManualToForm();
        } else {
            resetLivePanel();
            if (isDemoCheckbox) isDemoCheckbox.checked = true;
            clearHiddenTelemetry();
            refreshChecklist();
        }
    }

    if (tabLive) tabLive.addEventListener('click', () => switchMode('live'));
    if (tabManual) tabManual.addEventListener('click', () => switchMode('manual'));

    [tabLive, tabManual].filter(Boolean).forEach((tab) => {
        tab.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                e.preventDefault();
                const next = tab === tabLive ? tabManual : tabLive;
                if (next) {
                    next.click();
                    next.focus();
                }
            }
        });
    });

    [manualPh, manualMoisture, manualMoistureUnit, manualTemp, manualEc].filter(Boolean).forEach((inp) => {
        inp.addEventListener('input', () => {
            if (testingMethodInput && testingMethodInput.value === 'manual_entry') syncManualToForm();
        });
        inp.addEventListener('change', () => {
            if (testingMethodInput && testingMethodInput.value === 'manual_entry') syncManualToForm();
        });
    });

    [sampleName, collectionDate].filter(Boolean).forEach((inp) => {
        inp.addEventListener('input', refreshChecklist);
    });

    soilTestForm.addEventListener('submit', () => {
        if (testingMethodInput && testingMethodInput.value === 'manual_entry') {
            syncManualToForm();
        }
    });

    registerSubmitLock(soilTestForm, saveBtn, 'Saving & assessing sample...');

    if (toggleBtn) {
        toggleBtn.addEventListener('click', () => {
            const nextTesting = !isTesting;
            if (nextTesting) {
                isTesting = true;
                if (statusIcon) statusIcon.classList.add('connected');
                setDeviceBadge('badge-green', 'Receiving demo data');
                if (statusHeading) statusHeading.textContent = 'ESP32-01 connected';
                if (statusText) statusText.textContent = 'Simulated 4-channel readings captured. Ready to save sample.';
                toggleBtn.textContent = 'Stop test';
                toggleBtn.className = 'btn btn-secondary';
                if (readingsGrid) readingsGrid.hidden = false;

                if (formPh) formPh.value = '6.2';
                if (formMoisture) formMoisture.value = '31';
                if (formMoistureUnit) formMoistureUnit.value = 'raw index';
                if (formTemp) formTemp.value = '28';
                if (formEc) formEc.value = '1.15';
            } else {
                resetLivePanel();
                clearHiddenTelemetry();
            }
            refreshChecklist();
        });
    }

    refreshChecklist();
}
