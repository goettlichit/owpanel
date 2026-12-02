<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the daily comparison found on a server that the panel does not know
 * (E-214), and when it last ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('leftovers')->nullable();
            $table->timestamp('leftovers_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['leftovers', 'leftovers_checked_at']);
        });
    }
};
