@extends('layouts.app', ['title' => 'Sample History'])

@section('content')
    <div class="page-title">
        <div>
            <h1>Sample History</h1>
            <p>Search, review, and compare soil samples side by side with quality and provenance intact.</p>
        </div>
        <button type="button" class="btn btn-secondary" id="compareSamplesBtn" disabled>Compare samples (0/2)</button>
    </div>

    <!-- Filter Bar with Form Support -->
    <form method="GET" action="{{ route('history') }}" class="filterbar card">
        <label class="search wide">
            <x-icon name="search" :size="18" />
            <input type="text" name="search" id="historySearchInput" aria-label="Search sample ID, name, or location" value="{{ request('search') }}" placeholder="Search sample ID, name, or location">
        </label>
        <input type="date" name="date" aria-label="Collection date" title="Filter by collection date" id="historyDateFilter" value="{{ request('date') }}">
        <select name="status" id="historyStatusFilter" aria-label="Assessment state">
            <option value="All" {{ request('status') === 'All' ? 'selected' : '' }}>All assessment states</option>
            <option value="Preliminary" {{ request('status') === 'Preliminary' ? 'selected' : '' }}>Preliminary</option>
            <option value="Reviewed" {{ request('status') === 'Reviewed' ? 'selected' : '' }}>Reviewed</option>
            <option value="Incomplete" {{ request('status') === 'Incomplete' ? 'selected' : '' }}>Incomplete</option>
        </select>
        <button type="submit" class="btn btn-secondary" id="applyHistoryFilter">Filter</button>
        @if(request()->hasAny(['search', 'date', 'status']))
            <a href="{{ route('history') }}" class="btn btn-ghost">Reset</a>
        @endif
    </form>

    <!-- 4-Sensor Telemetry Trend Chart -->
    @php
        $trendPayload = $sensorTrend ?? [
            'labels' => [],
            'ph' => [],
            'ec' => [],
            'moisture' => [],
            'temperature' => [],
            'has_data' => false,
        ];
    @endphp
    <section class="card sensor-trend-card" id="sensorTrendSection">
        <div class="sensor-trend-head">
            <div>
                <span class="section-kicker">4-sensor telemetry trends</span>
                <h2>Soil Sensor Trend Lines: how pH, EC, moisture, and temperature moved</h2>
                <p>pH and EC (mS/cm) on the left axis; Moisture (%) and Temperature (°C) on the right axis.</p>
            </div>
            <div class="sensor-pills">
                <span class="sensor-pill"><i class="dot-ph" aria-hidden="true"></i> Soil pH</span>
                <span class="sensor-pill"><i class="dot-ec" aria-hidden="true"></i> EC (mS/cm)</span>
                <span class="sensor-pill"><i class="dot-moisture" aria-hidden="true"></i> Moisture (%)</span>
                <span class="sensor-pill"><i class="dot-temp" aria-hidden="true"></i> Temperature (°C)</span>
            </div>
        </div>

        @if($trendPayload['has_data'])
            <div class="sensor-chart-container">
                <canvas id="sensorTrendChart" data-trend='@json($trendPayload)' aria-label="Soil 4-sensor telemetry trend chart" role="img"></canvas>
            </div>
        @else
            <div class="fert-empty-state" style="margin-bottom: 0;">
                <canvas id="sensorTrendChart" data-trend='@json($trendPayload)' hidden></canvas>
                <p style="margin: 0;">No sensor telemetry readings are recorded for the current filter. Register a new soil sample to view 4-sensor trend lines.</p>
            </div>
        @endif
    </section>

    <!-- History Samples Table -->
    <section class="card table-card history-table">
        <div class="table-scroll">
            <table id="historyTable">
                <thead>
                    <tr>
                        <th style="width: 48px;"><span class="sr-only">Compare</span></th>
                        <th>Sample</th>
                        <th>Collected</th>
                        <th>Location</th>
                        <th>Device</th>
                        <th>Valid data</th>
                        <th>Assessment</th>
                        <th>Candidate crops</th>
                        <th>Report</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($samples as $sample)
                        <tr data-id="{{ $sample['id'] }}"
                            data-sample='@json($sample)'
                            data-report-url="{{ route('report', ['id' => $sample['id']]) }}">
                            <td>
                                <input type="checkbox"
                                       class="sample-checkbox"
                                       value="{{ $sample['id'] }}"
                                       aria-label="Select sample {{ $sample['id'] }} for side-by-side comparison"
                                       style="width: 18px; height: 18px; accent-color: var(--green-700);">
                            </td>
                            <td>
                                <b>{{ $sample['id'] }}</b>
                                <small>{{ $sample['name'] }}</small>
                            </td>
                            <td>{{ $sample['date'] }}</td>
                            <td>{{ $sample['location'] }}</td>
                            <td>{{ $sample['device'] }}</td>
                            <td><b>{{ $sample['valid_count'] }}</b></td>
                            <td>
                                <x-badge :tone="$sample['assessment'] === 'Reviewed' ? 'green' : 'amber'">
                                    {{ $sample['assessment'] }}
                                </x-badge>
                            </td>
                            <td>{{ $sample['crops'] }}</td>
                            <td>
                                <a href="{{ route('report', ['id' => $sample['id']]) }}" class="btn btn-ghost btn-compact">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" style="text-align: center; padding: 24px; color: var(--muted);">
                                No soil samples matched the selected filters.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if(isset($paginator) && $paginator->hasPages())
            <div class="pagination">
                <span>Showing {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} of {{ $paginator->total() }} samples</span>
                <div>
                    @if ($paginator->onFirstPage())
                        <button type="button" class="btn btn-ghost" disabled>Previous</button>
                    @else
                        <a href="{{ $paginator->previousPageUrl() }}" class="btn btn-ghost">Previous</a>
                    @endif

                    @if ($paginator->hasMorePages())
                        <a href="{{ $paginator->nextPageUrl() }}" class="btn btn-secondary">Next</a>
                    @else
                        <button type="button" class="btn btn-secondary" disabled>Next</button>
                    @endif
                </div>
            </div>
        @else
            <div class="pagination">
                <span>Showing {{ count($samples) }} samples</span>
            </div>
        @endif
    </section>

    <!-- Side-by-Side Sample Comparison Modal -->
    <div class="compare-modal-backdrop" id="sampleCompareModal" hidden role="dialog" aria-modal="true" aria-labelledby="sampleCompareTitle">
        <div class="compare-modal">
            <div class="compare-modal-head">
                <div>
                    <span class="section-kicker">Side-by-side review</span>
                    <h2 id="sampleCompareTitle">Soil Sample Comparison</h2>
                </div>
                <button type="button" class="btn btn-ghost" id="closeSampleCompareBtn" aria-label="Close comparison modal">Close</button>
            </div>
            <div class="table-scroll">
                <table id="sampleCompareTable" style="white-space: normal;"></table>
            </div>
        </div>
    </div>
@endsection

