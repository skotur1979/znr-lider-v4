<!DOCTYPE html>
<html lang="hr">
<head>

    <meta charset="UTF-8">

    <title>{{ $title }}</title>

    <style>

        @page {
            margin: 20mm 13mm 18mm 13mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9px;
            color: #1f2937;
            line-height: 1.4;
        }

        .header {
            margin-bottom: 16px;
            padding-bottom: 10px;
            border-bottom: 3px solid #1f2937;
        }

        .brand {
            font-size: 23px;
            font-weight: bold;
            color: #1f2937;
            margin-bottom: 4px;
        }

        .report-title {
            font-size: 15px;
            font-weight: bold;
            text-transform: uppercase;
        }

        .subtitle {
            margin-top: 6px;
            font-size: 10px;
            color: #4b5563;
        }

        .footer {
            position: fixed;
            bottom: -34px;
            left: 0;
            right: 0;
            border-top: 1px solid #d1d5db;
            padding-top: 6px;
            font-size: 8px;
            color: #6b7280;
        }

        h2 {
            font-size: 13px;
            margin-top: 19px;
            margin-bottom: 7px;
            padding-bottom: 5px;
            border-bottom: 1px solid #d1d5db;
            color: #1f2937;
            page-break-after: avoid;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }

        thead {
            display: table-header-group;
        }

        tr {
            page-break-inside: avoid;
        }

        th {
            padding: 7px 6px;
            border: 1px solid #374151;
            background: #1f2937;
            color: #ffffff;
            text-align: left;
            font-weight: bold;
            font-size: 9px;
        }

        td {
            padding: 5px 6px;
            border: 1px solid #d1d5db;
            vertical-align: middle;
            word-wrap: break-word;
        }

        tbody tr:nth-child(even) {
            background: #f8fafc;
        }

        .details-table td:first-child {
            width: 30%;
            font-weight: bold;
            background: #f3f4f6;
        }

        .summary-table td:not(:first-child),
        .summary-table th:not(:first-child) {
            text-align: center;
        }

        .summary-total td {
            font-weight: bold;
            border-top: 2px solid #9ca3af;
        }

        .summary-cards {
            border-collapse: separate;
            border-spacing: 7px;
            margin-left: -7px;
            margin-bottom: 14px;
        }

        .summary-cards td {
            width: 25%;
            padding: 12px;
            text-align: center;
        }

        .stat-number {
            font-size: 21px;
            font-weight: bold;
        }

        .stat-label {
            font-size: 9px;
            font-weight: bold;
            margin-top: 4px;
        }

        .neutral {
            background: #f3f4f6;
            color: #374151;
        }

        .danger {
            background: #ff0000;
            color: #ffffff;
            font-weight: bold;
        }

        .warning {
            background: #ffff00;
            color: #000000;
            font-weight: bold;
        }

        .success {
            background: #ffffff;
            color: #000000;
        }

        .empty-row {
            color: #6b7280;
            text-align: center;
            font-style: italic;
            padding: 10px;
        }

        .status-cell {
            font-weight: bold;
            text-align: center;
        }

        .note {
            font-size: 8px;
            color: #6b7280;
            margin-top: 7px;
            margin-bottom: 12px;
        }

        .center {
            text-align: center;
        }

    </style>

</head>

<body>

    <div class="footer">

        ZNR LIDER |
        {{ $organization }} |
        Izrađeno: {{ $generated_at }}

    </div>

    <div class="header">

        <div class="brand">
            ZNR LIDER
        </div>

        <div class="report-title">
            {{ $title }}
        </div>

        <div class="subtitle">
            {{ $organization }} — {{ $location_name }}
        </div>

        <div class="subtitle">
            Datum izrade: {{ $generated_at }}
        </div>

    </div>

    <table class="summary-cards">

        <tr>

            <td class="neutral">

                <div class="stat-number">
                    {{ $total_resources }}
                </div>

                <div class="stat-label">
                    Dodijeljeni aktivni resursi
                </div>

            </td>

            <td class="{{ $totals['danger'] > 0
                ? 'danger'
                : 'neutral' }}">

                <div class="stat-number">
                    {{ $totals['danger'] }}
                </div>

                <div class="stat-label">
                    Istekli rokovi
                </div>

            </td>

            <td class="{{ $totals['warning'] > 0
                ? 'warning'
                : 'neutral' }}">

                <div class="stat-number">
                    {{ $totals['warning'] }}
                </div>

                <div class="stat-label">
                    Uskoro istječe
                </div>

            </td>

            <td class="neutral">

                <div class="stat-number">
                    {{ $totals['success'] }}
                </div>

                <div class="stat-label">
                    Važeći rokovi
                </div>

            </td>

        </tr>

    </table>

    <div class="note">

        Izvještaj prikazuje podatke dostupne korisniku
        prema njegovim korisničkim ovlastima.
        Broj rokova može biti veći od broja resursa.

    </div>

    @foreach ($sections as $section)

        <h2>
            {{ $loop->iteration }}.
            {{ $section['title'] }}
        </h2>

        <table class="{{ $section['title'] === 'Sažetak'
            ? 'details-table'
            : (
                $section['title'] === 'Pregled rokova'
                    ? 'summary-table'
                    : ''
            ) }}">

            <thead>

                <tr>

                    @foreach ($section['headings'] as $heading)

                        <th>
                            {{ $heading }}
                        </th>

                    @endforeach

                </tr>

            </thead>

            <tbody>

                @forelse ($section['rows'] as $row)

                    <tr class="{{ ($row[0] ?? '') === 'UKUPNO'
                        ? 'summary-total'
                        : '' }}">

                        @foreach ($row as $index => $value)

                            @php

                                $statusColumn =
                                    $section['status_column'];

                                $isStatus =
                                    $statusColumn !== null
                                    && $statusColumn === $index + 1;

                                /*
                                 * Oznacavamo datum isteka
                                 * i pripadajuci status roka.
                                 */

                                $isDeadlineCell =
                                    $statusColumn !== null
                                    && in_array(
                                        $index + 1,
                                        [
                                            $statusColumn - 1,
                                            $statusColumn,
                                        ],
                                        true
                                    );

                                $deadlineStatus =
                                    $statusColumn !== null
                                        ? (string) (
                                            $row[$statusColumn - 1]
                                            ?? ''
                                        )
                                        : '';

                                $highlightDeadline =
                                    $isDeadlineCell
                                    && in_array(
                                        $deadlineStatus,
                                        [
                                            'Isteklo',
                                            'Uskoro istječe',
                                        ],
                                        true
                                    );

                                $colors =
                                    $highlightDeadline
                                        ? \App\Services\WorkLocationReportService::statusColors(
                                            $deadlineStatus
                                        )
                                        : null;
                                /*
                                 * U zbirnom pregledu
                                 * ne bojimo nule niti
                                 * neprimjenjive vrijednosti.
                                 */

                                $summaryClass =
                                    $section['title'] === 'Pregled rokova'
                                    && is_numeric($value)
                                    && (float) $value > 0
                                        ? match ($index) {
                                            2 => 'danger',
                                            3 => 'warning',
                                            default => '',
                                        }
                                        : '';

                            @endphp

                            <td

                                class="{{ $isStatus || $highlightDeadline
                                    ? 'status-cell'
                                    : $summaryClass }}"

                                @if ($colors)

                                    style="
                                        background-color: #{{ $colors['background'] }};
                                        color: #{{ $colors['text'] }};
                                    "

                                @endif

                            >

                                {{ $value }}

                            </td>

                        @endforeach

                    </tr>

                @empty

                    <tr>

                        <td
                            colspan="{{ count($section['headings']) }}"
                            class="empty-row"
                        >

                            {{ match ($section['title']) {

                                'Povijest dodjela' =>
                                    'Nema zaključenih dodjela.',

                                'Zapažanja',
                                'Nadzori i 5S',
                                'Dozvole za rad',
                                'Incidenti – ozljede' =>
                                    'Nema povezanih zapisa.',

                                default =>
                                    'Nema aktivnih dodijeljenih resursa.',

                            } }}

                        </td>

                    </tr>

                @endforelse

            </tbody>

        </table>

        @if ($section['title'] === 'Sigurnost i aktivnosti')

            <div class="note">

                Sigurnosne aktivnosti obuhvaćaju sve godine
                i neobrisane zapise povezane s lokacijom,
                u skladu s korisničkim ovlastima.

                Vremensko stanje dozvola za rad ne predstavlja
                potvrdu odobrenja radova, potpisa ili ispunjavanja
                sigurnosnih uvjeta.

                Duži opisi prikazani su u sažetom obliku.
                Cjeloviti podaci dostupni su u centralnim evidencijama.

            </div>

        @endif

    @endforeach

    <div class="note">

        Napomena: crveno označava istekle rokove,
        a žuto rokove koji istječu unutar 30 dana,
        uključujući današnji datum.

        Važeći rokovi s više od 30 dana
        do isteka nisu posebno označeni.

        Izvještaj je generiran prema stanju
        evidencija na datum izrade.

    </div>

</body>
</html>