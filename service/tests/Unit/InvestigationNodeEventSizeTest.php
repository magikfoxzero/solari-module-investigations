<?php

namespace Tests\Unit;

use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Events\NodeAdded;
use NewSolari\Investigations\Events\NodeUpdated;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node event's payload carries the node's width and height as numbers: 0.0 for a node that has none (a node
 * not saved: the creating hook that fills them has not run), not null. The events are public and take any node, so
 * "every node an event carries has a width" does not make the (float) casts' mutants equivalent (MUT-8 "Who can
 * reach a method", 2026-12-12).
 */
class InvestigationNodeEventSizeTest extends TestCase
{
    #[Test]
    public function test_a_node_without_a_size_is_sent_with_zero_width_and_height(): void
    {
        $node = new InvestigationNode(['investigation_id' => 'inv-size', 'entity_type' => 'note', 'entity_id' => 'note-size', 'x' => 10, 'y' => 20]);
        $node->record_id = 'node-size';
        $user = new IdentityUser(['username' => 'sizeuser']);
        $user->record_id = 'user-size';

        foreach ([new NodeAdded($node, $user), new NodeUpdated($node, $user)] as $event) {
            $sent = $event->broadcastWith()['node'];
            $this->assertSame(0.0, $sent['width'], $event::class);
            $this->assertSame(0.0, $sent['height'], $event::class);
            $this->assertSame([10.0, 20.0], [$sent['x'], $sent['y']], $event::class);
        }
    }
}
