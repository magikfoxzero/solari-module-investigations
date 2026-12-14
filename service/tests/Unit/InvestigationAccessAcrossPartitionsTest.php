<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A case's own access rule (the canvas channel's): nobody from another partition opens it, not
 * even its creator and not when it is public; in its partition the creator and, for reading, a
 * public case let them in.
 */
class InvestigationAccessAcrossPartitionsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_a_user_of_another_partition_never_opens_the_case(): void
    {
        $home = IdentityPartition::create(['record_id' => 'inv-xp-home', 'name' => 'Home', 'description' => 't']);
        $away = IdentityPartition::create(['record_id' => 'inv-xp-away', 'name' => 'Away', 'description' => 't']);
        $user = fn (string $id, IdentityPartition $p): IdentityUser => IdentityUser::create([
            'record_id' => $id, 'partition_id' => $p->record_id, 'username' => str_replace('-', '', $id),
            'email' => "{$id}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
        $creator = $user('inv-xp-creator', $away); // created it, but works in another partition now
        $local = $user('inv-xp-local', $home);
        $case = Investigation::create([
            'record_id' => 'inv-xp-case', 'title' => 'Case', 'case_number' => 'CASE-XP-001',
            'partition_id' => $home->record_id, 'created_by' => $creator->record_id, 'is_public' => true,
        ]);

        foreach (['read', 'update'] as $action) {
            $this->assertFalse($case->canAccess($creator, $action), $action);
        }
        $this->assertTrue($case->canAccess($local, 'read'), 'public, same partition');
        $this->assertFalse($case->canAccess($local, 'update'), 'public is read only');

        $case->created_by = $local->record_id;
        $this->assertTrue($case->canAccess($local, 'update'), 'the creator, same partition');
    }
}
