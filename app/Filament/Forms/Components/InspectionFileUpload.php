<?php

namespace App\Filament\Forms\Components;

use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Support\InspectionAttachmentLimits;
use Filament\Forms\Components\FileUpload;

class InspectionFileUpload extends FileUpload
{
    protected array $wholeFileValidationRules = [];

    /*
     * Dodatna pravila koja se primjenjuju
     * na cijeli popis priloga.
     */

    public function wholeFileRules(
        array $rules
    ): static {
        $this->wholeFileValidationRules = $rules;

        return $this;
    }

    public function getValidationRules(): array
    {
        /*
         * Zadržavamo sva postojeća Filament pravila:
         *
         * - broj priloga,
         * - veličina pojedinačnog priloga,
         * - dopušteni formati,
         * - zaštita putanja datoteka.
         */

        $rules = parent::getValidationRules();

        $existingPaths = [];

        $record = $this->getRecord();

        /*
         * Redovno uređivanje zapisa dopušta
         * zadržavanje postojećih priloga.
         *
         * Akcija Novo ispitivanje koristi
         * storeFiles(false) te ne prihvaća putanje
         * prethodno spremljenih priloga.
         */

        if (
            $this->shouldStoreFiles()
            && (
                $record instanceof Machine
                || $record instanceof Miscellaneous
            )
        ) {
            $paths = $record->getOriginal('pdf');

            if (is_array($paths)) {
                $existingPaths = $paths;
            }
        }

        $rules[] = InspectionAttachmentLimits::rule(
            $existingPaths
        );

        /*
         * Pravila poput kvote organizacije
         * provjeravaju cijeli popis novih priloga.
         */

        foreach (
            $this->wholeFileValidationRules
            as $rule
        ) {
            $rules[] = $this->evaluate($rule);
        }

        return $rules;
    }
}