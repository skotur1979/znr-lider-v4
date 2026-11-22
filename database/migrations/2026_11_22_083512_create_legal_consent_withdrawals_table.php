<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'legal_consent_withdrawals',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId('legal_acceptance_id')
                    ->nullable()
                    ->constrained('legal_acceptances')
                    ->nullOnDelete();

                $table->string('user_name')->nullable();
                $table->string('user_email')->nullable();
                $table->string('organization_name')->nullable();

                $table->string('terms_version', 20)->nullable();
                $table->string('privacy_version', 20)->nullable();
                $table->string('cookies_version', 20)->nullable();
                $table->string('dpa_version', 20)->nullable();
                $table->string('security_version', 20)->nullable();
                $table->string('retention_version', 20)->nullable();

                $table->text('reason')->nullable();

                $table->timestamp('withdrawn_at')->index();

                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();

                $table->timestamps();

                $table->index([
                    'user_id',
                    'withdrawn_at',
                ]);
            }
        );

        /*
         * Audit datum ne smije imati
         * ON UPDATE CURRENT_TIMESTAMP.
         */
        DB::statement(
            'ALTER TABLE legal_consent_withdrawals
             MODIFY withdrawn_at TIMESTAMP NOT NULL
             DEFAULT CURRENT_TIMESTAMP'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'legal_consent_withdrawals'
        );
    }
};