<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Reconnect server" after a total loss (E-210): a code for one existing
 * server that may replace its host key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_join_tokens', function (Blueprint $table) {
            $table->boolean('replace_key')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('server_join_tokens', function (Blueprint $table) {
            $table->dropColumn('replace_key');
        });
    }
};
