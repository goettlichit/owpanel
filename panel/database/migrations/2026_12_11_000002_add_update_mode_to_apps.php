<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the images of an app are updated (E-255): by hand, automatically
 * for new builds and fixes, or automatically for everything; and which
 * newer images an automatic update last tried, so a failed one is not
 * tried again every night.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->string('update_mode', 10)->default('manual')->after('images_checked_at');
            $table->string('auto_update_tried', 64)->nullable()->after('update_mode');
        });
    }

    public function down(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->dropColumn(['update_mode', 'auto_update_tried']);
        });
    }
};
