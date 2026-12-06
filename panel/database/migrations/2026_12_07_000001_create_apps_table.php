<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Docker apps on application servers (E-222): a Compose project per app.
 * The variables are kept encrypted (cast "encrypted"); the panel sends them
 * to the server on stdin only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apps', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained()->restrictOnDelete();
            $table->string('name', 32)->unique();
            $table->longText('compose');
            $table->longText('env')->nullable();
            // deploying, running, stopped, failed, removing (App::STATUSES).
            $table->string('status', 16)->default('deploying');
            $table->string('error', 64)->nullable();
            // As app-status and the app scripts report them.
            $table->json('services')->nullable();
            $table->timestamp('checked_at')->nullable();
            // Stop the app for its backup (E-223), used from the backups on.
            $table->boolean('backup_stop')->default(true);
            $table->timestamps();
        });

        Schema::table('server_tasks', function (Blueprint $table) {
            $table->foreignUlid('app_id')->nullable()->after('database_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('server_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('app_id');
        });
        Schema::dropIfExists('apps');
    }
};
