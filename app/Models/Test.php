<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Test extends Model
{
    use LogsActivity;

    protected static string $activityModule = 'Testovi';

    protected $fillable = [
        'user_id',
        'naziv',
        'sifra',
        'opis',
        'minimalni_prolaz',
        'source_test_id',
        'is_archived',
    ];

    protected $casts = [
        'minimalni_prolaz' => 'integer',
        'is_archived' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }
    /**
     * Globalni test iz kojeg je nastala
     * organizacijska verzija.
     */
    public function sourceTest(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'source_test_id'
        );
    }
    /**
     * Organizacijske kopije globalnog testa.
     */
    public function organizationCopies(): HasMany
    {
        return $this->hasMany(
            self::class,
            'source_test_id'
        );
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(TestAttempt::class);
    }
}
