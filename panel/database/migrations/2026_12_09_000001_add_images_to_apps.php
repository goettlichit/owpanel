<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether newer images wait in the registries for the services of an app
 * (E-237), from app-images, and when that was checked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->json('images')->nullable()->after('stopped_services');
            $table->timestamp('images_checked_at')->nullable()->after('images');
        });
    }

    public function down(): void
    {
        Schema::table('apps', function (Blueprint $table) {
            $table->dropColumn(['images', 'images_checked_at']);
        });
    }
};
