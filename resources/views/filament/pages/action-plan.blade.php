<x-filament-panels::page>

    @php
        $summary = $this->getPlanSummary();

        $statusFilter =
            data_get(
                $this->tableFilters,
                'status.value'
            );

        $deadlineFilter =
            data_get(
                $this->tableFilters,
                'deadline.value'
            );

        $activeCard = match (true) {
            $statusFilter === 'closed' =>
                'closed',

            $statusFilter === 'active'
                && $deadlineFilter === 'overdue' =>
                'overdue',

            $statusFilter === 'active'
                && $deadlineFilter === 'due_soon' =>
                'due_soon',

            $statusFilter === 'active'
                && blank($deadlineFilter) =>
                'open',

            default =>
                null,
        };

        $cards = [
            [
                'key' => 'open',
                'label' => 'Otvorene aktivnosti',
                'count' => $summary['open'],
                'color' => '#3b82f6',
                'icon' => 'heroicon-o-clipboard-document-list',
                'tooltip' => 'Prikaži sve otvorene aktivnosti',
            ],
            [
                'key' => 'overdue',
                'label' => 'Istekao rok',
                'count' => $summary['overdue'],
                'color' => '#ef4444',
                'icon' => 'heroicon-o-exclamation-circle',
                'tooltip' => 'Prikaži aktivnosti kojima je istekao rok',
            ],
            [
                'key' => 'due_soon',
                'label' => 'Uskoro istječe',
                'count' => $summary['due_soon'],
                'color' => '#f59e0b',
                'icon' => 'heroicon-o-clock',
                'tooltip' => 'Prikaži aktivnosti koje istječu unutar 30 dana',
            ],
            [
                'key' => 'closed',
                'label' => 'Završene aktivnosti',
                'count' => $summary['closed'],
                'color' => '#22c55e',
                'icon' => 'heroicon-o-check-circle',
                'tooltip' => 'Prikaži sve završene aktivnosti',
            ],
        ];
    @endphp

    <div
        style="
            display: grid;
            grid-template-columns:
                repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
        "
    >

        @foreach ($cards as $card)

            <button
                type="button"
                wire:key="action-plan-summary-{{ $card['key'] }}"
                wire:click="applySummaryFilter('{{ $card['key'] }}')"
                wire:loading.attr="disabled"
                wire:target="applySummaryFilter"
                title="{{ $card['tooltip'] }}"
                aria-pressed="{{ $activeCard === $card['key'] ? 'true' : 'false' }}"
                style="
                    display: block;
                    width: 100%;
                    text-align: left;
                    cursor: pointer;
                    border: 0;
                    padding: 0;
                    background: transparent;
                    color: inherit;
                    border-radius: 12px;
                    outline-offset: -2px;
                    outline: {{ $activeCard === $card['key']
                        ? '2px solid ' . $card['color']
                        : 'none' }};
                "
            >

                <x-filament::section>

                    <div
                        style="
                            display: flex;
                            align-items: center;
                            justify-content: space-between;
                            gap: 12px;
                        "
                    >

                        <div>

                            <div class="text-sm font-medium">

                                {{ $card['label'] }}

                            </div>

                            <div
                                style="
                                    font-size: 30px;
                                    font-weight: 700;
                                    color: {{ $card['color'] }};
                                    margin-top: 6px;
                                "
                            >

                                {{ $card['count'] }}

                            </div>

                        </div>

                        <x-filament::icon
                            :icon="$card['icon']"
                            style="
                                width: 30px;
                                height: 30px;
                                color: {{ $card['color'] }};
                            "
                        />

                    </div>

                </x-filament::section>

            </button>

        @endforeach

    </div>

    {{-- Jedinstvena tablica aktivnosti --}}

    {{ $this->table }}

</x-filament-panels::page>