<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep a supporting index for the MariaDB foreign key before removing uniqueness.
        if (! Schema::hasIndex('flowers', 'flowers_component_stem_lookup')) {
            Schema::table('flowers', fn (Blueprint $t) => $t->index('component_stem_flower_id', 'flowers_component_stem_lookup'));
        }
        if (Schema::hasIndex('flowers', 'flowers_component_stem_unique')) {
            Schema::table('flowers', fn (Blueprint $t) => $t->dropUnique('flowers_component_stem_unique'));
        }
    }

    public function down(): void
    {
        if (DB::table('flowers')->whereNotNull('component_stem_flower_id')->groupBy('component_stem_flower_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Shared stems exist. Resolve shared links before restoring uniqueness.');
        }
        Schema::table('flowers', fn (Blueprint $t) => $t->unique('component_stem_flower_id', 'flowers_component_stem_unique'));
        Schema::table('flowers', fn (Blueprint $t) => $t->dropIndex('flowers_component_stem_lookup'));
    }
};
