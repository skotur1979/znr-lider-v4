<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

class TestSnapshotPhotoService
{
    /**
     * Arhivira fotografije iz snimke testa
     * bez promjene teksta, odgovora, tocnosti
     * i ostalih povijesnih podataka.
     *
     * Istovjetan sadrzaj u istoj organizaciji
     * koristi istu arhivsku datoteku.
     */
    public function archiveSnapshot(
        array $snapshot,
        int $ownerId
    ): array {
        if (
            $ownerId <= 0
            || ! is_array($snapshot['questions'] ?? null)
        ) {
            throw new RuntimeException(
                'Neispravni podaci povijesne snimke testa.'
            );
        }

        foreach (
            $snapshot['questions']
            as $questionIndex => $question
        ) {
            if (! is_array($question)) {
                throw new RuntimeException(
                    'Neispravni podaci pitanja u snimci testa.'
                );
            }

            $snapshot['questions']
                [$questionIndex]['slika_path'] =
                $this->archiveImage(
                    $question['slika_path'] ?? null,
                    'questions',
                    $ownerId
                );

            $answers = $question['answers'] ?? [];

            if (! is_array($answers)) {
                throw new RuntimeException(
                    'Neispravni podaci odgovora u snimci testa.'
                );
            }

            foreach (
                $answers
                as $answerIndex => $answer
            ) {
                if (! is_array($answer)) {
                    throw new RuntimeException(
                        'Neispravan odgovor u snimci testa.'
                    );
                }

                $snapshot['questions']
                    [$questionIndex]['answers']
                    [$answerIndex]['slika_path'] =
                    $this->archiveImage(
                        $answer['slika_path'] ?? null,
                        'answers',
                        $ownerId
                    );
            }
        }

        return $snapshot;
    }


    /**
     * Sigurno ucitavanje fotografija iz povijesnog
     * snapshota za HTML i PDF prikaz.
     *
     * Novi arhivi: local (private) disk.
     * Postojeci arhivi: public disk.
     * Legacy slike pitanja/odgovora: public disk.
     *
     * Putanja arhiva mora pripadati vlasniku pokusaja.
     *
     * @return array{contents: string, extension: string}|null
     */
    public function readSnapshotImage(
        ?string $path,
        int $ownerId
    ): ?array {
        if ($ownerId <= 0 || blank($path)) {
            return null;
        }

        $clean = ltrim(trim($path), '/');

        // Podrska za povijesne putanje storage/...
        if (str_starts_with($clean, 'storage/')) {
            $clean = substr($clean, strlen('storage/'));
        }

        // Odbijanje opasnih i neispravnih putanja.
        if (
            $clean === ''
            || str_contains($clean, '..')
            || str_contains($clean, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $clean)
        ) {
            return null;
        }

        $extension = strtolower(
            pathinfo($clean, PATHINFO_EXTENSION)
        );

        if (! in_array(
            $extension,
            ['jpg', 'jpeg', 'png', 'gif', 'webp'],
            true
        )) {
            return null;
        }

        $archivePrefix =
            'test-attempt-images/organizations/'
            . $ownerId
            . '/';

        $isArchive = str_starts_with(
            $clean,
            'test-attempt-images/'
        );

        if ($isArchive) {
            // Nije dopusteno citanje arhiva druge organizacije.
            if (! str_starts_with($clean, $archivePrefix)) {
                return null;
            }

            // Arhivi moraju imati SHA-256 naziv.
            $expectedHash = pathinfo(
                $clean,
                PATHINFO_FILENAME
            );

            if (! preg_match(
                '/^[a-f0-9]{64}$/D',
                $expectedHash
            )) {
                return null;
            }

            // Privatna arhiva ima prednost nad starom javnom.
            $diskNames = ['local', 'public'];
        } elseif (
            str_starts_with($clean, 'questions/')
            || str_starts_with($clean, 'answers/')
        ) {
            // Kompatibilnost sa starijim fotografijama.
            $diskNames = ['public'];
        } else {
            return null;
        }

        foreach ($diskNames as $diskName) {
            $disk = Storage::disk($diskName);

            if (! $disk->exists($clean)) {
                continue;
            }

            $contents = $disk->get($clean);

            if (
                ! is_string($contents)
                || $contents === ''
            ) {
                return null;
            }

            // Provjera integriteta arhivirane fotografije.
            if (
                $isArchive
                && ! hash_equals(
                    $expectedHash,
                    hash('sha256', $contents)
                )
            ) {
                return null;
            }

            return [
                'contents' => $contents,
                'extension' => $extension,
            ];
        }

        return null;
    }

    private function archiveImage(
        ?string $sourcePath,
        string $kind,
        int $ownerId
    ): ?string {
        if (blank($sourcePath)) {
            return null;
        }

        $sourcePath = ltrim(
            trim($sourcePath),
            '/'
        );

        /*
         * Podrska za starije putanje koje
         * imaju prefiks storage/.
         */
        if (
            str_starts_with(
                $sourcePath,
                'storage/'
            )
        ) {
            $sourcePath = substr(
                $sourcePath,
                strlen('storage/')
            );
        }

        /*
         * Ne dopustamo proizvoljne putanje
         * izvan direktorija pitanja/odgovora.
         */
        if (
            ! str_starts_with(
                $sourcePath,
                $kind . '/'
            )
            || str_contains($sourcePath, '..')
            || str_contains($sourcePath, '\\')
        ) {
            throw new RuntimeException(
                'Nedopustena putanja fotografije u testu.'
            );
        }

        $extension = strtolower(
            pathinfo(
                $sourcePath,
                PATHINFO_EXTENSION
            )
        );

        if (
            ! in_array(
                $extension,
                ['jpg', 'jpeg', 'png', 'gif', 'webp'],
                true
            )
        ) {
            throw new RuntimeException(
                'Nepodrzan format fotografije u testu.'
            );
        }

        /*
         * Izvorne fotografije pitanja i odgovora
         * ostaju na postojecem public disku.
         *
         * Arhivska kopija sprema se zasebno
         * na privatni local disk.
         */
        $sourceDisk = Storage::disk('public');

        if (! $sourceDisk->exists($sourcePath)) {
            throw new RuntimeException(
                'Fotografija testa nije pronadena na disku.'
            );
        }

        $contents = $sourceDisk->get($sourcePath);

        if (
            ! is_string($contents)
            || $contents === ''
        ) {
            throw new RuntimeException(
                'Fotografiju testa nije moguce procitati.'
            );
        }

        $hash = hash('sha256', $contents);

        /*
         * Arhivska putanja ovisi o:
         * - organizaciji
         * - stvarnom sadrzaju fotografije
         * - formatu datoteke.
         */
        $archivePath =
            'test-attempt-images/organizations/'
            . $ownerId
            . '/'
            . $hash
            . '.'
            . $extension;
        /*
         * Nove arhivske fotografije spremamo
         * na privatni local disk.
         *
         * U ovoj aplikaciji local disk koristi:
         * storage/app/private
         *
         * Stare javne arhive ne premjestamo,
         * ne mijenjamo i ne brisemo.
         */
        $archiveDisk = Storage::disk('local');

        /*
         * Ako ista privatna fotografija vec postoji,
         * ponovno je koristimo, ali tek nakon
         * provjere integriteta.
         */
        if ($archiveDisk->exists($archivePath)) {
            $archivedContents =
                $archiveDisk->get($archivePath);

            if (
                ! is_string($archivedContents)
                || ! hash_equals(
                    $hash,
                    hash(
                        'sha256',
                        $archivedContents
                    )
                )
            ) {
                throw new RuntimeException(
                    'Arhivska fotografija testa nije ispravna.'
                );
            }
        } elseif (
            ! $archiveDisk->put(
                $archivePath,
                $contents
            )
        ) {
            throw new RuntimeException(
                'Fotografiju testa nije moguce arhivirati.'
            );
        }

        return $archivePath;

    }
}
