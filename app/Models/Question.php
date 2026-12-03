<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Question extends Model
{
    use LogsActivity;

    protected static string $activityModule = 'Pitanja';

    protected $fillable = [
        'user_id',
        'test_id',
        'source_question_id',
        'is_active',
        'tekst',
        'slika_path',
        'visestruki_odgovori',
    ];

    protected $casts = [
        'visestruki_odgovori' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        /*
         * Vlasnik pitanja uvijek mora biti
         * jednak vlasniku pripadajuceg testa.
         */
        static::saving(function (Question $question): void {
            if (! $question->test_id) {
                return;
            }

            $test = Test::query()
                ->find($question->test_id);

            if (! $test) {
                return;
            }

            $question->user_id = $test->user_id;
        });
        /*
         * Zastita od brisanja pitanja koja:
         * - imaju povijesne odgovore kandidata
         * - imaju organizacijske kopije.
         *
         * deleting mora biti registriran izravno
         * u booted(), ne unutar saving().
         */
        static::deleting(function (Question $question): void {
            $hasHistory = AttemptAnswer::query()
                ->where(
                    'question_id',
                    $question->getKey()
                )
                ->exists();

            $hasOrganizationCopies = $question
                ->organizationCopies()
                ->exists();

            if (
                $hasHistory
                || $hasOrganizationCopies
            ) {
                throw ValidationException::withMessages([
                    'question' =>
                        'Pitanje nije moguće obrisati jer '
                        . 'se koristi u povijesti testiranja '
                        . 'ili ima organizacijske kopije. '
                        . 'Umjesto brisanja deaktivirajte pitanje.',
                ]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }
    /**
     * Originalno globalno pitanje.
     */
    public function sourceQuestion(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'source_question_id'
        );
    }

    /**
     * Kopije ovog pitanja.
     */
    public function organizationCopies(): HasMany
    {
        return $this->hasMany(
            self::class,
            'source_question_id'
        );
    }
}