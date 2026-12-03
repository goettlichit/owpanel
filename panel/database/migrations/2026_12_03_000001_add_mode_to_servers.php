<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servers the panel only watches (E-189, E-215): the mode of a server and
 * of the code it joins with, and the update state of an application on it
 * (Mailcow) with the time of the last check, and the ports that Docker
 * publishes there past the firewall (E-216).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('mode', 16)->default('managed');
            $table->json('app_updates')->nullable();
            $table->timestamp('app_updates_checked_at')->nullable();
            $table->string('app_updates_error', 64)->nullable();
            $table->json('published_ports')->nullable();
        });
        Schema::table('server_join_tokens', function (Blueprint $table) {
            $table->string('mode', 16)->default('managed');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['mode', 'app_updates', 'app_updates_checked_at', 'app_updates_error', 'published_ports']);
        });
        Schema::table('server_join_tokens', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};
