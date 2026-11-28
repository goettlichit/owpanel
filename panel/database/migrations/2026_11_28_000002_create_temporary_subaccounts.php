<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subaccounts the panel opens only for one task, e.g. to copy the backups
 * of a website (E-202), so it deletes them afterwards, also after a crash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('temporary_subaccounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->nullable()->constrained('server_tasks')->nullOnDelete();
            $table->unsignedBigInteger('box_id');
            $table->unsignedBigInteger('subaccount_id');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->index('removed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temporary_subaccounts');
    }
};
