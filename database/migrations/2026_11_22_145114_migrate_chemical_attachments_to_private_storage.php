<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chemicals')) {
            return;
        }

        $this->moveAttachments(
            'public',
            'local'
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('chemicals')) {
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
            Storage::disk(
                $sourceDisk
            );

        $target =
            Storage::disk(
                $targetDisk
            );

        foreach (
            $this->attachmentPaths()
            as $path
        ) {
            $sourceExists =
                $source->exists(
                    $path
                );

            $targetExists =
                $target->exists(
                    $path
                );

            /*
             * Već migrirano:
             * target postoji, source više ne postoji.
             */
            if (
                ! $sourceExists
                && $targetExists
            ) {
                continue;
            }

            /*
             * Obje kopije postoje.
             *
             * Smijemo obrisati source samo ako
             * su veličine identične.
             */
            if (
                $sourceExists
                && $targetExists
            ) {
                $sourceSize =
                    $source->size(
                        $path
                    );

                $targetSize =
                    $target->size(
                        $path
                    );

                if (
                    $sourceSize
                    !==
                    $targetSize
                ) {
                    throw new RuntimeException(
                        "Chemical attachment ima različitu veličinu na {$sourceDisk} i {$targetDisk}: {$path}"
                    );
                }

                $source->delete(
                    $path
                );

                if (
                    $source->exists(
                        $path
                    )
                ) {
                    throw new RuntimeException(
                        "Nije moguće ukloniti source Chemical attachment: {$path}"
                    );
                }

                continue;
            }

            /*
             * DB referenca postoji, ali datoteka ne postoji
             * ni na source ni na target disku.
             *
             * Migraciju zaustavljamo umjesto da tiho
             * ostavimo broken attachment.
             */
            if (
                ! $sourceExists
                && ! $targetExists
            ) {
                throw new RuntimeException(
                    "Chemical attachment nije pronađen ni na {$sourceDisk} ni na {$targetDisk}: {$path}"
                );
            }

            $sourceSize =
                $source->size(
                    $path
                );

            $stream =
                $source->readStream(
                    $path
                );

            if (
                $stream === false
            ) {
                throw new RuntimeException(
                    "Nije moguće otvoriti Chemical attachment za čitanje: {$path}"
                );
            }

            try {
                $written =
                    $target->put(
                        $path,
                        $stream
                    );
            } finally {
                if (
                    is_resource(
                        $stream
                    )
                ) {
                    fclose(
                        $stream
                    );
                }
            }

            if (
                ! $written
                || ! $target->exists(
                    $path
                )
            ) {
                throw new RuntimeException(
                    "Nije moguće kopirati Chemical attachment na {$targetDisk}: {$path}"
                );
            }

            $targetSize =
                $target->size(
                    $path
                );

            if (
                $sourceSize
                !==
                $targetSize
            ) {
                /*
                 * Ne ostavljamo nepotpunu kopiju.
                 */
                $target->delete(
                    $path
                );

                throw new RuntimeException(
                    "Veličina kopiranog Chemical attachmenta nije jednaka izvorniku: {$path}"
                );
            }

            /*
             * Source brišemo tek nakon uspješne
             * i verificirane kopije.
             */
            $source->delete(
                $path
            );

            if (
                $source->exists(
                    $path
                )
            ) {
                throw new RuntimeException(
                    "Chemical attachment je kopiran, ali source nije moguće ukloniti: {$path}"
                );
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function attachmentPaths(): array
    {
        return DB::table('chemicals')
            ->whereNotNull(
                'attachments'
            )
            ->pluck(
                'attachments'
            )
            ->flatMap(
                function ($value): array {
                    $items =
                        json_decode(
                            (string) $value,
                            true
                        );

                    return is_array(
                        $items
                    )
                        ? $items
                        : [];
                }
            )
            ->filter(
                fn ($path): bool =>
                    is_string(
                        $path
                    )
                    && filled(
                        $path
                    )
            )
            ->map(
                function (
                    string $path
                ): string {
                    $path =
                        str_replace(
                            '\\',
                            '/',
                            ltrim(
                                trim(
                                    $path
                                ),
                                '/'
                            )
                        );

                    if (
                        str_contains(
                            $path,
                            "\0"
                        )
                        || preg_match(
                            '#(^|/)\.\.(/|$)#',
                            $path
                        )
                        || ! str_starts_with(
                            $path,
                            'chemicals/'
                        )
                    ) {
                        throw new RuntimeException(
                            "Neispravna Chemical attachment putanja: {$path}"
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