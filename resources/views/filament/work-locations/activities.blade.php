@php
    $location = $getRecord();

    $observations = app(
        \App\Services\WorkLocationActivitySummaryService::class
    )->observations($location);

    $inspections = app(
        \App\Services\WorkLocationActivitySummaryService::class
    )->inspections($location);

    $workPermits = app(
        \App\Services\WorkLocationActivitySummaryService::class
    )->workPermits($location);

    $incidents = app(
        \App\Services\WorkLocationActivitySummaryService::class
    )->incidents($location);
@endphp

<div style="display: flex; flex-direction: column; gap: 6px;">

    @if ($observations !== null)

        <div
            class="rounded-xl border border-gray-200 dark:border-white/10"
            style="
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 16px;
                padding: 14px;
            "
        >

            {{-- Naziv modula i statistika --}}

            <div style="
                display: flex;
                align-items: flex-start;
                gap: 12px;
                flex: 1;
                min-width: 220px;
            ">

                <div style="
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 36px;
                    height: 36px;
                    flex-shrink: 0;
                    border-radius: 9px;
                    background: rgba(245, 158, 11, 0.12);
                    color: #d97706;
                ">

                    <x-filament::icon
                        icon="heroicon-o-exclamation-circle"
                        style="width: 20px; height: 20px;"
                    />

                </div>

                <div style="
                    display: flex;
                    flex-direction: column;
                    gap: 7px;
                ">

                    <div class="text-base font-semibold" style="font-size: 16px;">

                        Zapažanja

                        <span class="text-gray-500 dark:text-gray-400">
                            ({{ $observations['total'] }})
                        </span>

                    </div>

                    <div style="
                        display: flex;
                        align-items: center;
                        flex-wrap: wrap;
                        gap: 5px;
                    ">

                        <x-filament::badge color="danger">

                            {{ $observations['not_started'] }}
                            nije započeto

                        </x-filament::badge>

                        <x-filament::badge color="warning">

                            {{ $observations['in_progress'] }}
                            u tijeku

                        </x-filament::badge>

                        <x-filament::badge color="success">

                            {{ $observations['completed'] }}
                            završeno

                        </x-filament::badge>

                    </div>

                </div>

            </div>

            {{-- Postojeća centralna evidencija --}}

            <div style="
                display: flex;
                align-items: center;
                justify-content: flex-end;
                flex-wrap: wrap;
                gap: 8px;
            ">

                <x-filament::button
                    tag="a"
                    :href="$observations['view_url']"
                    color="gray"
                    size="sm"
                    icon="heroicon-o-eye"
                >

                    Pregled

                </x-filament::button>

                @if ($observations['create_url'])

                    <x-filament::button
                        tag="a"
                        :href="$observations['create_url']"
                        color="primary"
                        size="sm"
                        icon="heroicon-o-plus"
                    >

                        Novo zapažanje

                    </x-filament::button>

                @endif

            </div>

                </div>

    @endif

    @if ($inspections !== null)

        @if ($observations !== null)

            <hr style="
                width: 100%;
                margin: 0;
                border: 0;
                border-top: 1px solid rgba(128, 128, 128, 0.30);
            ">

        @endif

        <div
            class="rounded-xl border border-gray-200 dark:border-white/10"
            style="
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 16px;
                padding: 14px;
            "
        >

            {{-- Naziv modula i statistika --}}

            <div style="
                display: flex;
                align-items: flex-start;
                gap: 12px;
                flex: 1;
                min-width: 220px;
            ">

                <div style="
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 36px;
                    height: 36px;
                    flex-shrink: 0;
                    border-radius: 9px;
                    background: rgba(37, 99, 235, 0.12);
                    color: #2563eb;
                ">

                    <x-filament::icon
                        icon="heroicon-o-clipboard-document-check"
                        style="width: 20px; height: 20px;"
                    />

                </div>

                <div style="
                    display: flex;
                    flex-direction: column;
                    gap: 7px;
                ">

                    <div class="text-base font-semibold" style="font-size: 16px;">

                        Nadzori i 5S

                        <span class="text-gray-500 dark:text-gray-400">
                            ({{ $inspections['total'] }})
                        </span>

                    </div>

                    <div style="
                        display: flex;
                        align-items: center;
                        flex-wrap: wrap;
                        gap: 5px;
                    ">

                        <x-filament::badge color="info">

                            {{ $inspections['general'] }}
                            nadzora

                        </x-filament::badge>

                        <x-filament::badge color="success">

                            {{ $inspections['five_s'] }}
                            5S nadzora

                        </x-filament::badge>

                    </div>

                </div>

            </div>

            {{-- Postojeća centralna evidencija --}}

            <div style="
                display: flex;
                align-items: center;
                justify-content: flex-end;
                flex-wrap: wrap;
                gap: 8px;
            ">

                <x-filament::button
                    tag="a"
                    :href="$inspections['view_url']"
                    color="gray"
                    size="sm"
                    icon="heroicon-o-eye"
                >

                    Pregled

                </x-filament::button>

                @if ($inspections['create_url'])

                    <x-filament::button
                        tag="a"
                        :href="$inspections['create_url']"
                        color="primary"
                        size="sm"
                        icon="heroicon-o-plus"
                    >

                        Novi nadzor

                    </x-filament::button>

                @endif

                @if ($inspections['create_five_s_url'])

                    <x-filament::button
                        tag="a"
                        :href="$inspections['create_five_s_url']"
                        color="success"
                        size="sm"
                        icon="heroicon-o-squares-2x2"
                    >

                        Novi 5S

                    </x-filament::button>

                @endif

            </div>

                </div>

    @endif

    @if ($workPermits !== null)

        @if ($observations !== null || $inspections !== null)

            <hr style="
                width: 100%;
                margin: 0;
                border: 0;
                border-top: 1px solid rgba(128, 128, 128, 0.30);
            ">

        @endif

        <div
            class="rounded-xl border border-gray-200 dark:border-white/10"
            style="
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 16px;
                padding: 14px;
            "
        >

            {{-- Naziv modula i statistika --}}

            <div style="
                display: flex;
                align-items: flex-start;
                gap: 12px;
                flex: 1;
                min-width: 220px;
            ">

                <div style="
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 36px;
                    height: 36px;
                    flex-shrink: 0;
                    border-radius: 9px;
                    background: rgba(147, 51, 234, 0.12);
                    color: #9333ea;
                ">

                    <x-filament::icon
                        icon="heroicon-o-document-check"
                        style="width: 20px; height: 20px;"
                    />

                </div>

                <div style="
                    display: flex;
                    flex-direction: column;
                    gap: 7px;
                ">

                    <div class="text-base font-semibold" style="font-size: 16px;">

                        Dozvole za rad

                        <span class="text-gray-500 dark:text-gray-400">
                            ({{ $workPermits['total'] }})
                        </span>

                    </div>

                    <div
                        title="Informativni pregled prema datumima valjanosti i evidentiranom završetku radova."
                        style="
                            display: flex;
                            align-items: center;
                            flex-wrap: wrap;
                            gap: 5px;
                        "
                    >

                        <x-filament::badge color="success">

                            {{ $workPermits['valid'] }}
                            vremenski važećih

                        </x-filament::badge>

                        <x-filament::badge color="danger">

                            {{ $workPermits['expired'] }}
                            isteklih

                        </x-filament::badge>

                        <x-filament::badge color="info">

                            {{ $workPermits['completed'] }}
                            završenih

                        </x-filament::badge>

                        @if ($workPermits['pending'] > 0)

                            <x-filament::badge color="warning">

                                {{ $workPermits['pending'] }}
                                čeka početak / nastavak

                            </x-filament::badge>

                        @endif

                        @if ($workPermits['undefined'] > 0)

                            <x-filament::badge color="gray">

                                {{ $workPermits['undefined'] }}
                                nepotpuni datumi

                            </x-filament::badge>

                        @endif

                    </div>

                </div>

            </div>

            {{-- Postojeća centralna evidencija --}}

            <div style="
                display: flex;
                align-items: center;
                justify-content: flex-end;
                flex-wrap: wrap;
                gap: 8px;
            ">

                <x-filament::button
                    tag="a"
                    :href="$workPermits['view_url']"
                    color="gray"
                    size="sm"
                    icon="heroicon-o-eye"
                >

                    Pregled

                </x-filament::button>

                @if ($workPermits['create_url'])

                    <x-filament::button
                        tag="a"
                        :href="$workPermits['create_url']"
                        color="primary"
                        size="sm"
                        icon="heroicon-o-plus"
                    >

                        Nova dozvola

                    </x-filament::button>

                @endif

            </div>

                </div>

    @endif

    @if ($incidents !== null)

        @if (
            $observations !== null
            || $inspections !== null
            || $workPermits !== null
        )

            <hr style="
                width: 100%;
                margin: 0;
                border: 0;
                border-top: 1px solid rgba(128, 128, 128, 0.30);
            ">

        @endif

        <div
            class="rounded-xl border border-gray-200 dark:border-white/10"
            style="
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 16px;
                padding: 14px;
            "
        >

            {{-- Naziv modula i statistika --}}

            <div style="
                display: flex;
                align-items: flex-start;
                gap: 12px;
                flex: 1;
                min-width: 220px;
            ">

                <div style="
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 36px;
                    height: 36px;
                    flex-shrink: 0;
                    border-radius: 9px;
                    background: rgba(220, 38, 38, 0.12);
                    color: #dc2626;
                ">

                    <x-filament::icon
                        icon="heroicon-o-eye"
                        style="width: 20px; height: 20px;"
                    />

                </div>

                <div style="
                    display: flex;
                    flex-direction: column;
                    gap: 7px;
                ">

                    <div class="text-base font-semibold" style="font-size: 16px;">

                        Incidenti – ozljede

                        <span class="text-gray-500 dark:text-gray-400">
                            ({{ $incidents['total'] }})
                        </span>

                    </div>

                    <div
                        title="Statistika svih povezanih incidenata na lokaciji, bez ograničenja godine."
                        style="
                            display: flex;
                            align-items: center;
                            flex-wrap: wrap;
                            gap: 5px;
                        "
                    >

                        <x-filament::badge color="danger">

                            {{ $incidents['lta'] }} LTA

                        </x-filament::badge>

                        <x-filament::badge color="warning">

                            {{ $incidents['mta'] }} MTA

                        </x-filament::badge>

                        <x-filament::badge color="info">

                            {{ $incidents['faa'] }} FAA

                        </x-filament::badge>

                        <x-filament::badge color="gray">

                            {{ $incidents['lost_days'] }}
                            izgubljenih radnih dana

                        </x-filament::badge>

                    </div>

                </div>

            </div>

            {{-- Postojeća centralna evidencija --}}

            <div style="
                display: flex;
                align-items: center;
                justify-content: flex-end;
                flex-wrap: wrap;
                gap: 8px;
            ">

                <x-filament::button
                    tag="a"
                    :href="$incidents['view_url']"
                    color="gray"
                    size="sm"
                    icon="heroicon-o-eye"
                >

                    Pregled

                </x-filament::button>

                @if ($incidents['create_url'])

                    <x-filament::button
                        tag="a"
                        :href="$incidents['create_url']"
                        color="primary"
                        size="sm"
                        icon="heroicon-o-plus"
                    >

                        Novi incident

                    </x-filament::button>

                @endif

            </div>

        </div>

    @endif

</div>