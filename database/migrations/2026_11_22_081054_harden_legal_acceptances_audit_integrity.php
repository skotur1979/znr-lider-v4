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
         * Audit zapis mora preživjeti brisanje korisnika.
         *
         * Snapshot podaci (ime, e-mail, organizacija,
         * verzije dokumenata, IP, user-agent) ostaju
         * sačuvani, a user_id postaje NULL.
         */
        Schema::table(
            'legal_acceptances',
            function (Blueprint $table): void {
                $table->dropForeign(
                    ['user_id']
                );
            }
        );

        Schema::table(
            'legal_acceptances',
            function (Blueprint $table): void {
                $table
                    ->unsignedBigInteger('user_id')
                    ->nullable()
                    ->change();
            }
        );

        Schema::table(
            'legal_acceptances',
            function (Blueprint $table): void {
                $table
                    ->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        );

        /*
         * Datum prihvaćanja je povijesni audit podatak.
         * Ne smije imati ON UPDATE CURRENT_TIMESTAMP.
         */
        DB::statement(
            'ALTER TABLE legal_acceptances
             MODIFY accepted_at TIMESTAMP NOT NULL
             DEFAULT CURRENT_TIMESTAMP'
        );
    }

    public function down(): void
    {
        /*
         * Rollback nije moguć ako postoje audit zapisi
         * čiji je user_id postao NULL nakon brisanja
         * korisnika.
         */
        $nullUserCount = DB::table(
            'legal_acceptances'
        )
            ->whereNull('user_id')
            ->count();

        if ($nullUserCount > 0) {
            throw new \RuntimeException(
                'Cannot rollback legal_acceptances user_id to NOT NULL because orphaned audit snapshots exist.'
            );
        }

        Schema::table(
            'legal_acceptances',
            function (Blueprint $table): void {
                $table->dropForeign(
                    ['user_id']
                );
            }
        );

        Schema::table(
            'legal_acceptances',
            function (Blueprint $table): void {
                $table
                    ->unsignedBigInteger('user_id')
                    ->nullable(false)
                    ->change();
            }
        );

        Schema::table(
            'legal_acceptances',
            function (Blueprint $table): void {
                $table
                    ->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->cascadeOnDelete();
            }
        );

        DB::statement(
            'ALTER TABLE legal_acceptances
             MODIFY accepted_at TIMESTAMP NOT NULL
             DEFAULT CURRENT_TIMESTAMP
             ON UPDATE CURRENT_TIMESTAMP'
        );
    }
};