<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration for INVESTIGATIONS module tables.
 * Auto-generated from schema dump.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::disableForeignKeyConstraints();

        if (!Schema::hasTable('investigation_connections')) {
            Schema::create('investigation_connections', function (Blueprint $table) {
                $table->string('record_id', 36)->primary();
                $table->string('investigation_id', 36);
                $table->string('from_node_id', 36);
                $table->string('to_node_id', 36);
                $table->string('from_side', 16)->default('right');
                $table->string('to_side', 16)->default('left');
                $table->enum('style', ['solid', 'dashed', 'dotted'])->default('solid');
                $table->enum('path_type', ['curved', 'straight', 'orthogonal'])->default('curved');
                $table->string('color', 7)->default('#6b7280');
                $table->decimal('thickness', 3, 1)->default(2.0);
                $table->enum('arrow_type', ['none', 'forward', 'backward', 'both'])->default('forward');
                $table->string('relationship_type', 64)->nullable();
                $table->string('relationship_label')->nullable();
                $table->enum('sentiment', ['neutral', 'positive', 'negative'])->default('neutral');
                $table->integer('weight')->default(5);
                $table->text('notes')->nullable();
                $table->string('partition_id', 36);
                $table->boolean('deleted')->default(false);
                $table->string('deleted_by', 36)->nullable();
                $table->timestamps();
                $table->index('investigation_id', 'investigation_connections_investigation_id_index');
                $table->index('from_node_id', 'investigation_connections_from_node_id_index');
                $table->index('to_node_id', 'investigation_connections_to_node_id_index');
                $table->index('partition_id', 'investigation_connections_partition_id_index');
                $table->index('relationship_type', 'investigation_connections_relationship_type_index');
                $table->index('deleted', 'investigation_connections_deleted_index');
                $table->foreign('from_node_id')->references('record_id')->on('investigation_nodes')->onDelete('cascade');
                $table->foreign('investigation_id')->references('record_id')->on('investigations')->onDelete('cascade');
                // Cross-module FK skipped: investigation_connections_partition_id_foreign -> identity_partitions.record_id
                $table->foreign('to_node_id')->references('record_id')->on('investigation_nodes')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('investigation_drawings')) {
            Schema::create('investigation_drawings', function (Blueprint $table) {
                $table->string('record_id', 36)->primary();
                $table->string('investigation_id', 36);
                $table->string('tool', 32)->default('pencil');
                $table->json('points');
                $table->string('color', 7)->default('#000000');
                $table->decimal('size', 5, 1)->default(2.0);
                $table->enum('line_style', ['solid', 'dashed', 'dotted'])->nullable();
                $table->decimal('thickness', 3, 1)->nullable();
                $table->enum('arrow_type', ['none', 'one-way', 'two-way'])->nullable();
                $table->string('text', 500)->nullable();
                $table->integer('z_index')->default(0);
                $table->string('partition_id', 36);
                $table->boolean('deleted')->default(false);
                $table->string('deleted_by', 36)->nullable();
                $table->timestamps();
                $table->index('investigation_id', 'investigation_drawings_investigation_id_index');
                $table->index('partition_id', 'investigation_drawings_partition_id_index');
                $table->index('deleted', 'investigation_drawings_deleted_index');
                $table->foreign('investigation_id')->references('record_id')->on('investigations')->onDelete('cascade');
                // Cross-module FK skipped: investigation_drawings_partition_id_foreign -> identity_partitions.record_id
            });
        }

        if (!Schema::hasTable('investigation_nodes')) {
            Schema::create('investigation_nodes', function (Blueprint $table) {
                $table->string('record_id', 36)->primary();
                $table->string('investigation_id', 36);
                $table->string('entity_type', 64);
                $table->string('entity_id', 36);
                $table->decimal('x', 10, 2)->default(0.00);
                $table->decimal('y', 10, 2)->default(0.00);
                $table->decimal('width', 10, 2)->default(200.00);
                $table->decimal('height', 10, 2)->default(100.00);
                $table->integer('z_index')->default(0);
                $table->json('style')->nullable();
                $table->string('label_override')->nullable();
                $table->text('notes')->nullable();
                $table->json('tags')->nullable();
                $table->boolean('is_pinned')->default(false);
                $table->boolean('is_collapsed')->default(false);
                $table->string('partition_id', 36);
                $table->boolean('deleted')->default(false);
                $table->string('deleted_by', 36)->nullable();
                $table->timestamps();
                $table->unique(['investigation_id', 'entity_type', 'entity_id'], 'inv_nodes_unique');
                $table->index('investigation_id', 'investigation_nodes_investigation_id_index');
                $table->index('partition_id', 'investigation_nodes_partition_id_index');
                $table->index(['entity_type', 'entity_id'], 'investigation_nodes_entity_type_entity_id_index');
                $table->index('deleted', 'investigation_nodes_deleted_index');
                $table->foreign('investigation_id')->references('record_id')->on('investigations');
                // Cross-module FK skipped: investigation_nodes_partition_id_foreign -> identity_partitions.record_id
            });
        }

        if (!Schema::hasTable('investigations')) {
            Schema::create('investigations', function (Blueprint $table) {
                $table->string('record_id', 36)->primary();
                $table->string('title');
                $table->string('case_number');
                $table->text('description')->nullable();
                $table->string('status')->default('open');
                $table->string('priority')->default('medium');
                $table->json('canvas_state')->nullable();
                $table->string('default_layout', 20)->default('freeform');
                $table->date('start_date')->nullable();
                $table->date('end_date')->nullable();
                $table->date('due_date')->nullable();
                $table->string('lead_investigator_id')->nullable();
                $table->string('lead_investigator_name')->nullable();
                $table->string('case_type')->nullable();
                $table->string('jurisdiction')->nullable();
                $table->string('location')->nullable();
                $table->string('agency')->nullable();
                $table->boolean('is_confidential')->default(false);
                $table->boolean('is_sensitive')->default(false);
                $table->string('access_level')->default('internal');
                $table->string('tags')->nullable();
                $table->string('related_cases')->nullable();
                $table->unsignedInteger('evidence_count')->default(0);
                $table->unsignedInteger('witness_count')->default(0);
                $table->unsignedInteger('suspect_count')->default(0);
                $table->unsignedInteger('victim_count')->default(0);
                $table->unsignedInteger('document_count')->default(0);
                $table->unsignedInteger('note_count')->default(0);
                $table->unsignedInteger('task_count')->default(0);
                $table->string('partition_id', 36);
                $table->string('created_by', 36)->nullable();
                $table->string('updated_by', 36)->nullable();
                $table->boolean('is_public')->default(false);
                $table->timestamp('deleted_at')->nullable();
                $table->string('deleted_by', 36)->nullable();
                $table->boolean('deleted')->default(false);
                $table->timestamps();
                $table->unique('case_number', 'investigations_case_number_unique');
                $table->index(['partition_id', 'case_number'], 'investigations_partition_id_case_number_index');
                $table->index(['partition_id', 'status'], 'investigations_partition_id_status_index');
                $table->index(['partition_id', 'priority'], 'investigations_partition_id_priority_index');
                $table->index(['partition_id', 'case_type'], 'investigations_partition_id_case_type_index');
                $table->index(['partition_id', 'jurisdiction'], 'investigations_partition_id_jurisdiction_index');
                $table->index(['partition_id', 'agency'], 'investigations_partition_id_agency_index');
                $table->index(['partition_id', 'is_confidential'], 'investigations_partition_id_is_confidential_index');
                $table->index(['partition_id', 'is_sensitive'], 'investigations_partition_id_is_sensitive_index');
                $table->index(['partition_id', 'access_level'], 'investigations_partition_id_access_level_index');
                $table->index('deleted_by', 'investigations_deleted_by_foreign');
                $table->index('deleted', 'investigations_deleted_index');
                $table->index('created_by', 'investigations_created_by_foreign');
                $table->index('updated_by', 'investigations_updated_by_foreign');
                $table->index('lead_investigator_id', 'investigations_lead_investigator_id_foreign');
                // Cross-module FK skipped: investigations_created_by_foreign -> identity_users.record_id
                // Cross-module FK skipped: investigations_deleted_by_foreign -> identity_users.record_id
                // Cross-module FK skipped: investigations_lead_investigator_id_foreign -> identity_users.record_id
                // Cross-module FK skipped: investigations_partition_id_foreign -> identity_partitions.record_id
                // Cross-module FK skipped: investigations_updated_by_foreign -> identity_users.record_id
            });
        }

        // Archive table
        if (!Schema::hasTable('investigation_connections_archive')) {
            Schema::create('investigation_connections_archive', function (Blueprint $table) {
                $table->bigIncrements('archive_id');
                $table->string('original_record_id', 36);
                $table->string('investigation_id', 36);
                $table->string('from_node_id', 36);
                $table->string('to_node_id', 36);
                $table->string('from_side', 16);
                $table->string('to_side', 16);
                $table->string('style');
                $table->string('path_type');
                $table->string('color', 7);
                $table->decimal('thickness', 3, 1)->default(2.0);
                $table->string('arrow_type');
                $table->string('relationship_type', 64)->nullable();
                $table->string('relationship_label')->nullable();
                $table->string('sentiment');
                $table->integer('weight')->default(5);
                $table->text('notes')->nullable();
                $table->string('partition_id', 36);
                $table->boolean('deleted')->default(false);
                $table->string('deleted_by', 36)->nullable();
                $table->timestamp('archived_at')->useCurrent();
                $table->string('archived_by', 64)->default('system-archive-daemon');
                $table->timestamps();
                $table->index(['partition_id', 'original_record_id'], 'idx_investigation_connections_archive_partition_record');
                $table->index('archived_at', 'idx_investigation_connections_archive_archived_at');
                $table->index('original_record_id', 'investigation_connections_archive_original_record_id_index');
            });
        }

        // Archive table
        if (!Schema::hasTable('investigation_drawings_archive')) {
            Schema::create('investigation_drawings_archive', function (Blueprint $table) {
                $table->bigIncrements('archive_id');
                $table->string('original_record_id', 36);
                $table->string('investigation_id', 36);
                $table->string('tool', 32);
                $table->json('points');
                $table->string('color', 7);
                $table->decimal('size', 5, 1)->default(2.0);
                $table->string('line_style')->nullable();
                $table->decimal('thickness', 3, 1)->nullable();
                $table->string('arrow_type')->nullable();
                $table->string('text', 500)->nullable();
                $table->integer('z_index')->default(0);
                $table->string('partition_id', 36);
                $table->boolean('deleted')->default(false);
                $table->string('deleted_by', 36)->nullable();
                $table->timestamp('archived_at')->useCurrent();
                $table->string('archived_by', 64)->default('system-archive-daemon');
                $table->timestamps();
                $table->index(['partition_id', 'original_record_id'], 'idx_investigation_drawings_archive_partition_record');
                $table->index('archived_at', 'idx_investigation_drawings_archive_archived_at');
                $table->index('original_record_id', 'investigation_drawings_archive_original_record_id_index');
            });
        }

        // Archive table
        if (!Schema::hasTable('investigation_nodes_archive')) {
            Schema::create('investigation_nodes_archive', function (Blueprint $table) {
                $table->bigIncrements('archive_id');
                $table->string('original_record_id', 36);
                $table->string('investigation_id', 36);
                $table->string('entity_type', 64);
                $table->string('entity_id', 36);
                $table->decimal('x', 10, 2)->default(0.00);
                $table->decimal('y', 10, 2)->default(0.00);
                $table->decimal('width', 10, 2)->default(200.00);
                $table->decimal('height', 10, 2)->default(100.00);
                $table->integer('z_index')->default(0);
                $table->json('style')->nullable();
                $table->string('label_override')->nullable();
                $table->text('notes')->nullable();
                $table->json('tags')->nullable();
                $table->boolean('is_pinned')->default(false);
                $table->boolean('is_collapsed')->default(false);
                $table->string('partition_id', 36);
                $table->boolean('deleted')->default(false);
                $table->string('deleted_by', 36)->nullable();
                $table->timestamp('archived_at')->useCurrent();
                $table->string('archived_by', 64)->default('system-archive-daemon');
                $table->timestamps();
                $table->index(['partition_id', 'original_record_id'], 'idx_investigation_nodes_archive_partition_record');
                $table->index('archived_at', 'idx_investigation_nodes_archive_archived_at');
                $table->index('original_record_id', 'investigation_nodes_archive_original_record_id_index');
            });
        }

        // Archive table
        if (!Schema::hasTable('investigations_archive')) {
            Schema::create('investigations_archive', function (Blueprint $table) {
                $table->bigIncrements('archive_id');
                $table->string('original_record_id', 36);
                $table->string('title');
                $table->string('case_number');
                $table->text('description')->nullable();
                $table->string('status');
                $table->string('priority');
                $table->json('canvas_state')->nullable();
                $table->string('default_layout', 20);
                $table->date('start_date')->nullable();
                $table->date('end_date')->nullable();
                $table->date('due_date')->nullable();
                $table->string('lead_investigator_id')->nullable();
                $table->string('lead_investigator_name')->nullable();
                $table->string('case_type')->nullable();
                $table->string('jurisdiction')->nullable();
                $table->string('location')->nullable();
                $table->string('agency')->nullable();
                $table->boolean('is_confidential')->default(false);
                $table->boolean('is_sensitive')->default(false);
                $table->string('access_level');
                $table->string('tags')->nullable();
                $table->string('related_cases')->nullable();
                $table->unsignedInteger('evidence_count')->default(0);
                $table->unsignedInteger('witness_count')->default(0);
                $table->unsignedInteger('suspect_count')->default(0);
                $table->unsignedInteger('victim_count')->default(0);
                $table->unsignedInteger('document_count')->default(0);
                $table->unsignedInteger('note_count')->default(0);
                $table->unsignedInteger('task_count')->default(0);
                $table->string('partition_id', 36);
                $table->string('created_by', 36);
                $table->string('updated_by', 36)->nullable();
                $table->boolean('is_public')->default(false);
                $table->timestamp('deleted_at')->nullable();
                $table->string('deleted_by', 36)->nullable();
                $table->boolean('deleted')->default(false);
                $table->timestamp('archived_at')->useCurrent();
                $table->string('archived_by', 64)->default('system-archive-daemon');
                $table->timestamps();
                $table->index(['partition_id', 'original_record_id'], 'idx_investigations_archive_partition_record');
                $table->index('archived_at', 'idx_investigations_archive_archived_at');
                $table->index('original_record_id', 'investigations_archive_original_record_id_index');
            });
        }

        Schema::enableForeignKeyConstraints();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('investigations_archive');
        Schema::dropIfExists('investigation_nodes_archive');
        Schema::dropIfExists('investigation_drawings_archive');
        Schema::dropIfExists('investigation_connections_archive');
        Schema::dropIfExists('investigations');
        Schema::dropIfExists('investigation_nodes');
        Schema::dropIfExists('investigation_drawings');
        Schema::dropIfExists('investigation_connections');
        Schema::enableForeignKeyConstraints();
    }
};
