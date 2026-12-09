@php
    $statistics = app(
        \App\Services\WorkLocationStatisticsService::class
    )->calculate($record);

    /*
    |--------------------------------------------------------------------------
    | Postojeće oznake rokova aplikacije
    |--------------------------------------------------------------------------
    */

    $statuses = [
        'danger' => [
            'label' => 'Isteklo',
            'icon' => 'heroicon-o-x-circle',
        ],

        'warning' => [
            'label' => 'Uskoro',
            'icon' => 'heroicon-o-exclamation-triangle',
        ],

        'success' => [
            'label' => 'Važeće',
            'icon' => 'heroicon-o-check-circle',
        ],
    ];

    /*
    |--------------------------------------------------------------------------
    | Ikone povezanih modula
    |--------------------------------------------------------------------------
    */

    $moduleIcons = [
        'employees' => 'heroicon-o-users',
        'machines' => 'heroicon-o-cog-6-tooth',
        'fires' => 'heroicon-o-fire',
        'chemicals' => 'heroicon-o-beaker',
        'first_aid' => 'heroicon-o-heart',
        'miscellaneous' => 'heroicon-o-clipboard-document-check',
        'documentation' => 'heroicon-o-folder-open',
    ];

    $deadlineRows = collect($statistics['rows'])
        ->filter(
            fn (array $row): bool =>
                $row['has_deadlines']
        );

    $totalDeadlines = array_sum(
        $statistics['totals']
    );
@endphp

<div class="wl-statistics">

    @if (count($statistics['rows']) > 0)

        {{-- ====================================================== --}}
        {{-- STATISTIČKE KARTICE --}}
        {{-- ====================================================== --}}

        <div class="wl-stat-grid">

            @foreach ($statistics['rows'] as $row)

                <div class="wl-stat-card">

                    <div class="wl-stat-heading">

                        <div class="wl-stat-icon">

                            <x-filament::icon
                                :icon="$moduleIcons[$row['type']] ?? 'heroicon-o-squares-2x2'"
                            />

                        </div>

                        <span class="wl-stat-title">
                            {{ $row['label'] }}
                        </span>

                    </div>

                    <div class="wl-stat-value">
                        {{ $row['count'] }}
                    </div>

                    @if ($row['has_deadlines'])

                        <div class="wl-stat-badges">

                            @foreach ($statuses as $color => $status)

                                <x-filament::badge
                                    :color="$color"
                                    :icon="$status['icon']"
                                    :title="$status['label']"
                                    size="sm"
                                >
                                    {{ $row['counts'][$color] }}
                                </x-filament::badge>

                            @endforeach

                        </div>

                    @else

                        <div class="wl-stat-caption">
                            Dodijeljeni zapisi
                        </div>

                    @endif

                </div>

            @endforeach

            {{-- UKUPNO STANJE ROKOVA --}}

            @if ($deadlineRows->isNotEmpty())

                <div class="wl-stat-card">

                    <div class="wl-stat-heading">

                        <div class="wl-stat-icon">

                            <x-filament::icon
                                icon="heroicon-o-calendar-days"
                            />

                        </div>

                        <span class="wl-stat-title">
                            Ukupno rokova
                        </span>

                    </div>

                    <div class="wl-stat-value">
                        {{ $totalDeadlines }}
                    </div>

                    <div class="wl-stat-badges">

                        @foreach ($statuses as $color => $status)

                            <x-filament::badge
                                :color="$color"
                                :icon="$status['icon']"
                                :title="$status['label']"
                                size="sm"
                            >
                                {{ $statistics['totals'][$color] }}
                            </x-filament::badge>

                        @endforeach

                    </div>

                </div>

            @endif

        </div>

        {{-- ====================================================== --}}
        {{-- GRAFIČKI PRIKAZ STANJA ROKOVA --}}
        {{-- ====================================================== --}}

        @if ($deadlineRows->isNotEmpty())

            <div class="wl-deadline-section">

                <div class="wl-section-heading">
                    Status rokova evidencija
                </div>

                <div class="wl-deadline-bars">

                    @foreach ($deadlineRows as $row)

                        @php
                            $total = array_sum(
                                $row['counts']
                            );

                            $successPercent = $total > 0
                                ? $row['counts']['success'] / $total * 100
                                : 0;

                            $warningPercent = $total > 0
                                ? $row['counts']['warning'] / $total * 100
                                : 0;

                            $dangerPercent = $total > 0
                                ? $row['counts']['danger'] / $total * 100
                                : 0;
                        @endphp

                        <div class="wl-deadline-row">

                            <div class="wl-deadline-label">

                                <div class="wl-deadline-name">
                                    {{ $row['label'] }}
                                </div>

                                <div class="wl-deadline-count">
                                    {{ $total }} rokova
                                </div>

                            </div>

                            <div
                                class="wl-progress-track"
                                role="img"
                                aria-label="{{ $row['label'] }}: {{ $row['counts']['danger'] }} isteklo, {{ $row['counts']['warning'] }} uskoro, {{ $row['counts']['success'] }} važeće"
                            >

                                @if ($successPercent > 0)

                                    <div
                                        class="wl-progress-success"
                                        style="width: {{ number_format($successPercent, 6, '.', '') }}%"
                                        title="{{ $row['counts']['success'] }} važećih rokova"
                                    ></div>

                                @endif

                                @if ($warningPercent > 0)

                                    <div
                                        class="wl-progress-warning"
                                        style="width: {{ number_format($warningPercent, 6, '.', '') }}%"
                                        title="{{ $row['counts']['warning'] }} rokova uskoro istječe"
                                    ></div>

                                @endif

                                @if ($dangerPercent > 0)

                                    <div
                                        class="wl-progress-danger"
                                        style="width: {{ number_format($dangerPercent, 6, '.', '') }}%"
                                        title="{{ $row['counts']['danger'] }} isteklih rokova"
                                    ></div>

                                @endif

                            </div>

                        </div>

                    @endforeach

                </div>

                {{-- LEGENDA ROKOVA --}}

                <div class="wl-legend">

                    <x-filament::badge
                        color="success"
                        icon="heroicon-o-check-circle"
                        size="sm"
                    >
                        Važeće
                    </x-filament::badge>

                    <x-filament::badge
                        color="warning"
                        icon="heroicon-o-exclamation-triangle"
                        size="sm"
                    >
                        Istječe unutar 30 dana
                    </x-filament::badge>

                    <x-filament::badge
                        color="danger"
                        icon="heroicon-o-x-circle"
                        size="sm"
                    >
                        Isteklo
                    </x-filament::badge>

                </div>

            </div>

        @endif

        {{-- ====================================================== --}}
        {{-- DETALJNI PREGLED ROKOVA --}}
        {{-- ====================================================== --}}

        @if (count($statistics['deadlines']) > 0)

            <details class="wl-deadline-details">

                <summary class="wl-details-summary">

                    <div class="wl-summary-left">

                        <x-filament::icon
                            icon="heroicon-o-calendar-days"
                            class="wl-summary-icon"
                        />

                        <span>
                            Detaljni pregled rokova
                            ({{ count($statistics['deadlines']) }})
                        </span>

                    </div>

                    <x-filament::icon
                        icon="heroicon-o-chevron-down"
                        class="wl-summary-chevron"
                    />

                </summary>

                <div class="wl-table-container">

                    <table class="wl-deadline-table">

                        <thead>

                            <tr>
                                <th>Modul</th>
                                <th>Naziv</th>
                                <th>Vrsta roka</th>
                                <th>Vrijedi do</th>
                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($statistics['deadlines'] as $deadline)

                                <tr>

                                    <td>
                                        {{ $deadline['module'] }}
                                    </td>

                                    <td>
                                        {{ $deadline['name'] }}
                                    </td>

                                    <td>
                                        {{ $deadline['label'] }}
                                    </td>

                                    <td class="wl-date-cell">

                                        <x-filament::badge
                                            :color="$deadline['color']"
                                            :icon="$deadline['icon']"
                                            :title="$deadline['tooltip']"
                                            size="sm"
                                        >
                                            {{ $deadline['date'] }}
                                        </x-filament::badge>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>

            </details>

        @endif

    @else

        <div class="wl-empty">
            Nema dostupnih evidencija za prikaz statistike.
        </div>

    @endif

    {{-- ========================================================== --}}
    {{-- LOKALNI STILOVI STATISTIKE --}}
    {{-- ========================================================== --}}

    <style>

        /*
        |--------------------------------------------------------------------------
        | Osnovne boje - svijetla tema
        |--------------------------------------------------------------------------
        */

        .wl-statistics {
            --wl-card-bg: #ffffff;
            --wl-border: #e5e7eb;
            --wl-text: #111827;
            --wl-muted: #6b7280;
            --wl-track: #e5e7eb;
            --wl-header-bg: #f9fafb;
            --wl-icon-bg: rgba(245, 158, 11, 0.10);
            --wl-icon-color: #b45309;

            color: var(--wl-text);
            container-type: inline-size;
        }

        /*
        |--------------------------------------------------------------------------
        | Tamna tema
        |--------------------------------------------------------------------------
        */

        .dark .wl-statistics {
            --wl-card-bg: #18181b;
            --wl-border: rgba(255, 255, 255, 0.10);
            --wl-text: #f4f4f5;
            --wl-muted: #a1a1aa;
            --wl-track: #303036;
            --wl-header-bg: rgba(255, 255, 255, 0.035);
            --wl-icon-bg: rgba(245, 158, 11, 0.12);
            --wl-icon-color: #f59e0b;
        }

        /*
        |--------------------------------------------------------------------------
        | Raspored kartica
        |--------------------------------------------------------------------------
        */

        .wl-statistics .wl-stat-grid {
            display: grid;
            grid-template-columns: repeat(
                4,
                minmax(0, 1fr)
            );
            gap: 12px;
        }

        .wl-statistics .wl-stat-card {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 9px;
            padding: 14px 16px;
            border: 1px solid var(--wl-border);
            border-radius: 12px;
            background: var(--wl-card-bg);
        }

        .wl-statistics .wl-stat-heading {
            display: flex;
            align-items: center;
            gap: 9px;
            min-width: 0;
        }

        .wl-statistics .wl-stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 34px;
            width: 34px;
            height: 34px;
            border-radius: 9px;
            background: var(--wl-icon-bg);
            color: var(--wl-icon-color);
        }

        .wl-statistics .wl-stat-icon svg {
            width: 19px;
            height: 19px;
        }

        .wl-statistics .wl-stat-title {
            min-width: 0;
            font-size: 13px;
            line-height: 1.35;
            font-weight: 600;
            color: var(--wl-text);
        }

        .wl-statistics .wl-stat-value {
            font-size: 30px;
            font-weight: 700;
            line-height: 1.15;
            letter-spacing: -0.5px;
            font-variant-numeric: tabular-nums;
            color: var(--wl-text);
        }

        .wl-statistics .wl-stat-caption {
            display: flex;
            align-items: center;
            min-height: 22px;
            font-size: 12px;
            color: var(--wl-muted);
        }

        .wl-statistics .wl-stat-badges {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 5px;
            min-height: 22px;
        }

        /*
        |--------------------------------------------------------------------------
        | Grafički prikaz rokova
        |--------------------------------------------------------------------------
        */

        .wl-statistics .wl-deadline-section {
            margin-top: 21px;
            padding-top: 18px;
            border-top: 1px solid var(--wl-border);
        }

        .wl-statistics .wl-section-heading {
            margin-bottom: 15px;
            font-size: 15px;
            font-weight: 650;
            color: var(--wl-text);
        }

        .wl-statistics .wl-deadline-bars {
            display: flex;
            flex-direction: column;
            gap: 13px;
        }

        .wl-statistics .wl-deadline-row {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .wl-statistics .wl-deadline-label {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }

        .wl-statistics .wl-deadline-name {
            font-size: 13px;
            font-weight: 500;
            color: var(--wl-text);
        }

        .wl-statistics .wl-deadline-count {
            font-size: 12px;
            white-space: nowrap;
            color: var(--wl-muted);
        }

        .wl-statistics .wl-progress-track {
            display: flex;
            width: 100%;
            height: 9px;
            overflow: hidden;
            border-radius: 999px;
            background: var(--wl-track);
        }

        .wl-statistics .wl-progress-success {
            height: 100%;
            background: #16a34a;
        }

        .wl-statistics .wl-progress-warning {
            height: 100%;
            background: #eab308;
        }

        .wl-statistics .wl-progress-danger {
            height: 100%;
            background: #dc2626;
        }

        .wl-statistics .wl-legend {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin-top: 16px;
        }

        /*
        |--------------------------------------------------------------------------
        | Detaljni pregled rokova
        |--------------------------------------------------------------------------
        */

        .wl-statistics .wl-deadline-details {
            margin-top: 20px;
            border: 1px solid var(--wl-border);
            border-radius: 10px;
            overflow: hidden;
        }

        .wl-statistics .wl-details-summary {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 13px 15px;
            background: var(--wl-header-bg);
            cursor: pointer;
            list-style: none;
            font-size: 13px;
            font-weight: 600;
        }

        .wl-statistics .wl-details-summary::-webkit-details-marker {
            display: none;
        }

        .wl-statistics .wl-summary-left {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .wl-statistics .wl-summary-icon {
            flex-shrink: 0;
            width: 18px;
            height: 18px;
            color: var(--wl-muted);
        }

        .wl-statistics .wl-summary-chevron {
            flex-shrink: 0;
            width: 16px;
            height: 16px;
            color: var(--wl-muted);
            transition: transform 0.15s ease;
        }

        .wl-statistics details[open] .wl-summary-chevron {
            transform: rotate(180deg);
        }

        .wl-statistics .wl-table-container {
            width: 100%;
            overflow-x: auto;
        }

        .wl-statistics .wl-deadline-table {
            width: 100%;
            min-width: 600px;
            border-collapse: collapse;
            font-size: 13px;
        }

        .wl-statistics .wl-deadline-table th {
            padding: 12px 15px;
            text-align: left;
            font-weight: 600;
            color: var(--wl-muted);
            background: var(--wl-header-bg);
            border-bottom: 1px solid var(--wl-border);
        }

        .wl-statistics .wl-deadline-table td {
            padding: 12px 15px;
            border-bottom: 1px solid var(--wl-border);
        }

        .wl-statistics .wl-deadline-table tbody tr:last-child td {
            border-bottom: none;
        }

        .wl-statistics .wl-deadline-table tbody tr:hover {
            background: var(--wl-header-bg);
        }

        .wl-statistics .wl-date-cell {
            white-space: nowrap;
        }

        .wl-statistics .wl-empty {
            padding: 15px 0;
            font-size: 13px;
            color: var(--wl-muted);
        }

        /*
        |--------------------------------------------------------------------------
        | Prilagodba širini sadržaja
        |--------------------------------------------------------------------------
        */

        @container (max-width: 950px) {

            .wl-statistics .wl-stat-grid {
                grid-template-columns: repeat(
                    3,
                    minmax(0, 1fr)
                );
            }
        }

        @container (max-width: 700px) {

            .wl-statistics .wl-stat-grid {
                grid-template-columns: repeat(
                    2,
                    minmax(0, 1fr)
                );
            }

            .wl-statistics .wl-stat-card {
                padding: 12px;
            }

            .wl-statistics .wl-stat-value {
                font-size: 26px;
            }
        }

        @container (max-width: 350px) {

            .wl-statistics .wl-stat-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }

    </style>

</div>