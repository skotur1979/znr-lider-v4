<div>
    @if (! $preview)
        <div style="
            padding:16px;
            border:1px solid #f59e0b;
            border-radius:12px;
        ">
            Pregled nije dostupan. Vratite se na prethodni
            korak i ponovno provjerite Excel datoteku.
        </div>
    @else
        @php
            $summary = $preview['summary'];

            $cards = [
                [
                    'label' => 'Ukupno redaka',
                    'value' => $summary['total'],
                    'color' => '#60a5fa',
                ],
                [
                    'label' => 'Novi zapisi',
                    'value' => $summary['created'],
                    'color' => '#22c55e',
                ],
                [
                    'label' => 'Za ažuriranje',
                    'value' => $summary['updated'],
                    'color' => '#60a5fa',
                ],
                [
                    'label' => 'Bez promjena',
                    'value' => $summary['unchanged'],
                    'color' => '#94a3b8',
                ],
                [
                    'label' => 'Duplikati',
                    'value' => $summary['duplicates'],
                    'color' => '#f59e0b',
                ],
                [
                    'label' => 'Pogreške',
                    'value' => $summary['errors']
                        + $summary['file_errors'],
                    'color' => '#ef4444',
                ],
            ];
        @endphp

        <div style="
            display:grid;
            grid-template-columns:
                repeat(auto-fit, minmax(125px, 1fr));
            gap:10px;
            margin-bottom:18px;
        ">
            @foreach ($cards as $card)
                <div style="
                    padding:14px;
                    border:1px solid rgba(148,163,184,.25);
                    border-radius:12px;
                    text-align:center;
                ">
                    <div style="
                        font-size:.8rem;
                        font-weight:600;
                    ">
                        {{ $card['label'] }}
                    </div>

                    <div style="
                        font-size:1.6rem;
                        font-weight:900;
                        color:{{ $card['color'] }};
                        margin-top:5px;
                    ">
                        {{ $card['value'] }}
                    </div>
                </div>
            @endforeach
        </div>

        @if ($summary['file_errors'] > 0)
            <div style="
                padding:12px;
                border:1px solid #ef4444;
                border-radius:10px;
                margin-bottom:14px;
                color:#ef4444;
            ">
                Excel datoteka ima neispravno zaglavlje.
                Uvoz nije moguć dok se pogreške ne isprave.
            </div>
        @endif

        @if (! empty($preview['issues']))
            <div style="
                font-size:.95rem;
                font-weight:800;
                margin-bottom:10px;
            ">
                Popis pogrešaka i duplikata
            </div>

            <div style="
                max-height:320px;
                overflow:auto;
                border:1px solid rgba(148,163,184,.25);
                border-radius:10px;
            ">
                <table style="
                    width:100%;
                    border-collapse:collapse;
                    text-align:left;
                    font-size:.8rem;
                ">
                    <thead>
                        <tr>
                            <th style="padding:10px;">
                                List
                            </th>

                            <th style="padding:10px;">
                                Redak
                            </th>

                            <th style="padding:10px;">
                                Naziv
                            </th>

                            <th style="padding:10px;">
                                Opis
                            </th>
                        </tr>
                    </thead>

                    <tbody>
                        @foreach ($preview['issues'] as $issue)
                            <tr style="
                                border-top:1px solid
                                rgba(148,163,184,.20);
                            ">
                                <td style="padding:10px;">
                                    {{ $issue['sheet'] }}
                                </td>

                                <td style="padding:10px;">
                                    {{ $issue['row'] }}
                                </td>

                                <td style="padding:10px;">
                                    {{ $issue['name'] ?? '—' }}
                                </td>

                                <td style="
                                    padding:10px;
                                    color:{{
                                        $issue['status'] === 'duplicate'
                                            ? '#f59e0b'
                                            : '#ef4444'
                                    }};
                                ">
                                    {{ $issue['message'] }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($preview['issue_count'] > 200)
                <div style="
                    margin-top:8px;
                    font-size:.8rem;
                ">
                    Prikazano je prvih 200 od
                    {{ $preview['issue_count'] }}
                    pronađenih problema.
                </div>
            @endif
        @else
            <div style="
                padding:12px;
                border:1px solid #22c55e;
                border-radius:10px;
                color:#22c55e;
            ">
                Provjera je završena bez pogrešaka
                i ponovljenih redaka.
            </div>
        @endif

        <div style="
            margin-top:14px;
            font-size:.8rem;
            line-height:1.5;
        ">
            Podaci još nisu spremljeni u bazu.
            Odaberite način uvoza i potvrdite spremanje.
            Neispravni redci i duplikati neće se uvesti.
        </div>
    @endif
</div>