<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The external system tried to create a customer whose number the panel
 * already has, with other data (E-266). Kept are the time and the names of
 * the fields that differ, never the values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('api_conflict_at')->nullable()->after('payment_notice_reference');
            $table->json('api_conflict_fields')->nullable()->after('api_conflict_at');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['api_conflict_at', 'api_conflict_fields']);
        });
    }
};
