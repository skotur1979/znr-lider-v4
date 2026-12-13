<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_permits', function (Blueprint $table) {

            $table->foreignId('work_location_id')
                ->nullable()
                ->after('user_id')
                ->constrained('work_locations')
                ->nullOnDelete();

            $table->index(
                ['work_location_id', 'user_id'],
                'work_permits_work_location_owner_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('work_permits', function (Blueprint $table) {

            $table->dropForeign(['work_location_id']);

            $table->dropIndex(
                'work_permits_work_location_owner_idx'
            );

            $table->dropColumn('work_location_id');
        });
    }
};