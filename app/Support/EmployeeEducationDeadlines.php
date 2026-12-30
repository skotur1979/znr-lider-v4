<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Support\Carbon;

/**
 * Samo prikaz obveza koje odgovaraju odabranom pregledu edukacija.
 * Ne stvara zapise i ne mijenja postojeću logiku izračuna rokova.
 */
final class EmployeeEducationDeadlines
{
    public static function forEmployee(Employee $employee, ?string $view): array
    {
        $color = match ($view) {
            'certificates_expired' => 'danger',
            'certificates_expiring' => 'warning',
            default => null,
        };

        if ($color === null) {
            return [];
        }

        $rows = [];

        self::append($rows, $color, 'ZNR – Rad na siguran način',
            $employee->znrTrainingDueDate(), true);

        self::append($rows, $color, 'Zaštita od požara',
            $employee->fireProtectionTrainingDueDate(), true,
            $employee->fireProtectionTrainingBadgeIcon(),
            $employee->fireProtectionTrainingTooltip());

        self::append($rows, $color, 'Toksikologija',
            $employee->toxicology_valid_until);

        self::append($rows, $color, 'Zapaljive tekućine i plinovi',
            $employee->handling_flammable_materials_valid_until);

        self::append($rows, $color, 'Ovlaštenik ZNR',
            $employee->employers_authorization_valid_until);

        foreach ($employee->certificates as $certificate) {
            self::append($rows, $color,
                filled($certificate->title) ? (string) $certificate->title : 'Ostala edukacija',
                $certificate->valid_until);
        }

        usort($rows, fn (array $a, array $b): int =>
            [$a['date'], $a['title']] <=> [$b['date'], $b['title']]);

        return $rows;
    }

    private static function append(
        array &$rows,
        string $wantedColor,
        string $title,
        mixed $date,
        bool $dueFromEmployment = false,
        ?string $icon = null,
        ?string $tooltip = null,
    ): void {
        if (ExpiryBadge::color($date) !== $wantedColor) {
            return;
        }

        $parsed = Carbon::parse($date);

        $rows[] = [
            'title' => $title,
            'date' => $parsed->format('Y-m-d'),
            'label' => ($dueFromEmployment ? 'Rok: ' : '') . $parsed->format('d.m.Y.'),
            'color' => $wantedColor,
            'icon' => $icon ?? ExpiryBadge::icon($date),
            'tooltip' => $tooltip ?? ExpiryBadge::tooltip($date),
        ];
    }
}
