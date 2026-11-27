<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nadzori previously did not use granular permissions. All org_user
     * accounts that had access to this module effectively had all actions.
     * Preserve that behavior when turning on controlled permissions.
     */
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'module_permissions')) {
            throw new \RuntimeException('Users module_permissions column is missing. Migration was not applied.');
        }

        DB::transaction(function (): void {
            DB::table('users')
                ->where('role', 'org_user')
                ->whereNotNull('module_permissions')
                ->chunkById(100, function ($users): void {
                    foreach ($users as $user) {
                        $permissions = json_decode(
                            (string) $user->module_permissions,
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );

                        if (! is_array($permissions)) {
                            throw new \RuntimeException('Unexpected module_permissions JSON for user ID ' . $user->id);
                        }

                        // Do not change previously assigned explicit permissions.
                        if (array_key_exists('inspections', $permissions)) {
                            continue;
                        }

                        $permissions['inspections'] = ['view', 'create', 'update', 'delete'];

                        DB::table('users')
                            ->where('id', $user->id)
                            ->update([
                                'module_permissions' => json_encode(
                                    $permissions,
                                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                                ),
                            ]);
                    }
                });
        });
    }

    /**
     * Intentionally one-way: removing the key on rollback could erase
     * permissions subsequently chosen by organization administrators.
     */
    public function down(): void
    {
        // No destructive rollback of user preferences.
    }
};
