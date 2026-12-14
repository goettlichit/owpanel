<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens for the panel's own API (E-261). Only the SHA-256 of a token is
 * stored, with its last four characters to tell tokens apart. The audit
 * log names the token that changed something.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 100);
            $table->char('token_hash', 64)->unique();
            $table->string('hint', 4);
            $table->json('abilities');
            $table->json('allowed_ips')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->ulid('api_token_id')->nullable()->after('customer_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['api_token_id']);
            $table->dropColumn('api_token_id');
        });
        Schema::dropIfExists('api_tokens');
    }
};
