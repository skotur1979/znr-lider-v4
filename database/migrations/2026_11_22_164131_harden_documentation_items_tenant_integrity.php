<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Legacy projekt više nema originalni migration
         * source-of-truth za documentation_items.
         *
         * Na fresh instalaciji zato stvaramo završnu strukturu.
         */
        if (! Schema::hasTable('documentation_items')) {
            Schema::create(
                'documentation_items',
                function (Blueprint $table): void {
                    $table->id();

                    $table->string('naziv', 191);

                    $table->string('tvrtka', 191)
                        ->nullable();

                    $table->date('datum_izrade')
                        ->nullable();

                    $table->string('status_napomena', 191)
                        ->nullable();

                    $table->json('prilozi')
                        ->nullable();

                    $table->timestamps();

                    $table->foreignId('user_id')
                        ->nullable()
                        ->constrained('users')
                        ->restrictOnDelete();
                }
            );

            return;
        }

        /*
         * Legacy ownership:
         *
         * Ako je zapis spremljen direktno na org_user,
         * ownership prebacujemo na njegov canonical ownerId().
         *
         * NULL owner zapise ne diramo jer stvarnog ownera
         * nije sigurno moguće zaključiti.
         */
        $subuserOwnedItems =
            DB::table('documentation_items as d')
                ->join(
                    'users as u',
                    'u.id',
                    '=',
                    'd.user_id'
                )
                ->whereNotNull('u.parent_user_id')
                ->select([
                    'd.id',
                    'u.parent_user_id',
                ])
                ->get();

        foreach ($subuserOwnedItems as $row) {
            $newOwnerId =
                (int) $row->parent_user_id;

            if ($newOwnerId <= 0) {
                continue;
            }

            DB::table('documentation_items')
                ->where('id', $row->id)
                ->update([
                    'user_id' => $newOwnerId,
                ]);

            /*
             * Eventualni QR mora imati isti owner
             * kao i Documentation zapis.
             */
            if (Schema::hasTable('qr_codes')) {
                DB::table('qr_codes')
                    ->where(
                        'type',
                        'documentation'
                    )
                    ->where(
                        'qrable_type',
                        'App\\Models\\DocumentationItem'
                    )
                    ->where(
                        'qrable_id',
                        $row->id
                    )
                    ->update([
                        'owner_id' => $newOwnerId,
                    ]);
            }
        }

        /*
         * Hard-delete korisnika više ne smije
         * pretvoriti dokumentaciju u NULL-owner zapis.
         */
        if (
            $this->foreignKeyExists(
                'documentation_items',
                'documentation_items_user_id_foreign'
            )
        ) {
            Schema::table(
                'documentation_items',
                function (Blueprint $table): void {
                    $table->dropForeign(
                        'documentation_items_user_id_foreign'
                    );
                }
            );
        }

        Schema::table(
            'documentation_items',
            function (Blueprint $table): void {
                $table
                    ->foreign(
                        'user_id',
                        'documentation_items_user_id_foreign'
                    )
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();
            }
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('documentation_items')) {
            return;
        }

        if (
            $this->foreignKeyExists(
                'documentation_items',
                'documentation_items_user_id_foreign'
            )
        ) {
            Schema::table(
                'documentation_items',
                function (Blueprint $table): void {
                    $table->dropForeign(
                        'documentation_items_user_id_foreign'
                    );
                }
            );
        }

        Schema::table(
            'documentation_items',
            function (Blueprint $table): void {
                $table
                    ->foreign(
                        'user_id',
                        'documentation_items_user_id_foreign'
                    )
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        );

        /*
         * Canonicalizirani owner ID-evi namjerno se
         * ne vraćaju na stare podkorisnike.
         *
         * Također ne dropamo documentation_items tablicu
         * jer je na postojećim instalacijama postojala
         * prije ove migracije.
         */
    }

    private function foreignKeyExists(
        string $table,
        string $constraint
    ): bool {
        return DB::selectOne(
            '
                SELECT 1
                FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                  AND CONSTRAINT_NAME = ?
                  AND CONSTRAINT_TYPE = ?
                LIMIT 1
            ',
            [
                $table,
                $constraint,
                'FOREIGN KEY',
            ]
        ) !== null;
    }
};