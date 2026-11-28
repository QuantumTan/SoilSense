const DEBOUNCE_MS = 300;
const MIN_QUERY_LENGTH = 2;

function formatCoord(value) {
    const num = Number(value);
    return Number.isFinite(num) ? num.toFixed(4) : '';
}

function setInputValue(input, value) {
    if (!input) return;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

function bindFarmLocator(container) {
    if (!container || container.dataset.locatorBound === '1') {
        return;
    }
    container.dataset.locatorBound = '1';

    const latTargetId = container.dataset.latTarget || '';
    const lonTargetId = container.dataset.lonTarget || '';
    const locationTargetId = container.dataset.locationTarget || '';
    const searchUrl = container.dataset.searchUrl || '/locations/search';
    const reverseUrl = container.dataset.reverseUrl || '/locations/reverse';

    const searchWrap = container.querySelector('.locator-search-wrap');
    const searchInput = container.querySelector('[data-locator-search]');
    const dropdown = container.querySelector('[data-locator-dropdown]');
    const gpsBtn = container.querySelector('[data-locator-gps]');
    const gpsLabel = container.querySelector('[data-locator-gps-label]');
    const statusBox = container.querySelector('[data-locator-status]');
    const statusText = container.querySelector('[data-locator-status-text]');

    let debounceTimer = null;
    let activeController = null;
    let results = [];
    let activeIndex = -1;
    let isProgrammaticUpdate = false;

    const getTargets = () => ({
        latInput: latTargetId ? document.getElementById(latTargetId) : null,
        lonInput: lonTargetId ? document.getElementById(lonTargetId) : null,
        locationInput: locationTargetId ? document.getElementById(locationTargetId) : null,
    });

    const setStatus = (message, tone = 'neutral') => {
        if (!statusBox || !statusText) return;
        statusBox.classList.remove('is-locked', 'is-loading', 'is-error');
        if (tone === 'locked' || tone === 'loading' || tone === 'error') {
            statusBox.classList.add(`is-${tone}`);
        }
        statusText.textContent = message;
    };

    const closeDropdown = () => {
        if (!dropdown || !searchInput) return;
        dropdown.hidden = true;
        dropdown.innerHTML = '';
        searchInput.setAttribute('aria-expanded', 'false');
        searchInput.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    };

    const openDropdown = () => {
        if (!dropdown || !searchInput) return;
        dropdown.hidden = false;
        searchInput.setAttribute('aria-expanded', 'true');
    };

    const renderDropdownState = (message, isError = false, dismissible = true) => {
        if (!dropdown) return;
        dropdown.innerHTML = '';
        const item = document.createElement('li');
        item.className = isError ? 'locator-option-state is-error' : 'locator-option-state';
        item.setAttribute('role', 'status');
        item.textContent = message;
        if (dismissible) {
            item.addEventListener('click', () => {
                closeDropdown();
            });
        }
        dropdown.appendChild(item);
        openDropdown();
    };

    const updateActiveOption = (nextIndex) => {
        if (!dropdown || !searchInput || results.length === 0) return;
        const options = dropdown.querySelectorAll('.locator-option');
        if (options.length === 0) return;

        activeIndex = ((nextIndex % options.length) + options.length) % options.length;

        options.forEach((opt, idx) => {
            const isActive = idx === activeIndex;
            opt.classList.toggle('is-active', isActive);
            opt.setAttribute('aria-selected', isActive ? 'true' : 'false');
            if (isActive) {
                searchInput.setAttribute('aria-activedescendant', opt.id);
                opt.scrollIntoView({ block: 'nearest' });
            }
        });
    };

    const selectResult = (index) => {
        const item = results[index];
        if (!item) return;

        const latStr = formatCoord(item.latitude);
        const lonStr = formatCoord(item.longitude);
        const fallbackLabel = [item.name, item.admin1, item.country].filter(Boolean).join(', ');
        const label = (typeof item.label === 'string' && item.label.trim()) ? item.label.trim() : fallbackLabel;

        const { latInput, lonInput, locationInput } = getTargets();

        isProgrammaticUpdate = true;
        if (latStr) setInputValue(latInput, latStr);
        if (lonStr) setInputValue(lonInput, lonStr);
        if (locationInput && label) setInputValue(locationInput, label);
        isProgrammaticUpdate = false;

        if (searchInput && label) {
            searchInput.value = label;
        }

        const statusLabel = label
            ? `Place locked: ${label} (${latStr}, ${lonStr})`
            : `Coordinates locked: ${latStr}, ${lonStr}`;
        setStatus(statusLabel, 'locked');
        closeDropdown();
    };

    const renderResults = (items) => {
        results = Array.isArray(items) ? items : [];
        activeIndex = -1;

        if (!dropdown) return;
        dropdown.innerHTML = '';

        if (results.length === 0) {
            renderDropdownState('No matching places found. Try a nearby town, city, or province.');
            return;
        }

        results.forEach((item, idx) => {
            const li = document.createElement('li');
            li.className = 'locator-option';
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', 'false');
            li.id = `${dropdown.id}-opt-${idx}`;
            li.dataset.index = String(idx);

            const main = document.createElement('span');
            main.className = 'locator-option-main';
            const fallbackLabel = [item.name, item.admin1, item.country].filter(Boolean).join(', ');
            main.textContent = (typeof item.label === 'string' && item.label.trim()) ? item.label.trim() : fallbackLabel;

            const meta = document.createElement('span');
            meta.className = 'locator-option-meta';
            const latStr = formatCoord(item.latitude);
            const lonStr = formatCoord(item.longitude);
            const cc = typeof item.country_code === 'string' && item.country_code.trim() ? item.country_code.trim().toUpperCase() : '';
            meta.textContent = cc ? `${latStr}, ${lonStr} · ${cc}` : `${latStr}, ${lonStr}`;

            li.appendChild(main);
            li.appendChild(meta);

            li.addEventListener('mousedown', (event) => {
                event.preventDefault();
            });
            li.addEventListener('click', () => {
                selectResult(idx);
            });
            li.addEventListener('mouseenter', () => {
                updateActiveOption(idx);
            });

            dropdown.appendChild(li);
        });

        openDropdown();
    };

    if (searchInput && dropdown) {
        searchInput.addEventListener('input', () => {
            const query = searchInput.value.trim();

            if (debounceTimer) {
                window.clearTimeout(debounceTimer);
                debounceTimer = null;
            }
            if (activeController) {
                activeController.abort();
                activeController = null;
            }

            if (query.length < MIN_QUERY_LENGTH) {
                results = [];
                closeDropdown();
                return;
            }

            debounceTimer = window.setTimeout(async () => {
                renderDropdownState('Searching places...', false, false);
                activeController = new AbortController();

                try {
                    const url = new URL(searchUrl, window.location.origin);
                    url.searchParams.set('q', query);

                    const response = await fetch(url.toString(), {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        signal: activeController.signal,
                    });

                    if (!response.ok) {
                        throw new Error(`Location search returned HTTP ${response.status}`);
                    }

                    const payload = await response.json();
                    renderResults(payload?.results ?? []);
                } catch (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    results = [];
                    renderDropdownState('Location search is temporarily unavailable. Enter coordinates manually below.', true);
                } finally {
                    activeController = null;
                }
            }, DEBOUNCE_MS);
        });

        searchInput.addEventListener('keydown', (event) => {
            if (dropdown.hidden) return;

            if (event.key === 'ArrowDown') {
                if (results.length === 0) return;
                event.preventDefault();
                updateActiveOption(activeIndex < results.length - 1 ? activeIndex + 1 : 0);
            } else if (event.key === 'ArrowUp') {
                if (results.length === 0) return;
                event.preventDefault();
                updateActiveOption(activeIndex > 0 ? activeIndex - 1 : results.length - 1);
            } else if (event.key === 'Enter') {
                if (results.length === 0) return;
                event.preventDefault();
                selectResult(activeIndex >= 0 ? activeIndex : 0);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeDropdown();
            }
        });

        document.addEventListener('click', (event) => {
            const scope = searchWrap || container;
            if (!scope.contains(event.target)) {
                closeDropdown();
            }
        });
    }

    const resetGpsButton = () => {
        if (!gpsBtn) return;
        gpsBtn.disabled = false;
        gpsBtn.removeAttribute('aria-busy');
        gpsBtn.classList.remove('is-loading');
        if (gpsLabel) {
            gpsLabel.textContent = 'Use my GPS location';
        }
    };

    if (gpsBtn) {
        gpsBtn.addEventListener('focus', () => {
            closeDropdown();
        });
        gpsBtn.addEventListener('click', () => {
            closeDropdown();

            if (!('geolocation' in navigator) || !navigator.geolocation) {
                setStatus('Browser GPS is unavailable on this device. Search your town above or enter coordinates manually.', 'error');
                return;
            }

            gpsBtn.disabled = true;
            gpsBtn.setAttribute('aria-busy', 'true');
            gpsBtn.classList.add('is-loading');
            if (gpsLabel) {
                gpsLabel.textContent = 'Locating...';
            }
            setStatus('Requesting device GPS coordinates...', 'loading');

            navigator.geolocation.getCurrentPosition(
                async (position) => {
                    const latStr = formatCoord(position.coords.latitude);
                    const lonStr = formatCoord(position.coords.longitude);
                    const { latInput, lonInput, locationInput } = getTargets();

                    isProgrammaticUpdate = true;
                    setInputValue(latInput, latStr);
                    setInputValue(lonInput, lonStr);
                    isProgrammaticUpdate = false;

                    setStatus(`GPS locked: ${latStr}, ${lonStr}. Looking up place name...`, 'loading');

                    try {
                        const url = new URL(reverseUrl, window.location.origin);
                        url.searchParams.set('lat', latStr);
                        url.searchParams.set('lon', lonStr);

                        const response = await fetch(url.toString(), {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                        });

                        if (!response.ok) {
                            throw new Error(`Reverse geocoding returned HTTP ${response.status}`);
                        }

                        const data = await response.json();
                        const resolvedLabel = typeof data?.label === 'string' ? data.label.trim() : '';

                        if (resolvedLabel) {
                            isProgrammaticUpdate = true;
                            if (locationInput) {
                                setInputValue(locationInput, resolvedLabel);
                            }
                            isProgrammaticUpdate = false;

                            if (searchInput) {
                                searchInput.value = resolvedLabel;
                            }
                            setStatus(`GPS locked: ${latStr}, ${lonStr} (${resolvedLabel})`, 'locked');
                        } else {
                            setStatus(`GPS locked: ${latStr}, ${lonStr}`, 'locked');
                        }
                    } catch (_err) {
                        setStatus(`GPS locked: ${latStr}, ${lonStr}`, 'locked');
                    } finally {
                        resetGpsButton();
                    }
                },
                (err) => {
                    let message = 'Unable to detect GPS coordinates. Search your town above or enter coordinates manually.';
                    if (err && err.code === 1) {
                        message = 'Location permission denied. Allow GPS access in your browser or search your town above.';
                    } else if (err && err.code === 2) {
                        message = 'GPS position is currently unavailable. Search your town above or enter coordinates manually.';
                    } else if (err && err.code === 3) {
                        message = 'GPS request timed out after 10 seconds. Try again or search your town above.';
                    }
                    setStatus(message, 'error');
                    resetGpsButton();
                },
                {
                    enableHighAccuracy: true,
                    timeout: 10000,
                    maximumAge: 60000,
                }
            );
        });
    }

    const { latInput, lonInput } = getTargets();
    const syncManualCoords = () => {
        if (isProgrammaticUpdate || !latInput || !lonInput) return;
        const latVal = latInput.value.trim();
        const lonVal = lonInput.value.trim();
        if (latVal !== '' && lonVal !== '' && Number.isFinite(Number(latVal)) && Number.isFinite(Number(lonVal))) {
            setStatus(`Manual coordinates: ${formatCoord(latVal)}, ${formatCoord(lonVal)}`, 'locked');
        }
    };

    if (latInput) latInput.addEventListener('change', syncManualCoords);
    if (lonInput) lonInput.addEventListener('change', syncManualCoords);
}

export function initFarmLocators(root = document) {
    root.querySelectorAll('[data-farm-locator]').forEach((container) => {
        bindFarmLocator(container);
    });
}
