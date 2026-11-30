<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More about a certificate on the page "Zertifikat" (E-207): issue date,
 * issuer, key, names and the renewal configuration, as site-certificates
 * read them; and the next run of certbot.timer on the server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->json('certificate')->nullable()->after('certificate_expires_at');
        });
        Schema::table('servers', function (Blueprint $table) {
            $table->timestamp('certificate_renewal_next')->nullable()->after('certificate_renewal');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('certificate');
        });
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('certificate_renewal_next');
        });
    }
};
