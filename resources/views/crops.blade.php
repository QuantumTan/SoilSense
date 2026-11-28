@extends('layouts.app', ['title' => 'Crop Recommendations'])

@section('content')
    <div class="page-title">
        <div>
            <h1>Crop Recommendations</h1>
            <p>
                Explore candidate crops using documented FAO/DA-BAR requirements
                @if($latestSample)
                    and measurements from sample <b>{{ $latestSample->sample_code }}</b>.
                @else
                    against your soil sample measurements.
                @endif
            </p>
        </div>
        <button type="button" class="btn btn-secondary" id="compareCountBtn" disabled>Compare crops (0/3)</button>
    </div>

    @if(session('status'))
        <div class="notice success" role="status">
            <x-icon name="check" />
            <div>
                <b>Location and weather updated</b>
                <span>{{ session('status') }}</span>
            </div>
        </div>
    @endif

    @if($errors->any())
        <div class="notice error" role="alert">
            <x-icon name="warning" />
            <div>
                <b>Please review the field location input:</b>
                <ul>
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    <!-- Evidence Methodology Notice -->
    <div class="notice evidence">
        <x-icon name="flask" />
        <div>
            <b>How recommendations work</b>
            <span>Results compare available readings to crop-specific ranges. Suitability describes fit; evidence completeness describes how much is known. Neither guarantees harvest yield.</span>
        </div>
        <a href="#scoringMethodology">View scoring method</a>
    </div>

    @if($latestSample)
        @php
            $rainAdv = isset($latestRainAdvisory) && is_array($latestRainAdvisory) ? $latestRainAdvisory : null;
            $resolvedLocation = $latestSample->location
                ?: ($rainAdv['location_label'] ?? 'Laguna, PH (Default)');
            $hasSavedCoords = $latestSample->latitude !== null && $latestSample->longitude !== null;
            $rainStatus = $rainAdv['status'] ?? 'manual_check';
            $rainApiFailed = (bool) ($rainAdv['api_failed'] ?? false);

            if ($rainAdv && $rainStatus === 'proceed' && !$rainApiFailed) {
                $rainTone = 'green';
                $rainLabel = 'Proceed';
            } elseif ($rainAdv && $rainStatus === 'delay' && !$rainApiFailed) {
                $rainTone = 'red';
                $rainLabel = 'Delay Application';
            } else {
                $rainTone = 'amber';
                $rainLabel = 'Manual Check';
            }

            $cropsLocationAction = \Illuminate\Support\Facades\Route::has('crops.location.update')
                ? route('crops.location.update')
                : url('/crops/location');
        @endphp
        <section class="card weather-location-bar" id="cropsLocationWeatherBar" aria-label="Field location and 72-hour weather outlook">
            <div class="weather-location-main">
                <div class="weather-location-info">
                    <span class="section-kicker">Field location &amp; 72h Rain Guard ({{ $latestSample->sample_code }})</span>
                    <div class="weather-location-title">
                        <x-icon name="map" :size="17" />
                        <h2>{{ $resolvedLocation }}</h2>
                        @if($hasSavedCoords)
                            <span class="weather-location-coords">
                                {{ number_format((float) $latestSample->latitude, 4) }}, {{ number_format((float) $latestSample->longitude, 4) }}
                            </span>
                            <x-badge tone="green" :dot="false">Saved GPS</x-badge>
                        @else
                            <x-badge tone="amber" :dot="false">Default Laguna coordinates</x-badge>
                        @endif
                    </div>
                    @if($rainAdv && !empty($rainAdv['message']))
                        <p class="weather-location-note">{{ $rainAdv['message'] }}</p>
                    @elseif(!$hasSavedCoords)
                        <p class="weather-location-note">Using default Laguna, PH coordinates until you save a farm location for this sample.</p>
                    @endif
                </div>

                <div class="weather-pills">
                    @if($rainAdv)
                        <x-badge :tone="$rainTone">{{ $rainLabel }}</x-badge>
                        @if(isset($rainAdv['precipitation_sum_mm']))
                            <span class="weather-pill">
                                <x-icon name="droplet" :size="14" />
                                <b>{{ number_format((float) $rainAdv['precipitation_sum_mm'], 1) }} mm</b>
                                <span>72h rain</span>
                            </span>
                        @endif
                        @if(isset($rainAdv['max_precipitation_probability']))
                            <span class="weather-pill">
                                <b>{{ (int) round((float) $rainAdv['max_precipitation_probability']) }}%</b>
                                <span>max rain prob.</span>
                            </span>
                        @endif
                    @else
                        <x-badge tone="amber">Manual Check</x-badge>
                        <span class="weather-pill">
                            <span>72h forecast updates when location is saved</span>
                        </span>
                    @endif
                </div>
            </div>

            <details class="locator-drawer" {{ $errors->hasAny(['latitude', 'longitude', 'location', 'sample_code']) ? 'open' : '' }}>
                <summary>
                    <span>Change or auto-locate farm</span>
                    <x-icon name="chevron" :size="15" />
                </summary>
                <form method="POST" action="{{ $cropsLocationAction }}" id="cropsLocationForm">
                    @csrf
                    <input type="hidden" name="sample_code" value="{{ $latestSample->sample_code }}">

                    <x-farm-locator
                        latInputId="cropsLocLat"
                        lonInputId="cropsLocLon"
                        locationInputId="cropsLocName"
                        :initialLat="old('latitude', $latestSample->latitude)"
                        :initialLon="old('longitude', $latestSample->longitude)"
                        :initialLocation="old('location', $latestSample->location)"
                        :compact="true"
                    />

                    <div class="locator-drawer-fields">
                        <label>
                            <span>Farm or place name</span>
                            <input
                                type="text"
                                name="location"
                                id="cropsLocName"
                                value="{{ old('location', $latestSample->location) }}"
                                placeholder="e.g. Los Banos, Laguna, Philippines"
                            >
                            @error('location') <span class="field-error">{{ $message }}</span> @enderror
                        </label>
                        <label>
                            <span>Latitude <span class="required-mark">*</span></span>
                            <input
                                type="number"
                                step="0.0001"
                                name="latitude"
                                id="cropsLocLat"
                                min="-90"
                                max="90"
                                required
                                value="{{ old('latitude', $latestSample->latitude) }}"
                                placeholder="14.1699"
                            >
                            @error('latitude') <span class="field-error">{{ $message }}</span> @enderror
                        </label>
                        <label>
                            <span>Longitude <span class="required-mark">*</span></span>
                            <input
                                type="number"
                                step="0.0001"
                                name="longitude"
                                id="cropsLocLon"
                                min="-180"
                                max="180"
                                required
                                value="{{ old('longitude', $latestSample->longitude) }}"
                                placeholder="121.2441"
                            >
                            @error('longitude') <span class="field-error">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <div class="locator-drawer-actions">
                        <small>Updates sample {{ $latestSample->sample_code }} coordinates and refreshes 30-day Open-Meteo climate plus 72h Rain Guard.</small>
                        <button type="submit" class="btn btn-primary" id="saveCropsLocationBtn">Save location &amp; refresh weather</button>
                    </div>
                </form>
            </details>
        </section>
    @endif

    @if(!empty($latestCropRecommendation))
        @php
            $mlTopCrops = is_array($latestCropRecommendation->top_predictions)
                ? array_slice($latestCropRecommendation->top_predictions, 0, 3)
                : [];
            $mlClimate = is_array($latestCropRecommendation->climate_context)
                ? $latestCropRecommendation->climate_context
                : [];
        @endphp
        <section class="card ml-crops-banner" id="cropsMlBanner">
            <div class="ml-crops-banner-main">
                <div>
                    <span class="section-kicker">Latest sample ML + climate signal ({{ $latestSample->sample_code }})</span>
                    <h2>
                        Top Match: {{ $latestCropRecommendation->predicted_crop }}
                        <small>({{ (int) round($latestCropRecommendation->confidence * 100) }}% ML confidence)</small>
                    </h2>
                    <p>
                        @if(!empty($mlTopCrops))
                            Top 3: {{ implode(', ', array_map(fn ($p) => ($p['display_name'] ?? $p['crop'] ?? '') . ' ' . (int) round(((float) ($p['probability'] ?? 0)) * 100) . '%', $mlTopCrops)) }}
                        @endif
                        @if(!empty($mlClimate))
                            · {{ $mlClimate['location_label'] ?? 'Laguna, PH (Default)' }} ({{ number_format((float) ($mlClimate['mean_air_temp_c'] ?? 0), 1) }} °C, {{ number_format((float) ($mlClimate['mean_humidity_pct'] ?? 0), 0) }}% RH, {{ number_format((float) ($mlClimate['seasonal_rainfall_mm'] ?? 0), 0) }} mm rain)
                        @endif
                    </p>
                </div>
                <div class="fertilizer-badges">
                    <x-badge :tone="$latestCropRecommendation->fallback_used ? 'amber' : 'green'">
                        {{ $latestCropRecommendation->fallback_used ? 'FAO fallback active' : 'ML + Climate active' }}
                    </x-badge>
                    <a href="{{ route('report', ['id' => $latestSample->sample_code]) }}#cropMlRecommendationSection" class="btn btn-secondary">Inspect guardrails</a>
                </div>
            </div>
        </section>
    @endif

    <!-- Quick Filter Chips -->
    <div class="crop-chip-bar" id="cropPresetBar" role="group" aria-label="Quick suitability filters">
        <button type="button" class="crop-chip is-active" data-preset="all" aria-pressed="true">
            All crops ({{ count($crops) }})
        </button>
        <button type="button" class="crop-chip" data-preset="best_suitable" aria-pressed="false">
            Best &amp; Suitable Only ({{ $bestSuitableCount ?? 0 }})
        </button>
        <button type="button" class="crop-chip" data-preset="strong_match" aria-pressed="false">
            Strong Match
        </button>
        <button type="button" class="crop-chip" data-preset="ml_match" aria-pressed="false">
            ML + Climate Picks
        </button>
        <button type="button" class="crop-chip" data-preset="sea_focus" aria-pressed="false">
            Southeast Asian Crops
        </button>
    </div>

    <!-- Filter Bar -->
    <section class="filterbar card">
        <label class="search wide">
            <x-icon name="search" :size="18" />
            <input type="text" id="cropSearchInput" aria-label="Search crops" placeholder="Search rice, mango, pechay, cacao...">
        </label>
        <select id="statusFilter" aria-label="Status filter">
            <option value="All">All statuses</option>
            <option value="BestAndSuitable">Best &amp; Suitable Only</option>
            <option value="Strong Match">Strong Match</option>
            <option value="Potential Match">Potential Match</option>
            <option value="Limited Match">Limited Match</option>
            <option value="Insufficient Data">Insufficient Data</option>
        </select>
        <select id="categoryFilter" aria-label="Category filter">
            <option value="All">All crop categories</option>
            @foreach(($categories ?? []) as $catOption)
                <option value="{{ $catOption }}">{{ $catOption }}</option>
            @endforeach
        </select>
        <select id="sortFilter" aria-label="Sort order">
            <option value="completeness">Sort: Match score</option>
            <option value="combined">Sort: Combined fit (FAO + ML)</option>
            <option value="name">Crop name (A–Z)</option>
        </select>
    </section>

    <!-- Catalog Count Head -->
    <div class="catalog-head">
        <span><b id="visibleCount">{{ count($crops) }} crops</b> match your filters</span>
        <small>
            @if($latestSample)
                Using {{ $usableParams ?? 0 }} valid parameter{{ ($usableParams ?? 0) === 1 ? '' : 's' }} · {{ $incompleteParams ?? 0 }} incomplete
            @else
                No sample evaluated yet · showing baseline profiles
            @endif
        </small>
    </div>

    <!-- Crop Grid -->
    <div class="crop-grid catalog" id="cropsGridContainer">
        @foreach($crops as $crop)
            <div class="crop-card-wrapper"
                 data-name="{{ strtolower($crop['name']) }}"
                 data-crop-label="{{ $crop['name'] }}"
                 data-scientific="{{ $crop['scientific'] }}"
                 data-status="{{ $crop['status'] }}"
                 data-category="{{ $crop['category'] ?? '' }}"
                 data-score="{{ $crop['score'] ?? 0 }}"
                 data-combined-score="{{ $crop['combined_score'] ?? ($crop['score'] ?? 0) }}"
                 data-ml-match="{{ !empty($crop['is_ml_match']) ? '1' : '0' }}"
                 data-sea="{{ !empty($crop['is_sea_focus']) ? '1' : '0' }}"
                 data-ph="{{ $crop['range'] }}"
                 data-temp="{{ $crop['min_temp'] !== null && $crop['max_temp'] !== null ? $crop['min_temp'] . '–' . $crop['max_temp'] . '°C' : 'N/A' }}"
                 data-moisture="{{ $crop['min_moisture'] !== null && $crop['max_moisture'] !== null ? $crop['min_moisture'] . '–' . $crop['max_moisture'] . '%' : 'N/A' }}"
                 data-ec="{{ $crop['max_ec'] !== null ? '<= ' . $crop['max_ec'] . ' mS/cm' : 'N/A' }}"
                 data-support="{{ $crop['support'] }}"
                 data-limit="{{ $crop['limit'] }}">
                <x-crop-card :crop="$crop" :selectable="true" headingLevel="h2" />
            </div>
        @endforeach
    </div>

    <!-- Empty Filter State -->
    <div class="empty-state-box" id="cropsEmptyState" hidden>
        <h3>No crops match your filters</h3>
        <p>Try clearing your search keyword or switching status and category filters back to all.</p>
        <button type="button" class="btn btn-secondary" id="resetCropFiltersBtn">Reset filters</button>
    </div>

    <!-- Compare Strip -->
    <section class="card compare-strip" id="compareStrip">
        <div>
            <x-icon name="sprout" :size="24" />
            <div>
                <b>Compare crop requirements side by side</b>
                <small>Check 2 or 3 crops above to inspect pH, temperature, moisture, EC limits, and suitability notes together.</small>
            </div>
        </div>
        <button type="button" class="btn btn-secondary" id="compareSelectedBtn" disabled>Compare selected crops</button>
    </section>

    <!-- Scoring Methodology Breakdown -->
    <section class="card methodology-card" id="scoringMethodology">
        <span class="section-kicker">Transparent rules</span>
        <h2>Suitability Scoring Methodology</h2>
        <p>Crop suitability uses weighted agronomic tolerances over valid sensor channels only. Uncalibrated moisture (`raw index`) and missing channels are excluded rather than guessed.</p>
        <div class="methodology-grid">
            <div class="methodology-item">
                <b>Soil pH (45% weight)</b>
                <small>Optimal band scores 100; tolerable range scores 75; outside tolerable range scores 15 and caps tier.</small>
            </div>
            <div class="methodology-item">
                <b>Salinity EC (25% weight)</b>
                <small>At or below max EC threshold scores 100; exceeding max EC scores 15 and flags salinity stress.</small>
            </div>
            <div class="methodology-item">
                <b>Soil Moisture (15% weight)</b>
                <small>Evaluated only when calibrated in % VWC. Raw ADC index readings are flagged as uncalibrated.</small>
            </div>
            <div class="methodology-item">
                <b>Temperature (15% weight)</b>
                <small>Compared against crop-specific ambient/soil thermal thresholds; requires at least 2 valid parameters.</small>
            </div>
        </div>
    </section>

    <!-- Side-by-Side Crop Comparison Modal -->
    <div class="compare-modal-backdrop" id="cropCompareModal" hidden role="dialog" aria-modal="true" aria-labelledby="cropCompareTitle">
        <div class="compare-modal">
            <div class="compare-modal-head">
                <div>
                    <span class="section-kicker">Side-by-side matrix</span>
                    <h2 id="cropCompareTitle">Crop Requirements Comparison</h2>
                </div>
                <button type="button" class="btn btn-ghost" id="closeCropCompareBtn" aria-label="Close comparison modal">Close</button>
            </div>
            <div class="table-scroll">
                <table id="cropCompareTable" style="white-space: normal;"></table>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const searchInput = document.getElementById('cropSearchInput');
        const statusFilter = document.getElementById('statusFilter');
        const categoryFilter = document.getElementById('categoryFilter');
        const sortFilter = document.getElementById('sortFilter');
        const presetButtons = document.querySelectorAll('#cropPresetBar .crop-chip');
        const container = document.getElementById('cropsGridContainer');
        const countDisplay = document.getElementById('visibleCount');
        const emptyState = document.getElementById('cropsEmptyState');
        const resetBtn = document.getElementById('resetCropFiltersBtn');

        const compareCheckboxes = document.querySelectorAll('.crop-compare-checkbox');
        const compareCountBtn = document.getElementById('compareCountBtn');
        const compareSelectedBtn = document.getElementById('compareSelectedBtn');
        const compareModal = document.getElementById('cropCompareModal');
        const compareTable = document.getElementById('cropCompareTable');
        const closeCompareBtn = document.getElementById('closeCropCompareBtn');
        let selectedCrops = [];
        let lastCompareTrigger = null;
        let activePreset = 'all';

        function setPresetButton(preset) {
            activePreset = preset;
            presetButtons.forEach(btn => {
                const isMatch = btn.getAttribute('data-preset') === preset;
                btn.classList.toggle('is-active', isMatch);
                btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
            });
        }

        function filterCrops() {
            const query = searchInput.value.toLowerCase().trim();
            const status = statusFilter.value;
            const category = categoryFilter.value;
            const cards = Array.from(container.getElementsByClassName('crop-card-wrapper'));

            let visibleCount = 0;

            cards.forEach(card => {
                const name = card.getAttribute('data-name') || '';
                const scientific = (card.getAttribute('data-scientific') || '').toLowerCase();
                const cardStatus = card.getAttribute('data-status');
                const cardCategory = card.getAttribute('data-category');
                const isMlMatch = card.getAttribute('data-ml-match') === '1';
                const isSea = card.getAttribute('data-sea') === '1';

                const matchesQuery = !query || name.includes(query) || scientific.includes(query);
                const matchesStatus = status === 'BestAndSuitable'
                    ? (cardStatus === 'Strong Match' || cardStatus === 'Potential Match')
                    : (status === 'All' || cardStatus === status);
                const matchesCategory = (category === 'All') || (cardCategory === category);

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
                    visibleCount++;
                } else {
                    card.style.display = 'none';
                }
            });

            countDisplay.textContent = `${visibleCount} crop${visibleCount === 1 ? '' : 's'}`;
            emptyState.hidden = visibleCount > 0;
        }

        function sortCrops() {
            const sortBy = sortFilter.value;
            const cards = Array.from(container.getElementsByClassName('crop-card-wrapper'));
            cards.sort((a, b) => {
                if (sortBy === 'name') {
                    return a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
                }
                if (sortBy === 'combined') {
                    return (parseFloat(b.getAttribute('data-combined-score')) || 0) - (parseFloat(a.getAttribute('data-combined-score')) || 0);
                }
                return (parseFloat(b.getAttribute('data-score')) || 0) - (parseFloat(a.getAttribute('data-score')) || 0);
            });
            cards.forEach(card => container.appendChild(card));
        }

        function updateCompareButtons() {
            const count = selectedCrops.length;
            compareCountBtn.textContent = `Compare crops (${count}/3)`;
            compareCountBtn.disabled = count < 2;
            compareSelectedBtn.disabled = count < 2;
        }

        function openComparison(trigger) {
            if (selectedCrops.length < 2) return;
            lastCompareTrigger = trigger;

            const rows = [
                { label: 'Scientific name', key: 'scientific' },
                { label: 'Suitability tier', key: 'status' },
                { label: 'Match score', key: 'score', fmt: v => v && v !== '0' ? `${v}%` : 'Pending' },
                { label: 'Soil pH range', key: 'ph' },
                { label: 'Temperature range', key: 'temp' },
                { label: 'Moisture range', key: 'moisture' },
                { label: 'Max salinity (EC)', key: 'ec' },
                { label: 'Supporting factors', key: 'support' },
                { label: 'Limiting factors', key: 'limit' },
            ];

            const headerCells = selectedCrops.map(w => `<th>${w.dataset.cropLabel}</th>`).join('');
            const bodyRows = rows.map(r => {
                const cells = selectedCrops.map(w => {
                    const raw = w.dataset[r.key] || 'N/A';
                    return `<td>${r.fmt ? r.fmt(raw) : raw}</td>`;
                }).join('');
                return `<tr><th>${r.label}</th>${cells}</tr>`;
            }).join('');

            compareTable.innerHTML = `<thead><tr><th>Attribute</th>${headerCells}</tr></thead><tbody>${bodyRows}</tbody>`;
            compareModal.hidden = false;
            closeCompareBtn.focus();
        }

        function closeComparison() {
            compareModal.hidden = true;
            if (lastCompareTrigger) lastCompareTrigger.focus();
        }

        compareCheckboxes.forEach(cb => {
            cb.addEventListener('change', function () {
                const wrapper = this.closest('.crop-card-wrapper');
                if (this.checked) {
                    if (selectedCrops.length >= 3) {
                        this.checked = false;
                        if (window.SoilSenseUI) {
                            window.SoilSenseUI.toast('You can compare a maximum of 3 crops side by side.', 'warning');
                        }
                        return;
                    }
                    selectedCrops.push(wrapper);
                } else {
                    selectedCrops = selectedCrops.filter(item => item !== wrapper);
                }
                updateCompareButtons();
            });
        });

        compareCountBtn.addEventListener('click', () => openComparison(compareCountBtn));
        compareSelectedBtn.addEventListener('click', () => openComparison(compareSelectedBtn));
        closeCompareBtn.addEventListener('click', closeComparison);
        compareModal.addEventListener('click', (e) => {
            if (e.target === compareModal) closeComparison();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !compareModal.hidden) closeComparison();
        });

        presetButtons.forEach(btn => {
            btn.addEventListener('click', () => {
                const preset = btn.getAttribute('data-preset') || 'all';
                setPresetButton(preset);
                if (preset === 'best_suitable') {
                    statusFilter.value = 'BestAndSuitable';
                } else if (preset === 'strong_match') {
                    statusFilter.value = 'Strong Match';
                } else if (preset === 'all') {
                    statusFilter.value = 'All';
                } else if (statusFilter.value !== 'All' && statusFilter.value !== 'BestAndSuitable') {
                    statusFilter.value = 'All';
                }
                if (preset === 'ml_match') {
                    sortFilter.value = 'combined';
                    sortCrops();
                }
                filterCrops();
            });
        });

        searchInput.addEventListener('input', filterCrops);
        statusFilter.addEventListener('change', () => {
            if (statusFilter.value === 'BestAndSuitable') {
                setPresetButton('best_suitable');
            } else if (statusFilter.value === 'Strong Match') {
                setPresetButton('strong_match');
            } else if (statusFilter.value === 'All' && (activePreset === 'best_suitable' || activePreset === 'strong_match')) {
                setPresetButton('all');
            }
            filterCrops();
        });
        categoryFilter.addEventListener('change', filterCrops);
        sortFilter.addEventListener('change', () => {
            sortCrops();
            filterCrops();
        });
        resetBtn.addEventListener('click', () => {
            searchInput.value = '';
            statusFilter.value = 'All';
            categoryFilter.value = 'All';
            sortFilter.value = 'completeness';
            setPresetButton('all');
            sortCrops();
            filterCrops();
        });

        const cropsLocationForm = document.getElementById('cropsLocationForm');
        const saveCropsLocationBtn = document.getElementById('saveCropsLocationBtn');
        if (cropsLocationForm && saveCropsLocationBtn) {
            cropsLocationForm.addEventListener('submit', () => {
                saveCropsLocationBtn.disabled = true;
                saveCropsLocationBtn.textContent = 'Updating location & weather...';
            });
        }
    });
</script>
@endpush
