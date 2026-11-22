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
         * Legacy projekt nije imao migration source-of-truth
         * za tablicu chemicals.
         *
         * Na fresh instalaciji stvaramo završnu strukturu.
         */
        if (! Schema::hasTable('chemicals')) {
            Schema::create('chemicals', function (Blueprint $table): void {
                $table->id();

                $table->string('product_name', 191);

                $table->string('cas_number', 191)
                    ->nullable();

                $table->string('ufi_number', 191)
                    ->nullable();

                $table->json('hazard_pictograms')
                    ->nullable();

                $table->text('h_statements')
                    ->nullable();

                $table->text('p_statements')
                    ->nullable();

                $table->string('usage_location', 191)
                    ->nullable();

                $table->string('annual_quantity', 191)
                    ->nullable();

                $table->string('gvi_kgvi', 191)
                    ->nullable();

                $table->string('voc', 191)
                    ->nullable();

                $table->date('stl_hzjz')
                    ->nullable();

                $table->timestamps();

                $table->json('attachments')
                    ->nullable();

                $table->softDeletes();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->index(
                    [
                        'user_id',
                        'deleted_at',
                    ],
                    'chemicals_user_deleted_idx'
                );
            });

            return;
        }

        /*
         * Legacy ownership:
         *
         * Ako je Chemical spremljen na org_user korisnika,
         * prebacujemo ga na njegovog glavnog ownera.
         *
         * Npr. postojeći user_id 14 -> owner 12.
         *
         * NULL owner zapise NE diramo jer se njihov stvarni
         * poslovni owner ne može pouzdano zaključiti.
         */
        $subuserOwnedChemicals = DB::table('chemicals as c')
            ->join(
                'users as u',
                'u.id',
                '=',
                'c.user_id'
            )
            ->whereNotNull('u.parent_user_id')
            ->select([
                'c.id',
                'c.user_id',
                'u.parent_user_id',
            ])
            ->get();

        foreach ($subuserOwnedChemicals as $row) {
            $newOwnerId =
                (int) $row->parent_user_id;

            if ($newOwnerId <= 0) {
                continue;
            }

            DB::table('chemicals')
                ->where(
                    'id',
                    $row->id
                )
                ->update([
                    'user_id' =>
                        $newOwnerId,
                ]);

            /*
             * Ako je za taj Chemical već postojao QR,
             * njegov owner mora ostati usklađen.
             */
            if (Schema::hasTable('qr_codes')) {
                DB::table('qr_codes')
                    ->where(
                        'type',
                        'chemical'
                    )
                    ->where(
                        'qrable_type',
                        'App\\Models\\Chemical'
                    )
                    ->where(
                        'qrable_id',
                        $row->id
                    )
                    ->update([
                        'owner_id' =>
                            $newOwnerId,
                    ]);
            }
        }

        /*
         * Legacy UFI placeholderi nisu stvarni UFI brojevi.
         */
        DB::table('chemicals')
            ->where(function ($query): void {
                $query
                    ->whereNull('ufi_number')
                    ->orWhereRaw(
                        "TRIM(ufi_number) = ''"
                    )
                    ->orWhereRaw(
                        "TRIM(ufi_number) = '/'"
                    )
                    ->orWhereRaw(
                        "TRIM(ufi_number) = '-'"
                    );
            })
            ->update([
                'ufi_number' => null,
            ]);

        /*
         * Normalizacija postojećih GHS kodova.
         *
         * Poznate vrijednosti tipa:
         * ghs03 -> GHS03
         *
         * Nepoznate vrijednosti ne brišemo.
         */
        $rows = DB::table('chemicals')
            ->whereNotNull(
                'hazard_pictograms'
            )
            ->orderBy('id')
            ->get([
                'id',
                'hazard_pictograms',
            ]);

        foreach ($rows as $row) {
            $items =
                json_decode(
                    (string) $row->hazard_pictograms,
                    true
                );

            if (! is_array($items)) {
                continue;
            }

            $normalized = collect($items)
                ->map(function ($value): string {
                    $value =
                        trim(
                            (string) $value
                        );

                    if (
                        preg_match(
                            '/^GHS0[1-9]$/i',
                            $value
                        )
                    ) {
                        return strtoupper(
                            $value
                        );
                    }

                    return $value;
                })
                ->filter(
                    fn (string $value): bool =>
                        $value !== ''
                )
                ->unique()
                ->values()
                ->all();

            DB::table('chemicals')
                ->where(
                    'id',
                    $row->id
                )
                ->update([
                    'hazard_pictograms' =>
                        json_encode(
                            $normalized,
                            JSON_UNESCAPED_UNICODE
                        ),
                ]);
        }

        /*
         * user_id više ne smije tiho postati NULL
         * ako se pokuša hard-delete korisnika.
         */
        if (
            $this->foreignKeyExists(
                'chemicals',
                'chemicals_user_id_foreign'
            )
        ) {
            Schema::table(
                'chemicals',
                function (Blueprint $table): void {
                    $table->dropForeign(
                        'chemicals_user_id_foreign'
                    );
                }
            );
        }

        Schema::table(
            'chemicals',
            function (Blueprint $table): void {
                $table
                    ->foreign(
                        'user_id',
                        'chemicals_user_id_foreign'
                    )
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();
            }
        );

        if (
            ! $this->indexExists(
                'chemicals',
                'chemicals_user_deleted_idx'
            )
        ) {
            Schema::table(
                'chemicals',
                function (Blueprint $table): void {
                    $table->index(
                        [
                            'user_id',
                            'deleted_at',
                        ],
                        'chemicals_user_deleted_idx'
                    );
                }
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('chemicals')) {
            return;
        }

        if (
            $this->indexExists(
                'chemicals',
                'chemicals_user_deleted_idx'
            )
        ) {
            Schema::table(
                'chemicals',
                function (Blueprint $table): void {
                    $table->dropIndex(
                        'chemicals_user_deleted_idx'
                    );
                }
            );
        }

        if (
            $this->foreignKeyExists(
                'chemicals',
                'chemicals_user_id_foreign'
            )
        ) {
            Schema::table(
                'chemicals',
                function (Blueprint $table): void {
                    $table->dropForeign(
                        'chemicals_user_id_foreign'
                    );
                }
            );
        }

        Schema::table(
            'chemicals',
            function (Blueprint $table): void {
                $table
                    ->foreign(
                        'user_id',
                        'chemicals_user_id_foreign'
                    )
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        );

        /*
         * Namjerno ne vraćamo:
         * - normalizirane owner ID-eve,
         * - UFI placeholdere,
         * - lowercase GHS oznake.
         *
         * To su korekcije legacy podataka.
         *
         * Također ne dropamo chemicals tablicu jer je
         * na postojećim instalacijama postojala prije
         * ove migracije.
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

    private function indexExists(
        string $table,
        string $index
    ): bool {
        return DB::selectOne(
            '
                SELECT 1
                FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                  AND INDEX_NAME = ?
                LIMIT 1
            ',
            [
                $table,
                $index,
            ]
        ) !== null;
    }
};