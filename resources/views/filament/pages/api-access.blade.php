<x-filament-panels::page>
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

        <form wire:submit="createToken" class="space-y-4">

            <div class="space-y-1">
                <label
                    for="api-token-name"
                    class="block text-sm font-medium"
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
                    <p class="text-sm text-danger-600">
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <div class="space-y-1">
                <label
                    for="api-token-expiration"
                    class="block text-sm font-medium"
                >
                    Rok važenja
                </label>

                <select
                    id="api-token-expiration"
                    wire:model="expiresInDays"
                    class="w-full max-w-sm rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                >
                    <option value="7">7 dana</option>
                    <option value="30">30 dana</option>
                    <option value="90">90 dana</option>
                    <option value="180">180 dana</option>
                    <option value="365">365 dana</option>
                </select>

                @error('expiresInDays')
                    <p class="text-sm text-danger-600">
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <x-filament::button
                type="submit"
                wire:loading.attr="disabled"
                wire:target="createToken"
            >
                Izradi token
            </x-filament::button>
        </form>

        @if($issuedToken !== null)
            <div
                class="mt-6 space-y-3 rounded-lg border border-amber-400 p-4"
            >
                <p class="font-semibold">
                    Kopirajte token sada —
                    više se neće moći prikazati.
                </p>

                <input
                    type="text"
                    readonly
                    value="{{ $issuedToken }}"
                    class="w-full rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 font-mono text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-white"
                    onclick="this.select()"
                    aria-label="Novoizrađeni API token"
                />

                <p class="text-sm">
                    Token nemojte spremati u programski kod,
                    Git ili javne dokumente.
                </p>

                <x-filament::button
                    color="gray"
                    wire:click="clearIssuedToken"
                    type="button"
                >
                    Sakrij token
                </x-filament::button>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">
            Aktivni API tokeni
        </x-slot>

        <x-slot name="description">
            Prikazuju se samo tokeni vaše korisničke prijave
            izrađeni na ovoj stranici.
            Cjelovita vrijednost tokena ne prikazuje se ponovno.
        </x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-gray-700">
                        <th class="p-3">Integracija</th>
                        <th class="p-3">Izrađen</th>
                        <th class="p-3">Zadnji pristup</th>
                        <th class="p-3">Istječe</th>
                        <th class="p-3">Akcija</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse($this->activeTokens() as $token)
                        <tr
                            wire:key="api-token-{{ $token->id }}"
                            class="border-b border-gray-100 dark:border-gray-800"
                        >
                            <td class="p-3">
                                {{ \Illuminate\Support\Str::after(
                                    $token->name,
                                    'ZNR API v1 - '
                                ) }}
                            </td>

                            <td class="p-3">
                                {{ $token->created_at?->format('d.m.Y. H:i') ?? '—' }}
                            </td>

                            <td class="p-3">
                                {{ $token->last_used_at?->format('d.m.Y. H:i') ?? 'Nikad' }}
                            </td>

                            <td class="p-3">
                                {{ $token->expires_at?->format('d.m.Y. H:i') ?? '—' }}
                            </td>

                            <td class="p-3">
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
                                class="p-3 text-gray-500"
                                colspan="5"
                            >
                                Nema aktivnih API tokena.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
