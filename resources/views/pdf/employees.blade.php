@php
    use App\Support\EmployeeEducationDeadlines;
    use App\Support\EmployeePdfColumns;
    use Illuminate\Support\Carbon;

    $columnKeys = EmployeePdfColumns::normalize(
        $columnKeys ?? EmployeePdfColumns::LEGACY_KEYS
    );

    $educationDeadlineView = $educationDeadlineView ?? null;
    $educationOverview = in_array($educationDeadlineView, ['certificates_expired', 'certificates_expiring'], true);

    $today = Carbon::today();

    $fmt = fn ($d) => $d ? Carbon::parse($d)->format('d.m.Y.') : '—';

    $rokClass = function ($d) use ($today) {
        if (! $d) {
            return '';
        }

        $dt = Carbon::parse($d)->startOfDay();

        if ($dt->lt($today)) {
            return 'rok-expired';
        }

        if ($dt->lte($today->copy()->addDays(30))) {
            return 'rok-soon';
        }

        return 'rok-valid';
    };

    $certClass = fn ($d) => str_replace('rok-', 'cert-', $rokClass($d));

    $certSummary = function ($e) use ($certClass, $educationOverview, $educationDeadlineView) {
        if ($educationOverview) {
            $deadlines = EmployeeEducationDeadlines::forEmployee($e, $educationDeadlineView);
            $html = '';

            foreach ($deadlines as $item) {
                $class = $item['color'] === 'danger' ? 'cert-expired' : 'cert-soon';
                $html .= '<span class="cert-item ' . $class . '">' .
                    e($item['title'] . ' – ' . $item['label']) . '</span>';
            }

            return $html === '' ? '—' : $html;
        }

        $certs = $e->certificates?->sortBy('valid_until') ?? collect();

        if ($certs->isEmpty()) {
            return '—';
        }

        $html = '';
        $length = 0;

        foreach ($certs as $c) {
            $title = trim((string) $c->title);

            if ($title === '') {
                continue;
            }

            $until = $c->valid_until
                ? Carbon::parse($c->valid_until)->format('d.m.Y.')
                : null;

            $text = $until ? $title . ' (do ' . $until . ')' : $title;
            $class = $certClass($c->valid_until);

            $html .= '<span class="cert-item ' . $class . '">' . e($text) . '</span>';

            $length += mb_strlen($text);

            if ($length > 170) {
                $html .= '<span class="cert-item">…</span>';
                break;
            }
        }

        return $html === '' ? '—' : $html;
    };

    $title = match ($educationDeadlineView) {
        'certificates_expired' => 'Zaposlenici – Istekle edukacije',
        'certificates_expiring' => 'Zaposlenici – Edukacije uskoro istječu',
        default => 'Zaposlenici',
    };

    $extraStyles = '
        .rok-expired {
            background: #ff0000;
            color: #ffffff;
            font-weight: bold;
            text-align: center;
        }

        .rok-soon {
            background: #ffff00;
            color: #000000;
            font-weight: bold;
            text-align: center;
        }

        .rok-valid {
            background: #dcfce7;
            color: #166534;
            font-weight: bold;
            text-align: center;
        }

        .employee-name {
            font-weight: bold;
        }

        .cert-item {
            display: block;
            padding: 2px 3px;
            margin-bottom: 2px;
            line-height: 1.25;
        }

        .cert-expired {
            background: #ff0000;
            color: #ffffff;
            font-weight: bold;
        }

        .cert-soon {
            background: #ffff00;
            color: #000000;
            font-weight: bold;
        }

        .cert-valid {
            background: #dcfce7;
            color: #166534;
            font-weight: bold;
        }

        table th, table td {
            word-wrap: break-word;
        }
    ';

    if (count($columnKeys) > 12) {
        $extraStyles .= '
            table th, table td {
                font-size: 7pt;
                padding: 3px 2px;
            }
        ';
    }

    $columns = EmployeePdfColumns::columns($columnKeys);

    if ($educationOverview) {
        $columns = array_map(function (array $column): array {
            if ($column['key'] === 'certificates') {
                $column['label'] = 'Rokovi za rješavanje';
            }

            return $column;
        }, $columns);
    }

    $badge = fn (string $text, string $class = '') =>
        '<div class="' . $class . '">' . e($text) . '</div>';

    $dateWithExpiry = fn ($date) =>
        $badge($fmt($date), $rokClass($date));

    $recordedDate = fn ($date) =>
        $badge($fmt($date), $date ? 'rok-valid' : '');

    $znrTraining = function ($e) use ($badge, $fmt, $rokClass) {
        if ($e->occupational_safety_valid_from) {
            return $badge($fmt($e->occupational_safety_valid_from), 'rok-valid');
        }

        $due = $e->znrTrainingDueDate();

        return $badge(
            $due ? 'Rok: ' . $fmt($due) : '—',
            $rokClass($due)
        );
    };

    $fireTraining = function ($e) use ($badge) {
        $class = match ($e->fireProtectionTrainingStatus()) {
            'expired' => 'rok-expired',
            'expiring' => 'rok-soon',
            'completed' => 'rok-valid',
            default => '',
        };

        return $badge($e->fireProtectionTrainingDisplayLabel(), $class);
    };

    $alcoholResult = function ($result) use ($badge) {
        if (! filled($result)) {
            return '—';
        }

        $value = (float) str_replace(',', '.', (string) $result);

        return $badge(
            $result . ' ‰',
            $value > 0.5 ? 'rok-expired' : 'rok-valid'
        );
    };

    $rows = $employees->map(function ($e) use (
        $columns,
        $fmt,
        $dateWithExpiry,
        $recordedDate,
        $znrTraining,
        $fireTraining,
        $alcoholResult,
        $certSummary
    ) {
        $row = [];

        foreach ($columns as $column) {
            $key = $column['key'];

            $row[$key] = match ($key) {
                'name', 'workplace', 'organization_unit', 'article' =>
                    e(filled($e->{$key}) ? $e->{$key} : '—'),

                'medical_examination_valid_until',
                'toxicology_valid_until',
                'handling_flammable_materials_valid_until',
                'employers_authorization_valid_until' =>
                    $dateWithExpiry($e->{$key}),

                'occupational_safety_valid_from' => $znrTraining($e),

                'fire_protection_valid_from' => $fireTraining($e),

                'fire_protection_statement_at',
                'evacuation_valid_from',
                'first_aid_valid_from' => $recordedDate($e->{$key}),

                'last_alcohol_test_date' => $fmt($e->latestAlcoholTest?->test_date),

                'last_alcohol_test_result' => $alcoholResult($e->latestAlcoholTest?->result),

                'certificates' => $certSummary($e),

                'pdf' => (string) (is_array($e->pdf) ? count($e->pdf) : 0),

                default => '—',
            };
        }

        return $row;
    });
@endphp

@include('pdf.partials.report-table', [
    'title' => $title,
    'columns' => $columns,
    'rows' => $rows,
    'extraStyles' => $extraStyles,
])