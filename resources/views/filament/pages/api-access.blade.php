<x-filament-panels::page>

    <style>
        .znr-api-layout {
            display: grid;
            gap: 24px;
        }

        .znr-api-form {
            display: grid;
            gap: 20px;
        }

        .znr-api-field {
            display: grid;
            gap: 7px;
        }

        .znr-api-field-name {
            max-width: 600px;
        }

        .znr-api-field-expiration {
            max-width: 280px;
        }

        .znr-api-label {
            display: block;
            font-size: 14px;
            font-weight: 600;
            line-height: 1.5;
        }

        .znr-api-error {
            font-size: 13px;
            color: #dc2626;
        }

        .znr-api-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .znr-api-token-notice {
            margin-top: 24px;
            padding: 16px;
            border: 1px solid #f59e0b;
            border-radius: 10px;
            display: grid;
            gap: 12px;
        }

        .znr-api-token-notice strong {
            display: block;
            font-size: 14px;
        }

        .znr-api-token-input {
            display: block;
            width: 100%;
            box-sizing: border-box;
            padding: 11px 12px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: #f9fafb;
            color: #111827;
            font-family: monospace;
            font-size: 13px;
        }

        .znr-api-token-help {
            font-size: 13px;
            line-height: 1.6;
            color: #6b7280;
        }

        .znr-api-table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        .znr-api-table {
            width: 100%;
            min-width: 760px;
            border-collapse: collapse;
            font-size: 14px;
            text-align: left;
        }

        .znr-api-table th {
            padding: 14px 16px;
            border-bottom: 1px solid #e5e7eb;
            font-weight: 600;
            white-space: nowrap;
        }

        .znr-api-table td {
            padding: 14px 16px;
            border-bottom: 1px solid #f3f4f6;
            vertical-align: middle;
        }

        .znr-api-table tbody tr:last-child td {
            border-bottom: none;
        }

        .znr-api-table .znr-api-date {
            white-space: nowrap;
        }

        .znr-api-table .znr-api-empty {
            padding: 24px 16px;
            text-align: center;
            color: #6b7280;
        }

        .dark .znr-api-table th {
            border-bottom-color: #374151;
        }

        .dark .znr-api-table td {
            border-bottom-color: #374151;
        }

        .dark .znr-api-table .znr-api-empty,
        .dark .znr-api-token-help {
            color: #9ca3af;
        }

        .dark .znr-api-token-input {
            background: #111827;
            border-color: #4b5563;
            color: #f9fafb;
        }

        @media (max-width: 640px) {
            .znr-api-field-name,
            .znr-api-field-expiration {
                max-width: 100%;
            }

            .znr-api-table th,
            .znr-api-table td {
                padding: 12px;
            }
        }
    </style>

    <div class="znr-api-layout">

        {{-- NOVI API TOKEN --}}

        <x-filament::section>

            <x-slot name="heading">
                Novi API token
            </x-slot>

            <x-slot name="description">
                API token omogućuje čitanje podataka
                na koje vaša organizacija već ima pravo.
                Token ima isključivo ovlast api:read.
                Možete imati najviše 5 aktivnih tokena.
            </x-slot>

            <form
                wire:submit="createToken"
                class="znr-api-form"
            >

                {{-- NAZIV INTEGRACIJE --}}

                <div class="znr-api-field znr-api-field-name">

                    <label
                        for="api-token-name"
                        class="znr-api-label"
                    >
                        Naziv integracije
                    </label>

                    <x-filament::input.wrapper>
                        <x-filament::input
                            id="api-token-name"
                            type="text"
                            maxlength="80"
                            wire:model="tokenName"
                            placeholder="Npr. Power BI ili AI agent"
                            autocomplete="off"
                        />
                    </x-filament::input.wrapper>

                    @error('tokenName')
                        <p class="znr-api-error">
                            {{ $message }}
                        </p>
                    @enderror

                </div>

                {{-- ROK VAZENJA --}}

                <div class="znr-api-field znr-api-field-expiration">

                    <label
                        for="api-token-expiration"
                        class="znr-api-label"
                    >
                        Rok važenja
                    </label>

                    <x-filament::input.wrapper>
                        <x-filament::input.select
                            id="api-token-expiration"
                            wire:model="expiresInDays"
                        >
                            <option value="7">7 dana</option>
                            <option value="30">30 dana</option>
                            <option value="90">90 dana</option>
                            <option value="180">180 dana</option>
                            <option value="365">365 dana</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>

                    @error('expiresInDays')
                        <p class="znr-api-error">
                            {{ $message }}
                        </p>
                    @enderror

                </div>

                {{-- IZRADA TOKENA --}}

                <div class="znr-api-actions">

                    <x-filament::button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="createToken"
                    >
                        Izradi token
                    </x-filament::button>

                </div>

            </form>

            {{-- JEDNOKRATNI PRIKAZ TOKENA --}}

            @if($issuedToken !== null)

                <div class="znr-api-token-notice">

                    <strong>
                        Kopirajte token sada —
                        više se neće moći prikazati.
                    </strong>

                    <input
                        type="text"
                        readonly
                        value="{{ $issuedToken }}"
                        class="znr-api-token-input"
                        onclick="this.select()"
                        aria-label="Novoizrađeni API token"
                    />

                    <p class="znr-api-token-help">
                        Token čuvajte na sigurnom mjestu.
                        Nemojte ga spremati u programski kod,
                        Git repozitorij ili javne dokumente.
                    </p>

                    <div class="znr-api-actions">

                        <x-filament::button
                            color="gray"
                            type="button"
                            wire:click="clearIssuedToken"
                        >
                            Sakrij token
                        </x-filament::button>

                    </div>

                </div>

            @endif

        </x-filament::section>

        {{-- AKTIVNI API TOKENI --}}

        <x-filament::section>

            <x-slot name="heading">
                Aktivni API tokeni
            </x-slot>

            <x-slot name="description">
                Prikazuju se samo tokeni vaše korisničke prijave
                izrađeni na ovoj stranici.
                Cjelovita vrijednost tokena ne prikazuje se ponovno.
            </x-slot>

            <div class="znr-api-table-wrapper">

                <table class="znr-api-table">

                    <thead>
                        <tr>
                            <th scope="col">
                                Integracija
                            </th>

                            <th scope="col">
                                Izrađen
                            </th>

                            <th scope="col">
                                Zadnji pristup
                            </th>

                            <th scope="col">
                                Istječe
                            </th>

                            <th scope="col">
                                Akcija
                            </th>
                        </tr>
                    </thead>

                    <tbody>

                        @forelse($this->activeTokens() as $token)

                            <tr wire:key="api-token-{{ $token->id }}">

                                <td>
                                    {{ \Illuminate\Support\Str::after(
                                        $token->name,
                                        'ZNR API v1 - '
                                    ) }}
                                </td>

                                <td class="znr-api-date">
                                    {{ $token->created_at?->format('d.m.Y. H:i') ?? '—' }}
                                </td>

                                <td class="znr-api-date">
                                    {{ $token->last_used_at?->format('d.m.Y. H:i') ?? 'Nikad' }}
                                </td>

                                <td class="znr-api-date">
                                    {{ $token->expires_at?->format('d.m.Y. H:i') ?? '—' }}
                                </td>

                                <td>
                                    <x-filament::button
                                        color="danger"
                                        size="sm"
                                        type="button"
                                        wire:click="revokeToken({{ $token->id }})"
                                        wire:confirm="Želite li trajno opozvati ovaj API token?"
                                    >
                                        Opozovi
                                    </x-filament::button>
                                </td>

                            </tr>

                        @empty

                            <tr>
                                <td
                                    colspan="5"
                                    class="znr-api-empty"
                                >
                                    Nema aktivnih API tokena.
                                </td>
                            </tr>

                        @endforelse

                    </tbody>

                </table>

            </div>

        </x-filament::section>

    </div>

</x-filament-panels::page>
