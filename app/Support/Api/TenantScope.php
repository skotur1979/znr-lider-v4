<?php

namespace App\Support\Api;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

final class TenantScope
{
    public static function apply(
        Builder $query,
        User $user,
        string $column = 'user_id'
    ): Builder {
        /*
         * Superadmin vidi sve organizacije.
         */
        if ($user->isSuperAdmin()) {
            return $query;
        }

        /*
         * Fail closed ako model nema očekivanu
         * ownership kolonu.
         */
        $model = $query->getModel();

        if (
            ! Schema::hasColumn(
                $model->getTable(),
                $column
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        $ownerId = $user->ownerId();

        if ($ownerId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(
            $model->qualifyColumn($column),
            $ownerId
        );
    }
}