<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documentation_items')) {
            return;
        }

        $this->moveAttachments(
            'public',
            'local'
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('documentation_items')) {
            return;
        }

        $this->moveAttachments(
            'local',
            'public'
        );
    }

    private function moveAttachments(
        string $sourceDisk,
        string $targetDisk
    ): void {
        $source =
            Storage::disk($sourceDisk);

        $target =
            Storage::disk($targetDisk);

        foreach ($this->attachmentPaths() as $path) {
            $sourceExists =
                $source->exists($path);

            $targetExists =
                $target->exists($path);

            /*
             * Već migrirano.
             */
            if (
                ! $sourceExists
                && $targetExists
            ) {
                continue;
            }

            /*
             * Ako obje kopije postoje, brišemo source
             * samo ako su veličine identične.
             */
            if (
                $sourceExists
                && $targetExists
            ) {
                if (
                    $source->size($path)
                    !==
                    $target->size($path)
                ) {
                    throw new RuntimeException(
                        "Documentation attachment ima različitu veličinu na {$sourceDisk} i {$targetDisk}: {$path}"
                    );
                }

                $source->delete($path);

                if ($source->exists($path)) {
                    throw new RuntimeException(
                        "Nije moguće ukloniti source Documentation attachment: {$path}"
                    );
                }

                continue;
            }

            /*
             * DB referenca bez fizičke datoteke
             * zaustavlja migraciju.
             */
            if (
                ! $sourceExists
                && ! $targetExists
            ) {
                throw new RuntimeException(
                    "Documentation attachment nije pronađen ni na {$sourceDisk} ni na {$targetDisk}: {$path}"
                );
            }

            $sourceSize =
                $source->size($path);

            $stream =
                $source->readStream($path);

            if ($stream === false) {
                throw new RuntimeException(
                    "Nije moguće otvoriti Documentation attachment za čitanje: {$path}"
                );
            }

            try {
                $written =
                    $target->put(
                        $path,
                        $stream
                    );
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (
                ! $written
                || ! $target->exists($path)
            ) {
                throw new RuntimeException(
                    "Nije moguće kopirati Documentation attachment na {$targetDisk}: {$path}"
                );
            }

            if (
                $sourceSize
                !==
                $target->size($path)
            ) {
                $target->delete($path);

                throw new RuntimeException(
                    "Veličina kopiranog Documentation attachmenta nije jednaka izvorniku: {$path}"
                );
            }

            /*
             * Source brišemo tek nakon verificirane kopije.
             */
            $source->delete($path);

            if ($source->exists($path)) {
                throw new RuntimeException(
                    "Documentation attachment je kopiran, ali source nije moguće ukloniti: {$path}"
                );
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function attachmentPaths(): array
    {
        return DB::table('documentation_items')
            ->whereNotNull('prilozi')
            ->pluck('prilozi')
            ->flatMap(
                function ($value): array {
                    $items =
                        json_decode(
                            (string) $value,
                            true
                        );

                    return is_array($items)
                        ? $items
                        : [];
                }
            )
            ->filter(
                fn ($path): bool =>
                    is_string($path)
                    && filled($path)
            )
            ->map(
                function (string $path): string {
                    $path =
                        str_replace(
                            '\\',
                            '/',
                            ltrim(
                                trim($path),
                                '/'
                            )
                        );

                    if (
                        str_contains($path, "\0")
                        || preg_match(
                            '#(^|/)\.\.(/|$)#',
                            $path
                        )
                        || (
                            ! str_starts_with(
                                $path,
                                'pdfs/'
                            )
                            && ! str_starts_with(
                                $path,
                                'documentation/'
                            )
                        )
                    ) {
                        throw new RuntimeException(
                            "Neispravna Documentation attachment putanja: {$path}"
                        );
                    }

                    return $path;
                }
            )
            ->unique()
            ->values()
            ->all();
    }
};