<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class LearningCategory extends Model
{
    use LogsActivity;

    protected static string $activityModule = 'Kategorije edukacija';

    protected $fillable = [
        'user_id',
        'name',
        'color',
        'is_global',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_global' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(
            function (LearningCategory $category): void {
                /*
                 * Ownership postojećeg zapisa ne smije se
                 * mijenjati direktnim Eloquent/API updateom.
                 */
                if ($category->exists) {
                    $originalIsGlobal =
                        (bool) $category->getOriginal(
                            'is_global'
                        );

                    $currentIsGlobal =
                        (bool) $category->is_global;

                    $originalUserId =
                        $category->getOriginal('user_id');

                    $originalUserId =
                        $originalUserId === null
                            ? null
                            : (int) $originalUserId;

                    $currentUserId =
                        $category->user_id === null
                            ? null
                            : (int) $category->user_id;

                    if (
                        $originalIsGlobal !== $currentIsGlobal
                        || $originalUserId !== $currentUserId
                    ) {
                        throw ValidationException::withMessages([
                            'user_id' =>
                                'Vlasništvo postojeće kategorije nije dopušteno mijenjati.',
                        ]);
                    }
                }

                /*
                 * Globalna kategorija nema ownera.
                 */
                if ((bool) $category->is_global) {
                    $category->user_id = null;

                    return;
                }

                /*
                 * Organizacijska kategorija mora imati ownera.
                 */
                if ($category->user_id === null) {
                    throw ValidationException::withMessages([
                        'user_id' =>
                            'Organizacijska kategorija mora imati vlasnika.',
                    ]);
                }
            }
        );

        /*
         * Kategorija koja se koristi ne smije se obrisati.
         *
         * Time sprječavamo da ON DELETE SET NULL ostavi
         * edukacijske materijale bez kategorije.
         */
        static::deleting(
            function (LearningCategory $category): void {
                if ($category->materials()->exists()) {
                    throw ValidationException::withMessages([
                        'learning_category_id' =>
                            'Kategoriju nije moguće obrisati dok postoje edukacijski materijali koji je koriste.',
                    ]);
                }
            }
        );
    }

    public function materials(): HasMany
    {
        return $this->hasMany(
            LearningMaterial::class,
            'learning_category_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class
        );
    }
}