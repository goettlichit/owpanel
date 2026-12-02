<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A move switched the website but left its databases at the old server in
 * the panel (E-203); they belong where their website is.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('databases')->join('sites', 'sites.id', '=', 'databases.site_id')
            ->whereColumn('databases.server_id', '!=', 'sites.server_id')
            ->get(['databases.id', 'sites.server_id']) as $row) {
            DB::table('databases')->where('id', $row->id)->update(['server_id' => $row->server_id]);
        }
    }

    public function down(): void {}
};
