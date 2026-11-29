<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moving a website to another server (milestone 5.1b, E-203). While
 * move_target_id is set, nothing else about the website may change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->foreignUlid('move_target_id')->nullable()->constrained('servers')->restrictOnDelete();
            // The server the website came from, once it answers on the target.
            $table->foreignUlid('move_source_id')->nullable()->constrained('servers')->restrictOnDelete();
            $table->string('move_state', 20)->nullable();
            // Batch of all tasks of one move: "move:<ulid>".
            $table->string('move_batch', 40)->nullable();
            // The task whose end starts the next step.
            $table->ulid('move_task_id')->nullable();
            $table->json('move_report')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('move_target_id');
            $table->dropConstrainedForeignId('move_source_id');
            $table->dropColumn(['move_state', 'move_batch', 'move_task_id', 'move_report']);
        });
    }
};
