<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Controllers\InvestigationsController;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The case list's filters: ?search finds its text anywhere in the title, description, case
 * number, status or priority, with % and _ as plain characters; ?status, ?priority and ?is_public
 * keep the cases with that value; the newest change comes first; the rows are Investigations.
 */
class InvestigationListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-filter-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-filter-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invfilterowner',
            'email' => 'invfilterowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->owner->assignPermission(Permission::create([
            'record_id' => (string) Str::uuid(), 'name' => 'investigations.read', 'display_name' => 'Investigations read',
            'description' => 'investigations.read', 'permission_type' => 'action', 'entity_type' => 'investigations',
            'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
        ]));

        $this->case('harbor', 'Harbor fraud', 'A ledger of payments', 'CASE-HX-001', 'open', 'high', false);
        $this->case('cat', 'Missing cat', 'Last seen on Elm', 'CASE-CT-002', 'closed', 'low', true);
        $this->case('literal', '100% sure_thing', 'Odd title', 'CASE-LT-003', 'open', 'medium', false);
    }

    private function case(string $id, string $title, string $description, string $number, string $status, string $priority, bool $public): void
    {
        Investigation::create([
            'record_id' => "inv-filter-{$id}", 'title' => $title, 'description' => $description, 'case_number' => $number,
            'status' => $status, 'priority' => $priority, 'is_public' => $public,
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id,
        ]);
    }

    /** @param array<string, string> $query @return list<string> the listed cases, by id suffix, sorted */
    private function listed(array $query): array
    {
        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->getJson('/api/investigations?'.http_build_query($query))
            ->assertOk();
        $ids = array_map(static fn (string $id): string => substr($id, strlen('inv-filter-')), array_column($response->json('result.investigations'), 'record_id'));
        sort($ids);

        return $ids;
    }

    #[Test]
    public function test_the_search_finds_its_text_anywhere_in_the_searched_fields_and_only_there(): void
    {
        $this->assertSame(['harbor'], $this->listed(['search' => 'arbor fr']), 'title');
        $this->assertSame(['harbor'], $this->listed(['search' => 'ledger of']), 'description');
        $this->assertSame(['harbor'], $this->listed(['search' => 'HX-0']), 'case number');
        $this->assertSame(['cat'], $this->listed(['search' => 'lose']), 'status');
        $this->assertSame(['harbor'], $this->listed(['search' => 'igh']), 'priority');
        $this->assertSame([], $this->listed(['search' => 'Elm street']), 'no field has it');
    }

    /**
     * Not wildcards: they match no case without them. (MySQL, the stack's database, takes \ as
     * LIKE's escape and finds the one case that has them; SQLite has no default escape character,
     * so there the escaped pattern finds nothing - never every case.)
     */
    #[Test]
    public function test_percent_and_underscore_in_the_search_are_not_wildcards(): void
    {
        foreach (['%', '_', 'Harbor%fraud', 'Missing_cat'] as $term) {
            $this->assertSame([], array_values(array_diff($this->listed(['search' => $term]), ['literal'])), $term);
        }
    }

    #[Test]
    public function test_the_status_priority_and_visibility_filters_keep_the_cases_with_that_value(): void
    {
        $this->assertSame(['cat'], $this->listed(['status' => 'closed']));
        $this->assertSame(['harbor', 'literal'], $this->listed(['status' => 'open']));
        $this->assertSame(['harbor'], $this->listed(['priority' => 'high']));
        $this->assertSame(['cat'], $this->listed(['is_public' => '1']));
        $this->assertSame(['harbor'], $this->listed(['status' => 'open', 'priority' => 'high']));
    }

    /**
     * The list and the search show the most recently updated case first
     * (InvestigationsPlugin::getInvestigationsQuery(); MUT8-INV, 2026-12-08: no test read the
     * order). The cases were created, and their ids sort, in another order.
     */
    #[Test]
    public function test_the_list_and_the_search_show_the_most_recently_updated_case_first(): void
    {
        foreach (['harbor' => 3, 'cat' => 2, 'literal' => 1] as $id => $daysAgo) {
            DB::table((new Investigation)->getTable())->where('record_id', "inv-filter-{$id}")
                ->update(['updated_at' => now()->subDays($daysAgo)->format('Y-m-d H:i:s')]);
        }
        $as = $this->authenticateAs($this->owner, $this->partition->record_id);
        $order = static fn ($response): array => array_column($response->assertOk()->json('result.investigations'), 'record_id');

        $this->assertSame(['inv-filter-literal', 'inv-filter-cat', 'inv-filter-harbor'], $order($as->getJson('/api/investigations')));
        $this->assertSame(['inv-filter-literal', 'inv-filter-cat', 'inv-filter-harbor'], $order($as->getJson('/api/investigations/search?q=CASE-')));
    }

    /**
     * The list's rows are Investigations, in the query's order; anything else is a programming
     * error named by its type, not a row (InvestigationsController::investigations(); MUT8-INV,
     * 2026-12-08: no test reached the refusal).
     */
    #[Test]
    public function test_the_lists_rows_are_investigations_and_anything_else_is_refused_by_its_type(): void
    {
        $rows = new \ReflectionMethod(InvestigationsController::class, 'investigations');
        $cases = Investigation::orderBy('record_id')->get()->all();
        $this->assertCount(3, $cases);
        $this->assertSame($cases, $rows->invoke(null, $cases));

        try {
            $rows->invoke(null, [$cases[0], new \stdClass]);
            $this->fail('a row that is not an Investigation was taken');
        } catch (\LogicException $e) {
            $this->assertSame('getInvestigationsQuery() returned a stdClass', $e->getMessage());
        }
    }
}
