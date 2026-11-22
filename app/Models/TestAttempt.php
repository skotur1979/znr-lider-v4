<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TestAttempt extends Model
{
    use LogsActivity;

    protected static string $activityModule = 'Riješeni testovi';

    protected $fillable = [
        'test_id',
        'user_id',
        'ime_prezime',
        'radno_mjesto',
        'datum_rodjenja',
        'bodovi_osvojeni',
        'oib',
        'rezultat',
        'prolaz',
    ];

    protected $casts = [
        'datum_rodjenja' => 'date',
        'bodovi_osvojeni' => 'integer',
        'rezultat' => 'decimal:2',
        'prolaz' => 'boolean',

        /*
         * Snapshot testa čuva stanje testa,
         * pitanja i odgovora u trenutku rješavanja.
         *
         * Namjerno nije u $fillable jer se ne smije
         * prihvaćati iz korisničkog/API requesta.
         */
        'test_snapshot' => 'array',
    ];

    public function test(): BelongsTo
    {
        return $this->belongsTo(Test::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function odgovori(): HasMany
    {
        return $this->hasMany(
            AttemptAnswer::class,
            'test_attempt_id'
        );
    }
}