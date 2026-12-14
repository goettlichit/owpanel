<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One setting for checking and updating app images (E-260): the rhythm
 * of E-259 goes into the check interval, and a project updates by itself
 * or by hand, automatic meaning rebuilds and bug fixes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $settings = DB::table('settings')->whereIn('key', ['app_image_interval', 'app_update_rhythm'])->pluck('value', 'key');
        $hours = ['weekly' => 168, 'monthly' => 720][$settings['app_update_rhythm'] ?? ''] ?? 24;
        if ($hours > (int) ($settings['app_image_interval'] ?? 24)) {
            DB::table('settings')->updateOrInsert(['key' => 'app_image_interval'], ['value' => (string) $hours, 'updated_at' => now()]);
        }
        DB::table('settings')->where('key', 'app_update_rhythm')->delete();
        Cache::forget('owpanel.settings');
        DB::table('apps')->where('update_mode', 'all')->update(['update_mode' => 'safe']);

        Schema::table('apps', function (Blueprint $table) {
            $table->dropColumn(['update_rhythm', 'images_updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->string('update_rhythm', 10)->nullable()->after('update_mode');
            $table->timestamp('images_updated_at')->nullable()->after('update_rhythm');
        });
    }
};
