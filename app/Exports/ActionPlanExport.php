<?php

namespace App\Exports;

use App\Services\ActionPlanService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ActionPlanExport extends DefaultValueBinder implements
    FromCollection,
    WithHeadings,
    WithColumnFormatting,
    WithColumnWidths,
    WithCustomValueBinder,
    WithStyles,
    WithTitle
{
    protected Collection $rows;

    public function __construct(
        Collection $rows
    ) {
        $this->rows =
            $rows->values();
    }

    public function title(): string
    {
        return 'Akcijski plan';
    }

    public function headings(): array
    {
        return [
            'Organizacija',
            'Izvor',
            'Referenca',
            'Aktivnost / mjera',
            'Opis',
            'Lokacija / Gradilište',
            'Odgovorna osoba',
            'Dodijeljeni korisnik',
            'Prioritet',
            'Rok',
            'Status',
            'Datum završetka',
            'Stanje roka',
        ];
    }

    /**
     * Izvoz već autoriziranih i filtriranih
     * zapisa iz ActionPlan stranice.
     */
    public function collection(): Collection
    {
        return $this->rows->map(
            function (array $row): array {
                return [
                    $row['organization'] ?? '',

                    $row['source'] ?? '',

                    $row['source_reference'] ?? '',

                    $row['activity'] ?? '',

                    $row['description'] ?? '',

                    $row['location'] ?? '',

                    $row['responsible'] ?? '',

                    $row['assigned_user'] ?? '',

                    $this->priorityLabel(
                        $row['priority'] ?? null
                    ),

                    $this->excelDate(
                        $row['due_date'] ?? null
                    ),

                    ActionPlanService::STATUSES[
                        $row['status']
                    ] ?? $row['status'],

                    $this->excelDate(
                        $row['completed_at'] ?? null
                    ),

                    $this->deadlineLabel(
                        $row['deadline']
                    ),
                ];
            }
        );
    }

    /**
     * Zaštita od interpretacije korisničkog
     * teksta kao Excel formule.
     *
     * Datumi ostaju numeričke Excel vrijednosti.
     */
    public function bindValue(
        Cell $cell,
        $value
    ): bool {
        if (is_string($value)) {
            $cell->setValueExplicit(
                $value,
                DataType::TYPE_STRING
            );

            return true;
        }

        return parent::bindValue(
            $cell,
            $value
        );
    }

    protected function excelDate(
        ?string $date
    ): ?float {
        if (blank($date)) {
            return null;
        }

        return Date::dateTimeToExcel(
            Carbon::parse(
                $date,
                'Europe/Zagreb'
            )->startOfDay()
        );
    }

    protected function priorityLabel(
        ?string $priority
    ): string {
        return match ($priority) {
            'low' => 'Nizak',
            'medium' => 'Srednji',
            'high' => 'Visok',
            'critical' => 'Kritičan',
            default => $priority ?? '',
        };
    }

    protected function deadlineLabel(
        string $deadline
    ): string {
        return match ($deadline) {
            'overdue' => 'Rok istekao',
            'due_soon' => 'Istječe unutar 30 dana',
            'valid' => 'Rok važi',
            'no_date' => 'Bez roka',
            'closed' => 'Završeno',
            'transferred' => 'Pretvoreno u zapažanje',
            default => '',
        };
    }

    public function columnFormatting(): array
    {
        return [
            'J' => 'dd.mm.yyyy.',
            'L' => 'dd.mm.yyyy.',
        ];
    }

    /**
     * Laravel Excel koristi columnFormats().
     */
    public function columnFormats(): array
    {
        return $this->columnFormatting();
    }

    public function columnWidths(): array
    {
        return [
            'A' => 24,
            'B' => 24,
            'C' => 25,
            'D' => 55,
            'E' => 55,
            'F' => 28,
            'G' => 28,
            'H' => 28,
            'I' => 15,
            'J' => 16,
            'K' => 27,
            'L' => 19,
            'M' => 28,
        ];
    }

    public function styles(
        Worksheet $sheet
    ): array {
        $lastRow =
            $this->rows->count() + 1;

        /*
         * Zaglavlje dokumenta.
         */
        $sheet->getStyle('A1:M1')
            ->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => [
                        'rgb' => 'FFFFFF',
                    ],
                ],

                'fill' => [
                    'fillType' =>
                        Fill::FILL_SOLID,

                    'startColor' => [
                        'rgb' => '1F2937',
                    ],
                ],

                'alignment' => [
                    'horizontal' =>
                        Alignment::HORIZONTAL_CENTER,

                    'vertical' =>
                        Alignment::VERTICAL_CENTER,

                    'wrapText' => true,
                ],
            ]);

        $sheet->getRowDimension(1)
            ->setRowHeight(30);

        $sheet->freezePane('A2');

        $sheet->setAutoFilter(
            'A1:M' . $lastRow
        );

        if ($lastRow > 1) {
            $sheet->getStyle(
                'A2:M' . $lastRow
            )
                ->getAlignment()
                ->setVertical(
                    Alignment::VERTICAL_TOP
                )
                ->setWrapText(true);
        }

        /*
         * Boje rokova prema postojećoj
         * logici akcijskog plana.
         *
         * Boje su usklađene s izvozom
         * Radne opreme i ostalih modula:
         *
         * Crveno - istekao rok.
         * Žuto - istječe unutar 30 dana.
         *
         * Ostali rokovi nemaju posebnu
         * boju pozadine.
         */
        foreach (
            $this->rows as $index => $row
        ) {
            $excelRow = $index + 2;

            [$background, $foreground] =
                match ($row['deadline']) {
                    'overdue' => [
                        'FF0000',
                        '000000',
                    ],

                    'due_soon' => [
                        'FFFF00',
                        '000000',
                    ],

                    default => [
                        null,
                        null,
                    ],
                };

            foreach (
                [
                    'J' . $excelRow,
                    'M' . $excelRow,
                ] as $cell
            ) {
                $sheet->getStyle($cell)
                    ->getAlignment()
                    ->setHorizontal(
                        Alignment::HORIZONTAL_CENTER
                    )
                    ->setVertical(
                        Alignment::VERTICAL_CENTER
                    );

                if ($background !== null) {
                    $sheet->getStyle($cell)
                        ->applyFromArray([
                            'font' => [
                                'bold' => true,

                                'color' => [
                                    'rgb' => $foreground,
                                ],
                            ],

                            'fill' => [
                                'fillType' =>
                                    Fill::FILL_SOLID,

                                'startColor' => [
                                    'rgb' => $background,
                                ],
                            ],
                        ]);
                }
            }

            if (
                $row['status'] === 'closed'
            ) {
                $sheet->getStyle(
                    'K' . $excelRow
                )
                    ->getFont()
                    ->setBold(true)
                    ->getColor()
                    ->setRGB('166534');
            }
        }

        return [];
    }
}