<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Services\LayoutService;
use Tests\TestCase;

/**
 * The canvas, the default node size and the layout options as LayoutService states them (owner's
 * answer W4-20; INVEST-2, 2026-12-06; verification/coverage/investigations.md INVS-03, INVS-12):
 *
 *  - withinCanvas(): every x and y within +-100000 (InvestigationNode::POSITION_LIMIT, the range
 *    every route takes for a node's position), the edges included; NAN and INF are off it;
 *  - a node without a stored size is laid out as a node of 200 x 100 (the columns' defaults);
 *  - the options are padding and spacing: node_width, node_height, min_gap, canvas_width and
 *    canvas_height went (nothing read them once the sizes are the stored ones).
 */
class LayoutCanvasTest extends TestCase
{
    public function test_the_canvas_is_x_and_y_within_100000_the_edges_included(): void
    {
        $layout = new LayoutService();
        $this->assertSame(100000, InvestigationNode::POSITION_LIMIT);
        $this->assertTrue($layout->withinCanvas([]));
        $this->assertTrue($layout->withinCanvas([
            'a' => ['x' => 100000.0, 'y' => -100000.0], 'b' => ['x' => -100000.0, 'y' => 100000.0], 'c' => ['x' => 0.0, 'y' => 0.0],
        ]));
        foreach ([[100000.01, 0.0], [-100000.01, 0.0], [0.0, 100000.01], [0.0, -100000.01], [NAN, 0.0], [0.0, NAN], [INF, 0.0], [0.0, -INF]] as [$x, $y]) {
            $this->assertFalse($layout->withinCanvas(['a' => ['x' => 1.0, 'y' => 1.0], 'b' => ['x' => $x, 'y' => $y]]),
                'off the canvas: ('.var_export($x, true).', '.var_export($y, true).')');
        }
    }

    public function test_a_node_without_a_stored_size_is_laid_out_as_200_by_100(): void
    {
        $bare = [];
        $sized = [];
        $connections = [];
        for ($k = 0; $k < 12; $k++) {
            $bare[] = ['record_id' => "n{$k}"];
            $sized[] = ['record_id' => "n{$k}", 'width' => 200.0, 'height' => 100.0];
            if ($k > 0) {
                $connections[] = ['from_node_id' => 'n'.intdiv($k - 1, 3), 'to_node_id' => "n{$k}"];
            }
        }
        $layout = new LayoutService();
        foreach ($layout->getValidLayoutTypes() as $type) {
            $this->assertSame(
                $layout->calculateLayout($type, $sized, $connections),
                $layout->calculateLayout($type, $bare, $connections),
                $type
            );
        }
        $this->assertSame([200.0, 100.0], [LayoutService::DEFAULT_NODE_WIDTH, LayoutService::DEFAULT_NODE_HEIGHT]);
    }

    public function test_the_options_are_padding_and_spacing(): void
    {
        $layout = new LayoutService();
        $this->assertSame(['padding', 'spacing'], $layout->optionNames());
        $this->assertSame([
            'padding' => 'nullable|numeric|between:0,10000',
            'spacing' => 'nullable|numeric|between:0,2000',
        ], $layout->optionRules());

        // an option nothing reads changes nothing (calculateLayout() reads the two names only)
        $nodes = [['record_id' => 'a', 'width' => 300.0, 'height' => 90.0], ['record_id' => 'b'], ['record_id' => 'c', 'width' => 60.0, 'height' => 40.0]];
        $connections = [['from_node_id' => 'a', 'to_node_id' => 'b']];
        foreach ($layout->getValidLayoutTypes() as $type) {
            $this->assertSame(
                $layout->calculateLayout($type, $nodes, $connections, ['padding' => 20.0]),
                $layout->calculateLayout($type, $nodes, $connections, [
                    'padding' => 20.0, 'node_width' => 800.0, 'node_height' => 30.0, 'min_gap' => 500.0, 'canvas_width' => 100.0, 'canvas_height' => 100.0,
                ]),
                $type
            );
        }
    }
}
