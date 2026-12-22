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
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A number a client sends that is not finite once PHP reads it is refused at the door (422,
 * nothing stored), in every request field that StoredNumber reads back (OQ-06: a stored one is our
 * data malformed, a logged 500 on every read of the case): a node's x, y, width and height
 * (create, restore, change, bulk add, the positions batch), a drawing's points, size and thickness
 * (add, change, batch), the canvas state's zoom and pan (the canvas route, create and update of
 * the case) and the layout's options that a layout reads (padding, spacing; the others it ignores,
 * and stores nothing of). A client can send it in two forms:
 *  - as text ("1e999", "-1e999", a 400-digit string): Laravel's `numeric` rule takes it, and each
 *    of these fields is bounded (`between`, `min`/`max`; the bulk add, the positions batch and the
 *    drawing batch check |x| and |y| against their limit in the controller), which the text fails.
 *    That was so before OQ-06; this pins it.
 *  - as a JSON number (1e999, -1e999, a 400-digit integer; sent as the raw body, since
 *    json_encode() cannot write an infinity): json_decode reads it as INF or -INF, and core's
 *    RefuseNonFiniteNumbers, the last global middleware of every app, refuses the body before any
 *    route runs, naming the field's dotted path. Before it, 31 of these 37 field/route pairs
 *    answered 500 (the bounded rules hand "INF" to Brick's BigNumber::of(), whose exception the
 *    validator does not catch: REVIEW-OQA MEDIUM 1); the 6 x/y fields of the three batches were the
 *    controller's 422. Nothing was stored either way.
 */
class InvestigationNonFiniteWritesRefusedTest extends TestCase
{
    use RefreshDatabase;

    /** Where a case's value goes in its body; the JSON-number cases put the number's text there. */
    private const VALUE = '__non_finite__';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    private InvestigationNode $node;

    private InvestigationDrawing $drawing;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-nfw-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-nfw-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invnfwowner',
            'email' => 'invnfwowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update', 'create'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-nfw-case', 'title' => 'Case', 'case_number' => 'CASE-NFW-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->event = $this->event('Placed');
        $this->node = InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $this->event->record_id,
            'x' => 100, 'y' => 100, 'width' => 200, 'height' => 100, 'partition_id' => $this->partition->record_id,
        ]);
        $this->drawing = InvestigationDrawing::create([
            'investigation_id' => $this->investigation->record_id, 'partition_id' => $this->partition->record_id,
            'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#000000', 'size' => 2, 'z_index' => 0,
        ]);
    }

    /** @return array<string, list<mixed>> */
    public static function nonFinite(): array
    {
        return ['1e999' => ['1e999'], '-1e999' => ['-1e999'], '400 digits' => [str_repeat('9', 400)]];
    }

    #[Test]
    #[DataProvider('nonFinite')]
    public function a_non_finite_number_is_refused_in_every_field_the_stored_readers_take(string $value): void
    {
        $cases = $this->cases($value);

        $before = $this->snapshot();
        $answered = [];
        foreach ($cases as $label => [$method, $uri, $body]) {
            $status = $this->send($method, $uri, $body)->getStatusCode();
            if ($status !== 422) {
                $answered[$label] = $status;
            }
        }

        $this->assertCount(37, $cases);
        $this->assertSame([], $answered, 'answered something else than 422');
        $this->assertSame($before, $this->snapshot(), 'nothing stored');
    }

    /** The same numbers as JSON numbers: 1e999, -1e999 and a 400-digit integer, written into the raw body. */
    #[Test]
    #[DataProvider('nonFinite')]
    public function a_non_finite_json_number_is_refused_in_every_field_naming_it(string $number): void
    {
        $cases = $this->cases(self::VALUE);

        $before = $this->snapshot();
        $answered = [];
        foreach ($cases as $label => [$method, $uri, $body, $path]) {
            $json = str_replace('"'.self::VALUE.'"', $number, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $response = $this->sendRaw($method, $uri, $json);
            $errors = $response->json('errors');
            $named = is_array($errors) ? array_keys($errors) : [];
            if ($response->getStatusCode() !== 422 || $named !== [$path]) {
                $answered[$label] = $response->getStatusCode().' '.substr((string) $response->getContent(), 0, 120);
            }
        }

        $this->assertCount(37, $cases);
        $this->assertSame([], $answered, 'answered something else than a 422 naming the field');
        $this->assertSame($before, $this->snapshot(), 'nothing stored');
    }

    /**
     * Every field/route pair the stored readers take: label => [method, uri, body, the dotted path of
     * $value in the body].
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    private function cases(string $value): array
    {
        $base = "/api/investigations/{$this->investigation->record_id}";
        $other = $this->event('Other');
        $fresh = $this->event('Fresh');
        $node = $this->node->record_id;
        $drawing = $this->drawing->record_id;
        $point = fn (string $axis): array => [['x' => 1, 'y' => 1, $axis => $value]];
        $cases = [];
        foreach (['x', 'y', 'width', 'height'] as $field) {
            $cases["POST nodes {$field}"] = ['POST', "{$base}/nodes", ['entity_type' => 'event', 'entity_id' => $fresh->record_id, 'x' => 5, 'y' => 5, $field => $value], $field];
            $cases["PUT node {$field}"] = ['PUT', "{$base}/nodes/{$node}", [$field => $value], $field];
        }
        foreach (['x', 'y'] as $field) {
            $cases["POST nodes/bulk {$field}"] = ['POST', "{$base}/nodes/bulk", ['entities' => [['entity_type' => 'event', 'entity_id' => $other->record_id, 'x' => 5, 'y' => 5, $field => $value]]], "entities.0.{$field}"];
            $cases["PUT nodes/positions {$field}"] = ['PUT', "{$base}/nodes/positions", ['positions' => [['node_id' => $node, 'x' => 5, 'y' => 5, $field => $value]]], "positions.0.{$field}"];
            $cases["POST drawings points {$field}"] = ['POST', "{$base}/drawings", ['tool' => 'line', 'points' => $point($field)], "points.0.{$field}"];
            $cases["PUT drawing points {$field}"] = ['PUT', "{$base}/drawings/{$drawing}", ['points' => $point($field)], "points.0.{$field}"];
            $cases["PUT drawings/batch points {$field}"] = ['PUT', "{$base}/drawings/batch", ['drawings' => [['tool' => 'line', 'points' => $point($field)]]], "drawings.0.points.0.{$field}"];
        }
        foreach (['size', 'thickness'] as $field) {
            // finite points: the field under test is the only non-finite value of the body
            $cases["POST drawings {$field}"] = ['POST', "{$base}/drawings", ['tool' => 'line', 'points' => [['x' => 1, 'y' => 1]], $field => $value], $field];
            $cases["PUT drawing {$field}"] = ['PUT', "{$base}/drawings/{$drawing}", [$field => $value], $field];
        }
        foreach (['zoom', 'panX', 'panY'] as $field) {
            $cases["PUT canvas {$field}"] = ['PUT', "{$base}/canvas", [$field => $value], $field];
            $cases["POST investigations canvas_state {$field}"] = ['POST', '/api/investigations', ['title' => 'New', 'canvas_state' => [$field => $value]], "canvas_state.{$field}"];
            $cases["PUT investigation canvas_state {$field}"] = ['PUT', $base, ['canvas_state' => [$field => $value]], "canvas_state.{$field}"];
        }
        foreach (['padding', 'spacing'] as $field) {
            $cases["POST layout {$field}"] = ['POST', "{$base}/layout", ['layout_type' => 'grid', $field => $value], $field];
        }

        // a removed node, re-added through POST /nodes (the restore takes the same fields)
        $gone = InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $other->record_id,
            'x' => 1, 'y' => 1, 'partition_id' => $this->partition->record_id,
        ]);
        $gone->forceFill(['deleted' => true])->save();
        foreach (['x', 'y', 'width', 'height'] as $field) {
            $cases["POST nodes restore {$field}"] = ['POST', "{$base}/nodes", ['entity_type' => 'event', 'entity_id' => $other->record_id, 'x' => 5, 'y' => 5, $field => $value], $field];
        }

        return $cases;
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'nodes' => DB::table('investigation_nodes')->orderBy('record_id')->get()->map(fn ($r) => (array) $r)->all(),
            'drawings' => DB::table('investigation_drawings')->orderBy('record_id')->get()->map(fn ($r) => (array) $r)->all(),
            'investigations' => DB::table('investigations')->orderBy('record_id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $uri, array $body): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)->json($method, $uri, $body);
    }

    /** $json as the request's body, as it is (json() would encode the body itself) */
    private function sendRaw(string $method, string $uri, string $json): TestResponse
    {
        $this->authenticateAs($this->owner, $this->partition->record_id);
        $server = $this->transformHeadersToServerVars(['Content-Type' => 'application/json', 'Accept' => 'application/json']);

        return $this->call($method, $uri, [], [], [], $server, $json);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }
}
