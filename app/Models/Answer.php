<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class Answer extends Model
{
    use LogsActivity;

    protected static string $activityModule = 'Odgovori';

    protected $fillable = [
        'user_id',
        'question_id',
        'source_answer_id',
        'is_active',
        'tekst',
        'slika_path',
        'is_correct',
    ];

    protected $casts = [
        'is_correct' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        /*
         * Vlasnik odgovora mora odgovarati
         * vlasniku pripadajuceg testa.
         */
        static::saving(function (Answer $answer): void {
            if (! $answer->question_id) {
                return;
            }

            $question = Question::query()
                ->with('test')
                ->find($answer->question_id);

            if (! $question || ! $question->test) {
                return;
            }
            $answer->user_id = $question->test->user_id;
        });

        /*
         * Zastita brisanja odgovora.
         *
         * Registrira se neovisno o saving()
         * kako bi vrijedila i pri izravnom
         * Eloquent brisanju postojeceg zapisa.
         */
        static::deleting(function (Answer $answer): void {
            $user = Auth::user();

            /*
             * Zadrzavamo postojeci izuzetak
             * za interne CLI postupke bez
             * prijavljenog korisnika.
             */
            if ($user === null) {
                return;
            }

            $answer->loadMissing('question.test');

            $test = $answer->question?->test;

            /*
             * Provjera pripadnosti organizaciji.
             */
            $belongsToOrganization =
                $test !== null
                && $test->user_id !== null
                && User::query()
                    ->whereKey($test->user_id)
                    ->where(
                        function ($query) use ($user): void {
                            $query
                                ->where(
                                    'id',
                                    $user->ownerId()
                                )
                                ->orWhere(
                                    'parent_user_id',
                                    $user->ownerId()
                                );
                        }
                    )
                    ->exists();

            abort_unless(
                $test !== null
                && $user->canAccessApplication()
                && $user->hasModulePermission(
                    'answers',
                    'delete'
                )
                && (
                    $user->isSuperAdmin()
                        ? $test->user_id === null
                        : $belongsToOrganization
                ),
                403
            );

            /*
             * Odgovor koji se koristi u povijesti
             * ili ima organizacijske kopije
             * ne smije se fizicki obrisati.
             */
            if (
                AttemptAnswer::query()
                    ->where(
                        'answer_id',
                        $answer->getKey()
                    )
                    ->exists()

                || self::query()
                    ->where(
                        'source_answer_id',
                        $answer->getKey()
                    )
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'answers' =>
                        'Odgovor se koristi u povijesti '
                        . 'ili ima organizacijske kopije. '
                        . 'Umjesto brisanja isključite '
                        . 'opciju Aktivan odgovor.',
                ]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /**
     * Originalni globalni odgovor.
     */
    public function sourceAnswer(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'source_answer_id'
        );
    }

    /**
     * Kopije ovog odgovora.
     */
    public function organizationCopies(): HasMany
    {
        return $this->hasMany(
            self::class,
            'source_answer_id'
        );
    }
}