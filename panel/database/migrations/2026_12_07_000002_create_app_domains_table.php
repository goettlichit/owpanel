<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Domains of Docker apps (E-227): each leads through the gateway and the
 * backend NGINX of the application server to one service and port of the
 * app, published on 127.0.0.1:<host_port>. The key at gateway and backend
 * is owa<host_port>.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_domains', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('domain', 253)->unique();
            $table->string('service', 63);
            $table->unsignedInteger('port');
            // 20000 to 29999, unique over all servers, so the key is unique too.
            $table->unsignedInteger('host_port')->unique();
            $table->unsignedInteger('body')->default(100);
            $table->unsignedInteger('timeout')->default(300);
            // pending, active, failed, removing (AppDomain::STATUS_*).
            $table->string('status', 16)->default('pending');
            $table->string('error', 64)->nullable();
            $table->boolean('want_tls')->default(true);
            $table->boolean('tls')->default(false);
            $table->timestamp('certificate_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_domains');
    }
};
