<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An own IPv6 per website (E-206): on for a new installation (no setting),
 * off for one that already has websites, where the administrator switches
 * it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('settings')->where('key', 'site_ipv6')->exists() || ! DB::table('sites')->exists()) {
            return;
        }
        DB::table('settings')->insert([
            'key' => 'site_ipv6',
            'value' => '0',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['site_ipv6', 'site_ipv6_prefix', 'site_ipv6_active'])->delete();
    }
};
