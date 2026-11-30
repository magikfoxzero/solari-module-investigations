<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A case number is unique in its partition, not across the instance. The global unique index let a
 * partition's case numbers block every other partition's (a case number another tenant uses could
 * not be created) and told any user which case numbers other tenants use: creating one that exists
 * elsewhere was the constraint violation, a 500, instead of a 201 (2026-11-30, core's
 * TenantIsolationPropertyTest). InvestigationsController validates the uniqueness per partition
 * (a 422); this index backs it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('investigations')) {
            return;
        }
        Schema::table('investigations', function (Blueprint $table) {
            $table->dropUnique('investigations_case_number_unique');
            $table->unique(['partition_id', 'case_number'], 'investigations_partition_case_number_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('investigations')) {
            return;
        }
        Schema::table('investigations', function (Blueprint $table) {
            $table->dropUnique('investigations_partition_case_number_unique');
            $table->unique('case_number', 'investigations_case_number_unique');
        });
    }
};
