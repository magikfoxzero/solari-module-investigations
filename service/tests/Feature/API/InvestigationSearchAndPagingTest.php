<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The case list (GET /api/investigations) and the search route (GET /api/investigations/search?q=):
 * 15 cases a page unless per_page asks, never more than 100, with the page's place in the list
 * (current_page, last_page, per_page, total). The search route finds its term anywhere in a title,
 * description or case number and nowhere else; % and _ in it are plain characters; a folder filter
 * it cannot read finds nothing. The list leaves the canvas out unless with_relations asks for it.
 */
class InvestigationSearchAndPagingTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-page-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-page-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invpageowner',
            'email' => 'invpageowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->owner->assignPermission(Permission::create([
            'record_id' => (string) Str::uuid(), 'name' => 'investigations.read', 'display_name' => 'Investigations read',
            'description' => 'investigations.read', 'permission_type' => 'action', 'entity_type' => 'investigations',
            'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
        ]));
    }

    #[Test]
    public function test_a_page_holds_fifteen_cases_unless_asked_and_never_more_than_one_hundred(): void
    {
        for ($i = 1; $i <= 101; $i++) {
            $this->case(sprintf('h%03d', $i), "Harbour case {$i}", 'Payments', sprintf('CASE-HB-%03d', $i));
        }

        foreach ([
            'list' => fn (array $query): TestResponse => $this->fetch('/api/investigations', $query),
            'search' => fn (array $query): TestResponse => $this->fetch('/api/investigations/search', ['q' => 'Harbour'] + $query),
        ] as $route => $get) {
            $first = $get([]);
            $first->assertOk();
            $this->assertCount(15, (array) $first->json('result.investigations'), $route);
            $this->assertSame(['current_page' => 1, 'last_page' => 7, 'per_page' => 15, 'total' => 101], $first->json('result.pagination'), $route);

            $most = $get(['per_page' => 101]);
            $most->assertOk();
            $this->assertCount(100, (array) $most->json('result.investigations'), $route);
            $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 100, 'total' => 101], $most->json('result.pagination'), $route);

            $last = $get(['per_page' => 100, 'page' => 2]);
            $last->assertOk();
            $this->assertCount(1, (array) $last->json('result.investigations'), $route);
            $this->assertSame(['current_page' => 2, 'last_page' => 2, 'per_page' => 100, 'total' => 101], $last->json('result.pagination'), $route);
        }
    }

    #[Test]
    public function test_the_search_route_finds_its_term_inside_a_description_or_case_number_and_nowhere_else(): void
    {
        $this->case('alpha', 'Alpha', 'seen near the lighthouse at dawn', 'CASE-A');
        $this->case('beta', 'Beta', 'quiet night', 'CASE-LH-77');
        $this->case('plain', 'Plain', 'nothing here', 'CASE-C');

        $this->assertSame(['alpha'], $this->found('lighthouse'), 'inside the description');
        $this->assertSame(['beta'], $this->found('LH'), 'inside the case number');
        $this->assertSame([], $this->found('_'), 'an underscore is no wildcard');
        $this->assertSame([], $this->found('%'), 'a percent sign is no wildcard');
        $this->assertSame([], $this->found('ledger'), 'no field has it');
    }

    /**
     * A backslash in the term is a plain character too. MySQL (the stack's database) takes \ as
     * LIKE's escape, so there the escaped term finds the one case that has a backslash; SQLite has
     * no default escape character, so there it finds nothing. Neither finds a case without one.
     */
    #[Test]
    public function test_a_backslash_in_the_search_is_a_plain_character(): void
    {
        $this->case('path', 'C:\\temp files', 'a path', 'CASE-P');
        $this->case('rate', 'Rate 50%', 'a rate', 'CASE-R');
        $this->case('plain', 'Plain', 'nothing here', 'CASE-C');

        $found = $this->found('\\');
        $this->assertSame([], array_values(array_diff($found, ['path'])));
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame(['path'], $found);
        }
    }

    #[Test]
    public function test_a_search_in_a_folder_the_caller_cannot_read_finds_nothing(): void
    {
        $this->case('alpha', 'Alpha', 'seen near the lighthouse at dawn', 'CASE-A');

        $this->assertSame(['alpha'], $this->found('lighthouse'));
        $response = $this->fetch('/api/investigations/search', ['q' => 'lighthouse', 'folder_id' => 'folder-missing']);
        $response->assertOk();
        $this->assertSame([], $response->json('result.investigations'));
        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0], $response->json('result.pagination'));
    }

    #[Test]
    public function test_the_list_leaves_the_canvas_out_unless_with_relations_asks_for_it(): void
    {
        $this->case('alpha', 'Alpha', 'Payments', 'CASE-A');

        $plain = $this->fetch('/api/investigations', []);
        $plain->assertOk();
        $row = (array) $plain->json('result.investigations.0');
        $this->assertSame('inv-page-alpha', $row['record_id'] ?? null);
        $this->assertArrayNotHasKey('nodes', $row);
        $this->assertArrayNotHasKey('connections', $row);

        $withCanvas = $this->fetch('/api/investigations', ['with_relations' => 1]);
        $withCanvas->assertOk();
        $row = (array) $withCanvas->json('result.investigations.0');
        $this->assertSame([[], []], [$row['nodes'] ?? null, $row['connections'] ?? null]);
    }

    private function case(string $id, string $title, string $description, string $number): void
    {
        Investigation::create([
            'record_id' => "inv-page-{$id}", 'title' => $title, 'description' => $description, 'case_number' => $number,
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    /** @return list<string> the cases the search route finds for $term, by id suffix, sorted */
    private function found(string $term): array
    {
        $response = $this->fetch('/api/investigations/search', ['q' => $term]);
        $response->assertOk();
        $ids = array_map(static fn (string $id): string => substr($id, strlen('inv-page-')), array_column((array) $response->json('result.investigations'), 'record_id'));
        sort($ids);

        return $ids;
    }

    /** @param array<string, mixed> $query */
    private function fetch(string $path, array $query): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->getJson($path.($query === [] ? '' : '?'.http_build_query($query)));
    }
}
