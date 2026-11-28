import { describe, it, expect, beforeEach } from 'vitest';
import { initAnalysisWizard, evaluateReadinessState } from '../../resources/js/analysis-wizard';

function mountAnalysisDom() {
    document.body.innerHTML = `
        <form id="soilTestForm">
            <input type="hidden" name="testing_method" id="testingMethodInput" value="prototype_sensor">
            <input type="hidden" name="ph" id="formPh" value="">
            <input type="hidden" name="moisture" id="formMoisture" value="">
            <input type="hidden" name="moisture_unit" id="formMoistureUnit" value="raw index">
            <input type="hidden" name="temperature" id="formTemp" value="">
            <input type="hidden" name="ec" id="formEc" value="">

            <input type="text" id="sampleName" value="North Plot">
            <input type="date" id="collectionDate" value="2026-11-28">

            <button type="button" id="tabLiveBtn" class="active" aria-selected="true">Live</button>
            <button type="button" id="tabManualBtn" aria-selected="false">Manual</button>

            <div id="liveTestSection">
                <span id="deviceStatusIcon"></span>
                <span id="deviceStatusBadge" class="badge badge-gray">Ready</span>
                <h3 id="deviceStatusHeading">Connect</h3>
                <p id="deviceStatusText">Waiting</p>
                <button type="button" id="toggleLiveTestBtn">Start live test</button>
                <div id="liveReadingsGrid" hidden></div>
            </div>

            <div id="manualTestSection" hidden>
                <input type="number" id="manualPh" value="6.5">
                <input type="number" id="manualTemp" value="26">
                <input type="number" id="manualMoisture" value="55">
                <select id="manualMoistureUnit">
                    <option value="% VWC" selected>Calibrated</option>
                    <option value="raw index">Raw</option>
                </select>
                <input type="number" id="manualEc" value="1.4">
            </div>

            <input type="checkbox" id="isDemoCheckbox" checked>

            <div id="qualityRing" style="--pct: 0;"></div>
            <b id="qualityRatio">0/5</b>
            <p id="qualityFeedback"></p>
            <p id="checkMetadata"></p>
            <p id="checkPh"></p>
            <p id="checkMoisture"></p>
            <p id="checkReadings"></p>
            <p id="checkStability"></p>

            <button type="submit" id="saveAndAssessBtn">Save &amp; see crop recommendations</button>
        </form>
    `;
    initAnalysisWizard(document);
}

describe('analysis-wizard (AUD-38, AUD-52)', () => {
    beforeEach(() => {
        mountAnalysisDom();
    });

    it('clears hidden telemetry when switching from manual back to live mode or clicking Stop test', () => {
        const tabManual = document.getElementById('tabManualBtn');
        const tabLive = document.getElementById('tabLiveBtn');
        const toggleBtn = document.getElementById('toggleLiveTestBtn');

        const formPh = document.getElementById('formPh');
        const formMoisture = document.getElementById('formMoisture');
        const formMoistureUnit = document.getElementById('formMoistureUnit');
        const formTemp = document.getElementById('formTemp');
        const formEc = document.getElementById('formEc');

        // Switch to Manual -> syncs manual inputs
        tabManual.click();
        expect(formPh.value).toBe('6.5');
        expect(formMoisture.value).toBe('55');
        expect(formMoistureUnit.value).toBe('% VWC');
        expect(formTemp.value).toBe('26');
        expect(formEc.value).toBe('1.4');

        // Switch back to Live -> clears stale manual inputs
        tabLive.click();
        expect(formPh.value).toBe('');
        expect(formMoisture.value).toBe('');
        expect(formMoistureUnit.value).toBe('raw index');
        expect(formTemp.value).toBe('');
        expect(formEc.value).toBe('');

        // Start live test -> populates simulated telemetry
        toggleBtn.click();
        expect(toggleBtn.textContent).toBe('Stop test');
        expect(formPh.value).toBe('6.2');
        expect(formEc.value).toBe('1.15');

        // Stop test -> clears simulated telemetry
        toggleBtn.click();
        expect(toggleBtn.textContent).toBe('Start live test');
        expect(formPh.value).toBe('');
        expect(formMoisture.value).toBe('');
        expect(formTemp.value).toBe('');
        expect(formEc.value).toBe('');
    });

    it('enforces physical bounds for calibrated moisture, temperature, and EC in readiness checklist', () => {
        const valid = evaluateReadinessState({
            sampleName: 'Plot A',
            collectionDate: '2026-11-28',
            ph: '6.5',
            moisture: '60',
            moistureUnit: '% VWC',
            temperature: '26',
            ec: '1.5',
            testingMethod: 'manual_entry',
            isTesting: false,
        });
        expect(valid.score).toBe(5);

        const outOfBounds = evaluateReadinessState({
            sampleName: 'Plot A',
            collectionDate: '2026-11-28',
            ph: '6.5',
            moisture: '150',
            moistureUnit: '% VWC',
            temperature: '85',
            ec: '35',
            testingMethod: 'manual_entry',
            isTesting: false,
        });
        expect(outOfBounds.moistCalibrated).toBe(false);
        expect(outOfBounds.allFour).toBe(false);
        expect(outOfBounds.score).toBe(3);
    });

    it('locks submit on submit and resets on pageshow', () => {
        const form = document.getElementById('soilTestForm');
        const saveBtn = document.getElementById('saveAndAssessBtn');

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(saveBtn.disabled).toBe(true);
        expect(saveBtn.textContent).toBe('Saving & assessing sample...');

        window.dispatchEvent(new Event('pageshow'));
        expect(saveBtn.disabled).toBe(false);
        expect(saveBtn.textContent).toContain('Save & see crop recommendations');
    });
});
