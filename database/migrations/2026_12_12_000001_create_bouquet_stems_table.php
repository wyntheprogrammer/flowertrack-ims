<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catalog references only. Finished bouquets have independent stock.
        Schema::create('bouquet_stems', function (Blueprint $table) {
            $table->foreignId('bouquet_id')->constrained('flowers')->cascadeOnDelete();
            $table->foreignId('stem_id')->constrained('flowers')->cascadeOnDelete();
            $table->primary(['bouquet_id', 'stem_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bouquet_stems');
    }
};
