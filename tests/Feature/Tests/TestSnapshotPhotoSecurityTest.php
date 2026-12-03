<?php

namespace Tests\Feature\Tests;

use App\Services\TestSnapshotPhotoService;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class TestSnapshotPhotoSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Photo security tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Storage::fake('public');
        Storage::fake('local');
    }

    private function snapshot(
        ?string $questionPath,
        ?string $answerPath
    ): array {
        return [
            'schema_version' => 1,
            'test' => ['id' => 16, 'naziv' => 'Kontrolni test'],
            'questions' => [
                [
                    'id' => 108,
                    'tekst' => 'Kontrolno pitanje?',
                    'slika_path' => $questionPath,
                    'answers' => [
                        [
                            'id' => 316,
                            'tekst' => 'Da',
                            'slika_path' => $answerPath,
                            'is_correct' => true,
                            'selected' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    public function test_photos_are_archived_without_changing_original_files(): void
    {
        $disk = Storage::disk('public');
        $disk->put('questions/source.png', 'QUESTION-CONTENT');
        $disk->put('answers/source.jpg', 'ANSWER-CONTENT');

        $original = $this->snapshot('questions/source.png', 'answers/source.jpg');
        $archived = app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($original, 13);

        $q = data_get($archived, 'questions.0.slika_path');
        $a = data_get($archived, 'questions.0.answers.0.slika_path');

        $this->assertSame(
            'test-attempt-images/organizations/13/' . hash('sha256', 'QUESTION-CONTENT') . '.png',
            $q
        );
        $this->assertSame(
            'test-attempt-images/organizations/13/' . hash('sha256', 'ANSWER-CONTENT') . '.jpg',
            $a
        );
                $this->assertSame(
            'QUESTION-CONTENT',
            Storage::disk('local')->get($q)
        );

        $this->assertSame(
            'ANSWER-CONTENT',
            Storage::disk('local')->get($a)
        );

        // Arhivske kopije ne smiju nastati na public disku.
        $this->assertFalse($disk->exists($q));
        $this->assertFalse($disk->exists($a));
        $this->assertSame('QUESTION-CONTENT', $disk->get('questions/source.png'));
        $this->assertSame('ANSWER-CONTENT', $disk->get('answers/source.jpg'));
        $this->assertSame('questions/source.png', data_get($original, 'questions.0.slika_path'));
        $this->assertSame('answers/source.jpg', data_get($original, 'questions.0.answers.0.slika_path'));
        $this->assertSame('Kontrolno pitanje?', data_get($archived, 'questions.0.tekst'));
        $this->assertTrue(data_get($archived, 'questions.0.answers.0.selected'));
    }

    public function test_same_photo_is_reused_within_one_organization(): void
    {
        $disk = Storage::disk('public');
        $disk->put('questions/first.png', 'SAME-BYTES');
        $disk->put('questions/second.png', 'SAME-BYTES');

        $service = app(TestSnapshotPhotoService::class);
        $first = $service->archiveSnapshot($this->snapshot('questions/first.png', null), 13);
        $second = $service->archiveSnapshot($this->snapshot('questions/second.png', null), 13);

        $this->assertSame(
            data_get($first, 'questions.0.slika_path'),
            data_get($second, 'questions.0.slika_path')
        );
                $this->assertCount(
            1,
            Storage::disk('local')->files(
                'test-attempt-images/organizations/13'
            )
        );

        $this->assertCount(
            0,
            $disk->files(
                'test-attempt-images/organizations/13'
            )
        );
    }

    public function test_same_photo_of_two_organizations_has_separate_archive_paths(): void
    {
        $disk = Storage::disk('public');
        $disk->put('questions/global.png', 'GLOBAL-IMAGE');

        $service = app(TestSnapshotPhotoService::class);
        $a = data_get(
            $service->archiveSnapshot($this->snapshot('questions/global.png', null), 13),
            'questions.0.slika_path'
        );
        $b = data_get(
            $service->archiveSnapshot($this->snapshot('questions/global.png', null), 20),
            'questions.0.slika_path'
        );

        $this->assertNotSame($a, $b);
        $this->assertStringStartsWith('test-attempt-images/organizations/13/', $a);
        $this->assertStringStartsWith('test-attempt-images/organizations/20/', $b);
        $this->assertSame(
            Storage::disk('local')->get($a),
            Storage::disk('local')->get($b)
        );
    }

    public function test_archived_photo_survives_replacement_of_source(): void
    {
        $disk = Storage::disk('public');
        $disk->put('questions/current.png', 'OLD-IMAGE');

        $archived = app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('questions/current.png', null), 13);
        $path = data_get($archived, 'questions.0.slika_path');

        $disk->put('questions/current.png', 'NEW-IMAGE');

        $this->assertSame('NEW-IMAGE', $disk->get('questions/current.png'));
        $this->assertSame(
            'OLD-IMAGE',
            Storage::disk('local')->get($path)
        );
    }

    public function test_empty_photo_paths_are_left_empty(): void
    {
        $snapshot = $this->snapshot(null, null);
        $result = app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($snapshot, 13);

        $this->assertSame($snapshot, $result);
        $this->assertSame(
            [],
            Storage::disk('public')->allFiles()
        );

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles()
        );
    }

    public function test_legacy_storage_prefix_is_supported(): void
    {
        Storage::disk('public')->put('questions/legacy.png', 'LEGACY-IMAGE');

        $result = app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('storage/questions/legacy.png', null), 13);

        $this->assertSame(
            'LEGACY-IMAGE',
                Storage::disk('local')->get(data_get($result, 'questions.0.slika_path'))
        );
    }

    public function test_missing_photo_rejects_archive_instead_of_saving_broken_path(): void
    {
        $this->expectException(RuntimeException::class);

        app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('questions/missing.jpg', null), 13);
    }

    public function test_path_traversal_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('questions/../outside.png', null), 13);
    }

    public function test_photo_from_wrong_directory_is_rejected(): void
    {
        Storage::disk('public')->put('answers/photo.png', 'OTHER-ANSWER');
        $this->expectException(RuntimeException::class);

        app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('answers/photo.png', null), 13);
    }

    public function test_unsupported_extension_is_rejected(): void
    {
        Storage::disk('public')->put('questions/document.pdf', 'DOCUMENT');
        $this->expectException(RuntimeException::class);

        app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('questions/document.pdf', null), 13);
    }

    public function test_existing_archive_with_wrong_content_is_rejected(): void
    {
        $disk = Storage::disk('public');
        $disk->put('questions/source.png', 'ORIGINAL-IMAGE');

        $archivePath = 'test-attempt-images/organizations/13/'
            . hash('sha256', 'ORIGINAL-IMAGE') . '.png';
        Storage::disk('local')->put(
            $archivePath,
            'CORRUPTED'
        );

        $this->expectException(RuntimeException::class);

        app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot('questions/source.png', null), 13);
    }

    public function test_invalid_organization_id_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        app(TestSnapshotPhotoService::class)
            ->archiveSnapshot($this->snapshot(null, null), 0);
    }

    public function test_private_archive_can_be_read_after_archiving(): void
    {
        $service = app(TestSnapshotPhotoService::class);

        Storage::disk('public')->put(
            'questions/private-source.png',
            'PRIVATE-IMAGE-CONTENT'
        );

        $archived = $service->archiveSnapshot(
            $this->snapshot('questions/private-source.png', null),
            13
        );

        $path = data_get(
            $archived,
            'questions.0.slika_path'
        );

        $this->assertTrue(
            Storage::disk('local')->exists($path)
        );

        $this->assertFalse(
            Storage::disk('public')->exists($path)
        );

        $this->assertSame(
            [
                'contents' => 'PRIVATE-IMAGE-CONTENT',
                'extension' => 'png',
            ],
            $service->readSnapshotImage($path, 13)
        );
    }

    public function test_existing_public_archive_remains_readable(): void
    {
        $contents = 'OLD-PUBLIC-ARCHIVE';

        $path = 'test-attempt-images/organizations/13/'
            . hash('sha256', $contents)
            . '.jpg';

        Storage::disk('public')->put(
            $path,
            $contents
        );

        $this->assertFalse(
            Storage::disk('local')->exists($path)
        );

        $this->assertSame(
            [
                'contents' => $contents,
                'extension' => 'jpg',
            ],
            app(TestSnapshotPhotoService::class)
                ->readSnapshotImage($path, 13)
        );
    }

    public function test_private_archive_has_priority_over_public_copy(): void
    {
        $contents = 'VALID-PRIVATE-ARCHIVE';

        $path = 'test-attempt-images/organizations/13/'
            . hash('sha256', $contents)
            . '.png';

        Storage::disk('local')->put(
            $path,
            $contents
        );

        Storage::disk('public')->put(
            $path,
            'CORRUPTED-PUBLIC-COPY'
        );

        $this->assertSame(
            $contents,
            app(TestSnapshotPhotoService::class)
                ->readSnapshotImage($path, 13)['contents']
        );
    }

    public function test_other_organization_cannot_read_private_archive(): void
    {
        $contents = 'TENANT-13-IMAGE';

        $path = 'test-attempt-images/organizations/13/'
            . hash('sha256', $contents)
            . '.png';

        Storage::disk('local')->put(
            $path,
            $contents
        );

        $service = app(TestSnapshotPhotoService::class);

        $this->assertNotNull(
            $service->readSnapshotImage($path, 13)
        );

        $this->assertNull(
            $service->readSnapshotImage($path, 20)
        );

        $this->assertNull(
            $service->readSnapshotImage($path, 1)
        );
    }

    public function test_corrupted_private_archive_is_rejected_without_public_fallback(): void
    {
        $contents = 'ORIGINAL-ARCHIVE-CONTENT';

        $path = 'test-attempt-images/organizations/13/'
            . hash('sha256', $contents)
            . '.png';

        // Privatni arhiv postoji, ali sadrzaj nije ispravan.
        Storage::disk('local')->put(
            $path,
            'CORRUPTED-PRIVATE-CONTENT'
        );

        // Javna kopija je ispravna.
        Storage::disk('public')->put(
            $path,
            $contents
        );

        /*
         * Ocekivano ponasanje:
         * ne prikazivati neispravnu privatnu fotografiju
         * i ne prelaziti tiho na javnu kopiju.
         */
        $this->assertNull(
            app(TestSnapshotPhotoService::class)
                ->readSnapshotImage($path, 13)
        );
    }

    public function test_legacy_question_and_answer_images_remain_readable(): void
    {
        Storage::disk('public')->put(
            'questions/old-question.png',
            'OLD-QUESTION-IMAGE'
        );

        Storage::disk('public')->put(
            'answers/old-answer.jpg',
            'OLD-ANSWER-IMAGE'
        );

        $service = app(TestSnapshotPhotoService::class);

        $question = $service->readSnapshotImage(
            'storage/questions/old-question.png',
            13
        );

        $answer = $service->readSnapshotImage(
            'answers/old-answer.jpg',
            13
        );

        $this->assertSame(
            'OLD-QUESTION-IMAGE',
            $question['contents']
        );

        $this->assertSame(
            'png',
            $question['extension']
        );

        $this->assertSame(
            'OLD-ANSWER-IMAGE',
            $answer['contents']
        );

        $this->assertSame(
            'jpg',
            $answer['extension']
        );
    }

    public function test_snapshot_reader_rejects_unsafe_paths(): void
    {
        Storage::disk('public')->put(
            'other-files/secret.png',
            'SHOULD-NOT-BE-READ'
        );

        $service = app(TestSnapshotPhotoService::class);

        $unsafePaths = [
            '../questions/photo.png',
            'questions/../other-files/secret.png',
            'questions\photo.png',
            'other-files/secret.png',
            'questions/document.pdf',
            'test-attempt-images/organizations/20/'
                . str_repeat('a', 64)
                . '.png',
            'test-attempt-images/organizations/13/'
                . 'not-a-valid-hash.png',
        ];

        foreach ($unsafePaths as $path) {
            $this->assertNull(
                $service->readSnapshotImage($path, 13),
                'Unsafe path was accepted: ' . $path
            );
        }
    }

    public function test_snapshot_reader_rejects_invalid_owner_and_missing_files(): void
    {
        $service = app(TestSnapshotPhotoService::class);

        $this->assertNull(
            $service->readSnapshotImage(
                'questions/anything.png',
                0
            )
        );

        $this->assertNull(
            $service->readSnapshotImage(
                'questions/missing.png',
                13
            )
        );

        $this->assertNull(
            $service->readSnapshotImage(null, 13)
        );

        $this->assertNull(
            $service->readSnapshotImage('', 13)
        );
    }
}
