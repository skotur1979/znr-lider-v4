@php
    use App\Models\Incident;
    use App\Models\User;
    use Illuminate\Support\Carbon;

    $barClass = match ($state) {
        'critical' => 'tsb-critical',
        'warning' => 'tsb-warning',
        default => 'tsb-ok',
    };

    $daysWithoutLta = null;
    $recordDaysWithoutLta = null;

    try {
        $user = auth()->user();

        $baseQuery = Incident::query()->withoutTrashed();

        if ($user && method_exists($user, 'isSuperAdmin') && ! $user->isSuperAdmin()) {
            $ownerId = method_exists($user, 'ownerId') ? $user->ownerId() : $user->id;

            $organizationUserIds = User::query()
                ->where('id', $ownerId)
                ->orWhere('parent_user_id', $ownerId)
                ->pluck('id');

            $baseQuery->whereIn('user_id', $organizationUserIds);
        }

        $ltaDates = (clone $baseQuery)
            ->where('type_of_incident', 'like', '%LTA%')
            ->whereNotNull('date_occurred')
            ->orderBy('date_occurred')
            ->pluck('date_occurred')
            ->map(fn ($date) => Carbon::parse($date)->startOfDay())
            ->values();

        $lastLtaDate = $ltaDates->last();

        if ($lastLtaDate) {
            $daysWithoutLta = $lastLtaDate->diffInDays(Carbon::today());
        }

        if ($ltaDates->count() > 0) {
            $record = 0;

            for ($i = 0; $i < $ltaDates->count() - 1; $i++) {
                $daysBetween = $ltaDates[$i]->diffInDays($ltaDates[$i + 1]);

                if ($daysBetween > $record) {
                    $record = $daysBetween;
                }
            }

            if ($daysWithoutLta !== null && $daysWithoutLta > $record) {
                $record = $daysWithoutLta;
            }

            $recordDaysWithoutLta = $record;
        }
    } catch (\Throwable $e) {
        $daysWithoutLta = null;
        $recordDaysWithoutLta = null;
    }

    $recordIsActive = $daysWithoutLta !== null
        && $recordDaysWithoutLta !== null
        && $daysWithoutLta >= $recordDaysWithoutLta;
@endphp

<x-filament-widgets::widget>
    <div class="tsb-wrap {{ $barClass }}">
        <div class="tsb-accent"></div>

        <div class="tsb-main">
            <div class="tsb-left">
                <div class="tsb-header">
                    <span class="tsb-dot"></span>
                    <span class="tsb-overline">Status sustava</span>

                    <span class="tsb-state-pill tsb-state-pill-{{ $state }}">
                        {{ $title }}
                    </span>
                </div>

                <div class="tsb-summary-row">
                    <div class="tsb-alert-icon">!</div>

                    <div class="tsb-summary-copy">
                        @if ($totalExpired > 0)
                            <div class="tsb-summary-title">
                                Sustav je kritičan zbog <strong>{{ $totalExpired }}</strong> isteklih stavki.
                            </div>
                            <div class="tsb-summary-desc">
                                Riješite istekle obaveze i smanjite rizik.
                            </div>
                        @elseif ($totalSoon > 0)
                            <div class="tsb-summary-title">
                                Sustav zahtijeva pažnju — <strong>{{ $totalSoon }}</strong> stavki uskoro istječe.
                            </div>
                            <div class="tsb-summary-desc">
                                Planirajte aktivnosti prije isteka rokova.
                            </div>
                        @else
                            <div class="tsb-summary-title">Sustav je uredan.</div>
                            <div class="tsb-summary-desc">
                                Trenutno nema isteklih ni skorih rokova.
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="tsb-right">

                    {{-- ISTEKLO --}}
                    <div class="tsb-score-card tsb-score-danger">
                        <div class="tsb-score-icon">
                            <x-filament::icon
                                icon="heroicon-o-calendar-days"
                                class="tsb-score-svg"
                            />
                        </div>

                        <div>
                            <span class="tsb-score-label">
                                Isteklo
                            </span>

                            <span class="tsb-score-value">
                                {{ $totalExpired }}
                            </span>
                        </div>
                    </div>


                    {{-- USKORO --}}
                    <div class="tsb-score-card tsb-score-warning">
                        <div class="tsb-score-icon">
                            <x-filament::icon
                                icon="heroicon-o-clock"
                                class="tsb-score-svg"
                            />
                        </div>

                        <div>
                            <span class="tsb-score-label">
                                Uskoro
                            </span>

                            <span class="tsb-score-value">
                                {{ $totalSoon }}
                            </span>
                        </div>
                    </div>


                    {{-- HSE PDF --}}
                    {{-- VAŽNO: gumb je direktni child .tsb-right --}}
                    <button
                        type="button"
                        class="tsb-report-card"
                        x-on:click="$dispatch('open-modal', { id: 'management-hse-report' })"
                    >
                        <x-filament::icon
                            icon="heroicon-o-document-chart-bar"
                            class="tsb-report-icon"
                        />

                        <div class="tsb-report-text">
                            <span class="tsb-report-label">
                                PDF
                            </span>

                            <span class="tsb-report-title">
                                HSE izvještaj
                            </span>
                        </div>
                    </button>


                    {{-- BEZ LTA --}}
                    <div class="tsb-score-card tsb-score-lta">
                        <div class="tsb-score-icon">
                            <x-filament::icon
                                icon="heroicon-o-shield-check"
                                class="tsb-score-svg"
                            />
                        </div>

                        <div>
                            <span class="tsb-score-label">
                                Bez LTA
                            </span>

                            <span class="tsb-score-value">
                                {{ $daysWithoutLta ?? '—' }}
                            </span>

                            <span class="tsb-score-small">
                                {{ $daysWithoutLta !== null ? 'dana' : '' }}
                            </span>
                        </div>
                    </div>


                    {{-- REKORD BEZ LTA --}}
                    <div
                        class="
                            tsb-score-card
                            tsb-score-record
                            {{ $recordIsActive ? 'tsb-record-active' : '' }}
                        "
                    >
                        <div class="tsb-score-icon">
                            <x-filament::icon
                                icon="heroicon-o-trophy"
                                class="tsb-score-svg"
                            />
                        </div>

                        <div>
                            <span class="tsb-score-label">
                                Rekord bez LTA
                            </span>

                            <span class="tsb-score-value">
                                {{ $recordDaysWithoutLta ?? '—' }}
                            </span>

                            <span class="tsb-score-small">
                                {{ $recordDaysWithoutLta !== null ? 'dana' : '' }}
                            </span>
                        </div>
                    </div>

                </div>

                </div>
                </div>


                {{-- ================================================================ --}}
                {{-- HSE REPORT MODAL                                                 --}}
                {{-- ================================================================ --}}
                {{-- VAŽNO: modal je izvan .tsb-right grida                           --}}

                <x-filament::modal
                    id="management-hse-report"
                    width="sm"
                >
                    <x-slot name="heading">
                        Upravljački HSE izvještaj
                    </x-slot>

                    <x-slot name="description">
                        Odaberi vrstu izvještaja, mjesec i godinu.
                    </x-slot>

                    <form
                        method="GET"
                        action="{{ route('znr.general-report.pdf') }}"
                        target="_blank"

                        x-data="{
                            month: {{ now()->month }},
                            year: {{ now()->year }},
                            monthOpen: false,
                            yearOpen: false,

                            monthLabels: {
                                1: 'Siječanj',
                                2: 'Veljača',
                                3: 'Ožujak',
                                4: 'Travanj',
                                5: 'Svibanj',
                                6: 'Lipanj',
                                7: 'Srpanj',
                                8: 'Kolovoz',
                                9: 'Rujan',
                                10: 'Listopad',
                                11: 'Studeni',
                                12: 'Prosinac'
                            }
                        }"

                        class="hse-report-form"
                    >
                        {{-- stvarne vrijednosti koje se šalju controlleru --}}
                        <input
                            type="hidden"
                            name="month"
                            x-bind:value="month"
                        >

                        <input
                            type="hidden"
                            name="year"
                            x-bind:value="year"
                        >


                        {{-- Vrsta HSE izvještaja --}}

                        @if (! auth()->user()?->isSuperAdmin())

                            <div
                                class="hse-report-field"
                                style="margin-bottom: 14px;"
                            >
                                <label
                                    for="hse-report-format"
                                    class="hse-report-label"
                                >
                                    Vrsta izvještaja
                                </label>

                                <select
                                    id="hse-report-format"
                                    name="format"
                                    class="hse-report-picker"
                                >
                                    <option value="summary">
                                        Mjesečni sažetak za voditelja
                                    </option>

                                    <option value="detailed" selected>
                                        Detaljni upravljački HSE izvještaj
                                    </option>
                                </select>
                            </div>

                        @else

                            <input
                                type="hidden"
                                name="format"
                                value="detailed"
                            >

                        @endif


                        <div class="hse-report-grid">

                            {{-- ======================================================== --}}
                            {{-- MJESEC                                                  --}}
                            {{-- ======================================================== --}}

                            <div
                                class="hse-report-field"
                                x-on:click.outside="monthOpen = false"
                            >
                                <label class="hse-report-label">
                                    Mjesec
                                </label>

                                <button
                                    type="button"
                                    class="hse-report-picker"
                                    x-on:click="
                                        monthOpen = ! monthOpen;
                                        yearOpen = false;
                                    "
                                >
                                    <span
                                        x-text="monthLabels[month]"
                                    ></span>

                                    <x-filament::icon
                                        icon="heroicon-m-chevron-down"
                                        class="hse-report-picker-icon"
                                    />
                                </button>


                                <div
                                    x-cloak
                                    x-show="monthOpen"
                                    x-transition
                                    class="hse-report-menu"
                                >
                                    @foreach ([
                                        1 => 'Siječanj',
                                        2 => 'Veljača',
                                        3 => 'Ožujak',
                                        4 => 'Travanj',
                                        5 => 'Svibanj',
                                        6 => 'Lipanj',
                                        7 => 'Srpanj',
                                        8 => 'Kolovoz',
                                        9 => 'Rujan',
                                        10 => 'Listopad',
                                        11 => 'Studeni',
                                        12 => 'Prosinac',
                                    ] as $monthNumber => $monthLabel)

                                        <button
                                            type="button"
                                            class="hse-report-option"
                                            x-bind:class="{
                                                'is-selected':
                                                    month === {{ $monthNumber }}
                                            }"
                                            x-on:click="
                                                month = {{ $monthNumber }};
                                                monthOpen = false;
                                            "
                                        >
                                            <span>
                                                {{ $monthLabel }}
                                            </span>

                                            <x-filament::icon
                                                icon="heroicon-m-check"
                                                class="hse-report-check"
                                                x-show="month === {{ $monthNumber }}"
                                            />
                                        </button>

                                    @endforeach
                                </div>
                            </div>


                            {{-- ======================================================== --}}
                            {{-- GODINA                                                  --}}
                            {{-- ======================================================== --}}

                            <div
                                class="hse-report-field"
                                x-on:click.outside="yearOpen = false"
                            >
                                <label class="hse-report-label">
                                    Godina
                                </label>

                                <button
                                    type="button"
                                    class="hse-report-picker"
                                    x-on:click="
                                        yearOpen = ! yearOpen;
                                        monthOpen = false;
                                    "
                                >
                                    <span
                                        x-text="year"
                                    ></span>

                                    <x-filament::icon
                                        icon="heroicon-m-chevron-down"
                                        class="hse-report-picker-icon"
                                    />
                                </button>


                                <div
                                    x-cloak
                                    x-show="yearOpen"
                                    x-transition
                                    class="hse-report-menu"
                                >
                                    @for (
                                        $yearOption = now()->year;
                                        $yearOption >= now()->year - 5;
                                        $yearOption--
                                    )
                                        <button
                                            type="button"
                                            class="hse-report-option"
                                            x-bind:class="{
                                                'is-selected':
                                                    year === {{ $yearOption }}
                                            }"
                                            x-on:click="
                                                year = {{ $yearOption }};
                                                yearOpen = false;
                                            "
                                        >
                                            <span>
                                                {{ $yearOption }}
                                            </span>

                                            <x-filament::icon
                                                icon="heroicon-m-check"
                                                class="hse-report-check"
                                                x-show="year === {{ $yearOption }}"
                                            />
                                        </button>
                                    @endfor
                                </div>
                            </div>

                        </div>


                        <div class="hse-report-actions">
                            <x-filament::button
                                type="submit"
                                icon="heroicon-o-document-arrow-down"
                                color="warning"
                            >
                                Generiraj PDF
                            </x-filament::button>
                        </div>

                    </form>
                </x-filament::modal>

    <style>
        .tsb-wrap{
            position:relative;
            overflow:hidden;
            border-radius:20px;
            padding:22px;
            margin-bottom:5px;
            border:1px solid rgba(148,163,184,.16);
            background:#ffffff;
            box-shadow:0 10px 26px rgba(15,23,42,.06);
        }

        .dark .tsb-wrap{
            background:
                radial-gradient(circle at 0% 0%, rgba(37,99,235,.22), transparent 34%),
                radial-gradient(circle at 100% 0%, rgba(239,68,68,.10), transparent 30%),
                linear-gradient(180deg, rgba(8,18,40,.98), rgba(4,10,24,.98));
            border:1px solid rgba(96,165,250,.18);
            box-shadow:0 18px 42px rgba(0,0,0,.24);
        }

        .tsb-accent{position:absolute;left:0;top:0;bottom:0;width:5px;background:#22c55e;box-shadow:0 0 22px rgba(34,197,94,.35);}
        .tsb-critical .tsb-accent{background:#ef4444;box-shadow:0 0 24px rgba(239,68,68,.45);}
        .tsb-warning .tsb-accent{background:#f59e0b;box-shadow:0 0 24px rgba(245,158,11,.40);}

        .tsb-main{display:flex;justify-content:space-between;gap:18px;align-items:center;flex-wrap:wrap;}
        .tsb-left{min-width:260px;flex:1;}
        .tsb-header{display:flex;align-items:center;gap:9px;margin-bottom:14px;flex-wrap:wrap;}

        .tsb-dot{width:11px;height:11px;border-radius:999px;background:#22c55e;box-shadow:0 0 0 5px rgba(34,197,94,.12);flex-shrink:0;}
        .tsb-warning .tsb-dot{background:#f59e0b;box-shadow:0 0 0 5px rgba(245,158,11,.12);}
        .tsb-critical .tsb-dot{background:#ef4444;box-shadow:0 0 0 5px rgba(239,68,68,.15);}

        .tsb-overline{font-size:.72rem;font-weight:900;letter-spacing:.08em;text-transform:uppercase;color:#64748b;}
        .dark .tsb-overline{color:#bfdbfe;}

        .tsb-state-pill{display:inline-flex;align-items:center;border-radius:999px;padding:4px 10px;font-size:.72rem;font-weight:900;line-height:1;border:1px solid transparent;}
        .tsb-state-pill-ok{color:#15803d;background:rgba(34,197,94,.10);border-color:rgba(34,197,94,.22);}
        .tsb-state-pill-warning{color:#d97706;background:rgba(245,158,11,.10);border-color:rgba(245,158,11,.22);}
        .tsb-state-pill-critical{color:#dc2626;background:rgba(239,68,68,.12);border-color:rgba(239,68,68,.24);}
        .dark .tsb-state-pill-ok{color:#86efac;background:rgba(34,197,94,.12);border-color:rgba(34,197,94,.24);}
        .dark .tsb-state-pill-warning{color:#fde68a;background:rgba(245,158,11,.12);border-color:rgba(245,158,11,.26);}
        .dark .tsb-state-pill-critical{color:#fecaca;background:rgba(239,68,68,.18);border-color:rgba(239,68,68,.32);}

        .tsb-summary-row{display:flex;align-items:center;gap:14px;}
        .tsb-alert-icon{width:52px;height:52px;display:flex;align-items:center;justify-content:center;flex-shrink:0;border-radius:18px;font-size:1.8rem;line-height:1;font-weight:1000;color:#ef4444;background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.28);box-shadow:0 0 24px rgba(239,68,68,.16);}
        .dark .tsb-alert-icon{color:#fca5a5;background:rgba(239,68,68,.15);border-color:rgba(239,68,68,.30);box-shadow:0 0 28px rgba(239,68,68,.18);}

        .tsb-summary-copy{
            min-width:0;
            flex:1;
        }
        .tsb-summary-title{
        font-size:1.18rem;
        line-height:1.22;
        font-weight:950;
        color:#0f172a;
        letter-spacing:-.02em;

        white-space:normal;
        overflow:visible;
        text-overflow:clip;

        max-width:620px;
    }
        .dark .tsb-summary-title{color:#ffffff;}
        .tsb-summary-title strong{color:#ef4444;font-weight:1000;}
        .tsb-summary-desc{margin-top:5px;max-width:520px;font-size:.82rem;line-height:1.35;color:#64748b;}
        .dark .tsb-summary-desc{color:#dbeafe;}

        .tsb-right{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}

        .tsb-report-card{
            min-width:118px;
            height:62px;
            display:flex;
            align-items:center;
            justify-content:flex-start;
            gap:10px;
            padding:0 14px;
            border-radius:16px;
            border:1px solid rgba(37,99,235,.40);
            background:rgba(37,99,235,.16);
            color:#1d4ed8;
            text-decoration:none;
            transition:all .15s ease;
            cursor:pointer;
            font:inherit;
        }

        .tsb-report-card:hover{transform:translateY(-2px);border-color:rgba(37,99,235,.70);background:rgba(37,99,235,.22);box-shadow:0 12px 22px rgba(37,99,235,.18);}
        .dark .tsb-report-card{background:rgba(37,99,235,.18);border-color:rgba(96,165,250,.45);color:#bfdbfe;}
        .dark .tsb-report-card:hover{background:rgba(37,99,235,.28);border-color:rgba(96,165,250,.70);}
        .tsb-report-icon{width:20px;height:20px;color:#2563eb;}
        .dark .tsb-report-icon{color:#60a5fa;}
        .tsb-report-text{display:flex;flex-direction:column;line-height:1.1;}
        .tsb-report-label{display:block;font-size:.72rem;line-height:1;font-weight:850;color:#2563eb;}
        .dark .tsb-report-label{color:#bfdbfe;}
        .tsb-report-title{display:block;margin-top:5px;font-size:.76rem;line-height:1.05;font-weight:950;color:#1e3a8a;white-space:nowrap;}
        .dark .tsb-report-title{color:#ffffff;}

        .tsb-score-card{
        min-width:118px;
        height:62px;
        display:flex;
        align-items:center;
        justify-content:center;
        gap:10px;
        padding:10px 13px;
        border-radius:15px;
        border:1px solid rgba(148,163,184,.16);
        background:rgba(255,255,255,.70);
        box-shadow:inset 0 1px 0 rgba(255,255,255,.05);
    }
        .tsb-score-card > div:last-child{
        display:flex;
        flex-direction:column;
        align-items:center;
        justify-content:center;
        text-align:center;
    }

        .dark .tsb-score-card{background:rgba(255,255,255,.045);border-color:rgba(148,163,184,.18);}
        .tsb-score-danger{border-color:rgba(239,68,68,.30);background:rgba(239,68,68,.075);}
        .tsb-score-warning{border-color:rgba(245,158,11,.30);background:rgba(245,158,11,.075);}
        .tsb-score-lta{border-color:rgba(34,197,94,.32);background:rgba(34,197,94,.08);}
        .tsb-score-record{border-color:rgba(59,130,246,.34);background:rgba(59,130,246,.08);}
        .dark .tsb-score-lta{border-color:rgba(74,222,128,.30);background:rgba(34,197,94,.08);}
        .dark .tsb-score-record{border-color:rgba(96,165,250,.32);background:rgba(59,130,246,.09);}

        .tsb-record-active{
            border-color:rgba(34,197,94,.55) !important;
            background:rgba(34,197,94,.12) !important;
            box-shadow:0 0 18px rgba(34,197,94,.22), inset 0 1px 0 rgba(255,255,255,.06);
        }

        .tsb-record-active .tsb-score-icon{
            color:#22c55e !important;
            background:rgba(34,197,94,.16) !important;
            border-color:rgba(34,197,94,.35) !important;
        }

        .tsb-record-active .tsb-score-value,
        .tsb-record-active .tsb-score-small{
            color:#22c55e !important;
        }

        .dark .tsb-record-active{
            border-color:rgba(74,222,128,.55) !important;
            background:rgba(34,197,94,.13) !important;
            box-shadow:0 0 22px rgba(34,197,94,.28), inset 0 1px 0 rgba(255,255,255,.06);
        }

        .tsb-score-icon{width:32px;height:32px;display:flex;align-items:center;justify-content:center;border-radius:12px;flex-shrink:0;}
        .tsb-score-danger .tsb-score-icon{color:#ef4444;background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.25);}
        .tsb-score-warning .tsb-score-icon{color:#f59e0b;background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.25);}
        .tsb-score-lta .tsb-score-icon{color:#22c55e;background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.25);}
        .tsb-score-record .tsb-score-icon{color:#3b82f6;background:rgba(59,130,246,.12);border:1px solid rgba(59,130,246,.25);}
        .tsb-score-svg{width:18px;height:18px;}

        .tsb-score-label{display:block;font-size:.70rem;line-height:1;font-weight:850;color:#64748b;white-space:nowrap;text-align:center;}
        .dark .tsb-score-label{color:#cbd5e1;}
        .tsb-score-value{display:block;margin-top:4px;font-size:1.34rem;line-height:1;font-weight:1000;color:#0f172a;letter-spacing:-.02em;text-align:center;}
        .dark .tsb-score-value{color:#ffffff;}
        .tsb-score-small{display:block;margin-top:2px;font-size:.66rem;line-height:1;font-weight:800;color:#16a34a;white-space:nowrap;text-align:center;}
        .dark .tsb-score-small{color:#86efac;}
        .tsb-score-record .tsb-score-small{color:#60a5fa;}

        .tsb-modules{margin-top:18px;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;}
        .tsb-module{min-height:72px;padding:13px 14px;border-radius:15px;border:1px solid rgba(148,163,184,.16);background:rgba(255,255,255,.64);transition:transform .15s ease,border-color .15s ease,background .15s ease,box-shadow .15s ease;}
        .dark .tsb-module{background:rgba(255,255,255,.035);border-color:rgba(148,163,184,.14);}
        .tsb-module:hover{transform:translateY(-2px);border-color:rgba(96,165,250,.36);box-shadow:0 10px 18px rgba(0,0,0,.10);}

        .tsb-module-ok{
            border-color:rgba(148,163,184,.16) !important;
            background:rgba(255,255,255,.64) !important;
        }

        .dark .tsb-module-ok{
            border-color:rgba(148,163,184,.14) !important;
            background:rgba(255,255,255,.035) !important;
        }

        .tsb-module-expired-low{
            border:1px solid rgba(245,158,11,.95) !important;
            background:#fff0c2 !important;
            box-shadow:0 8px 22px rgba(245,158,11,.24) !important;
        }

        .dark .tsb-module-expired-low{
            border:1px solid rgba(245,158,11,.90) !important;
            background:rgba(245,158,11,.28) !important;
            box-shadow:0 8px 22px rgba(245,158,11,.25) !important;
        }

        .tsb-module-expired-high{
            border:1px solid rgba(239,68,68,.95) !important;
            background:#ffd6d6 !important;
            box-shadow:0 10px 26px rgba(239,68,68,.30) !important;
        }

        .dark .tsb-module-expired-high{
            border:1px solid rgba(239,68,68,.92) !important;
            background:rgba(239,68,68,.32) !important;
            box-shadow:0 10px 26px rgba(239,68,68,.28) !important;
        }

        .tsb-module-inner{display:flex;align-items:center;gap:11px;min-width:0;width:100%;}
        .tsb-module-icon{width:28px;height:28px;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:1.15rem;line-height:1;}
        .tsb-module-text{min-width:0;flex:1;}
        .tsb-module-label{display:block;font-size:.88rem;line-height:1.15;font-weight:950;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .dark .tsb-module-label{color:#ffffff;}
        .tsb-module-stats{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:7px;font-size:.79rem;line-height:1;font-weight:900;}
        .tsb-expired-link,.tsb-expired-text{color:#ef4444;font-weight:1000;}
        .tsb-expired-link{text-decoration:none;cursor:pointer;transition:opacity .15s ease;}
        .tsb-expired-link:hover{opacity:.82;text-decoration:none;}
        .tsb-expired-blink{animation:tsbTextPulse 2.2s ease-in-out infinite;}
        .tsb-soon-text{color:#f59e0b;font-weight:1000;}
        .tsb-soon-link{
        color:#f59e0b;
        font-weight:1000;
        text-decoration:none;
        cursor:pointer;
    }

    .tsb-soon-link:hover{
        text-decoration:underline;
        opacity:.9;
    }
        .tsb-sep{color:#94a3b8;font-weight:900;}
        .tsb-chevron{margin-left:auto;flex-shrink:0;color:#93c5fd;font-size:1.45rem;line-height:1;opacity:.9;}

        @keyframes tsbTextPulse{
            0%{ text-shadow:0 0 0 rgba(239,68,68,0); }
            50%{ text-shadow:0 0 10px rgba(239,68,68,.75); }
            100%{ text-shadow:0 0 0 rgba(239,68,68,0); }
        }

        /*
        |--------------------------------------------------------------------------
        | Prikaz statusa sustava na računalu
        |--------------------------------------------------------------------------
        */

        @media (min-width:701px){

            .tsb-left{
                min-width:min(340px, 100%);
                flex:1;
            }

            .tsb-right{
                gap:8px;
                max-width:100%;
            }

            .tsb-score-card{
                min-width:96px;
                gap:7px;
                padding:8px 9px;
            }

            .tsb-score-icon{
                width:26px;
                height:26px;
                border-radius:10px;
            }

            .tsb-score-svg{
                width:16px;
                height:16px;
            }

            .tsb-report-card{
                min-width:110px;
                gap:7px;
                padding:0 10px;
            }

            .tsb-report-icon{
                width:18px;
                height:18px;
                flex-shrink:0;
            }
        }

        @media (max-width:1280px){
            .tsb-modules{grid-template-columns:repeat(2,minmax(0,1fr));}
        }

        @media (max-width:700px){

            .tsb-wrap{
                padding:18px 16px;
            }


            /*
            |--------------------------------------------------------------------------
            | Glavni status blok
            |--------------------------------------------------------------------------
            */

            .tsb-summary-row{
                display:flex;
                flex-direction:row;
                align-items:center;
                gap:12px;
            }

            .tsb-left{
                width:100%;
                min-width:0;
            }

            .tsb-summary-copy{
                width:auto;
                min-width:0;
                flex:1;
            }

            .tsb-summary-title{
                width:100%;
                max-width:none;

                font-size:1.16rem;
                line-height:1.25;

                white-space:normal;
                overflow:visible;
                text-overflow:clip;
            }


            /*
            |--------------------------------------------------------------------------
            | KPI kartice
            |--------------------------------------------------------------------------
            |
            | Mobilni raspored:
            |
            | Isteklo       | Uskoro
            | -----------------------
            | PDF HSE izvještaj
            | -----------------------
            | Bez LTA       | Rekord bez LTA
            |
            */

            .tsb-right{
                width:100%;
                min-width:0;

                display:grid;
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));

                gap:10px;

                align-items:stretch;
            }

            .tsb-right > *{
                min-width:0;
            }


            /*
            |--------------------------------------------------------------------------
            | Obične KPI kartice
            |--------------------------------------------------------------------------
            */

            .tsb-score-card{
                width:100%;
                min-width:0;

                box-sizing:border-box;

                display:flex;
                align-items:center;
                justify-content:center;
            }


            /*
            |--------------------------------------------------------------------------
            | HSE PDF
            |--------------------------------------------------------------------------
            |
            | Gumb je sada DIREKTNI child .tsb-right pa grid-column radi.
            |
            */

            .tsb-right > .tsb-report-card{
                grid-column:1 / -1;

                width:100%;
                min-width:0;
                max-width:none;

                box-sizing:border-box;

                display:flex;
                align-items:center;
                justify-content:center;

                text-align:center;
            }

            .tsb-report-text{
                display:flex;
                flex-direction:column;

                align-items:center;
                justify-content:center;

                text-align:center;
            }


            /*
            |--------------------------------------------------------------------------
            | Ikona upozorenja
            |--------------------------------------------------------------------------
            */

            .tsb-alert-icon{
                width:48px;
                height:48px;
                min-width:48px;

                font-size:1.6rem;
            }


            /*
            |--------------------------------------------------------------------------
            | Status modula
            |--------------------------------------------------------------------------
            */

            .tsb-modules{
                grid-template-columns:1fr;
            }
        }


        /*
        |--------------------------------------------------------------------------
        | HSE REPORT MODAL
        |--------------------------------------------------------------------------
        */

        [x-cloak]{
            display:none !important;
        }

        .hse-report-form{
            margin-top:8px;
        }

        .hse-report-grid{
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:14px;
        }

        .hse-report-field{
            position:relative;
            min-width:0;
        }

        .hse-report-label{
            display:block;
            margin-bottom:6px;

            color:#374151;

            font-size:.78rem;
            font-weight:800;
        }

        .dark .hse-report-label{
            color:#f3f4f6;
        }


        /*
        |--------------------------------------------------------------------------
        | PICKER
        |--------------------------------------------------------------------------
        */

        .hse-report-picker{
            width:100%;
            min-height:40px;

            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:10px;

            padding:0 11px;

            border:1px solid #d1d5db;
            border-radius:9px;

            background:#ffffff;
            color:#111827;

            font-size:.84rem;
            font-weight:650;
            text-align:left;

            cursor:pointer;
        }

        .dark .hse-report-picker{
            border-color:rgba(255,255,255,.12);
            background:#111827;
            color:#f9fafb;
        }

        .hse-report-picker:hover{
            border-color:#f59e0b;
        }

        .hse-report-picker:focus{
            outline:none;

            border-color:#f59e0b;

            box-shadow:
                0 0 0 2px
                rgba(245,158,11,.14);
        }

        .hse-report-picker-icon{
            width:16px;
            height:16px;

            flex:none;

            color:#6b7280;
        }

        .dark .hse-report-picker-icon{
            color:#9ca3af;
        }


        /*
        |--------------------------------------------------------------------------
        | DROPDOWN
        |--------------------------------------------------------------------------
        */

        .hse-report-menu{
            position:absolute;

            z-index:1000;

            top:calc(100% + 6px);
            left:0;
            right:0;

            max-height:260px;
            overflow-y:auto;

            padding:5px;

            border:1px solid #e5e7eb;
            border-radius:10px;

            background:#ffffff;

            box-shadow:
                0 12px 30px
                rgba(15,23,42,.18);
        }

        .dark .hse-report-menu{
            border-color:rgba(255,255,255,.10);

            background:#18181b;

            box-shadow:
                0 14px 34px
                rgba(0,0,0,.45);
        }


        /*
        |--------------------------------------------------------------------------
        | DROPDOWN OPTION
        |--------------------------------------------------------------------------
        */

        .hse-report-option{
            width:100%;

            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:10px;

            padding:8px 9px;

            border:0;
            border-radius:7px;

            background:transparent;
            color:#374151;

            font-size:.82rem;
            font-weight:600;
            text-align:left;

            cursor:pointer;
        }

        .dark .hse-report-option{
            color:#e5e7eb;
        }

        .hse-report-option:hover{
            background:#f3f4f6;
        }

        .dark .hse-report-option:hover{
            background:rgba(255,255,255,.07);
        }

        .hse-report-option.is-selected{
            background:rgba(245,158,11,.12);
            color:#d97706;
        }

        .dark .hse-report-option.is-selected{
            background:rgba(245,158,11,.14);
            color:#fbbf24;
        }

        .hse-report-check{
            width:15px;
            height:15px;

            flex:none;
        }


        /*
        |--------------------------------------------------------------------------
        | ACTIONS
        |--------------------------------------------------------------------------
        */

        .hse-report-actions{
            display:flex;
            justify-content:flex-end;

            margin-top:18px;
        }


        /*
        |--------------------------------------------------------------------------
        | MOBILE HSE MODAL
        |--------------------------------------------------------------------------
        */

        @media (max-width:640px){
            .hse-report-grid{
                grid-template-columns:1fr;
            }
        }

        @media (prefers-reduced-motion:reduce){
            .tsb-expired-blink,
            .tsb-module{
                animation:none;
                transition:none;
            }
        }
    </style>
</x-filament-widgets::widget>