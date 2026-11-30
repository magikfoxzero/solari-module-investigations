<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * Case numbers are unique per partition. The unique index was instance-wide, so a case number
 * another partition uses could not be created here, and trying told the caller it exists there:
 * the insert's violation answered 500 where a free number gave 201 (2026-11-30, core's
 * TenantIsolationPropertyTest). A duplicate within the partition is a 422 now, on create and on
 * update; another partition's numbers are no conflict.
 */
class InvestigationCaseNumberPartitionTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => 'icn-mine', 'name' => 'Mine', 'description' => 't']);
        IdentityPartition::create(['record_id' => 'icn-theirs', 'name' => 'Theirs', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'icn-user', 'partition_id' => 'icn-mine', 'username' => 'icnuser', 'email' => 'icn@example.com',
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
        DB::table('investigations')->insert([
            'record_id' => 'icn-their-case', 'title' => 'Theirs', 'case_number' => 'CASE-2026-001', 'status' => 'open',
            'partition_id' => 'icn-theirs', 'created_by' => 'icn-user', 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function api(): self
    {
        $this->flushHeaders();

        return $this->authenticateAs($this->user, 'icn-mine');
    }

    public function test_another_partitions_case_number_is_free_here_and_a_duplicate_here_is_a_422(): void
    {
        $this->api()->postJson('/api/investigations', ['title' => 'Mine', 'case_number' => 'CASE-2026-001'])->assertStatus(201);
        $this->api()->postJson('/api/investigations', ['title' => 'Mine again', 'case_number' => 'CASE-2026-001'])
            ->assertStatus(422);

        $this->api()->postJson('/api/investigations', ['title' => 'Other', 'case_number' => 'CASE-2026-002'])->assertStatus(201);
        $other = (string) DB::table('investigations')->where('case_number', 'CASE-2026-002')->value('record_id');
        $this->api()->putJson("/api/investigations/{$other}", ['case_number' => 'CASE-2026-001'])->assertStatus(422);
        $this->api()->putJson("/api/investigations/{$other}", ['case_number' => 'CASE-2026-002', 'title' => 'Renamed'])->assertOk();
    }
}
