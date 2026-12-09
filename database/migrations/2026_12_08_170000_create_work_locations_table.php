<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_locations', function (Blueprint $table): void {

            $table->id();

            /*
            |--------------------------------------------------------------------------
            | Vlasništvo zapisa
            |--------------------------------------------------------------------------
            */

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            /*
            |--------------------------------------------------------------------------
            | Osnovni podaci o lokaciji
            |--------------------------------------------------------------------------
            */

            $table->string('name');

            $table->string('code', 100)
                ->nullable();

            $table->string('type', 30)
                ->default('site');

            $table->string('status', 30)
                ->default('active');

            /*
            |--------------------------------------------------------------------------
            | Adresa i mjesto
            |--------------------------------------------------------------------------
            */

            $table->string('address')
                ->nullable();

            $table->string('postal_code', 20)
                ->nullable();

            $table->string('city', 150)
                ->nullable();

            $table->string('country', 100)
                ->nullable()
                ->default('Hrvatska');

            /*
            |--------------------------------------------------------------------------
            | Odgovorna osoba i kontakt
            |--------------------------------------------------------------------------
            */

            $table->foreignId('responsible_employee_id')
                ->nullable()
                ->constrained('employees')
                ->nullOnDelete();

            $table->string('responsible_name')
                ->nullable();

            $table->string('responsible_position')
                ->nullable();

            $table->string('responsible_phone', 100)
                ->nullable();

            $table->string('responsible_email')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Razdoblje izvođenja radova
            |--------------------------------------------------------------------------
            */

            $table->date('start_date')
                ->nullable();

            $table->date('planned_end_date')
                ->nullable();

            $table->date('actual_end_date')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Podaci o projektu
            |--------------------------------------------------------------------------
            */

            $table->string('client')
                ->nullable();

            $table->string('project_number', 150)
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Dodatni podaci i dokumentacija
            |--------------------------------------------------------------------------
            */

            $table->text('description')
                ->nullable();

            $table->text('notes')
                ->nullable();

            $table->json('attachments')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Arhiviranje i evidencija promjena
            |--------------------------------------------------------------------------
            */

            $table->timestamp('archived_at')
                ->nullable();

            $table->timestamps();

            $table->softDeletes();

            /*
            |--------------------------------------------------------------------------
            | Indeksi
            |--------------------------------------------------------------------------
            */

            $table->index(
                ['user_id', 'status', 'type'],
                'work_locations_owner_status_type_index'
            );

            $table->index(
                ['user_id', 'name'],
                'work_locations_owner_name_index'
            );

            $table->index(
                ['user_id', 'archived_at'],
                'work_locations_owner_archived_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_locations');
    }
};
