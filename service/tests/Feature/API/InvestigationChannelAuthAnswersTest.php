<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use NewSolari\Core\Contracts\PartitionAppServiceContract;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What channel-auth answers the WebSocket service (InvestigationsController::channelAuth(),
 * canUseInvestigationsApp(), Investigation::canAccess(); MUT8-INV, 2026-12-08: mutation testing
 * found these answers unchecked):
 *
 * - an authorised user comes with their id and user name;
 * - a partition admin is authorised without investigations.read, as over REST; a system user is
 *   authorised whatever their home partition;
 * - an inactive user is refused, and so is everyone while the investigations module is disabled;
 * - a case is looked up in the partition named: one of another partition, or none, is refused, and
 *   so is a user who may not read the case;
 * - a request without its fields is a 422, and a failure while deciding is a refusal, not an error.
 */
class InvestigationChannelAuthAnswersTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'inv-caa-p1';

    private IdentityUser $reader;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.service_token' => 'svc-token']);
        IdentityPartition::create(['record_id' => self::P, 'name' => 'P1', 'description' => 't']);
        IdentityPartition::create(['record_id' => 'inv-caa-p2', 'name' => 'P2', 'description' => 't']);

        $read = Permission::create([
            'record_id' => 'perm-inv-caa-read', 'name' => 'investigations.read', 'permission_type' => 'Read',
            'entity_type' => 'Investigation', 'partition_id' => self::P, 'plugin_id' => 'investigations-meta-app',
        ]);
        $this->reader = $this->user('inv-caa-reader');
        $this->reader->permissions()->attach($read->record_id);

        $this->investigation = Investigation::create([
            'record_id' => 'inv-caa-investigation', 'title' => 'Canvas', 'case_number' => 'CASE-CAA-001',
            'partition_id' => self::P, 'created_by' => $this->reader->record_id, 'is_public' => true,
        ]);
    }

    private function user(string $id, string $partitionId = self::P, bool $active = true): IdentityUser
    {
        return IdentityUser::create([
            'record_id' => $id, 'partition_id' => $partitionId, 'username' => $id,
            'email' => "{$id}@example.com", 'password_hash' => 'password', 'is_active' => $active,
        ]);
    }

    /** @param array<string, string> $fields */
    private function channelAuth(array $fields)
    {
        return $this->withToken('svc-token')->postJson('/api/investigations/channel-auth', $fields);
    }

    private function askFor(IdentityUser $user)
    {
        return $this->channelAuth([
            'user_id' => $user->record_id, 'partition_id' => self::P,
            'channel_name' => 'investigation.canvas.'.$this->investigation->record_id,
            'resource_id' => $this->investigation->record_id,
        ]);
    }

    #[Test]
    public function test_an_authorised_user_comes_with_their_id_and_name(): void
    {
        $this->askFor($this->reader)->assertOk()->assertExactJson([
            'authorized' => true,
            'user_info' => ['id' => 'inv-caa-reader', 'name' => 'inv-caa-reader'],
        ]);
    }

    #[Test]
    public function test_a_partition_admin_and_a_system_user_are_authorised(): void
    {
        $this->askFor($this->partitionAdmin())->assertOk()->assertJsonPath('authorized', true);

        $root = $this->user('inv-caa-root', 'inv-caa-p2'); // home partition elsewhere
        $root->setSystemUser(true);
        $this->askFor($root)->assertOk()->assertJsonPath('authorized', true);
    }

    #[Test]
    public function test_an_inactive_user_is_refused(): void
    {
        $this->reader->forceFill(['is_active' => false])->save();

        $this->askFor($this->reader)->assertOk()->assertExactJson(['authorized' => false]);
    }

    /**
     * The case is looked up in the partition the service names: a case of another partition, or
     * none, is refused to a user who may use investigations in the partition named.
     */
    #[Test]
    public function test_a_case_that_is_not_in_the_partition_named_is_refused(): void
    {
        $this->askFor($this->reader)->assertOk()->assertJsonPath('authorized', true); // the reader, in P

        $elsewhere = Investigation::create([
            'record_id' => 'inv-caa-elsewhere', 'title' => 'Elsewhere', 'case_number' => 'CASE-CAA-002',
            'partition_id' => 'inv-caa-p2', 'created_by' => $this->reader->record_id, 'is_public' => true,
        ]);
        foreach ([$elsewhere->record_id, 'inv-caa-missing'] as $resourceId) {
            $this->channelAuth(['user_id' => $this->reader->record_id, 'partition_id' => self::P, 'resource_id' => $resourceId])
                ->assertOk()->assertExactJson(['authorized' => false]);
        }
    }

    /** A user who may use investigations but may not read this case (private, not hers) is refused. */
    #[Test]
    public function test_a_user_who_may_not_read_the_case_is_refused(): void
    {
        $owner = $this->user('inv-caa-owner');
        $this->investigation->forceFill(['created_by' => $owner->record_id, 'is_public' => false])->save();

        $this->askFor($this->reader)->assertOk()->assertExactJson(['authorized' => false]);
    }

    #[Test]
    public function test_everyone_is_refused_while_the_module_is_disabled(): void
    {
        $this->assertTrue(app()->bound(ModuleRegistry::class), 'the module registry is bound, as in the app');
        config(['modules.investigations.enabled' => false]);

        $this->askFor($this->reader)->assertOk()->assertExactJson(['authorized' => false]);
    }

    #[Test]
    public function test_a_request_without_its_fields_is_a_422(): void
    {
        $fields = ['user_id' => $this->reader->record_id, 'partition_id' => self::P, 'resource_id' => $this->investigation->record_id];
        foreach (array_keys($fields) as $missing) {
            $sent = $fields;
            unset($sent[$missing]);
            // core's handleValidationException(): the first message as the answer
            $this->channelAuth($sent)->assertStatus(422)->assertJsonPath('value', false)
                ->assertJsonPath('result', 'The '.str_replace('_', ' ', $missing).' field is required.');
        }
    }

    /**
     * A failure while deciding is a refusal, and it is logged with its cause: the refusal tells the
     * WebSocket service nothing, so the log is the only trace of it.
     */
    #[Test]
    public function test_a_failure_while_deciding_is_a_refusal(): void
    {
        $this->mock(PartitionAppServiceContract::class, function ($mock): void {
            $mock->shouldReceive('isEnabled')->andThrow(new \RuntimeException('partition apps unavailable'));
        });
        Log::spy();

        $this->askFor($this->reader)->assertOk()->assertExactJson(['authorized' => false]);

        Log::shouldHaveReceived('error')
            ->with('InvestigationsController channelAuth error', ['error' => 'partition apps unavailable'])
            ->once();
    }

    /**
     * A partition admin may open any case of the partition, also a private one of another member
     * that nobody shared (Investigation::canAccess(); the case of the other tests is public).
     */
    #[Test]
    public function test_a_partition_admin_is_authorised_for_a_private_case_of_another_member(): void
    {
        $this->investigation->update(['is_public' => false]);
        $admin = $this->partitionAdmin();

        $this->askFor($admin)->assertOk()->assertJsonPath('authorized', true);
        // the same case is refused to a member who is neither its owner nor an admin
        $member = $this->user('inv-caa-member');
        $member->permissions()->attach('perm-inv-caa-read');
        $this->askFor($member)->assertOk()->assertExactJson(['authorized' => false]);
    }

    private function partitionAdmin(): IdentityUser
    {
        $admin = $this->user('inv-caa-admin');
        $admins = Group::create(['record_id' => 'group-inv-caa-admins', 'name' => 'Partition Admins', 'partition_id' => self::P, 'is_active' => true]);
        $admins->assignPermission(Permission::create([
            'record_id' => 'perm-inv-caa-padmin', 'name' => 'partitions.admin', 'permission_type' => 'action', 'entity_type' => 'partitions',
        ])->record_id);
        $admins->addUser($admin->record_id);

        return $admin;
    }
}
