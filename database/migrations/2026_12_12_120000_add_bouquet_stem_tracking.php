<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowers', function (Blueprint $table) {
            $table->foreignId('component_stem_flower_id')->nullable()->after('product_type')
                ->constrained('flowers')->restrictOnDelete();
            $table->unique('component_stem_flower_id', 'flowers_component_stem_unique');
        });

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->unsignedInteger('stems_per_bouquet')->nullable()->after('conversion_factor');
        });

        if (Schema::hasTable('batch_daily_observations')) {
            Schema::table('batch_daily_observations', function (Blueprint $table) {
                $table->unsignedInteger('stems_per_bouquet')->nullable()->after('base_unit');
                $table->unsignedInteger('stem_equivalent_opening_quantity')->nullable()->after('stems_per_bouquet');
                $table->unsignedInteger('stem_equivalent_spoiled_quantity')->nullable()->after('stem_equivalent_opening_quantity');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('batch_daily_observations')) {
            Schema::table('batch_daily_observations', function (Blueprint $table) {
                $table->dropColumn([
                    'stems_per_bouquet',
                    'stem_equivalent_opening_quantity',
                    'stem_equivalent_spoiled_quantity',
                ]);
            });
        }

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropColumn('stems_per_bouquet');
        });

        Schema::table('flowers', function (Blueprint $table) {
            $table->dropUnique('flowers_component_stem_unique');
            $table->dropConstrainedForeignId('component_stem_flower_id');
        });
    }
};
