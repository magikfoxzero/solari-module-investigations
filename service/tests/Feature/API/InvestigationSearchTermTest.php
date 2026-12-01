<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Constants\ApiConstants;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GET /api/investigations/search reads its term with core's requiredSearchTermFrom() (owner's
 * answer 9: one rule for every module): a blank term is a 400 "Search term is required" - it read
 * searchTermFrom(), and a blank term matched LIKE '%%', so ?q= listed every investigation - "0" is
 * a term, and a term longer than SEARCH_TERM_MAX_LENGTH characters is a 422.
 */
class InvestigationSearchTermTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => 'partition-invsearch', 'name' => 'Investigation search']);
        $this->user = IdentityUser::create([
            'record_id' => 'user-invsearch', 'partition_id' => 'partition-invsearch', 'username' => 'invsearch',
            'email' => 'invsearch@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
        foreach (['inv-search-zero' => 'Room 101 break-in', 'inv-search-other' => 'Missing cat'] as $id => $title) {
            Investigation::create([
                'record_id' => $id, 'title' => $title, 'case_number' => strtoupper($id),
                'partition_id' => 'partition-invsearch', 'created_by' => 'user-invsearch',
            ]);
        }
    }

    private function search(string $query): \Illuminate\Testing\TestResponse
    {
        return $this->authenticateAs($this->user, 'partition-invsearch')->getJson('/api/investigations/search'.$query);
    }

    #[Test]
    public function test_a_blank_term_is_a_400_not_every_investigation(): void
    {
        foreach (['', '?q=', '?q=%20%20'] as $query) {
            $this->search($query)->assertStatus(400)->assertJsonPath('result', 'Search term is required');
        }
    }

    #[Test]
    public function test_zero_is_a_term_and_a_long_one_a_422(): void
    {
        $ids = array_column($this->search('?q=0')->assertOk()->json('result.investigations'), 'record_id');
        $this->assertSame(['inv-search-zero'], $ids);

        $this->search('?q='.str_repeat('a', ApiConstants::SEARCH_TERM_MAX_LENGTH + 1))->assertStatus(422);
    }
}
