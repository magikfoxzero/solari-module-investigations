<?php

namespace Tests;

use NewSolari\Core\Testing\DispatchesActionsLikeWebos;
use NewSolari\Core\Testing\ForgetsGuards;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use DispatchesActionsLikeWebos;
    use ForgetsGuards;

    protected function authenticateAs(IdentityUser $user, ?string $partitionId = null)
    {
        $headers = [
            'x-api-key' => $user->username,
            'x-secret-key' => 'password',
            'X-Test-User-Id' => $user->record_id,
        ];

        if ($partitionId) {
            $headers['X-Partition-ID'] = $partitionId;
        }

        return $this->withHeaders($headers)
            ->withoutMiddleware('auth.api')
            ->withMiddleware(\NewSolari\Core\Security\TestAuthenticationMiddleware::class);
    }

    /** The rights a mind map's records need besides investigations.update: to create one of every kind. */
    protected function mayCreateRecords(IdentityUser $user): void
    {
        foreach (['people', 'places', 'entities', 'events', 'hypotheses', 'motives', 'inventory_objects', 'notes'] as $app) {
            $user->assignPermission(Permission::where('name', "{$app}.create")->where('partition_id', $user->partition_id)->first() ?? Permission::create([
                'name' => "{$app}.create", 'permission_type' => 'action', 'entity_type' => $app, 'partition_id' => $user->partition_id,
            ]));
        }
    }

    /** An event of $owner with this id: a node's text is written only by who may read its record (LEAK-MAP, 2026-12-24). */
    protected function ownEvent(string $id, IdentityUser $owner): string
    {
        DB::table('events')->insert([
            'record_id' => $id, 'partition_id' => $owner->partition_id, 'title' => $id, 'start_date' => '2026-12-24', 'end_date' => '2026-12-24',
            'is_public' => false, 'created_by' => $owner->record_id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
