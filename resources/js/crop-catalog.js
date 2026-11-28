import { registerSubmitLock, safeText, showToast } from './ui-helpers';

export const TIER_PRECEDENCE = {
    'Strong Match': 4,
    'Potential Match': 3,
    'Limited Match': 2,
    'Insufficient Data': 1,
};

export function getTierRank(status) {
    return TIER_PRECEDENCE[status] || 0;
}

export function sortCropCards(cards, sortBy = 'completeness') {
    const list = Array.from(cards);
    list.sort((a, b) => {
        const aName = a.getAttribute('data-name') || '';
        const bName = b.getAttribute('data-name') || '';

        if (sortBy === 'name') {
            return aName.localeCompare(bName);
        }

        const aTier = getTierRank(a.getAttribute('data-status'));
        const bTier = getTierRank(b.getAttribute('data-status'));
        if (bTier !== aTier) {
            return bTier - aTier;
        }

        const scoreAttr = sortBy === 'combined' ? 'data-combined-score' : 'data-score';
        const aScore = parseFloat(a.getAttribute(scoreAttr)) || 0;
        const bScore = parseFloat(b.getAttribute(scoreAttr)) || 0;
        if (bScore !== aScore) {
            return bScore - aScore;
        }

        return aName.localeCompare(bName);
    });
    return list;
}

export function renderCropCompareTable(compareTable, selectedCrops) {
    if (!compareTable) return;
    compareTable.replaceChildren();

    const rows = [
        { label: 'Scientific name', key: 'scientific' },
        { label: 'Suitability tier', key: 'status' },
        { label: 'Match score', key: 'score', fmt: (v) => (v && v !== '0' ? `${v}%` : 'Pending') },
        { label: 'Soil pH range', key: 'ph' },
        { label: 'Temperature range', key: 'temp' },
        { label: 'Moisture range', key: 'moisture' },
        { label: 'Max salinity (EC)', key: 'ec' },
        { label: 'Supporting factors', key: 'support' },
        { label: 'Limiting factors', key: 'limit' },
    ];

    const thead = document.createElement('thead');
    const headRow = document.createElement('tr');
    const attrHead = document.createElement('th');
    attrHead.textContent = 'Attribute';
    headRow.appendChild(attrHead);

    selectedCrops.forEach((wrapper) => {
        const th = document.createElement('th');
        th.textContent = safeText(wrapper.dataset.cropLabel, 'Crop');
        headRow.appendChild(th);
    });
    thead.appendChild(headRow);

    const tbody = document.createElement('tbody');
    rows.forEach((rowDef) => {
        const tr = document.createElement('tr');
        const th = document.createElement('th');
        th.textContent = rowDef.label;
        tr.appendChild(th);

        selectedCrops.forEach((wrapper) => {
            const td = document.createElement('td');
            const raw = safeText(wrapper.dataset[rowDef.key], 'N/A');
            td.textContent = rowDef.fmt ? rowDef.fmt(raw) : raw;
            tr.appendChild(td);
        });

        tbody.appendChild(tr);
    });

    compareTable.appendChild(thead);
    compareTable.appendChild(tbody);
}

export function initCropCatalog(root = document) {
    const container = root.getElementById ? root.getElementById('cropsGridContainer') : root.querySelector('#cropsGridContainer');
    if (!container || container.dataset.catalogBound === '1') return;
    container.dataset.catalogBound = '1';

    const getById = (id) => (root.getElementById ? root.getElementById(id) : root.querySelector(`#${id}`));

    const searchInput = getById('cropSearchInput');
    const statusFilter = getById('statusFilter');
    const categoryFilter = getById('categoryFilter');
    const sortFilter = getById('sortFilter');
    const presetButtons = root.querySelectorAll('#cropPresetBar .crop-chip');
    const countDisplay = getById('visibleCount');
    const emptyState = getById('cropsEmptyState');
    const resetBtn = getById('resetCropFiltersBtn');

    const compareCheckboxes = root.querySelectorAll('.crop-compare-checkbox');
    const compareCountBtn = getById('compareCountBtn');
    const compareSelectedBtn = getById('compareSelectedBtn');
    const compareModal = getById('cropCompareModal');
    const compareTable = getById('cropCompareTable');
    const closeCompareBtn = getById('closeCropCompareBtn');

    let selectedCrops = [];
    let lastCompareTrigger = null;
    let activePreset = 'all';
    let searchDebounceTimer = null;

    function setPresetButton(preset) {
        activePreset = preset;
        presetButtons.forEach((btn) => {
            const isMatch = btn.getAttribute('data-preset') === preset;
            btn.classList.toggle('is-active', isMatch);
            btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
        });
    }

    function filterCrops() {
        const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
        const status = statusFilter ? statusFilter.value : 'All';
        const category = categoryFilter ? categoryFilter.value : 'All';
        const cards = Array.from(container.getElementsByClassName('crop-card-wrapper'));

        let visibleCount = 0;

        cards.forEach((card) => {
            const name = card.getAttribute('data-name') || '';
            const scientific = (card.getAttribute('data-scientific') || '').toLowerCase();
            const cardStatus = card.getAttribute('data-status');
            const cardCategory = card.getAttribute('data-category');
            const isMlMatch = card.getAttribute('data-ml-match') === '1';
            const isSea = card.getAttribute('data-sea') === '1';

            const matchesQuery = !query || name.includes(query) || scientific.includes(query);
            const matchesStatus =
                status === 'BestAndSuitable'
                    ? cardStatus === 'Strong Match' || cardStatus === 'Potential Match'
                    : status === 'All' || cardStatus === status;
            const matchesCategory = category === 'All' || cardCategory === category;

            let matchesPreset = true;
            if (activePreset === 'best_suitable') {
                matchesPreset = cardStatus === 'Strong Match' || cardStatus === 'Potential Match';
            } else if (activePreset === 'strong_match') {
                matchesPreset = cardStatus === 'Strong Match';
            } else if (activePreset === 'ml_match') {
                matchesPreset = isMlMatch;
            } else if (activePreset === 'sea_focus') {
                matchesPreset = isSea;
            }

            if (matchesQuery && matchesStatus && matchesCategory && matchesPreset) {
                card.style.display = 'block';
                visibleCount += 1;
            } else {
                card.style.display = 'none';
            }
        });

        if (countDisplay) {
            countDisplay.textContent = `${visibleCount} crop${visibleCount === 1 ? '' : 's'}`;
        }
        if (emptyState) {
            emptyState.hidden = visibleCount > 0;
        }
    }

    function sortCrops() {
        const sortBy = sortFilter ? sortFilter.value : 'completeness';
        const sorted = sortCropCards(container.getElementsByClassName('crop-card-wrapper'), sortBy);
        const fragment = document.createDocumentFragment();
        sorted.forEach((card) => fragment.appendChild(card));
        container.appendChild(fragment);
    }

    function updateCompareButtons() {
        const count = selectedCrops.length;
        if (compareCountBtn) {
            compareCountBtn.textContent = `Compare crops (${count}/3)`;
            compareCountBtn.disabled = count < 2;
        }
        if (compareSelectedBtn) {
            compareSelectedBtn.disabled = count < 2;
        }
    }

    function openComparison(trigger) {
        if (selectedCrops.length < 2 || !compareModal || !compareTable) return;
        lastCompareTrigger = trigger;
        renderCropCompareTable(compareTable, selectedCrops);
        compareModal.hidden = false;
        if (closeCompareBtn) closeCompareBtn.focus();
    }

    function closeComparison() {
        if (!compareModal) return;
        compareModal.hidden = true;
        if (lastCompareTrigger) lastCompareTrigger.focus();
    }

    compareCheckboxes.forEach((cb) => {
        cb.addEventListener('change', function onCompareToggle() {
            const wrapper = this.closest('.crop-card-wrapper');
            if (!wrapper) return;
            if (this.checked) {
                if (selectedCrops.length >= 3) {
                    this.checked = false;
                    if (window.SoilSenseUI) {
                        window.SoilSenseUI.toast('You can compare a maximum of 3 crops side by side.', 'warning');
                    } else {
                        showToast('You can compare a maximum of 3 crops side by side.', 'warning');
                    }
                    return;
                }
                selectedCrops.push(wrapper);
            } else {
                selectedCrops = selectedCrops.filter((item) => item !== wrapper);
            }
            updateCompareButtons();
        });
    });

    if (compareCountBtn) compareCountBtn.addEventListener('click', () => openComparison(compareCountBtn));
    if (compareSelectedBtn) compareSelectedBtn.addEventListener('click', () => openComparison(compareSelectedBtn));
    if (closeCompareBtn) closeCompareBtn.addEventListener('click', closeComparison);
    if (compareModal) {
        compareModal.addEventListener('click', (e) => {
            if (e.target === compareModal) closeComparison();
        });
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && compareModal && !compareModal.hidden) closeComparison();
    });

    presetButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const preset = btn.getAttribute('data-preset') || 'all';
            setPresetButton(preset);
            if (statusFilter) {
                if (preset === 'best_suitable') {
                    statusFilter.value = 'BestAndSuitable';
                } else if (preset === 'strong_match') {
                    statusFilter.value = 'Strong Match';
                } else if (preset === 'all') {
                    statusFilter.value = 'All';
                } else if (statusFilter.value !== 'All' && statusFilter.value !== 'BestAndSuitable') {
                    statusFilter.value = 'All';
                }
            }
            if (preset === 'ml_match' && sortFilter) {
                sortFilter.value = 'combined';
                sortCrops();
            }
            filterCrops();
        });
    });

    if (searchInput) {
        searchInput.addEventListener('input', () => {
            if (searchDebounceTimer) {
                window.clearTimeout(searchDebounceTimer);
            }
            searchDebounceTimer = window.setTimeout(() => {
                searchDebounceTimer = null;
                filterCrops();
            }, 150);
        });
    }

    if (statusFilter) {
        statusFilter.addEventListener('change', () => {
            const val = statusFilter.value;
            if (val === 'BestAndSuitable') {
                setPresetButton('best_suitable');
            } else if (val === 'Strong Match') {
                setPresetButton('strong_match');
            } else if (val === 'All') {
                if (activePreset === 'best_suitable' || activePreset === 'strong_match') {
                    setPresetButton('all');
                }
            } else {
                setPresetButton('all');
            }
            filterCrops();
        });
    }

    if (categoryFilter) categoryFilter.addEventListener('change', filterCrops);
    if (sortFilter) {
        sortFilter.addEventListener('change', () => {
            sortCrops();
            filterCrops();
        });
    }

    if (resetBtn) {
        resetBtn.addEventListener('click', () => {
            if (searchDebounceTimer) {
                window.clearTimeout(searchDebounceTimer);
                searchDebounceTimer = null;
            }
            if (searchInput) searchInput.value = '';
            if (statusFilter) statusFilter.value = 'All';
            if (categoryFilter) categoryFilter.value = 'All';
            if (sortFilter) sortFilter.value = 'completeness';
            setPresetButton('all');
            sortCrops();
            filterCrops();
        });
    }

    const cropsLocationForm = getById('cropsLocationForm');
    const saveCropsLocationBtn = getById('saveCropsLocationBtn');
    if (cropsLocationForm && saveCropsLocationBtn) {
        registerSubmitLock(cropsLocationForm, saveCropsLocationBtn, 'Updating location & weather...');
    }

    // Ensure initial DOM ordering respects tier precedence cleanly
    sortCrops();
}
