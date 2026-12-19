<?php

namespace App\Services\ExcelImport;

class ImportPreviewResult
{
    private int $sheet = 0;

    private array $rows = [];

    private array $seen = [];

    private array $operations = [];

    public function beginSheet(): void
    {
        $this->sheet++;
    }

    public function add(
        int $row,
        string $status,
        string $message,
        ?string $name = null
    ): void {
        $this->rows[] = [
            'sheet' => $this->sheet,
            'row' => $row,
            'status' => $status,
            'message' => $message,
            'name' => $name,
        ];
    }

    public function claimIdentity(
        string $identity
    ): bool {
        if (isset($this->seen[$identity])) {
            return false;
        }

        $this->seen[$identity] = true;

        return true;
    }

    /**
     * Atomski rezervira sve identifikatore istog retka.
     * Ako je bilo koji već korišten, ne rezervira nijedan novi.
     */
    public function claimIdentities(array $identities): bool
    {
        foreach ($identities as $identity) {
            if (isset($this->seen[$identity])) {
                return false;
            }
        }

        foreach ($identities as $identity) {
            $this->seen[$identity] = true;
        }

        return true;
    }

    public function planCreate(
        array $data,
        array $context = []
    ): void {
        $operation = [
            'type' => 'create',
            'data' => $data,
        ];

        if ($context !== []) {
            $operation['context'] = $context;
        }

        $this->operations[] = $operation;
    }

    public function planUpdate(
        int $id,
        array $data,
        array $original,
        array $context = []
    ): void {
        $operation = [
            'type' => 'update',
            'id' => $id,
            'data' => $data,
            'original' => $original,
        ];

        if ($context !== []) {
            $operation['context'] = $context;
        }

        $this->operations[] = $operation;
    }

    /**
     * Poseban plan nepromijenjenog zaposlenika.
     * Omogućuje provjeru povezanih certifikata
     * i uključivanje njihovih podataka u fingerprint.
     */
    public function planUnchanged(
        int $id,
        array $original,
        array $context = []
    ): void {
        $operation = [
            'type' => 'unchanged',
            'id' => $id,
            'data' => [],
            'original' => $original,
        ];

        if ($context !== []) {
            $operation['context'] = $context;
        }

        $this->operations[] = $operation;
    }

    public function operations(): array
    {
        return $this->operations;
    }

    public function fingerprint(): string
    {
        return hash(
            'sha256',
            serialize([
                $this->rows,
                $this->operations,
            ])
        );
    }

    public function rows(): array
    {
        return $this->rows;
    }

    public function summary(): array
    {
        $summary = [
            'total' => 0,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'duplicates' => 0,
            'errors' => 0,
            'file_errors' => 0,
        ];

        foreach ($this->rows as $row) {
            switch ($row['status']) {
                case 'new':
                    $summary['created']++;
                    break;

                case 'update':
                    $summary['updated']++;
                    break;

                case 'unchanged':
                    $summary['unchanged']++;
                    break;

                case 'duplicate':
                    $summary['duplicates']++;
                    break;

                case 'error':
                    $summary['errors']++;
                    break;

                case 'file_error':
                    $summary['file_errors']++;
                    break;
            }

            if ($row['status'] !== 'file_error') {
                $summary['total']++;
            }
        }

        return $summary;
    }

    /**
     * Statistika planiranih dodatnih certifikata.
     * Ne mijenja postojeću statistiku redaka.
     */
    public function certificateSummary(): array
    {
        $summary = [
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
        ];

        foreach ($this->operations as $operation) {
            foreach (
                $operation['context']['certificates'] ?? []
                as $certificate
            ) {
                switch ($certificate['type']) {
                    case 'create':
                        $summary['created']++;
                        break;

                    case 'update':
                        $summary['updated']++;
                        break;

                    case 'unchanged':
                        $summary['unchanged']++;
                        break;
                }
            }
        }

        return $summary;
    }
}