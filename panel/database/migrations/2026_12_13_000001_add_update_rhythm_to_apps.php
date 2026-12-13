<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How often an app updates its images by itself (E-259): daily, at most
 * weekly or at most monthly, counted from its last update; null takes the
 * rhythm set for all projects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->string('update_rhythm', 10)->nullable()->after('update_mode');
            $table->timestamp('images_updated_at')->nullable()->after('update_rhythm');
        });
    }

    public function down(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->dropColumn(['update_rhythm', 'images_updated_at']);
        });
    }
};
