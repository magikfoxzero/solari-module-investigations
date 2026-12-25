<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * POST /api/investigations/{id}/drawings: who may draw on a case, and what a drawing may hold. A drawing is
 * added by whoever may change the case, to that case and in its partition, whatever the request says; every
 * field is taken up to its limit and refused, by its name and with nothing stored, past it.
 */
class InvestigationDrawingAddRuleTest extends TestCase
{
    use RefreshDatabase;

    private const LINE = ['tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 2, 'y' => 2]]];

    /** @var array<string, IdentityUser> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => 'draw-p', 'name' => 'P', 'description' => 't']);
        IdentityPartition::create(['record_id' => 'draw-q', 'name' => 'Q', 'description' => 't']);
        $permission = [];
        foreach (['read', 'update'] as $action) {
            $permission[$action] = Permission::create([
                'record_id' => "draw-{$action}", 'name' => "investigations.{$action}", 'display_name' => $action, 'description' => $action,
                'permission_type' => 'action', 'entity_type' => 'investigations', 'partition_id' => 'draw-p', 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        foreach (['owner', 'editor', 'reader', 'stranger'] as $name) {
            $this->users[$name] = IdentityUser::create([
                'record_id' => "draw-{$name}", 'partition_id' => 'draw-p', 'username' => "draw{$name}", 'email' => "draw{$name}@example.com",
                'password_hash' => 'password', 'is_active' => true,
            ]);
            $this->users[$name]->assignPermission($permission['read']);
            $this->users[$name]->assignPermission($permission['update']);
        }
        foreach (['case', 'other', 'gone'] as $id) {
            Investigation::create([
                'record_id' => "draw-{$id}", 'title' => $id, 'case_number' => "CASE-DRAW-{$id}", 'partition_id' => 'draw-p',
                'created_by' => 'draw-owner', 'is_public' => false,
            ]);
        }
        Investigation::findOrFail('draw-case')->shareWith($this->users['editor'], $this->users['owner'], 'write');
        Investigation::findOrFail('draw-case')->shareWith($this->users['reader'], $this->users['owner'], 'read');
        DB::table('investigations')->where('record_id', 'draw-gone')->update(['deleted' => true]);
    }

    #[Test]
    public function test_whoever_may_change_the_case_draws_on_it_and_nobody_else(): void
    {
        $status = [];
        foreach (array_keys($this->users) as $name) {
            $status[$name] = $this->draw(self::LINE, $name);
        }
        $this->assertSame(['owner' => 201, 'editor' => 201, 'reader' => 403, 'stranger' => 403], $status);
        $this->assertSame([404, 404], [$this->draw(self::LINE, 'owner', 'draw-gone'), $this->draw(self::LINE, 'owner', 'draw-none')]);
        $this->assertSame(2, InvestigationDrawing::withoutGlobalScope('notDeleted')->count(), 'a refusal stores nothing');
    }

    #[Test]
    public function test_a_drawing_goes_to_the_case_of_the_address_and_its_partition_whatever_the_request_says(): void
    {
        $this->assertSame(201, $this->draw(self::LINE + ['investigation_id' => 'draw-other', 'partition_id' => 'draw-q', 'record_id' => 'mine', 'deleted' => true], 'editor'));

        $row = DB::table('investigation_drawings')->sole();
        $this->assertSame(['draw-case', 'draw-p', false], [$row->investigation_id, $row->partition_id, (bool) $row->deleted]);
        $this->assertNotSame('mine', $row->record_id);
    }

    #[Test]
    public function test_every_field_is_taken_up_to_its_limit_and_refused_past_it(): void
    {
        $point = ['x' => 1, 'y' => 1];
        /** @var array<string, array{0: list<mixed>, 1: list<mixed>}> $limits field => [taken, refused] */
        $limits = [
            'tool' => [InvestigationDrawing::VALID_TOOLS, [null, 'spray', 7]],
            'points' => [[[$point], array_fill(0, 10000, $point)], [null, [], 'line', array_fill(0, 10001, $point)]],
            'color' => [['#00aaFF'], ['red', '#00aaF', '#00aaFFF', '00aaFF1', '#00aaGG']],
            'size' => [[0.5, 50], [0.4, 50.1, 'thick']],
            'line_style' => [[null, 'solid', 'dashed', 'dotted'], ['wavy']],
            'thickness' => [[null, 0.5, 50], [0.4, 50.1, 'thick']],
            'arrow_type' => [[null, 'none', 'one-way', 'two-way'], ['three-way']],
            'text' => [[null, str_repeat('é', 500)], [str_repeat('e', 501), ['a']]],
            'z_index' => [[0, 10000], [-1, 10001, 1.5]],
        ];
        foreach ($limits as $field => [$taken, $refused]) {
            foreach ($taken as $value) {
                InvestigationDrawing::query()->delete();
                $this->assertSame(201, $this->draw([$field => $value] + self::LINE), $field.' '.$this->shown($value));
                if (is_string($value)) {
                    $this->assertSame($value, DB::table('investigation_drawings')->where('deleted', false)->value($field));
                } elseif (is_int($value) || is_float($value)) {
                    $this->assertEqualsWithDelta($value, DB::table('investigation_drawings')->where('deleted', false)->value($field), 0.0001);
                }
            }
            $stored = InvestigationDrawing::withoutGlobalScope('notDeleted')->count();
            foreach ($refused as $value) {
                $this->assertSame(422, $this->draw([$field => $value] + self::LINE), $field.' '.$this->shown($value));
                $this->assertSame([$field], array_keys((array) $this->answer->json('errors')), $this->shown($value));
            }
            $this->assertSame($stored, InvestigationDrawing::withoutGlobalScope('notDeleted')->count(), "{$field}: a refusal stores nothing");
        }
    }

    private \Illuminate\Testing\TestResponse $answer;

    /** @param array<string, mixed> $body */
    private function draw(array $body, string $as = 'owner', string $case = 'draw-case'): int
    {
        $this->answer = $this->authenticateAs($this->users[$as], 'draw-p')->postJson("/api/investigations/{$case}/drawings", $body);

        return $this->answer->status();
    }

    private function shown(mixed $value): string
    {
        return mb_substr((string) json_encode($value), 0, 40);
    }
}
