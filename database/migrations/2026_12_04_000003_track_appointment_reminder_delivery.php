<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('reminder_key', 120)->nullable()->unique();
            $table->timestamp('push_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique(['reminder_key']);
            $table->dropColumn(['reminder_key', 'push_sent_at']);
        });
    }
};
