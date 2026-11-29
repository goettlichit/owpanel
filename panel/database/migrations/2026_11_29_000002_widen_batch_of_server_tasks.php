<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A move marks its tasks with "move:<ulid>" (E-203), longer than the ULID
 * the column held so far.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_tasks', function (Blueprint $table) {
            $table->string('batch', 40)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('server_tasks', function (Blueprint $table) {
            $table->ulid('batch')->nullable()->change();
        });
    }
};
