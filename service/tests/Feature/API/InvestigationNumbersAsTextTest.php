<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A number the batch routes take as text ("numeric": a JSON string of digits) is the same number as
 * the JSON number with the same digits: both are read as a PHP float and stored as that float, so
 * the database rounds the same value either way. Sent on as text, MySQL's DECIMAL columns round the
 * exact decimal instead ("2.004999999999999999999" to 2.00, while the float 2.005 stores as 2.01),
 * so the same digits stored two values depending on their JSON type. SQLite stores a REAL either
 * way: on SQLite these tests pass for any of the two, they decide on MySQL (MUT-8, "MySQL-only
 * differences").
 * - bulk add (POST /{id}/nodes/bulk): x and y (DECIMAL(10,2));
 * - node positions (PUT /{id}/nodes/positions): x and y;
 * - drawings batch (PUT /{id}/drawings/batch): size (DECIMAL(5,1)) and thickness (DECIMAL(3,1)).
 */
class InvestigationNumbersAsTextTest extends TestCase
{
    use RefreshDatabase;

    /** The digits of each test: their float is the shortest decimal one digit up (2.005, 3.005, 2.05). */
    private const X = '2.004999999999999999999';

    private const Y = '3.004999999999999999999';

    private const SIZE = '2.04999999999999999999';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-num-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-num-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invnumowner',
            'email' => 'invnumowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-num-investigation', 'title' => 'Case', 'case_number' => 'CASE-NUM-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function a_bulk_added_nodes_position_as_text_is_stored_as_the_same_digits_as_a_number(): void
    {
        [$asText, $asNumber] = [$this->event('Text'), $this->event('Number')];

        $this->send('POST', 'nodes/bulk', ['entities' => [
            ['entity_type' => 'event', 'entity_id' => $asText->record_id, 'x' => self::X, 'y' => self::Y],
            ['entity_type' => 'event', 'entity_id' => $asNumber->record_id, 'x' => 'num:'.self::X, 'y' => 'num:'.self::Y],
        ]])->assertStatus(201);

        $this->assertSame($this->storedPosition($asNumber->record_id), $this->storedPosition($asText->record_id));
    }

    #[Test]
    public function a_moved_nodes_position_as_text_is_stored_as_the_same_digits_as_a_number(): void
    {
        [$asText, $asNumber] = [$this->node('Text'), $this->node('Number')];

        $this->send('PUT', 'nodes/positions', ['positions' => [
            ['node_id' => $asText->record_id, 'x' => self::X, 'y' => self::Y],
            ['node_id' => $asNumber->record_id, 'x' => 'num:'.self::X, 'y' => 'num:'.self::Y],
        ]])->assertStatus(200)->assertJsonPath('result.updated_count', 2);

        $this->assertSame($this->storedPosition($asNumber->entity_id), $this->storedPosition($asText->entity_id));
    }

    #[Test]
    public function a_drawings_size_and_thickness_as_text_are_stored_as_the_same_digits_as_a_number(): void
    {
        $this->send('PUT', 'drawings/batch', ['drawings' => [
            ['tool' => 'line', 'points' => [['x' => 1, 'y' => 1]], 'size' => self::SIZE, 'thickness' => self::SIZE],
            ['tool' => 'line', 'points' => [['x' => 2, 'y' => 2]], 'size' => 'num:'.self::SIZE, 'thickness' => 'num:'.self::SIZE],
        ]])->assertStatus(200)->assertJsonPath('result.created', 2);

        $stored = [];
        foreach (DB::table('investigation_drawings')->where('investigation_id', $this->investigation->record_id)->get() as $row) {
            $points = json_decode((string) $row->points, true);
            $stored[(string) ($points[0]['x'] ?? 'no x')] = [$row->size, $row->thickness];
        }
        ksort($stored);
        $this->assertSame(['1', '2'], array_map('strval', array_keys($stored)));
        $this->assertSame($stored['2'], $stored['1']);
    }

    /** @return array{mixed, mixed} the node's x and y as the columns hold them, by its record's id */
    private function storedPosition(string $entityId): array
    {
        $row = DB::table('investigation_nodes')->where('entity_id', $entityId)->first();
        $this->assertNotNull($row, "a node for {$entityId}");

        return [$row->x, $row->y];
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function node(string $title): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $this->event($title)->record_id,
            'x' => 100, 'y' => 100, 'partition_id' => $this->partition->record_id,
        ]);
    }

    /**
     * The payload as JSON, where a string "num:<digits>" becomes the JSON number <digits> (json_encode
     * of a PHP float would send its shortest form, not these digits).
     *
     * @param array<string, mixed> $payload
     */
    private function send(string $method, string $path, array $payload): TestResponse
    {
        $json = (string) preg_replace('/"num:([-0-9.eE]+)"/', '$1', (string) json_encode($payload));
        $this->assertMatchesRegularExpression('/:\d\.\d{20,}[,}]/', $json, 'a JSON number with all its digits');
        $this->authenticateAs($this->owner, $this->partition->record_id);

        return $this->call($method, "/api/investigations/{$this->investigation->record_id}/{$path}", [], [], [],
            $this->transformHeadersToServerVars(['CONTENT_TYPE' => 'application/json', 'Accept' => 'application/json', 'CONTENT_LENGTH' => strlen($json)]),
            $json);
    }
}
