<?php

namespace Tests\Unit\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Entity\Models\RecordShare;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use Tests\TestCase;

/**
 * Core's Shareable trait referenced App\Broadcasting\Events\ChannelAccessRevoked, a class that
 * exists only in the core app. In the investigations service, deleting (or unsharing) an
 * investigation that had shares threw "Class not found": the API returned 500, the investigation
 * was not deleted and the share stayed active.
 */
class SharedInvestigationDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_shared_investigation_succeeds_and_ends_the_share(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'sid-partition', 'name' => 'SID', 'description' => 'x']);
        $owner = IdentityUser::create([
            'record_id' => 'sid-owner', 'username' => 'sidowner', 'email' => 'sidowner@example.com',
            'password_hash' => 'password', 'partition_id' => $partition->record_id, 'is_active' => true,
        ]);
        $reader = IdentityUser::create([
            'record_id' => 'sid-reader', 'username' => 'sidreader', 'email' => 'sidreader@example.com',
            'password_hash' => 'password', 'partition_id' => $partition->record_id, 'is_active' => true,
        ]);
        $investigation = Investigation::create([
            'record_id' => 'sid-investigation', 'title' => 'Shared', 'case_number' => 'CASE-SID-001',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        RecordShare::create([
            'record_id' => 'sid-share',
            'shareable_type' => $investigation->getMorphClass(),
            'shareable_id' => $investigation->record_id,
            'shared_with_user_id' => $reader->record_id,
            'permission' => 'read',
            'shared_by' => $owner->record_id,
            'partition_id' => $partition->record_id,
            'created_by' => $owner->record_id,
        ]);
        $channelInfo = (new \ReflectionMethod($investigation, 'getBroadcastChannelInfo'))->invoke($investigation);
        $this->assertNotNull($channelInfo, 'precondition: investigations broadcast on a canvas channel');

        $investigation->delete();

        $this->assertTrue((bool) Investigation::withoutGlobalScopes()->find('sid-investigation')?->deleted ?? true);
        $this->assertSame(0, RecordShare::where('shareable_id', 'sid-investigation')->where('deleted', false)->count(), 'the share ends with the record');
    }
}
