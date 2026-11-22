<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            ! Schema::hasTable('users')
            || ! Schema::hasColumn(
                'users',
                'module_permissions'
            )
        ) {
            return;
        }

        DB::table('users')
            ->where(
                'role',
                'org_user'
            )
            ->whereNotNull(
                'module_permissions'
            )
            ->select([
                'id',
                'module_permissions',
            ])
            ->orderBy('id')
            ->chunkById(
                100,
                function ($users): void {
                    foreach ($users as $user) {
                        $permissions =
                            json_decode(
                                (string) $user->module_permissions,
                                true
                            );

                        /*
                         * Ne popravljamo tiho neispravan JSON.
                         */
                        if (! is_array($permissions)) {
                            continue;
                        }

                        /*
                         * Ako je Chemicals već eksplicitno konfiguriran,
                         * postojeću odluku ne mijenjamo.
                         */
                        if (
                            array_key_exists(
                                'chemicals',
                                $permissions
                            )
                        ) {
                            continue;
                        }

                        /*
                         * Prije uvođenja granularnih Chemicals prava
                         * svaki org_user koji je imao pristup modulu
                         * imao je puna view/create/update/delete prava.
                         *
                         * Backfill zato čuva postojeće ponašanje.
                         */
                        $permissions['chemicals'] = [
                            'view',
                            'create',
                            'update',
                            'delete',
                        ];

                        DB::table('users')
                            ->where(
                                'id',
                                $user->id
                            )
                            ->update([
                                'module_permissions' =>
                                    json_encode(
                                        $permissions,
                                        JSON_UNESCAPED_UNICODE
                                    ),
                            ]);
                    }
                },
                'id'
            );
    }

    public function down(): void
    {
        /*
        * Namjerno ne uklanjamo Chemicals dozvole.
        *
        * Nakon izvršenja ove migracije org_admin može
        * promijeniti granularne Chemicals dozvole svojih
        * podkorisnika.
        *
        * Automatski rollback mogao bi tada izbrisati
        * stvarnu korisničku konfiguraciju nastalu nakon
        * migracije.
        *
        * Backfill je zato namjerno nepovratan.
        */
    }
};
