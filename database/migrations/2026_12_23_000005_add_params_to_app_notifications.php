<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications are now stored as English templates with their values
 * (e.g. ":group is over budget" + {group: groceries_daily}) so each family
 * member reads them in their own language. Older rows have no params and
 * are shown as they were saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->json('params')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('app_notifications', function (Blueprint $table) {
            $table->dropColumn('params');
        });
    }
};
