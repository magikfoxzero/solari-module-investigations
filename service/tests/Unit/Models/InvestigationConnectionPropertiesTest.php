<?php

namespace Tests\Unit\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a connection tells about itself: the two nodes it joins (its deletion ends, which core's
 * DeletionLedger uses to restore it only with both), a generated record_id as text, the
 * confidence of a weight (1-3 low, 4-6 medium, 7+ high; none: 5, medium), and the visual and
 * relationship properties the graph answer carries, with their defaults only where nothing is set.
 */
class InvestigationConnectionPropertiesTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $attributes */
    private static function connection(array $attributes): InvestigationConnection
    {
        return (new InvestigationConnection)->forceFill($attributes);
    }

    #[Test]
    public function test_a_stored_connection_names_its_two_nodes_and_has_a_text_id(): void
    {
        IdentityPartition::create(['record_id' => 'conn-props-p1', 'name' => 'P1', 'description' => 't']);
        IdentityUser::create([
            'record_id' => 'conn-props-user', 'username' => 'connprops', 'email' => 'connprops@example.com',
            'password_hash' => 'password', 'partition_id' => 'conn-props-p1', 'is_active' => true,
        ]);
        $case = Investigation::create([
            'record_id' => 'conn-props-case', 'title' => 'Case', 'case_number' => 'CASE-PROPS',
            'partition_id' => 'conn-props-p1', 'created_by' => 'conn-props-user', 'is_public' => true,
        ]);
        [$from, $to] = array_map(static fn (string $id): InvestigationNode => InvestigationNode::create([
            'investigation_id' => $case->record_id, 'entity_type' => 'person', 'entity_id' => $id, 'partition_id' => 'conn-props-p1',
        ]), ['person-from', 'person-to']);

        $connection = InvestigationConnection::create([
            'investigation_id' => $case->record_id, 'from_node_id' => $from->record_id, 'to_node_id' => $to->record_id,
            'partition_id' => 'conn-props-p1',
        ]);

        $this->assertIsString($connection->record_id);
        $this->assertSame(36, strlen($connection->record_id));
        $this->assertSame([['investigation_nodes', $from->record_id], ['investigation_nodes', $to->record_id]], $connection->deletionEnds());
        $this->assertSame([['investigation_nodes', null], ['investigation_nodes', null]], self::connection([])->deletionEnds());
    }

    #[Test]
    public function test_the_confidence_of_a_weight(): void
    {
        foreach ([1 => 'low', 3 => 'low', 4 => 'medium', 6 => 'medium', 7 => 'high', 10 => 'high'] as $weight => $level) {
            $this->assertSame($level, self::connection(['weight' => $weight])->confidence_level, "weight {$weight}");
        }
        $this->assertSame('medium', self::connection([])->confidence_level, 'no weight');
    }

    #[Test]
    public function test_the_visual_and_relationship_properties_keep_what_is_set(): void
    {
        $set = self::connection([
            'style' => InvestigationConnection::STYLE_DASHED, 'path_type' => InvestigationConnection::PATH_STRAIGHT,
            'color' => '#ef4444', 'thickness' => 2.5, 'arrow_type' => InvestigationConnection::ARROW_BOTH,
            'from_side' => InvestigationConnection::ANCHOR_TOP, 'to_side' => InvestigationConnection::ANCHOR_BOTTOM,
        ])->visual_properties;
        $this->assertSame([InvestigationConnection::STYLE_DASHED, InvestigationConnection::PATH_STRAIGHT, '#ef4444', 2.5, InvestigationConnection::ARROW_BOTH],
            [$set['style'], $set['pathType'], $set['color'], $set['thickness'], $set['arrowType']]);

        $defaults = self::connection([])->visual_properties;
        $this->assertSame([InvestigationConnection::STYLE_SOLID, InvestigationConnection::PATH_CURVED, '#6b7280', 2.0, InvestigationConnection::ARROW_FORWARD],
            [$defaults['style'], $defaults['pathType'], $defaults['color'], $defaults['thickness'], $defaults['arrowType']]);

        $this->assertSame(5, self::connection([])->relationship_properties['weight']);
        $this->assertSame(8, self::connection(['weight' => 8])->relationship_properties['weight']);
    }
}
