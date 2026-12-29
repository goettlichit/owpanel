<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How the last backup of each website ended (E-270). Kept at the website,
 * because tasks are deleted after 90 days. Filled from the tasks that are
 * still there, by the rules of Site::backupFinished().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->timestamp('backup_succeeded_at')->nullable()->after('backup_enabled');
            // Set while the last scheduled backup failed; a successful one clears it.
            $table->timestamp('backup_failed_at')->nullable()->after('backup_succeeded_at');
        });

        $last = fn (string $status) => DB::table('server_tasks')->where('script', 'site-backup')->where('status', $status)
            ->whereNotNull('site_id')->whereNotNull('finished_at');
        $succeeded = $last('succeeded')->groupBy('site_id')->selectRaw('site_id, max(finished_at) as at')->pluck('at', 'site_id');
        // Not those by hand, and not a step of a move.
        $failed = $last('failed')->where('arguments', 'not like', '%--manual%')
            ->where(fn ($query) => $query->whereNull('batch')->orWhere('batch', 'not like', 'move:%'))
            ->groupBy('site_id')->selectRaw('site_id, max(finished_at) as at')->pluck('at', 'site_id');

        foreach ($succeeded->keys()->merge($failed->keys())->unique() as $site) {
            $ok = $succeeded[$site] ?? null;
            $bad = $failed[$site] ?? null;
            DB::table('sites')->where('id', $site)->update([
                'backup_succeeded_at' => $ok,
                'backup_failed_at' => $bad !== null && ($ok === null || $bad > $ok) ? $bad : null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['backup_succeeded_at', 'backup_failed_at']);
        });
    }
};
