@extends('layouts.app', ['title' => 'Device Monitoring'])

@section('content')
    <div class="page-title">
        <div>
            <h1>Device Monitoring</h1>
            <p>Review connection state, sensor availability, and the latest API communication.</p>
        </div>
        <div class="segmented" id="stateSwitcher" role="group" aria-label="Preview device status state">
            <button type="button" class="active" data-state="online" aria-pressed="true">Online</button>
            <button type="button" data-state="offline" aria-pressed="false">Offline</button>
            <button type="button" data-state="error" aria-pressed="false">Error</button>
        </div>
    </div>

    <!-- Device Hero Banner -->
    <div class="device-hero card state-{{ $device?->status ?? 'online' }}" id="deviceHeroCard">
        <div class="device-identity">
            <span class="device-icon"><x-icon name="cpu" :size="30" /></span>
            <div>
                <span>{{ $device?->name ?? 'Primary soil station' }}</span>
                <h2>{{ $device?->device_uid ?? 'ESP32-01' }}</h2>
                <small>{{ $device?->is_demo ? 'Prototype device · Demo data' : 'Live field hardware' }} · {{ $device?->location ?? 'Laguna Station' }}</small>
            </div>
        </div>
        <div class="connection-state">
            <x-badge :tone="$device && $device->status === 'online' ? 'green' : ($device && $device->status === 'offline' ? 'gray' : 'amber')" id="deviceHeroBadge">
                {{ ucfirst($device?->status ?? 'online') }} · {{ $device?->is_demo ? 'demo' : 'live' }}
            </x-badge>
            <p id="deviceHeroText">
                @if($device && $device->last_seen_at)
                    Last packet received {{ $device->last_seen_at->diffForHumans() }} ({{ $device->last_seen_at->format('M d, g:i A') }}).
                @else
                    No telemetry communication recorded.
                @endif
            </p>
        </div>
        <button type="button" class="btn btn-secondary" id="deviceHeroActionBtn">View API details</button>
    </div>

    <!-- Device Telemetry & API Status Grid -->
    <div class="device-grid">
        <!-- Sensor Inventory -->
        <section class="card sensor-list">
            <div class="card-header">
                <div>
                    <span class="section-kicker">Connected hardware</span>
                    <h2>Sensor inventory</h2>
                </div>
                <x-badge tone="amber">1 needs attention</x-badge>
            </div>

            <div class="sensor-row">
                <span class="sensor-status" aria-hidden="true"></span>
                <div>
                    <b>pH probe</b>
                    <small>Output unit: pH</small>
                </div>
                <x-badge tone="green">Reporting</x-badge>
                <span><small>Calibration</small><b>Calibration recorded</b></span>
            </div>

            <div class="sensor-row">
                <span class="sensor-status amber" aria-hidden="true"></span>
                <div>
                    <b>Capacitive moisture</b>
                    <small>Output unit: % VWC / Raw index</small>
                </div>
                <x-badge tone="amber">Check mode</x-badge>
                <span><small>Calibration</small><b>Verify % VWC curve</b></span>
            </div>

            <div class="sensor-row">
                <span class="sensor-status" aria-hidden="true"></span>
                <div>
                    <b>DS18B20 temperature</b>
                    <small>Output unit: °C</small>
                </div>
                <x-badge tone="green">Reporting</x-badge>
                <span><small>Calibration</small><b>Factory digital probe</b></span>
            </div>

            <div class="sensor-row">
                <span class="sensor-status gray" aria-hidden="true"></span>
                <div>
                    <b>EC probe</b>
                    <small>Output unit: mS/cm</small>
                </div>
                <x-badge tone="gray">Optional</x-badge>
                <span><small>Calibration</small><b>Verify 1.41 mS/cm ref</b></span>
            </div>
        </section>

        <!-- API Endpoint Communication Panel -->
        <aside class="card api-panel" id="apiStatusPanel">
            <span class="section-kicker">Latest communication</span>
            <h2>API status</h2>

            <div class="api-status">
                <span class="check-ok" aria-hidden="true"><x-icon name="check" :size="15" /></span>
                <div>
                    <b>REST API active</b>
                    <small>POST /api/v1/readings · HTTP 201</small>
                </div>
            </div>

            <p><span>Auth method</span><b>Bearer / X-Device-Token</b></p>
            <p><span>Token hash</span><b>SHA-256 verified</b></p>
            <p><span>Rate limit</span><b>60 req/min</b></p>
            <p><span>Last sync</span><b id="apiPanelLastSync">{{ $device && $device->last_seen_at ? $device->last_seen_at->format('M d · g:i:s A') : 'Awaiting sensor' }}</b></p>
            <p><span>Recent records</span><b>{{ $recentReadings->count() }} telemetry packets</b></p>
            <p><span>Hardware link</span><b>ESP32 HTTP Client</b></p>
        </aside>
    </div>

    <!-- Hardware Simulator & Telemetry Testing Console -->
    <section
        class="simulator-card"
        data-device-simulator
        data-simulate-url="{{ \Illuminate\Support\Facades\Route::has('device.simulate') ? route('device.simulate') : url('/device/simulate') }}"
        data-device-uid="{{ $device?->device_uid ?? 'ESP32-01' }}"
    >
        <div class="card-header">
            <div>
                <span class="section-kicker">Interactive Hardware Pre-Test</span>
                <h2>ESP32 Telemetry Simulator</h2>
                <p>Adjust probe parameters and transmit simulated JSON telemetry packets through your authenticated SoilSense session.</p>
            </div>
            <x-badge tone="blue">Firmware Ready</x-badge>
        </div>

        <div class="sim-grid">
            <!-- Soil pH Tile -->
            <div class="sim-tile">
                <div class="sim-tile-header">
                    <div class="sim-tile-info">
                        <span class="sim-tile-icon"><x-icon name="flask" :size="18" /></span>
                        <div>
                            <b>Soil pH</b>
                            <small>Analog probe · GPIO 34</small>
                        </div>
                    </div>
                    <span class="sim-value-pill" id="simPhDisplay">6.4</span>
                </div>
                <div class="sim-slider-wrap">
                    <label for="simPhSlider" class="sr-only">Simulated Soil pH (4.0 to 9.0)</label>
                    <input type="range" class="sim-slider" id="simPhSlider" min="4.0" max="9.0" step="0.1" value="6.4" aria-valuetext="6.4 pH">
                    <div class="sim-range-labels">
                        <span>4.0 Acidic</span>
                        <span>7.0 Neutral</span>
                        <span>9.0 Alkaline</span>
                    </div>
                </div>
            </div>

            <!-- Soil Moisture Tile -->
            <div class="sim-tile">
                <div class="sim-tile-header">
                    <div class="sim-tile-info">
                        <span class="sim-tile-icon"><x-icon name="droplet" :size="18" /></span>
                        <div>
                            <b>Soil Moisture</b>
                            <small>Capacitive v2 · GPIO 35</small>
                        </div>
                    </div>
                    <span class="sim-value-pill" id="simMoistureDisplay">35.0%</span>
                </div>
                <div class="sim-slider-wrap">
                    <label for="simMoistureSlider" class="sr-only">Simulated Soil Moisture Percentage (10% to 85%)</label>
                    <input type="range" class="sim-slider" id="simMoistureSlider" min="10" max="85" step="0.5" value="35" aria-valuetext="35.0%">
                    <div class="sim-range-labels">
                        <span>10% Wilting</span>
                        <span>50% Field Cap.</span>
                        <span>85% Saturation</span>
                    </div>
                </div>
            </div>

            <!-- Temperature Tile -->
            <div class="sim-tile">
                <div class="sim-tile-header">
                    <div class="sim-tile-info">
                        <span class="sim-tile-icon"><x-icon name="temp" :size="18" /></span>
                        <div>
                            <b>Temperature</b>
                            <small>DS18B20 OneWire · GPIO 4</small>
                        </div>
                    </div>
                    <span class="sim-value-pill" id="simTempDisplay">27.0°C</span>
                </div>
                <div class="sim-slider-wrap">
                    <label for="simTempSlider" class="sr-only">Simulated Soil Temperature in Celsius (15 to 42)</label>
                    <input type="range" class="sim-slider" id="simTempSlider" min="15" max="42" step="0.5" value="27" aria-valuetext="27.0°C">
                    <div class="sim-range-labels">
                        <span>15°C Cool</span>
                        <span>27°C Optimal</span>
                        <span>42°C Stress</span>
                    </div>
                </div>
            </div>

            <!-- EC Tile -->
            <div class="sim-tile">
                <div class="sim-tile-header">
                    <div class="sim-tile-info">
                        <span class="sim-tile-icon"><x-icon name="bolt" :size="18" /></span>
                        <div>
                            <b>Salinity (EC)</b>
                            <small>EC probe · GPIO 32</small>
                        </div>
                    </div>
                    <span class="sim-value-pill" id="simEcDisplay">1.20 mS/cm</span>
                </div>
                <div class="sim-slider-wrap">
                    <label for="simEcSlider" class="sr-only">Simulated Salinity EC in mS/cm (0.0 to 4.0)</label>
                    <input type="range" class="sim-slider" id="simEcSlider" min="0.0" max="4.0" step="0.05" value="1.2" aria-valuetext="1.20 mS/cm">
                    <div class="sim-range-labels">
                        <span>0.0 Low Salt</span>
                        <span>2.0 Limit</span>
                        <span>4.0 Saline</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="sim-footer">
            <div class="sim-sample-select">
                <label for="simSampleCode">
                    <x-icon name="flask" :size="15" />
                    <span>Target Sample:</span>
                </label>
                <input type="text" id="simSampleCode" value="{{ $recentReadings->first()?->soilSample?->sample_code ?? 'SS-2025-018' }}" placeholder="SS-2025-018">

                <div class="sim-presets">
                    <span class="sim-presets-label">Presets:</span>
                    <button type="button" class="sim-preset-btn" data-ph="6.5" data-moisture="60" data-temp="26" data-ec="1.2">Optimal Loam</button>
                    <button type="button" class="sim-preset-btn" data-ph="5.2" data-moisture="22" data-temp="34" data-ec="0.6">Acidic / Dry</button>
                    <button type="button" class="sim-preset-btn" data-ph="7.8" data-moisture="75" data-temp="31" data-ec="3.2">Saline / Wet</button>
                </div>
            </div>

            <div class="sim-actions">
                <button type="button" class="btn btn-primary" id="sendSimulatedPacketBtn">
                    <x-icon name="wifi" :size="16" />
                    <span>Send ESP32 Telemetry</span>
                </button>
            </div>
        </div>

        <!-- Feedback Banner -->
        <div id="simFeedbackBanner" hidden></div>

        <!-- Raw JSON Drawer (collapsible) -->
        <details id="simJsonDrawer" class="sim-json-drawer" hidden>
            <summary>View Ingested Payload &amp; Assessment Response (JSON)</summary>
            <div id="simResponseBox" class="sim-response-box"></div>
        </details>
    </section>

    <!-- Live Transmission History Log -->
    <section class="card transmission">
        <div class="card-header">
            <div>
                <span class="section-kicker">Recent activity</span>
                <h2>Transmission history</h2>
            </div>
            <select aria-label="Filter events" id="transmissionLogFilter">
                <option value="all">All events</option>
                <option value="warnings">Warnings only</option>
            </select>
        </div>

        <div id="transmissionLogList">
            @forelse($recentReadings as $logReading)
                @php
                    $paramCount = collect([
                        $logReading->ph,
                        $logReading->moisture,
                        $logReading->temperature,
                        $logReading->ec,
                    ])->filter(fn ($v) => $v !== null)->count();
                    $hasWarning = ($logReading->moisture_unit === 'raw index') || ($paramCount < 4) || !$logReading->is_valid;
                    $eventLabel = $logReading->is_valid
                        ? ucfirst($logReading->data_source ?? 'demo') . ' packet recorded (' . ($logReading->soilSample?->sample_code ?? 'Sample #' . $logReading->soil_sample_id) . ')'
                        : 'Packet flagged invalid';
                    $noteLabel = $logReading->moisture_unit === 'raw index'
                        ? "{$paramCount} readings stored · Moisture uncalibrated"
                        : "{$paramCount} of 4 channels stored";
                @endphp
                <div class="log-row" data-type="{{ $hasWarning ? 'warning' : 'info' }}">
                    <span class="log-dot {{ $hasWarning ? 'amber' : '' }}" aria-hidden="true"></span>
                    <b>{{ $logReading->recorded_at ? $logReading->recorded_at->format('g:i:s A') : 'N/A' }}</b>
                    <span>{{ $eventLabel }}</span>
                    <small>{{ $noteLabel }}</small>
                </div>
            @empty
                <div class="log-row" data-type="warning">
                    <span class="log-dot amber" aria-hidden="true"></span>
                    <b>No packets</b>
                    <span>No sensor transmissions recorded yet</span>
                    <small>Use the simulator above to send a packet</small>
                </div>
            @endforelse
        </div>
    </section>
@endsection

