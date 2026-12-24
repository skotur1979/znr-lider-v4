<!DOCTYPE html>
<html lang="hr">

<head>

    <meta charset="UTF-8">

    <title>ZNR LIDER - Mjesečni HSE sažetak</title>

    <style>

        @page {
            margin: 14px;
        }

        * {
            font-family: "DejaVu Sans", sans-serif;
            box-sizing: border-box;
        }

        body {
            margin: 0;
            color: #0f172a;
            font-size: 10px;
            line-height: 1.3;
        }

        .header {
            background: #111827;
            color: #ffffff;
            padding: 18px 24px 16px;
            border-radius: 12px;
            margin-bottom: 10px;
        }

        .brand {
            font-size: 10px;
            font-weight: 900;
            letter-spacing: 1.3px;
            color: #f59e0b;
            text-transform: uppercase;
        }

        .title {
            margin-top: 6px;
            font-size: 23px;
            line-height: 28px;
            font-weight: 900;
        }

        .meta {
            margin-top: 5px;
            font-size: 10px;
            color: #cbd5e1;
        }

        .section-title {
            font-size: 13px;
            font-weight: 900;
            margin: 9px 0 5px;
            padding-bottom: 4px;
            border-bottom: 2px solid #f59e0b;
            page-break-after: avoid;
        }

        .stats {
            width: 100%;
            table-layout: fixed;
            border-collapse: separate;
            border-spacing: 6px;
            margin: 0 -6px 3px -6px;
            page-break-inside: avoid;
        }

        .stat {
            border-radius: 10px;
            padding: 7px 9px;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            vertical-align: top;
            page-break-inside: avoid;
        }

        .stat-red {
            background: #fff1f2;
            border-color: #fecdd3;
        }

        .stat-yellow {
            background: #fffbeb;
            border-color: #fde68a;
        }

        .stat-blue {
            background: #eff6ff;
            border-color: #bfdbfe;
        }

        .stat-green {
            background: #ecfdf5;
            border-color: #bbf7d0;
        }

        .stat-purple {
            background: #f5f3ff;
            border-color: #ddd6fe;
        }

        .stat-slate {
            background: #f8fafc;
            border-color: #cbd5e1;
        }

        .stat-label {
            font-size: 8px;
            font-weight: 900;
            color: #64748b;
            text-transform: uppercase;
            margin-bottom: 3px;
        }

        .stat-value {
            font-size: 19px;
            line-height: 21px;
            font-weight: 900;
        }

        .stat-note {
            margin-top: 2px;
            font-size: 8px;
            color: #64748b;
            font-weight: 700;
        }

        .red {
            color: #dc2626;
        }

        .yellow {
            color: #d97706;
        }

        .blue {
            color: #2563eb;
        }

        .green {
            color: #16a34a;
        }

        .purple {
            color: #7c3aed;
        }

        .slate {
            color: #334155;
        }

        .smart-box {
            background: #fef3c7;
            border: 1px solid #f59e0b;
            border-radius: 11px;
            padding: 7px 10px;
            margin-bottom: 7px;
            font-size: 9px;
            line-height: 12px;
            color: #92400e;
            page-break-inside: avoid;
        }

        .muted {
            color: #64748b;
            font-size: 8px;
            line-height: 12px;
        }

        .center {
            text-align: center;
        }

        .right {
            text-align: right;
        }

        table.data {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #e2e8f0;
            table-layout: fixed;
        }

        table.data thead {
            display: table-header-group;
        }

        table.data tr {
            page-break-inside: avoid;
        }

        table.data th {
            background: #f1f5f9;
            padding: 5px 7px;
            font-size: 9px;
            font-weight: 900;
            color: #334155;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
        }

        table.data td {
            padding: 4px 7px;
            font-size: 9px;
            color: #0f172a;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: middle;
            word-wrap: break-word;
        }

        table.data tr:nth-child(even) td {
            background: #f8fafc;
        }

        table.records th {
            padding: 6px 4px;
            font-size: 8px;
            text-align: center;
        }

        table.records td {
            padding: 6px 4px;
            font-size: 8.5px;
            vertical-align: top;
        }

        .badge {
            display: inline-block;
            min-width: 24px;
            border-radius: 999px;
            padding: 2px 5px;
            font-weight: 900;
            text-align: center;
            font-size: 8px;
        }

        .badge-red {
            background: #fee2e2;
            color: #dc2626;
            border: 1px solid #fecaca;
        }

        .badge-yellow {
            background: #fef3c7;
            color: #d97706;
            border: 1px solid #fde68a;
        }

        .badge-green {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }

        .badge-blue {
            background: #dbeafe;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
        }

        .badge-slate {
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #cbd5e1;
        }

        .deadline-badge {
            white-space: nowrap;
            font-size: 7.5px;
        }

        .activity {
            font-weight: bold;
            margin-bottom: 3px;
        }

        .priority-high {
            color: #dc2626;
            font-weight: 900;
        }

        .priority-medium {
            color: #d97706;
            font-weight: 900;
        }

        .priority-low {
            color: #15803d;
            font-weight: 900;
        }

        .actions-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 11px;
            padding: 8px 12px;
            page-break-inside: avoid;
        }

        .actions {
            margin: 0;
            padding-left: 16px;
        }

        .actions li {
            margin-bottom: 4px;
            font-size: 9px;
            line-height: 13px;
        }

        .conclusion {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-left: 5px solid #2563eb;
            border-radius: 11px;
            padding: 7px 10px;
            color: #1e3a8a;
            font-size: 9px;
            line-height: 13px;
            page-break-inside: avoid;
            margin-top: 8px;
        }

        .footer {
            margin-top: 9px;
            padding-top: 6px;
            border-top: 1px solid #e2e8f0;
            font-size: 8px;
            line-height: 11px;
            color: #64748b;
            text-align: center;
        }

        .page-break-before {
            page-break-before: always;
        }

        /* Kompaktniji raspored mjesečnog izvještaja */

        .header {
            padding: 14px 24px 12px;
            margin-bottom: 7px;
        }

        .section-title {
            margin: 4px 0 3px;
            padding-bottom: 2px;
        }

        .stats {
            border-spacing: 3px;
            margin: 0 -3px 1px -3px;
        }

        .stat {
            padding: 4px 9px;
        }

        table.data td {
            padding: 3px 7px;
        }

    </style>

</head>

<body>

    @php

        /*
         * Postojeća logika KPI sažetka.
         */
        $managementKpiRows = collect(
            $managementKpis ?? []
        )
            ->flatten(1)
            ->filter(
                fn (array $row): bool =>
                    in_array(
                        $row['category'] ?? '',
                        [
                            'ZNR',
                            'Okoliš',
                        ],
                        true
                    )
            )
            ->values();

        $kpiCounts = $managementKpiRows
            ->countBy(
                fn (array $row): string =>
                    match ($row['status'] ?? null) {
                        'success' => 'success',
                        'warning' => 'warning',
                        'danger' => 'danger',
                        default => 'unrated',
                    }
            );

        $shortText = fn ($value, $limit = 140) =>
            \Illuminate\Support\Str::limit(
                \Illuminate\Support\Str::squish(
                    (string) $value
                ),
                $limit
            );

        $formatKg = fn ($value) =>
            number_format(
                (float) $value,
                2,
                ',',
                '.'
            );

        /*
         * Priprema vizualnih kartica.
         *
         * Ne izvršava upite i ne mijenja
         * postojeće izračune pokazatelja.
         */
        $card = fn (
            string $label,
            $value,
            string $tone,
            string $note = ''
        ): array => [
            'label' => $label,
            'value' => $value,
            'tone' => $tone,
            'note' => $note,
        ];

        $monthlyGroups = [];

        /*
         * SIGURNOSNI DOGAĐAJI
         */
        if ($access['incidents'] ?? false) {
            $monthlyGroups[] = [
                'title' => 'Sigurnosni događaji',

                'cards' => [
                    $card(
                        'LTA',
                        $periodLta,
                        'red',
                        'ozljede s izgubljenim danima'
                    ),

                    $card(
                        'MTA',
                        $periodMta,
                        'yellow',
                        'medicinska obrada'
                    ),

                    $card(
                        'FAA',
                        $periodFaa,
                        'blue',
                        'prva pomoć'
                    ),

                    $card(
                        'Izgubljeni dani',
                        $periodLostDays,
                        'red',
                        'zbog LTA ozljeda'
                    ),
                ],
            ];
        }

        /*
         * ZAPAŽANJA
         */
        if ($access['observations'] ?? false) {
            $monthlyGroups[] = [
                'title' => 'Zapažanja',

                'cards' => [
                    $card(
                        'Near Miss',
                        $periodNearMiss,
                        'blue',
                        'skoro nezgode'
                    ),

                    $card(
                        'Negativna',
                        $periodNegative,
                        'red',
                        'negativna zapažanja'
                    ),

                    $card(
                        'Pozitivna',
                        $periodPositive,
                        'green',
                        'pozitivna zapažanja'
                    ),

                    $card(
                        'Ukupno',
                        $periodObservationTotal,
                        'slate',
                        'prijavljena zapažanja'
                    ),
                ],
            ];
        }

        /*
         * NADZORI I ZAVRŠENE AKTIVNOSTI
         */
        $executionCards = [];

        if ($access['inspections'] ?? false) {
            $executionCards[] = $card(
                'Provedeni nadzori',
                $periodInspections,
                'blue',
                'u odabranom mjesecu'
            );

            $executionCards[] = $card(
                'Ukupno nalaza',
                $periodFindingsTotal,
                'slate',
                'nalazi nadzora'
            );
        }

        if ($actionPlanAvailable) {
            $executionCards[] = $card(
                'Završene aktivnosti',
                $managementPlan['closed_in_period'],
                'green',
                's datumom završetka u mjesecu'
            );
        }

        if ($executionCards !== []) {
            $monthlyGroups[] = [
                'title' => 'Nadzori i provedba aktivnosti',

                'cards' => $executionCards,
            ];
        }

        /*
         * OKOLIŠ I OTPAD
         */
        if ($access['onto_records'] ?? false) {
            $monthlyGroups[] = [
                'title' => 'Okoliš i otpad',

                'cards' => [
                    $card(
                        'Neopasni otpad',
                        $formatKg(
                            $nonHazardousWasteKg
                        ),
                        'green',
                        'kg'
                    ),

                    $card(
                        'Opasni otpad',
                        $formatKg(
                            $hazardousWasteKg
                        ),
                        'red',
                        'kg'
                    ),

                    $card(
                        'Komunalni otpad',
                        $formatKg(
                            $municipalWasteKg
                        ),
                        'blue',
                        'kg'
                    ),
                ],
            ];
        }

        /*
         * KPI STATUS
         */
        if (
            ($access['kpis'] ?? false)
            && $managementKpiRows->isNotEmpty()
        ) {
            $monthlyGroups[] = [
                'title' => 'KPI status',

                'cards' => [
                    $card(
                        'U cilju',
                        $kpiCounts->get('success', 0),
                        'green',
                        'KPI pokazatelja'
                    ),

                    $card(
                        'Upozorenje',
                        $kpiCounts->get('warning', 0),
                        'yellow',
                        'zahtijeva praćenje'
                    ),

                    $card(
                        'Izvan cilja',
                        $kpiCounts->get('danger', 0),
                        'red',
                        'zahtijeva postupanje'
                    ),

                    $card(
                        'Bez ocjene',
                        $kpiCounts->get('unrated', 0),
                        'blue',
                        'nema rezultata ili cilja'
                    ),
                ],
            ];
        }

    @endphp


    {{-- ===================================================== --}}
    {{-- STRANICA 1: MJESEČNI HSE PREGLED                        --}}
    {{-- ===================================================== --}}

    <div class="header">

        <div class="brand">
            ZNR LIDER
        </div>

        <div class="title">
            Mjesečni HSE sažetak za voditelja
        </div>

        <div class="meta">

            {{ $organizationName }}

            &nbsp; · &nbsp;

            {{ $reportPeriodLabel }}

            &nbsp; · &nbsp;

            Izrađeno: {{ $reportDate }}

        </div>

    </div>


    @if ($periodIncomplete)

        <div class="smart-box">

            Odabrano mjesečno razdoblje još nije
            završeno. Prikazani su podaci evidentirani
            do trenutka izrade izvještaja.

        </div>

    @endif


    {{-- MJESEČNI REZULTATI --}}

    @forelse ($monthlyGroups as $group)

        <div class="section-title">

            {{ $group['title'] }}

        </div>

        <table class="stats">

            <tr>

                @foreach ($group['cards'] as $item)

                    <td
                        class="stat stat-{{ $item['tone'] }}"
                        style="width: {{ 100 / count($group['cards']) }}%;"
                    >

                        <div class="stat-label">

                            {{ $item['label'] }}

                        </div>

                        <div class="stat-value {{ $item['tone'] }}">

                            {{ $item['value'] }}

                        </div>

                        @if (filled($item['note']))

                            <div class="stat-note">

                                {{ $item['note'] }}

                            </div>

                        @endif

                    </td>

                @endforeach

            </tr>

        </table>

    @empty

        <div class="smart-box">

            Nema dostupnih mjesečnih pokazatelja
            za prikaz.

        </div>

    @endforelse


    @if (
        ($access['kpis'] ?? false)
        && $managementKpiRows->isEmpty()
    )

        <div class="section-title">
            KPI status
        </div>

        <div class="muted">

            Nema dostupnih KPI pokazatelja
            za odabrano razdoblje.

        </div>

    @endif


    {{-- ===================================================== --}}
    {{-- TRENUTNO STANJE EVIDENCIJSKIH ROKOVA                    --}}
    {{-- ===================================================== --}}

    <div class="section-title">
        Trenutno stanje evidencijskih rokova
    </div>

    <div class="muted">

        Stanje na datum izrade izvještaja.
        Operativne aktivnosti prikazane su
        zasebno u Akcijskom planu.

    </div>


    @if ($deadlineRows->isNotEmpty())

        <table class="stats">

            <tr>

                <td class="stat stat-red">

                    <div class="stat-label">
                        Isteklo
                    </div>

                    <div class="stat-value red">

                        {{ $deadlineExpired }}

                    </div>

                    <div class="stat-note">
                        zahtijeva postupanje
                    </div>

                </td>


                <td class="stat stat-yellow">

                    <div class="stat-label">
                        U 30 dana
                    </div>

                    <div class="stat-value yellow">

                        {{ $deadlineSoon }}

                    </div>

                    <div class="stat-note">
                        potrebno planirati
                    </div>

                </td>

            </tr>

        </table>


        <div class="section-title">
            Najkritičnija područja
        </div>

        <table class="data">

            <thead>

                <tr>

                    <th style="width: 60%;">
                        Područje
                    </th>

                    <th style="width: 20%; text-align: center;">
                        Isteklo
                    </th>

                    <th style="width: 20%; text-align: center;">
                        U 30 dana
                    </th>

                </tr>

            </thead>

            <tbody>

                @forelse ($topDeadlineRows as $row)

                    <tr>

                        <td>

                            {{ $row['label'] }}

                        </td>

                        <td class="center">

                            <span class="badge {{ $row['expired'] > 0 ? 'badge-red' : 'badge-slate' }}">

                                {{ $row['expired'] }}

                            </span>

                        </td>

                        <td class="center">

                            <span class="badge {{ $row['soon'] > 0 ? 'badge-yellow' : 'badge-slate' }}">

                                {{ $row['soon'] }}

                            </span>

                        </td>

                    </tr>

                @empty

                    <tr>

                        <td colspan="3" class="center">

                            Nema isteklih rokova ni
                            rokova koji istječu uskoro.

                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>

        <div
            class="muted"
            style="margin-top: 4px;"
        >

            Prikaz najviše pet prioritetnih
            evidencijskih područja.

        </div>

    @else

        <div class="smart-box">

            Nema dostupnih evidencijskih rokova
            za prikaz.

        </div>

    @endif


    <div class="footer">

        @if ($actionPlanAvailable)

            Završene aktivnosti odnose se na
            trenutačno završene zapise s evidentiranim
            datumom završetka u odabranom mjesecu.

            &nbsp; | &nbsp;

        @endif

        Podaci prema pravima korisnika.

        &nbsp; | &nbsp;

        ZNR LIDER

    </div>


    {{-- ===================================================== --}}
    {{-- STRANICA 2: PRIORITETNE UPRAVLJAČKE AKTIVNOSTI          --}}
    {{-- ===================================================== --}}

    @if ($actionPlanAvailable)

        <div class="page-break-before"></div>

        <div class="header">

            <div class="brand">
                ZNR LIDER
            </div>

            <div class="title">
                Prioritetne aktivnosti za voditelja
            </div>

            <div class="meta">

                {{ $organizationName }}

                &nbsp; · &nbsp;

                Trenutno stanje na: {{ $reportDate }}

            </div>

        </div>


        <div class="section-title">
            Operativno stanje
        </div>

        <table class="stats">

            <tr>

                <td class="stat stat-blue">

                    <div class="stat-label">
                        Otvorene aktivnosti
                    </div>

                    <div class="stat-value blue">

                        {{ $managementPlan['open'] }}

                    </div>

                    <div class="stat-note">
                        potrebno izvršavanje
                    </div>

                </td>


                <td class="stat stat-red">

                    <div class="stat-label">
                        Istekao rok
                    </div>

                    <div class="stat-value red">

                        {{ $managementPlan['overdue'] }}

                    </div>

                    <div class="stat-note">
                        zahtijeva postupanje
                    </div>

                </td>


                <td class="stat stat-yellow">

                    <div class="stat-label">
                        Uskoro istječe
                    </div>

                    <div class="stat-value yellow">

                        {{ $managementPlan['due_soon'] }}

                    </div>

                    <div class="stat-note">
                        izvršavanje unutar 30 dana
                    </div>

                </td>

            </tr>

        </table>


        <div class="section-title">
            Prioritetne mjere iz Akcijskog plana
        </div>

        <div
            class="muted"
            style="margin-bottom: 6px;"
        >

            Prikazuje se
            {{ $managementPlan['priority_rows']->count() }}
            od ukupno
            {{ $managementPlan['open'] }}
            otvorenih aktivnosti.

            Prednost imaju aktivnosti s prekoračenim
            rokovima, zatim aktivnosti kojima se
            rok približava.

        </div>


        <table class="data records">

            <thead>

                <tr>

                    <th style="width: 5%;">
                        Br.
                    </th>

                    <th style="width: 14%;">
                        Izvor
                    </th>

                    <th style="width: 38%;">
                        Aktivnost / mjera
                    </th>

                    <th style="width: 17%;">
                        Odgovorna osoba
                    </th>

                    <th style="width: 13%;">
                        Rok
                    </th>

                    <th style="width: 13%;">
                        Status
                    </th>

                </tr>

            </thead>

            <tbody>

                @forelse (
                    $managementPlan['priority_rows']
                    as $row
                )

                    @php

                        $deadlineClass = match (
                            $row['deadline']
                        ) {
                            'overdue' => 'badge-red',
                            'due_soon' => 'badge-yellow',
                            'valid' => 'badge-green',
                            default => 'badge-slate',
                        };

                        $statusClass = match (
                            $row['status']
                        ) {
                            'in_progress' => 'badge-yellow',
                            'closed' => 'badge-green',
                            default => 'badge-blue',
                        };

                        $priorityLabel = match (
                            $row['priority'] ?? null
                        ) {
                            'critical' => 'Kritičan',
                            'high' => 'Visok',
                            'medium' => 'Srednji',
                            'low' => 'Nizak',
                            default => null,
                        };

                        $priorityClass = match (
                            $row['priority'] ?? null
                        ) {
                            'critical', 'high' =>
                                'priority-high',

                            'medium' =>
                                'priority-medium',

                            'low' =>
                                'priority-low',

                            default => '',
                        };

                    @endphp

                    <tr>

                        <td class="center">

                            {{ $loop->iteration }}

                        </td>

                        <td>

                            {{ $shortText(
                                $row['source'],
                                60
                            ) }}

                        </td>

                        <td>

                            <div class="activity">

                                {{ $shortText(
                                    $row['activity'],
                                    150
                                ) }}

                            </div>

                            @if (filled($row['location'] ?? null))

                                <div class="muted">

                                    Lokacija:

                                    {{ $shortText(
                                        $row['location'],
                                        50
                                    ) }}

                                </div>

                            @endif

                            @if ($priorityLabel)

                                <div class="muted">

                                    Prioritet:

                                    <span class="{{ $priorityClass }}">

                                        {{ $priorityLabel }}

                                    </span>

                                </div>

                            @endif

                        </td>

                        <td>

                            {{ $shortText(
                                ($row['responsible'] ?? null)
                                ?: ($row['assigned_user'] ?? null)
                                ?: '—',
                                55
                            ) }}

                        </td>

                        <td class="center">

                            <span class="badge deadline-badge {{ $deadlineClass }}">

                                @if (filled($row['due_date'] ?? null))

                                    {{ \Illuminate\Support\Carbon::parse(
                                        $row['due_date']
                                    )->format('d.m.Y.') }}

                                @else

                                    Bez roka

                                @endif

                            </span>

                        </td>

                        <td class="center">

                            <span class="badge {{ $statusClass }}">

                                {{ \App\Services\ActionPlanService::STATUSES[
                                    $row['status']
                                ] ?? $row['status'] }}

                            </span>

                        </td>

                    </tr>

                @empty

                    <tr>

                        <td colspan="6" class="center">

                            Nema otvorenih aktivnosti
                            za prikaz.

                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>


        {{-- PREPORUČENE AKTIVNOSTI --}}

        <div class="section-title">
            Preporučeni prioriteti postupanja
        </div>

        <div class="actions-box">

            <ol class="actions">

                @if ($deadlineExpired > 0)

                    <li>

                        Planirati rješavanje

                        <strong class="red">
                            {{ $deadlineExpired }}
                        </strong>

                        evidentiranih isteklih rokova,
                        uz prednost najkritičnijim
                        područjima.

                    </li>

                @endif

                @if ($managementPlan['overdue'] > 0)

                    <li>

                        Prioritetno pregledati

                        <strong class="red">
                            {{ $managementPlan['overdue'] }}
                        </strong>

                        aktivnosti s prekoračenim
                        rokom izvršenja.

                    </li>

                @endif

                @if ($deadlineSoon > 0)

                    <li>

                        Pravovremeno planirati

                        <strong class="yellow">
                            {{ $deadlineSoon }}
                        </strong>

                        evidencijskih rokova koji
                        istječu unutar 30 dana.

                    </li>

                @endif

                @if ($managementPlan['due_soon'] > 0)

                    <li>

                        Pratiti izvršavanje

                        <strong class="yellow">
                            {{ $managementPlan['due_soon'] }}
                        </strong>

                        aktivnosti kojima se
                        približava rok.

                    </li>

                @endif

                @if (
                    $deadlineExpired === 0
                    && $deadlineSoon === 0
                    && $managementPlan['overdue'] === 0
                    && $managementPlan['due_soon'] === 0
                )

                    <li>

                        Nastaviti redovito praćenje
                        obveza i izvršavanje otvorenih
                        aktivnosti.

                    </li>

                @endif

            </ol>

        </div>


        {{-- ZAKLJUČAK --}}

        <div class="conclusion">

            <strong>Zaključak za voditelja:</strong>

            Potpuni popis aktivnosti, odgovornosti,
            rokova i mogućnost ažuriranja statusa
            dostupni su kroz Akcijski plan.

            Privatni radni zadaci nisu uključeni
            u ovaj upravljački sažetak.

        </div>


        <div class="footer">

            Izvještaj sadrži podatke iz modula
            kojima korisnik ima pravo pristupa.

            &nbsp; | &nbsp;

            ZNR LIDER

        </div>

    @endif

</body>

</html>