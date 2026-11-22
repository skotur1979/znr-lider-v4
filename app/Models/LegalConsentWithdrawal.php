<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegalConsentWithdrawal extends Model
{
    protected $fillable = [
        'user_id',
        'legal_acceptance_id',
        'user_name',
        'user_email',
        'organization_name',
        'terms_version',
        'privacy_version',
        'cookies_version',
        'dpa_version',
        'security_version',
        'retention_version',
        'reason',
        'withdrawn_at',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'withdrawn_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException(
                'Legal consent withdrawal audit records cannot be modified.'
            );
        });

        static::deleting(function (): void {
            throw new \LogicException(
                'Legal consent withdrawal audit records cannot be deleted.'
            );
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function legalAcceptance(): BelongsTo
    {
        return $this->belongsTo(LegalAcceptance::class);
    }
}
