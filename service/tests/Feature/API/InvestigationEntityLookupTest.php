<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Controllers\InvestigationsController;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The case lookup core's relationship routes use (RelationshipControllerTrait::findEntity): a case
 * of a partition the caller is in, and nothing - not "forbidden" - for a case of another
 * partition, a missing one, or a request without a user.
 */
class InvestigationEntityLookupTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_the_relationship_lookup_finds_only_cases_of_the_callers_partitions(): void
    {
        $mine = IdentityPartition::create(['record_id' => 'partition-inv-find', 'name' => 'Mine', 'description' => 't']);
        $other = IdentityPartition::create(['record_id' => 'partition-inv-find-other', 'name' => 'Other', 'description' => 't']);
        $user = IdentityUser::create([
            'record_id' => 'user-inv-find', 'partition_id' => $mine->record_id, 'username' => 'invfind',
            'email' => 'invfind@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach($mine->record_id);
        $case = fn (IdentityPartition $p, string $id): Investigation => Investigation::create([
            'record_id' => $id, 'title' => 'Case', 'case_number' => 'CASE-'.strtoupper($id),
            'partition_id' => $p->record_id, 'created_by' => $user->record_id, 'is_public' => true,
        ]);
        $own = $case($mine, 'inv-find-own');
        $foreign = $case($other, 'inv-find-foreign');

        $find = function (string $id, ?IdentityUser $as): ?Investigation {
            $request = Request::create('/api/investigations/'.$id);
            if ($as !== null) {
                $request->attributes->set('authenticated_user', $as);
            }
            $this->app->instance('request', $request);

            return (new \ReflectionMethod(InvestigationsController::class, 'findEntity'))->invoke(app(InvestigationsController::class), $id);
        };

        $this->assertSame($own->record_id, $find($own->record_id, $user)?->record_id);
        $this->assertNull($find($foreign->record_id, $user), 'a case of a partition she is not in');
        $this->assertNull($find('inv-find-not-there', $user), 'missing');
        $this->assertNull($find($own->record_id, null), 'no user on the request');
    }
}
