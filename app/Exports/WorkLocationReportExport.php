<?php

namespace App\Exports;

use App\Services\WorkLocationReportService;
use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkLocationReportExport
{
    /*
    |--------------------------------------------------------------------------
    | Izrada Excel dokumenta
    |--------------------------------------------------------------------------
    */

    public function workbook(
        array $report
    ): Spreadsheet {

        $spreadsheet = new Spreadsheet();

        $spreadsheet
            ->getProperties()
            ->setCreator('ZNR LIDER')
            ->setTitle($report['title'])
            ->setSubject('Lokacije i Gradilišta')
            ->setDescription(
                $report['location_name']
            );

        $spreadsheet
            ->getDefaultStyle()
            ->getFont()
            ->setName('DejaVu Sans')
            ->setSize(10);

        foreach ($report['sections'] as $index => $section) {

            $sheet = $index === 0
                ? $spreadsheet->getActiveSheet()
                : $spreadsheet->createSheet();

            $sheet->setTitle(
                $section['title']
            );

            $this->populateSheet(
                $sheet,
                $section
            );
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /*
    |--------------------------------------------------------------------------
    | Popunjavanje radnog lista
    |--------------------------------------------------------------------------
    */

    protected function populateSheet(
        Worksheet $sheet,
        array $section
    ): void {

        $headings = $section['headings'];

        $rows = $section['rows'];

        $lastColumn =
            Coordinate::stringFromColumnIndex(
                count($headings)
            );

        $lastRow = count($rows) + 1;

        /*
         * Zaglavlja tablice.
         */

        foreach ($headings as $index => $heading) {

            $column =
                Coordinate::stringFromColumnIndex(
                    $index + 1
                );

            $sheet->setCellValueExplicit(
                $column . '1',
                $heading,
                DataType::TYPE_STRING
            );
        }

        /*
         * Podaci.
         */

        foreach ($rows as $rowIndex => $row) {

            $excelRow = $rowIndex + 2;

            foreach ($row as $columnIndex => $value) {

                $columnNumber = $columnIndex + 1;

                $column =
                    Coordinate::stringFromColumnIndex(
                        $columnNumber
                    );

                $cell = $column . $excelRow;

                $dateFormat =
                    $section['date_formats'][
                        $columnNumber
                    ] ?? null;

                $this->writeCell(
                    $sheet,
                    $cell,
                    $value,
                    $dateFormat
                );
            }

            /*
             * Naizmjenicna pozadina redaka.
             */

            if ($excelRow % 2 === 0) {

                $sheet
                    ->getStyle(
                        "A{$excelRow}:{$lastColumn}{$excelRow}"
                    )
                    ->getFill()
                    ->setFillType(
                        Fill::FILL_SOLID
                    )
                    ->getStartColor()
                    ->setRGB('F8FAFC');
            }

            /*
             * Bojanje datuma isteka i statusa roka.
             *
             * Koristimo iste boje kao u ostalim
             * izvjestajima ZNR Lidera.
             *
             * Vazece rokove ne bojimo.
             */

            $statusColumn =
                $section['status_column'];

            if ($statusColumn !== null) {

                $status = (string) (
                    $row[$statusColumn - 1] ?? ''
                );

                if (
                    in_array(
                        $status,
                        [
                            'Isteklo',
                            'Uskoro istječe',
                        ],
                        true
                    )
                ) {

                    $colors =
                        WorkLocationReportService::statusColors(
                            $status
                        );

                    $deadlineCell =
                        Coordinate::stringFromColumnIndex(
                            $statusColumn - 1
                        ) . $excelRow;

                    $statusCell =
                        Coordinate::stringFromColumnIndex(
                            $statusColumn
                        ) . $excelRow;

                    $sheet
                        ->getStyle(
                            "{$deadlineCell}:{$statusCell}"
                        )
                        ->applyFromArray([

                            'font' => [
                                'bold' => true,
                                'color' => [
                                    'rgb' => $colors['text'],
                                ],
                            ],

                            'fill' => [
                                'fillType' => Fill::FILL_SOLID,
                                'startColor' => [
                                    'rgb' => $colors['background'],
                                ],
                            ],

                            'alignment' => [
                                'horizontal' =>
                                    Alignment::HORIZONTAL_CENTER,

                                'vertical' =>
                                    Alignment::VERTICAL_CENTER,
                            ],
                        ]);
                }
            }
        }

        /*
         * Zajednicko formatiranje tablice.
         */

        $sheet->getStyle(
            "A1:{$lastColumn}{$lastRow}"
        )->applyFromArray([

            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],

            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => [
                        'rgb' => 'D1D5DB',
                    ],
                ],
            ],
        ]);

        /*
         * Formatiranje zaglavlja.
         */

        $sheet->getStyle(
            "A1:{$lastColumn}1"
        )->applyFromArray([

            'font' => [
                'bold' => true,
                'color' => [
                    'rgb' => 'FFFFFF',
                ],
            ],

            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => [
                    'rgb' => '1F2937',
                ],
            ],

            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);

        $sheet
            ->getRowDimension(1)
            ->setRowHeight(32);

        /*
         * Sirine stupaca.
         */

        foreach ($section['widths'] as $index => $width) {

            $column =
                Coordinate::stringFromColumnIndex(
                    $index + 1
                );

            $sheet
                ->getColumnDimension($column)
                ->setWidth($width);
        }

        /*
         * Zbirni pregled rokova.
         */

        if (
            $section['title'] === 'Pregled rokova'
            && $lastRow > 1
        ) {

            $sheet->getStyle(
                "B2:E{$lastRow}"
            )
                ->getAlignment()
                ->setHorizontal(
                    Alignment::HORIZONTAL_CENTER
                );

            /*
             * U zbirnom pregledu bojimo samo
             * stvarne istekle rokove i rokove
             * koji uskoro istjecu.
             *
             * Nule i neprimjenjiva polja
             * ostaju bez posebnog oznacavanja.
             */

            $summaryColumns = [

                'C' => [
                    'index' => 2,
                    'status' => 'Isteklo',
                ],

                'D' => [
                    'index' => 3,
                    'status' => 'Uskoro istječe',
                ],
            ];

            foreach ($rows as $rowIndex => $row) {

                $excelRow = $rowIndex + 2;

                foreach (
                    $summaryColumns
                    as $column => $configuration
                ) {

                    $value =
                        $row[$configuration['index']]
                        ?? null;

                    if (
                        ! is_numeric($value)
                        || (float) $value <= 0
                    ) {
                        continue;
                    }

                    $colors =
                        WorkLocationReportService::statusColors(
                            $configuration['status']
                        );

                    $sheet->getStyle(
                        "{$column}{$excelRow}"
                    )->applyFromArray([

                        'font' => [
                            'bold' => true,
                            'color' => [
                                'rgb' => $colors['text'],
                            ],
                        ],

                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => [
                                'rgb' => $colors['background'],
                            ],
                        ],
                    ]);
                }
            }

            $sheet->getStyle(
                "A{$lastRow}:E{$lastRow}"
            )->getFont()->setBold(true);
        }

        /*
         * Zamrzavanje zaglavlja i filteri.
         */

        $sheet->freezePane('A2');

        if (
            $lastRow > 1
            && $section['title'] !== 'Sažetak'
        ) {

            $sheet->setAutoFilter(
                "A1:{$lastColumn}{$lastRow}"
            );
        }

        $sheet->setShowGridlines(false);

        $sheet
            ->getPageSetup()
            ->setFitToWidth(1)
            ->setFitToHeight(0);

        $sheet
            ->getPageSetup()
            ->setRowsToRepeatAtTopByStartAndEnd(
                1,
                1
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Siguran upis vrijednosti u Excel
    |--------------------------------------------------------------------------
    */

    protected function writeCell(
        Worksheet $sheet,
        string $cell,
        mixed $value,
        ?string $dateFormat = null
    ): void {

        /*
         * Datume spremamo kao stvarne
         * Excel numericke datume.
         */

        if (
            $dateFormat !== null
            && is_string($value)
            && $value !== '-'
        ) {

            $date = DateTimeImmutable::createFromFormat(
                '!' . $dateFormat,
                $value
            );

            if ($date !== false) {

                $sheet->setCellValueExplicit(
                    $cell,
                    Date::PHPToExcel($date),
                    DataType::TYPE_NUMERIC
                );

                $excelFormat =
                    str_contains($dateFormat, 'H:i')
                        ? 'dd.mm.yyyy. hh:mm'
                        : 'dd.mm.yyyy.';

                $sheet
                    ->getStyle($cell)
                    ->getNumberFormat()
                    ->setFormatCode($excelFormat);

                return;
            }
        }

        /*
         * Brojeve zadrzavamo kao brojeve.
         */

        if (
            is_int($value)
            || is_float($value)
        ) {

            $sheet->setCellValueExplicit(
                $cell,
                $value,
                DataType::TYPE_NUMERIC
            );

            return;
        }

        /*
         * Sve korisnicke tekstualne vrijednosti
         * izricito spremamo kao tekst.
         *
         * Sprjecava interpretaciju naziva
         * i drugih vrijednosti kao Excel formula.
         */

        $sheet->setCellValueExplicit(
            $cell,
            (string) ($value ?? ''),
            DataType::TYPE_STRING
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Preuzimanje izvjestaja
    |--------------------------------------------------------------------------
    */

    public function download(
        array $report,
        string $fileName
    ): StreamedResponse {

        $spreadsheet = $this->workbook(
            $report
        );

        return response()->streamDownload(

            function () use ($spreadsheet): void {

                try {

                    $writer = new Xlsx(
                        $spreadsheet
                    );

                    $writer->save(
                        'php://output'
                    );

                } finally {

                    $spreadsheet
                        ->disconnectWorksheets();
                }
            },

            $fileName,

            [

                'Content-Type' =>
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',

                'Cache-Control' =>
                    'private, no-store, max-age=0',
            ]
        );
    }
}