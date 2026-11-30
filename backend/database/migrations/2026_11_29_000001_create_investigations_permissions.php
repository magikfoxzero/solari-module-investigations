<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The investigations.* permissions, and the groups that hold them.
 *
 * /api/investigations checks permission:investigations.read/create/update/delete/export (and
 * InvestigationsController / InvestigationAIController check them again), but no install had
 * those rows: extracting the module from the monolith (22f43d75e, 2026-04-04) deleted core's
 * InvestigationsPermissionSeeder and nothing replaced it. Only system users and partition admins,
 * who skip the check, could use investigations; every other member got 403, records shared with
 * them included.
 *
 * Permissions are system-wide rows (partition_id NULL, like every other module's), granted per
 * partition through its groups. A group gets investigations.<action> when it holds
 * notes.<action>, i.e. the access it already has to notes: a seeded "Users" group (notes.read)
 * reads investigations, the "Users" group of a partition created through the API (notes.read,
 * .create, .update, .delete, .export) also writes them, "Partition Admins" get all six.
 *
 * Fresh installs: core's InvestigationsPermissionSeeder (AllPermissionsSeeder) creates the same
 * rows and IdentitySystemSeeder grants them; a partition created later gets them from
 * PartitionController's defaults.
 *
 * Idempotent: an existing row or grant is left as it is, and a permission an administrator
 * deleted (deleted = 1) is not re-created. down() removes nothing: the rows may predate this
 * migration (installs seeded before the extraction have them).
 */
return new class extends Migration
{
    private const PREFIX = 'investigations';

    /** What InvestigationsPlugin declares, described as core's seeder described it. */
    private const PERMISSIONS = [
        'create' => 'Create new investigation records',
        'read' => 'Read investigation records',
        'update' => 'Update investigation records',
        'delete' => 'Delete investigation records',
        'manage' => 'Manage all aspects of investigation records in the partition',
        'export' => 'Export investigation data',
    ];

    private const ENTITY_TYPE = 'investigations';

    private const PLUGIN_ID = 'investigations-meta-app';

    /** A group holding MIRROR.<action> gets PREFIX.<action>. */
    private const MIRROR = 'notes';

    public function up(): void
    {
        foreach (['permissions', 'groups', 'group_permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                return; // no identity tables, nothing to create or grant
            }
        }

        $now = now();
        foreach (self::PERMISSIONS as $action => $description) {
            $name = self::PREFIX.'.'.$action;
            $existing = DB::table('permissions')
                ->where('name', $name)
                ->whereNull('partition_id')
                ->orderBy('deleted') // a live row before a deleted one
                ->first(['record_id', 'deleted']);
            if ($existing && $existing->deleted) {
                continue;
            }

            $permissionId = $existing->record_id ?? null;
            if ($permissionId === null) {
                $permissionId = (string) Str::uuid();
                DB::table('permissions')->insert([
                    'record_id' => $permissionId,
                    'name' => $name,
                    'description' => $description,
                    'permission_type' => 'plugin',
                    'entity_type' => self::ENTITY_TYPE,
                    'plugin_id' => self::PLUGIN_ID,
                    'partition_id' => null,
                    'deleted' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $groupIds = DB::table('group_permissions')
                ->join('permissions', 'permissions.record_id', '=', 'group_permissions.permission_id')
                ->join('groups', 'groups.record_id', '=', 'group_permissions.group_id')
                ->where('permissions.name', self::MIRROR.'.'.$action)
                ->where('permissions.deleted', false)
                ->where('groups.deleted', false)
                ->whereNotExists(function ($query) use ($permissionId) {
                    $query->from('group_permissions as held')
                        ->whereColumn('held.group_id', 'group_permissions.group_id')
                        ->where('held.permission_id', $permissionId);
                })
                ->distinct()
                ->pluck('group_permissions.group_id');

            foreach ($groupIds->chunk(500) as $chunk) {
                DB::table('group_permissions')->insert($chunk->map(fn ($groupId) => [
                    'group_id' => $groupId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: see the class comment.
    }
};
