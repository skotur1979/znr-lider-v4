<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'users',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'users_parent_user_id_foreign'
                );

                $table
                    ->foreign('parent_user_id')
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'users',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'users_parent_user_id_foreign'
                );

                $table
                    ->foreign('parent_user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        );
    }
};