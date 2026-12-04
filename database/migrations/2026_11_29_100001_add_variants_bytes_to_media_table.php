<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The bytes of a file's derived files (thumbnail, video poster) count
     * towards the plan's storage too. Their sum is kept on the media row,
     * so usage stays one sum over one table. Rows that existed before this
     * column are filled in by `php artisan media:recount-storage`.
     */
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            // Sum of `media_variants.size_bytes` of this file. Kept by App\Models\MediaVariant.
            $table->unsignedBigInteger('variants_bytes')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropColumn('variants_bytes');
        });
    }
};
