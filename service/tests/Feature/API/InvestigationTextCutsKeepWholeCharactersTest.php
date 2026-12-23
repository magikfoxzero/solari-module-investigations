<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Texts cut to a limit (D-TEXT, batch E, 2026-12-22): a connection's label from an AI mind map (64, the column), a
 * drawing's text in a batch (500), and a suggestion's type and label (50 and 100, accept-connection's own limits) are
 * cut between whole characters (GraphemeText::cut). Each text has a family emoji of five code points across the
 * limit: mb_substr() kept its first code point, a person who was not the family.
 */
class InvestigationTextCutsKeepWholeCharactersTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'inv-tc-p';

    /** a man, a woman and a girl joined by ZWJ: one character of five code points */
    private const FAMILY = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

    private IdentityUser $system;

    private Investigation $case;

    /** @var list<array<string, mixed>> */
    private array $suggestions = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'P', 'description' => 't']);
        $this->system = IdentityUser::create([
            'record_id' => 'inv-tc-system', 'partition_id' => self::PARTITION, 'username' => 'invtcsystem',
            'email' => 'invtcsystem@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->system->setSystemUser(true);
        $this->case = Investigation::create([
            'record_id' => 'inv-tc-case', 'title' => 'Case', 'case_number' => 'CASE-TC-001',
            'partition_id' => self::PARTITION, 'created_by' => $this->system->record_id, 'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('detectSemanticDuplicates')->andReturn(['duplicates' => []]);
        $ai->shouldReceive('suggestMissingConnections')->andReturnUsing(fn (): array => ['suggestions' => $this->suggestions]);
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    #[Test]
    public function test_a_mind_maps_connection_label_is_cut_to_the_column_between_whole_characters(): void
    {
        $label = str_repeat('a', 63).self::FAMILY.'tail';
        $nodes = [['id' => 'n0', 'content' => 'One', 'type' => 'note'], ['id' => 'n1', 'content' => 'Two', 'type' => 'note']];

        $this->api('post', '/ai/apply-mindmap', ['nodes' => $nodes, 'connections' => [['fromId' => 'n0', 'toId' => 'n1', 'label' => $label]]])
            ->assertOk()->assertJsonPath('result.connectionsCreated', 1);

        $this->assertSame([str_repeat('a', 63)], DB::table('investigation_connections')->pluck('relationship_type')->all());
    }

    #[Test]
    public function test_a_drawings_text_in_a_batch_is_cut_at_500_characters_between_whole_characters(): void
    {
        $text = str_repeat('a', 499).self::FAMILY.'tail';
        $drawing = ['tool' => 'pencil', 'points' => [['x' => 0, 'y' => 0], ['x' => 10, 'y' => 10]], 'text' => $text];

        $this->api('put', '/drawings/batch', ['drawings' => [$drawing]])->assertOk();

        $this->assertSame([str_repeat('a', 499)], DB::table('investigation_drawings')->pluck('text')->all());
    }

    #[Test]
    public function test_a_suggestions_type_and_label_are_cut_between_whole_characters(): void
    {
        $from = $this->node('Ferry');
        $to = $this->node('Harbour');
        $this->suggestions = [[
            'fromId' => $from->record_id, 'toId' => $to->record_id, 'confidence' => 0.9, 'reason' => 'r',
            'type' => str_repeat('t', 49).self::FAMILY.'tail', 'label' => str_repeat('l', 99).self::FAMILY.'tail',
        ]];

        $answer = $this->api('post', '/ai/analyze-suggestions')->assertOk();

        $suggested = (array) $answer->json('result.suggestions');
        $this->assertCount(1, $suggested, $answer->getContent() ?: '');
        $this->assertSame(str_repeat('t', 49), $suggested[0]['relationshipType']);
        $this->assertSame(str_repeat('l', 99), $suggested[0]['relationshipLabel']);
    }

    /** @param  array<string, mixed>  $data */
    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->authenticateAs($this->system, self::PARTITION)
            ->json($method, "/api/investigations/{$this->case->record_id}{$path}", $data);
    }

    private function node(string $title): InvestigationNode
    {
        $event = Event::create([
            'title' => $title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => self::PARTITION, 'created_by' => $this->system->record_id, 'is_public' => false,
        ]);

        return InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => 0, 'y' => 0, 'partition_id' => self::PARTITION,
        ]);
    }
}
