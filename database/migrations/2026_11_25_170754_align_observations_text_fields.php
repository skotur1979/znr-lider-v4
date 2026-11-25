
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            // Detaljni opis zapažanja (forma: najviše 2000 znakova)
            $table->text('item')->change();

            // Lokacija zapažanja
            $table->string('location', 255)->change();

            // Odgovorna osoba (nije obavezno polje)
            $table->string('responsible', 255)
                ->nullable()
                ->change();
        });
    }

    public function down(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            $table->string('item', 191)->change();

            $table->string('location', 191)->change();

            $table->string('responsible', 191)
                ->nullable()
                ->change();
        });
    }
};
