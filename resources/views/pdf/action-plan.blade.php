<!DOCTYPE html>
<html lang="hr">

<head>

    <meta charset="UTF-8">

    <title>Akcijski plan - ZNR LIDER</title>

    <style>

        @page {
            margin: 18mm 12mm 15mm 12mm;
        }

        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9px;
            color: #1f2937;
        }

        h1 {
            margin: 0 0 4px 0;
            font-size: 21px;
            color: #17365d;
        }

        .header {
            margin-bottom: 14px;
            padding-bottom: 9px;
            border-bottom: 2px solid #17365d;
        }

        .subtitle {
            color: #64748b;
            font-size: 9px;
        }

        .summary {
            width: 100%;
            border-collapse: separate;
            border-spacing: 5px;
            margin-bottom: 14px;
            table-layout: fixed;
        }

        .summary td {
            width: 25%;
            padding: 8px;
            border: 1px solid #d1d5db;
            background: #f8fafc;
        }

        .summary-label {
            font-weight: bold;
            font-size: 9px;
        }

        .summary-number {
            font-size: 19px;
            font-weight: bold;
            margin-top: 3px;
        }

        .blue {
            color: #2563eb;
        }

        .red {
            color: #b91c1c;
        }

        .yellow {
            color: #b45309;
        }

        .green {
            color: #166534;
        }

        .records {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .records thead {
            display: table-header-group;
        }

        .records th {
            padding: 6px 4px;
            font-size: 8px;
            color: #ffffff;
            background: #17365d;
            border: 1px solid #d1d5db;
            text-align: center;
        }

        .records td {
            padding: 6px 4px;
            border: 1px solid #d1d5db;
            vertical-align: top;
            word-wrap: break-word;
        }

        .records tbody tr:nth-child(even) {
            background: #f8fafc;
        }

        .center {
            text-align: center;
        }

        .muted {
            color: #64748b;
            font-size: 8px;
        }

        .activity {
            font-weight: bold;
        }

        .description {
            margin-top: 4px;
            font-size: 8px;
        }

        .deadline {
            text-align: center;
        }

        .deadline-overdue {
            background: #ff0000;
            color: #ffffff;
            font-weight: bold;
            text-align: center;
        }

        .deadline-due-soon {
            background: #ffff00;
            color: #000000;
            font-weight: bold;
            text-align: center;
        }

        .deadline-valid,
        .deadline-closed {
            color: #1f2937;
        }

        .deadline-neutral {
            color: #4b5563;
        }

        .status-closed {
            font-weight: bold;
            color: #166534;
        }

        .status-in-progress {
            font-weight: bold;
            color: #b45309;
        }

        .status-transferred {
            color: #2563eb;
        }

        .footer {
            margin-top: 12px;
            padding-top: 8px;
            border-top: 1px solid #d1d5db;
            color: #64748b;
            font-size: 8px;
        }

    </style>

</head>

<body>

    <div class="header">

        <h1>Akcijski plan</h1>

        <div class="subtitle">

            ZNR LIDER

            &nbsp; | &nbsp;

            Datum izrade: {{ $generatedAt }}

            &nbsp; | &nbsp;

            Ukupno aktivnosti: {{ $rows->count() }}

        </div>

    </div>


    {{-- Sažetak izvezenih aktivnosti --}}

    <table class="summary">

        <tr>

            <td>

                <div class="summary-label">
                    Otvorene aktivnosti
                </div>

                <div class="summary-number blue">

                    {{ $summary['open'] }}

                </div>

            </td>

            <td>

                <div class="summary-label">
                    Istekao rok
                </div>

                <div class="summary-number red">

                    {{ $summary['overdue'] }}

                </div>

            </td>

            <td>

                <div class="summary-label">
                    Uskoro istječe
                </div>

                <div class="summary-number yellow">

                    {{ $summary['due_soon'] }}

                </div>

            </td>

            <td>

                <div class="summary-label">
                    Završene aktivnosti
                </div>

                <div class="summary-number green">

                    {{ $summary['closed'] }}

                </div>

            </td>

        </tr>

    </table>


    {{-- Popis aktivnosti --}}

    <table class="records">

        <thead>

            <tr>

                <th style="width: 3%;">
                    R.br.
                </th>

                <th style="width: 14%;">
                    Izvor
                </th>

                <th style="width: 27%;">
                    Aktivnost / mjera
                </th>

                <th style="width: 12%;">
                    Lokacija / Gradilište
                </th>

                <th style="width: 14%;">
                    Odgovorna osoba
                </th>

                <th style="width: 7%;">
                    Prioritet
                </th>

                <th style="width: 10%;">
                    Rok
                </th>

                <th style="width: 13%;">
                    Status
                </th>

            </tr>

        </thead>

        <tbody>

            @forelse ($rows as $row)

                @php

                    $priority = match ($row['priority']) {
                        'low' => 'Nizak',
                        'medium' => 'Srednji',
                        'high' => 'Visok',
                        'critical' => 'Kritičan',
                        default => $row['priority'] ?: '—',
                    };

                    $deadlineClass = match ($row['deadline']) {
                        'overdue' => 'deadline-overdue',
                        'due_soon' => 'deadline-due-soon',
                        'valid' => 'deadline-valid',
                        'closed' => 'deadline-closed',
                        default => 'deadline-neutral',
                    };

                    $statusClass = match ($row['status']) {
                        'closed' => 'status-closed',
                        'in_progress' => 'status-in-progress',
                        'transferred' => 'status-transferred',
                        default => '',
                    };

                @endphp

                <tr>

                    <td class="center">

                        {{ $loop->iteration }}

                    </td>

                    <td>

                        <strong>

                            {{ $row['source'] }}

                        </strong>

                        @if (filled($row['source_reference']))

                            <div class="muted">

                                {{ $row['source_reference'] }}

                            </div>

                        @endif

                        @if (filled($row['organization']))

                            <div class="muted">

                                {{ $row['organization'] }}

                            </div>

                        @endif

                    </td>

                    <td>

                        <div class="activity">

                            {{ $row['activity'] }}

                        </div>

                        @if (
                            filled($row['description'])
                            && $row['description'] !== $row['activity']
                        )

                            <div class="description">

                                {{ $row['description'] }}

                            </div>

                        @endif

                    </td>

                    <td>

                        {{ $row['location'] ?: '—' }}

                    </td>

                    <td>

                        {{ $row['responsible'] ?: '—' }}

                        @if (
                            filled($row['assigned_user'])
                            && $row['assigned_user'] !== $row['responsible']
                        )

                            <div class="muted">

                                Dodijeljeno:

                                {{ $row['assigned_user'] }}

                            </div>

                        @endif

                    </td>

                    <td class="center">

                        {{ $priority }}

                    </td>

                    <td class="deadline {{ $deadlineClass }}">

                        @if (filled($row['due_date']))

                            {{ \Illuminate\Support\Carbon::parse(
                                $row['due_date']
                            )->format('d.m.Y.') }}

                        @else

                            Bez roka

                        @endif

                    </td>

                    <td class="{{ $statusClass }}">

                        {{ \App\Services\ActionPlanService::STATUSES[
                            $row['status']
                        ] ?? $row['status'] }}

                        @if (filled($row['completed_at']))

                            <div class="muted">

                                Završeno:

                                {{ \Illuminate\Support\Carbon::parse(
                                    $row['completed_at']
                                )->format('d.m.Y.') }}

                            </div>

                        @endif

                    </td>

                </tr>

            @empty

                <tr>

                    <td
                        colspan="8"
                        class="center"
                    >

                        Nema aktivnosti za odabrane kriterije.

                    </td>

                </tr>

            @endforelse

        </tbody>

    </table>


    <div class="footer">

        Izvještaj sadrži aktivnosti prema odabranim filtrima
        i ovlastima korisnika u trenutku izvoza.

        &nbsp; | &nbsp;

        ZNR LIDER

    </div>

</body>

</html>