<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Remove server" (E-213): whether a removal runs or failed, whether it
 * deletes the backups, and why it failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('removal_state', 16)->nullable();
            $table->boolean('removal_backups')->default(false);
            $table->string('removal_error', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['removal_state', 'removal_backups', 'removal_error']);
        });
    }
};
