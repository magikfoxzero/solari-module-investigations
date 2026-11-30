<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\PartitionApp;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use Tests\TestCase;

/**
 * presence-investigation.canvas.{id} channel-auth must ask what REST asks
 * (routes/api.php: partition.app:investigations-meta-app + permission:investigations.read)
 * before the record-level canAccess(): a user who can't read investigations over REST must not
 * receive the canvas stream.
 */
class InvestigationChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    protected IdentityPartition $partition;

    protected IdentityUser $owner;

    protected IdentityUser $reader;

    protected IdentityUser $noPermission;

    protected Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.service_token' => 'svc-token']);

        $this->partition = IdentityPartition::create(['record_id' => 'inv-ca-p1', 'name' => 'P1', 'description' => 't']);

        $make = fn (string $id) => IdentityUser::create([
            'record_id' => $id,
            'partition_id' => $this->partition->record_id,
            'username' => $id,
            'email' => "{$id}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner = $make('inv-ca-owner');
        $this->reader = $make('inv-ca-reader');
        $this->noPermission = $make('inv-ca-noperm');

        $read = Permission::create([
            'record_id' => 'perm-investigations-read',
            'name' => 'investigations.read',
            'permission_type' => 'Read',
            'entity_type' => 'Investigation',
            'partition_id' => $this->partition->record_id,
            'plugin_id' => 'investigations-meta-app',
        ]);
        $this->owner->permissions()->attach($read->record_id);
        $this->reader->permissions()->attach($read->record_id);

        // A public investigation: canAccess('read') is true for everyone in the partition
        $this->investigation = Investigation::create([
            'record_id' => 'inv-ca-investigation',
            'title' => 'Canvas',
            'case_number' => 'CASE-CA-001',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => true,
        ]);
    }

    private function channelAuth(IdentityUser $user)
    {
        return $this->withToken('svc-token')->postJson('/api/investigations/channel-auth', [
            'user_id' => $user->record_id,
            'partition_id' => $this->partition->record_id,
            'channel_name' => 'investigation.canvas.'.$this->investigation->record_id,
            'resource_id' => $this->investigation->record_id,
        ]);
    }

    public function test_user_with_investigations_read_is_authorised(): void
    {
        $this->channelAuth($this->reader)->assertOk()->assertJsonPath('authorized', true);
    }

    public function test_user_without_investigations_read_is_refused_even_on_a_public_investigation(): void
    {
        $this->channelAuth($this->noPermission)->assertOk()->assertJsonPath('authorized', false);
    }

    public function test_refused_when_the_investigations_app_is_disabled_for_the_partition(): void
    {
        PartitionApp::create([
            'partition_id' => $this->partition->record_id,
            'plugin_id' => 'investigations-meta-app',
            'is_enabled' => false,
        ]);

        $this->channelAuth($this->reader)->assertOk()->assertJsonPath('authorized', false);
    }

    public function test_refused_for_non_admins_when_the_app_is_admin_only(): void
    {
        PartitionApp::create([
            'partition_id' => $this->partition->record_id,
            'plugin_id' => 'investigations-meta-app',
            'is_enabled' => true,
            'admin_only' => true,
        ]);

        $this->channelAuth($this->reader)->assertOk()->assertJsonPath('authorized', false);
    }
}
