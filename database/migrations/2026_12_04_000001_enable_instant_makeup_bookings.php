<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('types', fn (Blueprint $table) => $table->boolean('instant_service')->default(false));
        DB::table('types')->where('booking_type', 'service')
            ->whereRaw("lower(replace(replace(trim(name_en), ' ', ''), '-', '')) in ('makeupartist', 'makeupartists', 'makeup')")
            ->update(['instant_service' => true]);
    }

    public function down(): void
    {
        Schema::table('types', fn (Blueprint $table) => $table->dropColumn('instant_service'));
    }
};
