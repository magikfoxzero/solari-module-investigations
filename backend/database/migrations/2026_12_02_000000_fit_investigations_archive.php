<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * investigations_archive holds investigations' rows (core ArchiveTablesFitTest; found by FIXUP-2,
 * fixed by INVEST, 2026-12-02). ArchiveService copies a row's columns as they are, and
 * investigations.created_by is nullable (an investigation whose creator was removed, or one created
 * without one) while the archive's was NOT NULL: archiving such an investigation failed (counted
 * failed on every run), and with it its nodes, connections and drawings stayed in the live tables.
 * The archive's created_by is now nullable, as the table's (string 36).
 *
 * Nothing is released, so nothing is kept for old archive rows. down() makes the column NOT NULL
 * again only while no archived row lacks a creator (the old schema cannot hold such a row).
 */
return new class extends Migration
{
    private const TABLE = 'investigations_archive';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->string('created_by', 36)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || DB::table(self::TABLE)->whereNull('created_by')->exists()) {
            return;
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->string('created_by', 36)->nullable(false)->change();
        });
    }
};
