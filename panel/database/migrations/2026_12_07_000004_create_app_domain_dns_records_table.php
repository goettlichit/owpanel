<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DNS records the panel set for a domain of a Docker app (E-228), like
 * site_dns_records (E-116): only these go with the domain, and only while
 * they still hold the value the panel set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_domain_dns_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('app_domain_id')->constrained()->cascadeOnDelete();
            $table->string('zone_id', 64);
            $table->string('zone_name', 253);
            $table->string('name', 253);
            $table->string('type', 8);
            $table->string('value', 64);
            $table->unsignedInteger('ttl');
            $table->timestamps();

            $table->unique(['app_domain_id', 'name', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_domain_dns_records');
    }
};
