<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plugin's own checks: a node may link only the types investigations link (a refusal names
 * the type), a connection's fields go through its rules (both nodes on the canvas, different
 * ones), and the statistics' grouped counts are whole numbers - digit text as the driver may give
 * it, anything else a stored-data error naming the group.
 */
class InvestigationPluginInputChecksTest extends TestCase
{
    use RefreshDatabase;

    private InvestigationsPlugin $plugin;

    private Investigation $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = new InvestigationsPlugin;
        $partition = IdentityPartition::create(['record_id' => 'inv-checks-p1', 'name' => 'P1', 'description' => 't']);
        $this->case = Investigation::create([
            'record_id' => 'inv-checks-case', 'title' => 'Case', 'case_number' => 'CASE-CHK-001',
            'partition_id' => $partition->record_id, 'created_by' => 'someone', 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_node_of_a_type_investigations_do_not_link_is_refused_by_name(): void
    {
        try {
            $this->plugin->validateNodeData(['investigation_id' => $this->case->record_id, 'entity_type' => 'invoice', 'entity_id' => 'invoice-1']);
            $this->fail('an invoice node was accepted');
        } catch (ValidationException $e) {
            $this->assertSame(['entity_type' => ["Entity type 'invoice' is not linkable to investigations"]], $e->errors());
        }

        $this->assertSame(
            ['investigation_id' => $this->case->record_id, 'entity_type' => 'person', 'entity_id' => 'person-1'],
            $this->plugin->validateNodeData(['investigation_id' => $this->case->record_id, 'entity_type' => 'person', 'entity_id' => 'person-1'])
        );
    }

    /**
     * The field rules are checked first and their errors are the answer: a node that breaks them
     * and names an unlinkable type is told what is wrong with its fields, not only "not linkable"
     * (validateNodeData(); MUT8-INV, 2026-12-08).
     */
    #[Test]
    public function test_a_node_that_breaks_the_field_rules_is_told_so_before_the_type_is_checked(): void
    {
        try {
            $this->plugin->validateNodeData(['investigation_id' => $this->case->record_id, 'entity_type' => 'invoice', 'width' => 10]);
            $this->fail('a node without an entity_id was accepted');
        } catch (ValidationException $e) {
            $this->assertSame(['entity_id', 'width'], array_keys($e->errors()));
        }
    }

    #[Test]
    public function test_a_connections_fields_go_through_its_rules(): void
    {
        $node = fn (string $id): InvestigationNode => InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'event', 'entity_id' => "event-{$id}",
            'x' => 0, 'y' => 0, 'partition_id' => $this->case->partition_id,
        ]);
        $a = $node('a');
        $b = $node('b');

        foreach ([
            'the same node' => ['from_node_id' => $a->record_id, 'to_node_id' => $a->record_id],
            'no such node' => ['from_node_id' => $a->record_id, 'to_node_id' => 'node-nope'],
            'a weight out of range' => ['from_node_id' => $a->record_id, 'to_node_id' => $b->record_id, 'weight' => 11],
        ] as $case => $fields) {
            try {
                $this->plugin->validateConnectionData(['investigation_id' => $this->case->record_id] + $fields);
                $this->fail("accepted: {$case}");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors(), $case);
            }
        }

        $this->assertSame(
            ['investigation_id' => $this->case->record_id, 'from_node_id' => $a->record_id, 'to_node_id' => $b->record_id, 'weight' => 4],
            $this->plugin->validateConnectionData(['investigation_id' => $this->case->record_id, 'from_node_id' => $a->record_id, 'to_node_id' => $b->record_id, 'weight' => 4, 'unknown' => 'dropped'])
        );
    }

    #[Test]
    public function test_grouped_counts_are_whole_numbers_or_a_stored_data_error(): void
    {
        $counts = new \ReflectionMethod(InvestigationsPlugin::class, 'counts');

        $this->assertSame(['open' => 3, 'closed' => 2], $counts->invoke(null, new Collection(['open' => '3', 'closed' => 2])));

        foreach (['high' => 1.5, 'low' => '2.0', 'mid' => 'x'] as $group => $bad) {
            try {
                $counts->invoke(null, new Collection(['open' => 1, $group => $bad]));
                $this->fail("accepted a count of {$group}");
            } catch (MalformedDataException $e) {
                $this->assertSame("count.{$group}", $e->path);
                $this->assertSame(DataOrigin::Internal, $e->origin);
            }
        }
    }
}
