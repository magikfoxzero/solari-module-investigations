<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public accessors and relations of the investigation models are part of their interface: each
 * is called here directly, from outside the model, and its result checked. A method that became
 * protected would route the call through Model::__call and throw (MUT8-PVW).
 */
class ModelMethodsCallableDirectlyTest extends TestCase
{
    use RefreshDatabase;

    private Investigation $case;
    private InvestigationNode $from;
    private InvestigationNode $to;
    private InvestigationConnection $connection;
    private InvestigationDrawing $drawing;

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'pvw-inv-p1', 'name' => 'P1', 'description' => 't']);
        $this->case = Investigation::create([
            'record_id' => 'pvw-inv-case', 'title' => 'Case', 'case_number' => 'CASE-PVW-001',
            'partition_id' => $partition->record_id, 'created_by' => 'pvw-inv-user', 'is_public' => false,
        ]);
        $this->from = InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'place', 'entity_id' => 'pvw-gone-1',
            'x' => 10, 'y' => 20, 'width' => 200, 'height' => 100, 'label_override' => 'From label',
            'style' => ['borderColor' => '#123456', 3 => 'ignored'],
            'partition_id' => $partition->record_id,
        ]);
        $this->to = InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'person', 'entity_id' => 'pvw-gone-2',
            'x' => 400, 'y' => 20, 'width' => 200, 'height' => 100, 'partition_id' => $partition->record_id,
        ]);
        $this->connection = InvestigationConnection::create([
            'investigation_id' => $this->case->record_id, 'from_node_id' => $this->from->record_id,
            'to_node_id' => $this->to->record_id, 'relationship_type' => 'owns', 'relationship_label' => null,
            'style' => 'dashed', 'arrow_type' => 'both', 'weight' => 8, 'sentiment' => 'positive',
            'notes' => 'a note', 'partition_id' => $partition->record_id,
        ]);
        $this->drawing = InvestigationDrawing::create([
            'investigation_id' => $this->case->record_id, 'tool' => 'rectangle',
            'points' => [['x' => 10, 'y' => 20], ['x' => 50, 'y' => 100]], 'line_style' => 'dotted',
            'color' => '#abcdef', 'size' => 3, 'thickness' => 2.5, 'arrow_type' => 'one-way', 'text' => 'hi',
            'z_index' => 4, 'partition_id' => $partition->record_id,
        ]);
    }

    public static function methods(): array
    {
        $names = [
            'InvestigationConnection::investigation', 'InvestigationConnection::fromNode',
            'InvestigationConnection::toNode', 'InvestigationConnection::getDisplayLabelAttribute',
            'InvestigationConnection::getStrokeDashArrayAttribute', 'InvestigationConnection::getConfidenceLevelAttribute',
            'InvestigationConnection::getVisualPropertiesAttribute', 'InvestigationConnection::getRelationshipPropertiesAttribute',
            'InvestigationDrawing::investigation', 'InvestigationDrawing::getBoundsAttribute',
            'InvestigationDrawing::getCenterAttribute', 'InvestigationDrawing::getStrokeDashArrayAttribute',
            'InvestigationDrawing::getVisualPropertiesAttribute', 'InvestigationDrawing::coordinates',
            'InvestigationNode::getBoundsAttribute', 'InvestigationNode::getCenterXAttribute',
            'InvestigationNode::getCenterYAttribute', 'InvestigationNode::getDisplayLabelAttribute',
            'InvestigationNode::getEffectiveStyleAttribute', 'InvestigationNode::incomingConnections',
            'InvestigationNode::outgoingConnections', 'InvestigationNode::investigation',
        ];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[Test]
    #[DataProvider('methods')]
    public function test_the_method_is_callable_directly_and_returns_its_value(string $name): void
    {
        [$class, $method] = explode('::', $name);
        $this->{'check'.$class.ucfirst($method)}();
    }

    private function assertBelongsTo(BelongsTo $relation, string $class, string $key): void
    {
        $this->assertInstanceOf(BelongsTo::class, $relation);
        $this->assertInstanceOf($class, $relation->getRelated());
        $this->assertSame($key, $relation->getResults()->record_id);
    }

    private function checkInvestigationConnectionInvestigation(): void
    {
        $this->assertBelongsTo($this->connection->investigation(), Investigation::class, $this->case->record_id);
    }

    private function checkInvestigationConnectionFromNode(): void
    {
        $this->assertBelongsTo($this->connection->fromNode(), InvestigationNode::class, $this->from->record_id);
    }

    private function checkInvestigationConnectionToNode(): void
    {
        $this->assertBelongsTo($this->connection->toNode(), InvestigationNode::class, $this->to->record_id);
    }

    private function checkInvestigationConnectionGetDisplayLabelAttribute(): void
    {
        $this->assertSame('Owns', $this->connection->getDisplayLabelAttribute());
        $this->assertSame('Owns', $this->connection->display_label);
    }

    private function checkInvestigationConnectionGetStrokeDashArrayAttribute(): void
    {
        $this->assertSame('8,4', $this->connection->getStrokeDashArrayAttribute());
        $this->assertSame('8,4', $this->connection->stroke_dash_array);
    }

    private function checkInvestigationConnectionGetConfidenceLevelAttribute(): void
    {
        $this->assertSame('high', $this->connection->getConfidenceLevelAttribute());
        $this->assertSame('high', $this->connection->confidence_level);
    }

    private function checkInvestigationConnectionGetVisualPropertiesAttribute(): void
    {
        $props = $this->connection->getVisualPropertiesAttribute();
        $this->assertSame($this->connection->visual_properties, $props);
        $this->assertSame('dashed', $props['style']);
        $this->assertSame('8,4', $props['strokeDashArray']);
        $this->assertSame('both', $props['arrowType']);
        $this->assertTrue($props['hasSourceArrow']);
        $this->assertTrue($props['hasTargetArrow']);
        $this->assertSame('positive', $props['sentiment']);
        $this->assertSame('#22c55e', $props['sentimentColor']);
    }

    private function checkInvestigationConnectionGetRelationshipPropertiesAttribute(): void
    {
        $props = $this->connection->getRelationshipPropertiesAttribute();
        $this->assertSame($this->connection->relationship_properties, $props);
        $this->assertSame([
            'type' => 'owns', 'label' => 'Owns', 'weight' => 8, 'confidence' => 'high',
            'sentiment' => 'positive', 'notes' => 'a note',
        ], $props);
    }

    private function checkInvestigationDrawingInvestigation(): void
    {
        $this->assertBelongsTo($this->drawing->investigation(), Investigation::class, $this->case->record_id);
    }

    private function checkInvestigationDrawingGetBoundsAttribute(): void
    {
        $expected = ['left' => 10.0, 'top' => 20.0, 'right' => 50.0, 'bottom' => 100.0, 'width' => 40.0, 'height' => 80.0];
        $this->assertSame($expected, $this->drawing->getBoundsAttribute());
        $this->assertSame($expected, $this->drawing->bounds);
    }

    private function checkInvestigationDrawingGetCenterAttribute(): void
    {
        $this->assertSame(['x' => 30.0, 'y' => 60.0], $this->drawing->getCenterAttribute());
        $this->assertSame(['x' => 30.0, 'y' => 60.0], $this->drawing->center);
    }

    private function checkInvestigationDrawingGetStrokeDashArrayAttribute(): void
    {
        $this->assertSame('2,4', $this->drawing->getStrokeDashArrayAttribute());
        $this->assertSame('2,4', $this->drawing->stroke_dash_array);
    }

    private function checkInvestigationDrawingGetVisualPropertiesAttribute(): void
    {
        $props = $this->drawing->getVisualPropertiesAttribute();
        $this->assertSame($this->drawing->visual_properties, $props);
        $this->assertSame('rectangle', $props['tool']);
        $this->assertSame('#abcdef', $props['color']);
        $this->assertSame(3.0, $props['size']);
        $this->assertSame('dotted', $props['lineStyle']);
        $this->assertSame(2.5, $props['thickness']);
        $this->assertSame('2,4', $props['strokeDashArray']);
        $this->assertSame('hi', $props['text']);
        $this->assertSame(4, $props['zIndex']);
    }

    private function checkInvestigationDrawingCoordinates(): void
    {
        $this->assertSame([['x' => 10.0, 'y' => 20.0], ['x' => 50.0, 'y' => 100.0]], $this->drawing->coordinates());
    }

    private function checkInvestigationNodeGetBoundsAttribute(): void
    {
        $expected = ['left' => 10.0, 'top' => 20.0, 'right' => 210.0, 'bottom' => 120.0, 'width' => 200.0, 'height' => 100.0];
        $this->assertSame($expected, $this->from->getBoundsAttribute());
        $this->assertSame($expected, $this->from->bounds);
    }

    private function checkInvestigationNodeGetCenterXAttribute(): void
    {
        $this->assertSame(110.0, $this->from->getCenterXAttribute());
        $this->assertSame(110.0, $this->from->center_x);
    }

    private function checkInvestigationNodeGetCenterYAttribute(): void
    {
        $this->assertSame(70.0, $this->from->getCenterYAttribute());
        $this->assertSame(70.0, $this->from->center_y);
    }

    private function checkInvestigationNodeGetDisplayLabelAttribute(): void
    {
        $this->assertSame('From label', $this->from->getDisplayLabelAttribute());
        $this->assertSame('From label', $this->from->display_label);
        $this->assertSame('Unknown Entity', $this->to->getDisplayLabelAttribute());
    }

    private function checkInvestigationNodeGetEffectiveStyleAttribute(): void
    {
        $expected = ['backgroundColor' => '#d1fae5', 'borderColor' => '#123456', 'textColor' => '#065f46'];
        $this->assertSame($expected, $this->from->getEffectiveStyleAttribute());
        $this->assertSame($expected, $this->from->effective_style);
    }

    private function checkInvestigationNodeIncomingConnections(): void
    {
        $relation = $this->to->incomingConnections();
        $this->assertInstanceOf(HasMany::class, $relation);
        $this->assertSame([$this->connection->record_id], $relation->pluck('record_id')->all());
    }

    private function checkInvestigationNodeOutgoingConnections(): void
    {
        $relation = $this->from->outgoingConnections();
        $this->assertInstanceOf(HasMany::class, $relation);
        $this->assertSame([$this->connection->record_id], $relation->pluck('record_id')->all());
    }

    private function checkInvestigationNodeInvestigation(): void
    {
        $this->assertBelongsTo($this->from->investigation(), Investigation::class, $this->case->record_id);
    }
}
