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
         * ---------------------------------------------------------
         * 1. NORMALIZACIJA LEGACY PODATAKA LEARNING CENTRA
         * ---------------------------------------------------------
         *
         * Novi invariant:
         *
         * Globalni zapis:
         * - is_global = true
         * - user_id = NULL
         *
         * Organizacijski zapis:
         * - is_global = false
         * - user_id = owner organizacije
         */
        DB::transaction(function (): void {
            $superAdminIds =
                DB::table('users')
                    ->where('role', 'super_admin')
                    ->pluck('id')
                    ->map(
                        fn ($id): int => (int) $id
                    )
                    ->all();

            /*
             * Stari globalni zapisi mogli su imati
             * user_id superadmina.
             *
             * Takvi zapisi postaju pravi globalni zapisi.
             */
            if ($superAdminIds !== []) {
                DB::table('learning_categories')
                    ->where('is_global', true)
                    ->whereIn(
                        'user_id',
                        $superAdminIds
                    )
                    ->update([
                        'user_id' => null,
                    ]);

                DB::table('learning_materials')
                    ->where('is_global', true)
                    ->whereIn(
                        'user_id',
                        $superAdminIds
                    )
                    ->update([
                        'user_id' => null,
                    ]);
            }

            /*
             * Ako je zapis označen globalnim,
             * ali još uvijek ima organizacijskog ownera,
             * tretiramo ga kao organizacijski zapis.
             */
            DB::table('learning_categories')
                ->where('is_global', true)
                ->whereNotNull('user_id')
                ->update([
                    'is_global' => false,
                ]);

            DB::table('learning_materials')
                ->where('is_global', true)
                ->whereNotNull('user_id')
                ->update([
                    'is_global' => false,
                ]);

            /*
             * Organizacijski zapis bez ownera nije valjan.
             *
             * Ne brišemo legacy podatke.
             * Pretvaramo ih u globalne, ali ih
             * deaktiviramo kako ne bi postali
             * neočekivano vidljivi svim organizacijama.
             */
            DB::table('learning_categories')
                ->where('is_global', false)
                ->whereNull('user_id')
                ->update([
                    'is_global' => true,
                    'is_active' => false,
                ]);

            DB::table('learning_materials')
                ->where('is_global', false)
                ->whereNull('user_id')
                ->update([
                    'is_global' => true,
                    'is_active' => false,
                ]);

            /*
             * -----------------------------------------------------
             * GLOBALNA KATEGORIJA "Excel predlošci"
             * -----------------------------------------------------
             */
            $excelCategoryId =
                DB::table('learning_categories')
                    ->where(
                        'name',
                        'Excel predlošci'
                    )
                    ->where(
                        'is_global',
                        true
                    )
                    ->whereNull('user_id')
                    ->value('id');

            if (! $excelCategoryId) {
                $excelCategoryId =
                    DB::table('learning_categories')
                        ->insertGetId([
                            'user_id' => null,
                            'name' => 'Excel predlošci',
                            'color' => null,
                            'is_global' => true,
                            'is_active' => true,
                            'sort_order' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
            }

            /*
             * Globalni aplikacijski materijali
             * naziva "Excel predlošci" koriste
             * globalnu Excel kategoriju.
             *
             * Organizacijski materijali istog naziva
             * nisu zahvaćeni.
             */
            DB::table('learning_materials')
                ->where(
                    'is_global',
                    true
                )
                ->whereNull('user_id')
                ->where(
                    'title',
                    'Excel predlošci'
                )
                ->update([
                    'learning_category_id' =>
                        $excelCategoryId,
                ]);

            /*
             * -----------------------------------------------------
             * VALIDACIJA VEZE MATERIJAL -> KATEGORIJA
             * -----------------------------------------------------
             *
             * Globalni materijal smije koristiti
             * samo globalnu kategoriju:
             *
             * is_global = true
             * user_id = NULL
             *
             * Ako postoji nepoznati legacy slučaj,
             * ne brišemo materijal.
             *
             * Uklanjamo neispravnu vezu kategorije
             * i deaktiviramo materijal.
             */
            DB::statement("
                UPDATE learning_materials lm
                SET
                    lm.learning_category_id = NULL,
                    lm.is_active = 0
                WHERE
                    lm.is_global = 1
                    AND lm.learning_category_id IS NOT NULL
                    AND NOT EXISTS (
                        SELECT 1
                        FROM learning_categories lc
                        WHERE
                            lc.id = lm.learning_category_id
                            AND lc.is_global = 1
                            AND lc.user_id IS NULL
                    )
            ");

            /*
             * Organizacijski materijal smije koristiti:
             *
             * 1. globalnu kategoriju
             *    is_global = true
             *    user_id = NULL
             *
             * ili
             *
             * 2. kategoriju iste organizacije
             *    is_global = false
             *    category.user_id = material.user_id
             *
             * Svaku drugu legacy vezu uklanjamo
             * i materijal deaktiviramo.
             */
            DB::statement("
                UPDATE learning_materials lm
                SET
                    lm.learning_category_id = NULL,
                    lm.is_active = 0
                WHERE
                    lm.is_global = 0
                    AND lm.learning_category_id IS NOT NULL
                    AND NOT EXISTS (
                        SELECT 1
                        FROM learning_categories lc
                        WHERE
                            lc.id = lm.learning_category_id
                            AND (
                                (
                                    lc.is_global = 1
                                    AND lc.user_id IS NULL
                                )
                                OR
                                (
                                    lc.is_global = 0
                                    AND lc.user_id = lm.user_id
                                )
                            )
                    )
            ");
        });

        /*
         * ---------------------------------------------------------
         * 2. QR OWNER MORA BITI NULLABLE
         * ---------------------------------------------------------
         *
         * Organizacijski QR:
         * owner_id = owner organizacije
         *
         * Globalni QR:
         * owner_id = NULL
         *
         * MariaDB:
         * - uklanjamo postojeći FK
         * - mijenjamo stupac u nullable
         * - vraćamo FK s ON DELETE CASCADE
         */
        Schema::table(
            'qr_codes',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'qr_codes_owner_id_foreign'
                );
            }
        );

        Schema::table(
            'qr_codes',
            function (Blueprint $table): void {
                $table
                    ->unsignedBigInteger('owner_id')
                    ->nullable()
                    ->change();
            }
        );

        Schema::table(
            'qr_codes',
            function (Blueprint $table): void {
                $table
                    ->foreign(
                        'owner_id',
                        'qr_codes_owner_id_foreign'
                    )
                    ->references('id')
                    ->on('users')
                    ->cascadeOnDelete();
            }
        );

        /*
         * ---------------------------------------------------------
         * 3. NORMALIZACIJA POSTOJEĆIH LEARNING MATERIAL QR KODOVA
         * ---------------------------------------------------------
         *
         * Globalni materijal:
         * owner_id = NULL
         *
         * Organizacijski materijal:
         * owner_id = learning_materials.user_id
         *
         * Time popravljamo i legacy QR kodove nastale
         * dok je globalni materijal još imao user_id
         * superadmina.
         */
        DB::update(
            "
                UPDATE qr_codes q
                INNER JOIN learning_materials lm
                    ON lm.id = q.qrable_id
                SET
                    q.owner_id =
                        CASE
                            WHEN lm.is_global = 1
                                THEN NULL
                            ELSE lm.user_id
                        END
                WHERE
                    q.type = ?
                    AND q.qrable_type = ?
            ",
            [
                'learning_material',
                'App\\Models\\LearningMaterial',
            ]
        );

        /*
         * qrable je polimorfna veza i nema DB foreign key
         * prema learning_materials tablici.
         *
         * Ako postoji orphan Learning Material QR,
         * ne brišemo ga automatski.
         *
         * Samo ga deaktiviramo.
         */
        DB::update(
            "
                UPDATE qr_codes q
                LEFT JOIN learning_materials lm
                    ON lm.id = q.qrable_id
                SET
                    q.is_active = 0
                WHERE
                    q.type = ?
                    AND q.qrable_type = ?
                    AND lm.id IS NULL
            ",
            [
                'learning_material',
                'App\\Models\\LearningMaterial',
            ]
        );

        /*
         * ---------------------------------------------------------
         * 4. INDEKSI ZA TENANT / ACTIVE QUERYJE
         * ---------------------------------------------------------
         */

        if (
            ! Schema::hasIndex(
                'learning_materials',
                'learning_materials_scope_index'
            )
        ) {
            Schema::table(
                'learning_materials',
                function (Blueprint $table): void {
                    $table->index(
                        [
                            'is_global',
                            'user_id',
                            'is_active',
                        ],
                        'learning_materials_scope_index'
                    );
                }
            );
        }

        if (
            ! Schema::hasIndex(
                'learning_materials',
                'learning_materials_category_active_index'
            )
        ) {
            Schema::table(
                'learning_materials',
                function (Blueprint $table): void {
                    $table->index(
                        [
                            'learning_category_id',
                            'is_active',
                        ],
                        'learning_materials_category_active_index'
                    );
                }
            );
        }

        /*
         * Prije ove migracije FK learning_category_id
         * imao je vlastiti single-column indeks.
         *
         * Nakon što composite indeks postoji,
         * on može podržavati isti FK.
         *
         * Ako MariaDB nije sama uklonila stari
         * redundantni indeks, uklanjamo ga ovdje.
         */
        if (
            Schema::hasIndex(
                'learning_materials',
                'learning_materials_learning_category_id_foreign'
            )
        ) {
            Schema::table(
                'learning_materials',
                function (Blueprint $table): void {
                    $table->dropIndex(
                        'learning_materials_learning_category_id_foreign'
                    );
                }
            );
        }

        if (
            ! Schema::hasIndex(
                'learning_categories',
                'learning_categories_scope_index'
            )
        ) {
            Schema::table(
                'learning_categories',
                function (Blueprint $table): void {
                    $table->index(
                        [
                            'is_global',
                            'user_id',
                            'is_active',
                        ],
                        'learning_categories_scope_index'
                    );
                }
            );
        }
    }

    public function down(): void
    {
        /*
         * ---------------------------------------------------------
         * ROLLBACK INDEKSA
         * ---------------------------------------------------------
         *
         * learning_materials_category_active_index počinje sa
         * learning_category_id.
         *
         * MariaDB ga zato može koristiti kao indeks potreban
         * za foreign key:
         *
         * learning_materials_learning_category_id_foreign
         *
         * Prije uklanjanja composite indeksa vraćamo
         * single-column indeks koji je postojao prije
         * ove migracije.
         */

        if (
            ! Schema::hasIndex(
                'learning_materials',
                'learning_materials_learning_category_id_foreign'
            )
        ) {
            Schema::table(
                'learning_materials',
                function (Blueprint $table): void {
                    $table->index(
                        'learning_category_id',
                        'learning_materials_learning_category_id_foreign'
                    );
                }
            );
        }

        /*
         * Sada FK ima zaseban indeks pa composite indeks
         * možemo sigurno ukloniti.
         */
        if (
            Schema::hasIndex(
                'learning_materials',
                'learning_materials_category_active_index'
            )
        ) {
            Schema::table(
                'learning_materials',
                function (Blueprint $table): void {
                    $table->dropIndex(
                        'learning_materials_category_active_index'
                    );
                }
            );
        }

        /*
         * Scope indeks je možda već uklonjen ako je
         * prethodni rollback djelomično izvršen.
         */
        if (
            Schema::hasIndex(
                'learning_materials',
                'learning_materials_scope_index'
            )
        ) {
            Schema::table(
                'learning_materials',
                function (Blueprint $table): void {
                    $table->dropIndex(
                        'learning_materials_scope_index'
                    );
                }
            );
        }

        if (
            Schema::hasIndex(
                'learning_categories',
                'learning_categories_scope_index'
            )
        ) {
            Schema::table(
                'learning_categories',
                function (Blueprint $table): void {
                    $table->dropIndex(
                        'learning_categories_scope_index'
                    );
                }
            );
        }

        /*
         * Namjerno NE vraćamo:
         *
         * - legacy nekonzistentne podatke
         * - normalizirane Learning Material QR owner vrijednosti
         * - qr_codes.owner_id na NOT NULL
         *
         * Globalni QR legitimno koristi:
         *
         * owner_id = NULL
         *
         * pa bi vraćanje NOT NULL pravila moglo
         * onemogućiti rollback nakon što postoje
         * globalni QR zapisi.
         */
    }
};