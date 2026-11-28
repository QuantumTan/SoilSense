import { safeText, showToast, validateSameOriginPath } from './ui-helpers';

export function renderSampleCompareTable(compareTable, selectedRows, baseOrigin = window.location.origin) {
    if (!compareTable || selectedRows.length !== 2) return;
    compareTable.replaceChildren();

    const s1 = JSON.parse(selectedRows[0].dataset.sample || '{}');
    const s2 = JSON.parse(selectedRows[1].dataset.sample || '{}');
    const safeUrl1 = validateSameOriginPath(selectedRows[0].dataset.reportUrl, baseOrigin);
    const safeUrl2 = validateSameOriginPath(selectedRows[1].dataset.reportUrl, baseOrigin);

    const fields = [
        ['Sample Name', s1.name, s2.name],
        ['Collected', s1.date, s2.date],
        ['Location', s1.location, s2.location],
        ['Soil pH', s1.ph, s2.ph],
        ['Soil Moisture', s1.moisture, s2.moisture],
        ['Soil Temperature', s1.temperature, s2.temperature],
        ['Salinity (EC)', s1.ec, s2.ec],
        ['Recommended Fertilizer', s1.fertilizer || 'Not generated', s2.fertilizer || 'Not generated'],
        ['Valid Data', s1.valid_count, s2.valid_count],
        ['Assessment Status', s1.assessment, s2.assessment],
        ['Candidate Crops', s1.crops, s2.crops],
    ];

    const thead = document.createElement('thead');
    const headRow = document.createElement('tr');
    ['Field', safeText(s1.id, 'Sample 1'), safeText(s2.id, 'Sample 2')].forEach((headingText) => {
        const th = document.createElement('th');
        th.textContent = headingText;
        headRow.appendChild(th);
    });
    thead.appendChild(headRow);

    const tbody = document.createElement('tbody');
    fields.forEach(([label, v1, v2]) => {
        const tr = document.createElement('tr');
        const th = document.createElement('th');
        th.textContent = label;
        const td1 = document.createElement('td');
        td1.textContent = safeText(v1, 'N/A');
        const td2 = document.createElement('td');
        td2.textContent = safeText(v2, 'N/A');

        tr.appendChild(th);
        tr.appendChild(td1);
        tr.appendChild(td2);
        tbody.appendChild(tr);
    });

    const footerRow = document.createElement('tr');
    const footerTh = document.createElement('th');
    footerTh.textContent = 'Full Report';
    footerRow.appendChild(footerTh);

    [
        { url: safeUrl1, id: safeText(s1.id, 'Report') },
        { url: safeUrl2, id: safeText(s2.id, 'Report') },
    ].forEach(({ url, id }) => {
        const td = document.createElement('td');
        if (url) {
            const link = document.createElement('a');
            link.href = url;
            link.className = 'btn btn-secondary btn-compact';
            link.textContent = `Open ${id}`;
            td.appendChild(link);
        } else {
            const span = document.createElement('span');
            span.className = 'field-error';
            span.textContent = 'Invalid report URL';
            td.appendChild(span);
        }
        footerRow.appendChild(td);
    });

    tbody.appendChild(footerRow);

    compareTable.appendChild(thead);
    compareTable.appendChild(tbody);
}

export function initHistoryCompare(root = document) {
    const compareTable = root.getElementById ? root.getElementById('sampleCompareTable') : root.querySelector('#sampleCompareTable');
    const modal = root.getElementById ? root.getElementById('sampleCompareModal') : root.querySelector('#sampleCompareModal');
    if (!compareTable || !modal || modal.dataset.historyBound === '1') return;
    modal.dataset.historyBound = '1';

    const getById = (id) => (root.getElementById ? root.getElementById(id) : root.querySelector(`#${id}`));
    const checkboxes = root.querySelectorAll('.sample-checkbox');
    const compareBtn = getById('compareSamplesBtn');
    const closeBtn = getById('closeSampleCompareBtn');

    let selectedRows = [];

    checkboxes.forEach((cb) => {
        cb.addEventListener('change', function onSampleToggle() {
            const row = this.closest('tr');
            if (!row) return;
            if (this.checked) {
                if (selectedRows.length < 2) {
                    selectedRows.push(row);
                } else {
                    this.checked = false;
                    if (window.SoilSenseUI) {
                        window.SoilSenseUI.toast('You can compare a maximum of 2 samples side by side.', 'warning');
                    } else {
                        showToast('You can compare a maximum of 2 samples side by side.', 'warning');
                    }
                }
            } else {
                selectedRows = selectedRows.filter((r) => r !== row);
            }

            if (compareBtn) {
                compareBtn.textContent = `Compare samples (${selectedRows.length}/2)`;
                compareBtn.disabled = selectedRows.length !== 2;
            }
        });
    });

    function openModal() {
        if (selectedRows.length !== 2) return;
        renderSampleCompareTable(compareTable, selectedRows);
        modal.hidden = false;
        if (closeBtn) closeBtn.focus();
    }

    function closeModal() {
        modal.hidden = true;
        if (compareBtn) compareBtn.focus();
    }

    if (compareBtn) compareBtn.addEventListener('click', openModal);
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.hidden) closeModal();
    });
}
