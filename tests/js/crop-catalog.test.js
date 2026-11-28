import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { initCropCatalog, sortCropCards, renderCropCompareTable } from '../../resources/js/crop-catalog';

function mountCropsDom() {
    document.body.innerHTML = `
        <div id="globalToastContainer"></div>
        <button type="button" id="compareCountBtn" disabled>Compare crops (0/3)</button>
        <div id="cropPresetBar">
            <button type="button" class="crop-chip is-active" data-preset="all" aria-pressed="true">All crops (4)</button>
            <button type="button" class="crop-chip" data-preset="best_suitable" aria-pressed="false">Best &amp; Suitable Only (2)</button>
            <button type="button" class="crop-chip" data-preset="strong_match" aria-pressed="false">Strong Match</button>
            <button type="button" class="crop-chip" data-preset="ml_match" aria-pressed="false">ML + Climate Picks</button>
            <button type="button" class="crop-chip" data-preset="sea_focus" aria-pressed="false">Southeast Asian Crops</button>
        </div>
        <input type="text" id="cropSearchInput">
        <select id="statusFilter">
            <option value="All">All statuses</option>
            <option value="BestAndSuitable">Best &amp; Suitable Only</option>
            <option value="Strong Match">Strong Match</option>
            <option value="Potential Match">Potential Match</option>
            <option value="Limited Match">Limited Match</option>
            <option value="Insufficient Data">Insufficient Data</option>
        </select>
        <select id="categoryFilter">
            <option value="All">All crop categories</option>
            <option value="Leafy vegetables">Leafy vegetables</option>
            <option value="Fruit vegetables">Fruit vegetables</option>
        </select>
        <select id="sortFilter">
            <option value="completeness">Sort: Match score</option>
            <option value="combined">Sort: Combined fit (FAO + ML)</option>
            <option value="name">Crop name (A-Z)</option>
        </select>
        <b id="visibleCount">4 crops</b>
        <div id="cropsGridContainer">
            <div class="crop-card-wrapper" data-name="eggplant" data-crop-label="Eggplant" data-scientific="Solanum melongena" data-status="Limited Match" data-category="Fruit vegetables" data-score="78.8" data-combined-score="82.0" data-ml-match="0" data-sea="1" data-ph="pH 5.5-6.8" data-temp="22-32C" data-moisture="45-75%" data-ec="<= 2.5 mS/cm" data-support="pH ok" data-limit="Dry">
                <input type="checkbox" class="crop-compare-checkbox" value="Eggplant">
            </div>
            <div class="crop-card-wrapper" data-name="tomato" data-crop-label="Tomato" data-scientific="Solanum lycopersicum" data-status="Potential Match" data-category="Fruit vegetables" data-score="73.8" data-combined-score="74.0" data-ml-match="1" data-sea="0" data-ph="pH 5.5-7.5" data-temp="18-30C" data-moisture="45-75%" data-ec="<= 2.5 mS/cm" data-support="pH ok" data-limit="Uncalibrated">
                <input type="checkbox" class="crop-compare-checkbox" value="Tomato">
            </div>
            <div class="crop-card-wrapper" data-name="pechay" data-crop-label="Pechay" data-scientific="Brassica rapa" data-status="Strong Match" data-category="Leafy vegetables" data-score="92.0" data-combined-score="95.0" data-ml-match="1" data-sea="1" data-ph="pH 6.0-7.5" data-temp="18-28C" data-moisture="50-80%" data-ec="<= 2.0 mS/cm" data-support="All align" data-limit="None">
                <input type="checkbox" class="crop-compare-checkbox" value="Pechay">
            </div>
            <div class="crop-card-wrapper" data-name="xss-crop" data-crop-label="<img src=x onerror=alert(1)>" data-scientific="<script>alert(2)</script>" data-status="Insufficient Data" data-category="Leafy vegetables" data-score="0" data-combined-score="0" data-ml-match="0" data-sea="0" data-ph="Pending" data-temp="N/A" data-moisture="N/A" data-ec="N/A" data-support="<img src=y onerror=alert(3)>" data-limit="<b>Missing</b>">
                <input type="checkbox" class="crop-compare-checkbox" value="XSS">
            </div>
        </div>
        <div id="cropsEmptyState" hidden></div>
        <button type="button" id="resetCropFiltersBtn">Reset filters</button>
        <button type="button" id="compareSelectedBtn" disabled>Compare selected crops</button>
        <div id="cropCompareModal" hidden>
            <button type="button" id="closeCropCompareBtn">Close</button>
            <table id="cropCompareTable"></table>
        </div>
    `;
    initCropCatalog(document);
}

describe('crop-catalog (AUD-30, AUD-34, AUD-40, AUD-45)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        mountCropsDom();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('sorts crops by tier precedence before numeric score', () => {
        const container = document.getElementById('cropsGridContainer');
        const orderedNames = Array.from(container.children).map((el) => el.getAttribute('data-name'));
        // Strong Match (Pechay 92) > Potential Match (Tomato 73.8) > Limited Match (Eggplant 78.8) > Insufficient Data
        expect(orderedNames).toEqual(['pechay', 'tomato', 'eggplant', 'xss-crop']);

        const sortedCombined = sortCropCards(container.children, 'combined').map((el) => el.getAttribute('data-name'));
        expect(sortedCombined).toEqual(['pechay', 'tomato', 'eggplant', 'xss-crop']);

        const sortedAlpha = sortCropCards(container.children, 'name').map((el) => el.getAttribute('data-name'));
        expect(sortedAlpha).toEqual(['eggplant', 'pechay', 'tomato', 'xss-crop']);
    });

    it('clears activePreset when status dropdown switches to Limited Match, Potential Match, or Insufficient Data', () => {
        const strongChip = document.querySelector('[data-preset="strong_match"]');
        const allChip = document.querySelector('[data-preset="all"]');
        const statusFilter = document.getElementById('statusFilter');
        const visibleCount = document.getElementById('visibleCount');
        const emptyState = document.getElementById('cropsEmptyState');

        strongChip.click();
        expect(strongChip.classList.contains('is-active')).toBe(true);
        expect(visibleCount.textContent).toBe('1 crop');

        statusFilter.value = 'Limited Match';
        statusFilter.dispatchEvent(new Event('change'));
        expect(strongChip.classList.contains('is-active')).toBe(false);
        expect(allChip.classList.contains('is-active')).toBe(true);
        expect(visibleCount.textContent).toBe('1 crop');
        expect(emptyState.hidden).toBe(true);

        statusFilter.value = 'Potential Match';
        statusFilter.dispatchEvent(new Event('change'));
        expect(visibleCount.textContent).toBe('1 crop');

        statusFilter.value = 'Insufficient Data';
        statusFilter.dispatchEvent(new Event('change'));
        expect(visibleCount.textContent).toBe('1 crop');
    });

    it('debounces search input by 150ms', async () => {
        const searchInput = document.getElementById('cropSearchInput');
        const visibleCount = document.getElementById('visibleCount');

        searchInput.value = 'tomato';
        searchInput.dispatchEvent(new Event('input'));
        expect(visibleCount.textContent).toBe('4 crops');

        await vi.advanceTimersByTimeAsync(160);
        expect(visibleCount.textContent).toBe('1 crop');
    });

    it('renders crop comparison table via textContent without XSS injection', () => {
        const checkboxes = document.querySelectorAll('.crop-compare-checkbox');
        checkboxes[2].checked = true;
        checkboxes[2].dispatchEvent(new Event('change'));
        checkboxes[3].checked = true;
        checkboxes[3].dispatchEvent(new Event('change'));

        document.getElementById('compareSelectedBtn').click();

        const table = document.getElementById('cropCompareTable');
        expect(document.getElementById('cropCompareModal').hidden).toBe(false);
        expect(table.querySelectorAll('img, script, b').length).toBe(0);
        expect(table.textContent).toContain('<img src=x onerror=alert(1)>');
        expect(table.textContent).toContain('<script>alert(2)</script>');
    });
});
