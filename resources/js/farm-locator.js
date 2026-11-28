const DEBOUNCE_MS = 300;
const MIN_QUERY_LENGTH = 2;
const REVERSE_TIMEOUT_MS = 8000;

export function formatCoord(value) {
    if (value === null || value === undefined || value === '') return '';
    const num = Number(value);
    return Number.isFinite(num) ? num.toFixed(4) : '';
}

export function isValidCoordPair(lat, lon) {
    if (lat === null || lat === undefined || lat === '' || lon === null || lon === undefined || lon === '') {
        return false;
    }
    const latNum = Number(lat);
    const lonNum = Number(lon);
    return (
        Number.isFinite(latNum) &&
        Number.isFinite(lonNum) &&
        latNum >= -90 &&
        latNum <= 90 &&
        lonNum >= -180 &&
        lonNum <= 180
    );
}

export function bindFarmLocator(container) {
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
    let reverseController = null;
    let reverseTimeoutId = null;
    let interactionToken = 0;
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
        statusBox.classList.remove('is-locked', 'is-loading', 'is-error', 'is-warning');
        if (tone === 'locked' || tone === 'loading' || tone === 'error' || tone === 'warning') {
            statusBox.classList.add(`is-${tone}`);
        }
        statusText.textContent = message;
    };

    const setInputValue = (input, value) => {
        if (!input) return;
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const cancelPendingSearch = () => {
        if (debounceTimer) {
            window.clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    };

    const cancelPendingReverse = () => {
        if (reverseTimeoutId) {
            window.clearTimeout(reverseTimeoutId);
            reverseTimeoutId = null;
        }
        if (reverseController) {
            reverseController.abort();
            reverseController = null;
        }
    };

    const resetGpsButton = () => {
        if (!gpsBtn) return;
        gpsBtn.disabled = false;
        gpsBtn.removeAttribute('aria-busy');
        gpsBtn.classList.remove('is-loading');
        if (gpsLabel) {
            gpsLabel.textContent = 'Use my GPS location';
        }
    };

    const closeDropdown = () => {
        if (!dropdown || !searchInput) return;
        dropdown.hidden = true;
        dropdown.replaceChildren();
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
        dropdown.replaceChildren();
        const item = document.createElement('li');
        item.className = isError ? 'locator-option-state is-error' : 'locator-option-state';
        item.setAttribute('role', 'status');
        item.textContent = message;
        if (dismissible) {
            item.addEventListener('click', () => {
                cancelPendingSearch();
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
                if (typeof opt.scrollIntoView === 'function') {
                    opt.scrollIntoView({ block: 'nearest' });
                }
            }
        });
    };

    const selectResult = (index) => {
        const item = results[index];
        if (!item) return;

        cancelPendingSearch();
        cancelPendingReverse();
        interactionToken += 1;
        resetGpsButton();

        const latStr = formatCoord(item.latitude);
        const lonStr = formatCoord(item.longitude);
        const fallbackLabel = [item.name, item.admin1, item.country].filter(Boolean).join(', ');
        const label = typeof item.label === 'string' && item.label.trim() ? item.label.trim() : fallbackLabel;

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

    const renderResults = (items, degraded = false) => {
        results = Array.isArray(items) ? items : [];
        activeIndex = -1;

        if (!dropdown) return;
        dropdown.replaceChildren();

        if (results.length === 0) {
            if (degraded) {
                renderDropdownState('Location search is temporarily degraded. Enter coordinates manually below.', true);
                setStatus('Location search is temporarily unavailable. Enter coordinates manually below.', 'warning');
            } else {
                renderDropdownState('No matching places found. Try a nearby town, city, or province.');
            }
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
            main.textContent = typeof item.label === 'string' && item.label.trim() ? item.label.trim() : fallbackLabel;

            const meta = document.createElement('span');
            meta.className = 'locator-option-meta';
            const latStr = formatCoord(item.latitude);
            const lonStr = formatCoord(item.longitude);
            const cc = typeof item.country_code === 'string' && item.country_code.trim()
                ? item.country_code.trim().toUpperCase()
                : '';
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

        if (degraded) {
            setStatus('Location search is degraded. Verify coordinates after choosing a result.', 'warning');
        }

        openDropdown();
    };

    if (searchInput && dropdown) {
        searchInput.addEventListener('input', () => {
            const query = searchInput.value.trim();

            cancelPendingSearch();

            if (query.length < MIN_QUERY_LENGTH) {
                results = [];
                closeDropdown();
                return;
            }

            debounceTimer = window.setTimeout(async () => {
                debounceTimer = null;
                renderDropdownState('Searching places...', false, false);
                const controller = new AbortController();
                activeController = controller;

                try {
                    const url = new URL(searchUrl, window.location.origin);
                    url.searchParams.set('q', query);

                    const response = await fetch(url.toString(), {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        signal: controller.signal,
                    });

                    let payload = null;
                    try {
                        payload = await response.json();
                    } catch {
                        payload = null;
                    }

                    if (controller.signal.aborted) {
                        return;
                    }

                    if (response.status === 503 || !response.ok) {
                        results = [];
                        const errMessage = typeof payload?.message === 'string' && payload.message.trim()
                            ? payload.message.trim()
                            : 'Location search is temporarily unavailable. Enter coordinates manually below.';
                        renderDropdownState(errMessage, true);
                        setStatus('Location search service unavailable. Enter coordinates manually below.', 'warning');
                        return;
                    }

                    const isDegraded = Boolean(payload?.degraded);
                    renderResults(payload?.results ?? [], isDegraded);
                } catch (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    results = [];
                    renderDropdownState('Location search is temporarily unavailable. Enter coordinates manually below.', true);
                    setStatus('Location search failed. Enter coordinates manually below.', 'warning');
                } finally {
                    if (activeController === controller) {
                        activeController = null;
                    }
                }
            }, DEBOUNCE_MS);
        });

        searchInput.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                cancelPendingSearch();
                closeDropdown();
                return;
            }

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
            }
        });

        document.addEventListener('click', (event) => {
            const scope = searchWrap || container;
            if (!scope.contains(event.target)) {
                cancelPendingSearch();
                closeDropdown();
            }
        });
    }

    if (gpsBtn) {
        gpsBtn.addEventListener('focus', () => {
            cancelPendingSearch();
            closeDropdown();
        });

        gpsBtn.addEventListener('click', () => {
            cancelPendingSearch();
            cancelPendingReverse();
            closeDropdown();

            if (window.isSecureContext === false) {
                setStatus('Browser GPS requires HTTPS or localhost. Search your town above or enter coordinates manually.', 'warning');
                return;
            }

            if (!('geolocation' in navigator) || !navigator.geolocation) {
                setStatus('Browser GPS is unavailable on this device. Search your town above or enter coordinates manually.', 'error');
                return;
            }

            const myToken = ++interactionToken;

            gpsBtn.disabled = true;
            gpsBtn.setAttribute('aria-busy', 'true');
            gpsBtn.classList.add('is-loading');
            if (gpsLabel) {
                gpsLabel.textContent = 'Locating...';
            }
            setStatus('Requesting device GPS coordinates...', 'loading');

            navigator.geolocation.getCurrentPosition(
                async (position) => {
                    if (myToken !== interactionToken) return;

                    const rawLat = position?.coords?.latitude;
                    const rawLon = position?.coords?.longitude;
                    if (!isValidCoordPair(rawLat, rawLon)) {
                        setStatus('GPS returned invalid coordinates. Search your town above or enter coordinates manually.', 'error');
                        resetGpsButton();
                        return;
                    }

                    const latStr = formatCoord(rawLat);
                    const lonStr = formatCoord(rawLon);
                    const fallbackFieldLabel = `Field (${latStr}, ${lonStr})`;
                    const { latInput, lonInput, locationInput } = getTargets();

                    isProgrammaticUpdate = true;
                    setInputValue(latInput, latStr);
                    setInputValue(lonInput, lonStr);
                    isProgrammaticUpdate = false;

                    setStatus(`GPS locked: ${latStr}, ${lonStr}. Looking up place name...`, 'loading');

                    try {
                        const controller = new AbortController();
                        reverseController = controller;
                        reverseTimeoutId = window.setTimeout(() => {
                            controller.abort();
                        }, REVERSE_TIMEOUT_MS);

                        const url = new URL(reverseUrl, window.location.origin);
                        url.searchParams.set('lat', latStr);
                        url.searchParams.set('lon', lonStr);

                        const response = await fetch(url.toString(), {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            signal: controller.signal,
                        });

                        if (myToken !== interactionToken) return;

                        if (!response.ok) {
                            throw new Error(`Reverse geocoding returned HTTP ${response.status}`);
                        }

                        const data = await response.json();
                        if (myToken !== interactionToken) return;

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
                            isProgrammaticUpdate = true;
                            if (locationInput) {
                                setInputValue(locationInput, fallbackFieldLabel);
                            }
                            isProgrammaticUpdate = false;

                            if (searchInput) {
                                searchInput.value = '';
                            }
                            setStatus(`GPS locked: ${latStr}, ${lonStr} (${fallbackFieldLabel})`, 'locked');
                        }
                    } catch (_err) {
                        if (myToken !== interactionToken) return;

                        isProgrammaticUpdate = true;
                        if (locationInput) {
                            setInputValue(locationInput, fallbackFieldLabel);
                        }
                        isProgrammaticUpdate = false;

                        if (searchInput) {
                            searchInput.value = '';
                        }
                        setStatus(`GPS locked: ${latStr}, ${lonStr} (place name unavailable; set to ${fallbackFieldLabel})`, 'warning');
                    } finally {
                        if (reverseTimeoutId) {
                            window.clearTimeout(reverseTimeoutId);
                            reverseTimeoutId = null;
                        }
                        reverseController = null;
                        if (myToken === interactionToken) {
                            resetGpsButton();
                        }
                    }
                },
                (err) => {
                    if (myToken !== interactionToken) return;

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

        if (latVal === '' && lonVal === '') {
            interactionToken += 1;
            setStatus('Search your town or click Use my GPS location to fill coordinates automatically.', 'neutral');
            return;
        }

        if (latVal === '' || lonVal === '') {
            setStatus('Enter both latitude and longitude to lock manual coordinates.', 'warning');
            return;
        }

        if (!isValidCoordPair(latVal, lonVal)) {
            setStatus('Invalid coordinates: latitude must be -90 to 90 and longitude -180 to 180.', 'error');
            return;
        }

        interactionToken += 1;
        setStatus(`Manual coordinates: ${formatCoord(latVal)}, ${formatCoord(lonVal)}`, 'locked');
    };

    if (latInput) latInput.addEventListener('change', syncManualCoords);
    if (lonInput) lonInput.addEventListener('change', syncManualCoords);
}

export function initFarmLocators(root = document) {
    root.querySelectorAll('[data-farm-locator]').forEach((container) => {
        bindFarmLocator(container);
    });
}
