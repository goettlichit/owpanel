<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment notice of a customer (E-263): only the external system sets it
 * through the API; the text is the panel's own. No amounts, no free text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('payment_notice_at')->nullable()->after('external_id');
            $table->date('payment_notice_since')->nullable()->after('payment_notice_at');
            $table->string('payment_notice_reference', 40)->nullable()->after('payment_notice_since');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['payment_notice_at', 'payment_notice_since', 'payment_notice_reference']);
        });
    }
};
