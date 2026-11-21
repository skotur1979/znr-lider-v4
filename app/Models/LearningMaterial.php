<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

class LearningMaterial extends Model
{
    use LogsActivity;

    protected static string $activityModule = 'Edukacijski centar';

    protected $fillable = [
        'user_id',
        'learning_category_id',
        'title',
        'description',
        'type',
        'source_type',
        'url',
        'file_path',
        'links',
        'files',
        'is_global',
        'is_active',
        'sort_order',
        'content_types',
    ];

    protected function casts(): array
    {
        return [
            'is_global' => 'boolean',
            'is_active' => 'boolean',
            'links' => 'array',
            'files' => 'array',
            'content_types' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(
            function (LearningMaterial $material): void {
                $material->validateOwnershipIntegrity();
                $material->validateCategoryIntegrity();
            }
        );

        /*
         * qr_codes koristi polymorphic vezu pa DB nema
         * pravi FK prema learning_materials.
         *
         * Zato QR zapise brišemo zajedno s materijalom.
         */
        static::deleting(
            function (LearningMaterial $material): void {
                $material->qrCodes()->delete();
            }
        );
    }

    private function validateOwnershipIntegrity(): void
    {
        /*
         * Ownership postojećeg materijala ne smije se
         * mijenjati direktnim Eloquent/API updateom.
         */
        if ($this->exists) {
            $originalIsGlobal =
                (bool) $this->getOriginal(
                    'is_global'
                );

            $currentIsGlobal =
                (bool) $this->is_global;

            $originalUserId =
                $this->getOriginal('user_id');

            $originalUserId =
                $originalUserId === null
                    ? null
                    : (int) $originalUserId;

            $currentUserId =
                $this->user_id === null
                    ? null
                    : (int) $this->user_id;

            if (
                $originalIsGlobal !== $currentIsGlobal
                || $originalUserId !== $currentUserId
            ) {
                throw ValidationException::withMessages([
                    'user_id' =>
                        'Vlasništvo postojećeg edukacijskog materijala nije dopušteno mijenjati.',
                ]);
            }
        }

        /*
         * Globalni materijal nema ownera.
         */
        if ((bool) $this->is_global) {
            $this->user_id = null;

            return;
        }

        /*
         * Organizacijski materijal mora imati ownera.
         */
        if ($this->user_id === null) {
            throw ValidationException::withMessages([
                'user_id' =>
                    'Organizacijski edukacijski materijal mora imati vlasnika.',
            ]);
        }
    }

    private function validateCategoryIntegrity(): void
    {
        if ($this->learning_category_id === null) {
            throw ValidationException::withMessages([
                'learning_category_id' =>
                    'Edukacijski materijal mora imati kategoriju.',
            ]);
        }

        $category =
            LearningCategory::query()
                ->find(
                    $this->learning_category_id
                );

        if (! $category) {
            throw ValidationException::withMessages([
                'learning_category_id' =>
                    'Odabrana kategorija ne postoji.',
            ]);
        }

        /*
         * Kod novog materijala ili promjene kategorije
         * kategorija mora biti aktivna.
         *
         * Ako se kategorija kasnije deaktivira,
         * to neće blokirati uređivanje ostalih podataka
         * već postojećeg materijala.
         */
        if (
            (
                ! $this->exists
                || $this->isDirty(
                    'learning_category_id'
                )
            )
            && ! (bool) $category->is_active
        ) {
            throw ValidationException::withMessages([
                'learning_category_id' =>
                    'Odabrana kategorija nije aktivna.',
            ]);
        }

        /*
         * Globalni materijal smije koristiti samo
         * pravu globalnu kategoriju.
         */
        if ((bool) $this->is_global) {
            if (
                ! (bool) $category->is_global
                || $category->user_id !== null
            ) {
                throw ValidationException::withMessages([
                    'learning_category_id' =>
                        'Globalni materijal može koristiti samo globalnu kategoriju.',
                ]);
            }

            return;
        }

        /*
         * Organizacijski materijal smije koristiti:
         *
         * 1. globalnu kategoriju
         *
         * ili
         *
         * 2. organizacijsku kategoriju istog ownera.
         */
        $isValidGlobalCategory =
            (bool) $category->is_global
            && $category->user_id === null;

        $isValidOwnedCategory =
            ! (bool) $category->is_global
            && $category->user_id !== null
            && (int) $category->user_id
                === (int) $this->user_id;

        if (
            ! $isValidGlobalCategory
            && ! $isValidOwnedCategory
        ) {
            throw ValidationException::withMessages([
                'learning_category_id' =>
                    'Materijal ne može koristiti kategoriju druge organizacije.',
            ]);
        }
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(
            LearningCategory::class,
            'learning_category_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class
        );
    }

    public function qrCodes(): MorphMany
    {
        return $this->morphMany(
            QrCode::class,
            'qrable'
        );
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'manual' => 'Upute za korištenje',
            'excel_template' => 'Excel predložak',
            'pdf_form' => 'PDF obrazac',
            'faq' => 'FAQ / pomoć',
            'example' => 'Primjer',
            'video' => 'Video link',
            'website' => 'Korisni link',
            'document' => 'Dokument',
            'instruction' => 'Uputa',
            'other' => 'Ostalo',
            default => 'Materijal',
        };
    }

    public function hasLinks(): bool
    {
        return ! empty($this->url)
            || collect(
                $this->links ?? []
            )->contains(
                fn ($item) =>
                    ! blank(
                        $item['url'] ?? null
                    )
            );
    }

    public function hasFiles(): bool
    {
        return ! empty($this->file_path)
            || collect(
                $this->files ?? []
            )->filter()->isNotEmpty();
    }

    public function getAllLinks(): array
    {
        $links = [];

        if (! empty($this->url)) {
            $links[] = [
                'label' => 'Glavni link',
                'url' => $this->url,
            ];
        }

        foreach ($this->links ?? [] as $link) {
            if (
                ! blank(
                    $link['url'] ?? null
                )
            ) {
                $links[] = [
                    'label' =>
                        $link['label']
                        ?? 'Link',
                    'url' =>
                        $link['url'],
                ];
            }
        }

        return $links;
    }

    public function getAllFiles(): array
    {
        $files = [];

        if (! empty($this->file_path)) {
            $files[] = $this->file_path;
        }

        foreach ($this->files ?? [] as $file) {
            if (! blank($file)) {
                $files[] = $file;
            }
        }

        return $files;
    }
}