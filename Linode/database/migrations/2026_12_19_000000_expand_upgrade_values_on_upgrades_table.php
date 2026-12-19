<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Option-upgrade snapshots carry the whole configurable-option selection as
 * JSON. Four Linode options (Backups, Private IPv4, Region and the OS) already
 * exceed the original 255-character columns, so the insert failed before the
 * pending upgrade could be created.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('upgrades')) {
            return;
        }

        Schema::table('upgrades', function (Blueprint $table) {
            if (Schema::hasColumn('upgrades', 'original_value')) {
                $table->text('original_value')->nullable()->change();
            }
            if (Schema::hasColumn('upgrades', 'new_value')) {
                $table->text('new_value')->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('upgrades')) {
            return;
        }

        Schema::table('upgrades', function (Blueprint $table) {
            if (Schema::hasColumn('upgrades', 'original_value')) {
                $table->string('original_value')->nullable()->change();
            }
            if (Schema::hasColumn('upgrades', 'new_value')) {
                $table->string('new_value')->nullable()->change();
            }
        });
    }
};
