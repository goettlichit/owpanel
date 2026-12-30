<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the webhooks last knew about certificate and storage (E-269), so
 * each state is reported once. Null means nothing to report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // "expiring" or "expired"
            $table->string('webhook_certificate', 20)->nullable();
        });
        Schema::table('customers', function (Blueprint $table) {
            // 80 or 100
            $table->unsignedTinyInteger('webhook_storage')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('webhook_certificate'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('webhook_storage'));
    }
};
