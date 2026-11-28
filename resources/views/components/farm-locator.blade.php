@props([
    'latInputId',
    'lonInputId',
    'locationInputId' => null,
    'initialLat' => null,
    'initialLon' => null,
    'initialLocation' => null,
    'compact' => false,
])

@php
    $uid = 'fl-' . \Illuminate\Support\Str::slug($latInputId ?: 'locator');
    $searchUrl = \Illuminate\Support\Facades\Route::has('locations.search')
        ? route('locations.search')
        : url('/locations/search');
    $reverseUrl = \Illuminate\Support\Facades\Route::has('locations.reverse')
        ? route('locations.reverse')
        : url('/locations/reverse');

    $hasInitialCoords = $initialLat !== null && $initialLat !== '' && $initialLon !== null && $initialLon !== '';
    $formattedLat = $hasInitialCoords ? number_format((float) $initialLat, 4, '.', '') : null;
    $formattedLon = $hasInitialCoords ? number_format((float) $initialLon, 4, '.', '') : null;

    if ($hasInitialCoords) {
        $initialStatusText = $initialLocation
            ? "Coordinates locked: {$formattedLat}, {$formattedLon} ({$initialLocation})"
            : "Coordinates locked: {$formattedLat}, {$formattedLon}";
    } elseif (!empty($initialLocation)) {
        $initialStatusText = "Field label: {$initialLocation}. Search a town or click Use my GPS location to lock coordinates.";
    } else {
        $initialStatusText = 'Search your town or click Use my GPS location to fill coordinates automatically.';
    }
@endphp

<div
    class="farm-locator {{ $compact ? 'is-compact' : '' }}"
    data-farm-locator
    data-lat-target="{{ $latInputId }}"
    data-lon-target="{{ $lonInputId }}"
    @if($locationInputId) data-location-target="{{ $locationInputId }}" @endif
    data-search-url="{{ $searchUrl }}"
    data-reverse-url="{{ $reverseUrl }}"
>
    <label class="locator-label" for="{{ $uid }}-search">
        {{ $compact ? 'Auto-locate farm or search town' : 'Automatic farm locator' }}
    </label>

    <div class="locator-controls">
        <div class="locator-search-wrap">
            <x-icon name="search" :size="16" class="locator-search-icon" />
            <input
                type="text"
                id="{{ $uid }}-search"
                class="locator-search-input"
                data-locator-search
                autocomplete="off"
                spellcheck="false"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="false"
                aria-haspopup="listbox"
                aria-controls="{{ $uid }}-listbox"
                placeholder="Search town, city, or province (e.g. Los Banos, Bukidnon)"
            >
            <ul
                id="{{ $uid }}-listbox"
                class="locator-dropdown"
                role="listbox"
                aria-label="Matching locations"
                data-locator-dropdown
                hidden
            ></ul>
        </div>

        <button
            type="button"
            class="btn btn-secondary locator-gps-btn"
            data-locator-gps
        >
            <svg class="locator-gps-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="12" cy="12" r="3" />
                <circle cx="12" cy="12" r="7" />
                <path d="M12 2v3m0 14v3M2 12h3m14 0h3" />
            </svg>
            <span data-locator-gps-label>Use my GPS location</span>
        </button>
    </div>

    <div
        class="locator-status {{ $hasInitialCoords ? 'is-locked' : '' }}"
        data-locator-status
        role="status"
        aria-live="polite"
    >
        <x-icon name="map" :size="14" class="locator-status-icon" />
        <span data-locator-status-text>{{ $initialStatusText }}</span>
    </div>
</div>
