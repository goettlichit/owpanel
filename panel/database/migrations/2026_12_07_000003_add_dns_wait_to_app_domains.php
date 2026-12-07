<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A domain of a Docker app waits for its DNS records before the gateway
 * asks Let's Encrypt (E-227): since when, and what DNS said last.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_domains', function (Blueprint $table) {
            $table->timestamp('dns_wait_since')->nullable();
            $table->json('dns_state')->nullable();
            $table->timestamp('dns_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_domains', function (Blueprint $table) {
            $table->dropColumn(['dns_wait_since', 'dns_state', 'dns_checked_at']);
        });
    }
};
