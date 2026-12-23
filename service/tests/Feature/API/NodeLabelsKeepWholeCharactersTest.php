<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node's display_label taken from its record's title (InvestigationNode::truncateLabel()) is cut in characters,
 * not in bytes: up to 50 characters the title as it is, longer its first 47 characters and '...'. It is in the
 * answer of adding the node (POST /{id}/nodes), of the investigation (GET /{id}) and of its graph (GET /{id}/graph).
 * Cut in bytes, a title whose 47th byte fell inside a multi-byte character gave a label that is not UTF-8:
 * json_encode failed and each of these answered 500, so one accented or emoji title made the whole investigation
 * unreadable; a title of 26-50 accented characters was cut although it fits.
 */
class NodeLabelsKeepWholeCharactersTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> a record's title, the node's expected label */
    public static function titles(): array
    {
        return [
            'a four-byte character across byte 47' => [str_repeat('a', 46).'🔎'.str_repeat('b', 10), str_repeat('a', 46).'🔎...'],
            '40 two-byte characters, 80 bytes' => [str_repeat('é', 40), str_repeat('é', 40)],
            '50 four-byte characters exactly' => [str_repeat('🔎', 50), str_repeat('🔎', 50)],
            '51 two-byte characters' => [str_repeat('ü', 51), str_repeat('ü', 47).'...'],
        ];
    }

    /** @return iterable<string, array{string, string}> a record's title, the node's expected label: a grapheme cluster is never split (OQ-11) */
    public static function clustersAcrossTheCut(): iterable
    {
        $clusters = ['a combining accent' => "e\u{301}", 'a flag' => "\u{1F1EB}\u{1F1F7}",
            'a ZWJ emoji' => "\u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467}", 'Hangul jamo' => "\u{1112}\u{1161}\u{11AB}"];
        foreach ($clusters as $name => $cluster) {
            for ($inside = 1; $inside < mb_strlen($cluster, 'UTF-8'); $inside++) {
                $before = str_repeat('a', 47 - $inside);
                yield "{$name}, {$inside} code points before the cut" => [$before.$cluster.str_repeat('b', 60), $before.'...'];
            }
        }
    }

    #[Test]
    #[DataProvider('titles')]
    #[DataProvider('clustersAcrossTheCut')]
    public function test_a_nodes_label_is_cut_in_whole_characters_in_every_answer(string $title, string $label): void
    {
        $partition = IdentityPartition::create(['record_id' => 'nlw-p1', 'name' => 'P1', 'description' => 't']);
        $owner = IdentityUser::create([
            'record_id' => 'nlw-owner', 'partition_id' => $partition->record_id, 'username' => 'nlwowner',
            'email' => 'nlwowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        Investigation::create([
            'record_id' => 'nlw-case', 'title' => 'Case', 'case_number' => 'CASE-NLW-001',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        $event = Event::create([
            'title' => $title, 'description' => null, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);

        $added = $this->authenticateAs($owner, $partition->record_id)
            ->postJson('/api/investigations/nlw-case/nodes', ['entity_type' => 'event', 'entity_id' => $event->record_id]);
        $added->assertStatus(201);
        $this->assertSame($label, $added->json('result.node.display_label'), 'the added node');

        $shown = $this->authenticateAs($owner, $partition->record_id)->getJson('/api/investigations/nlw-case');
        $shown->assertStatus(200);
        $this->assertSame($label, $shown->json('result.investigation.visible_nodes.0.display_label'), 'the investigation');

        $graph = $this->authenticateAs($owner, $partition->record_id)->getJson('/api/investigations/nlw-case/graph');
        $graph->assertStatus(200);
        $this->assertSame($label, $graph->json('result.nodes.0.display_label'), 'the graph');
    }
}
