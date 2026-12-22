<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where the deterministic layouts put each node, as their docblocks state it (each node by its stored
 * size, the model's smallest one, 0, included; a node without one is 200 x 100):
 * - grid: columns as wide as their widest node and rows as tall as their tallest, max(30, spacing)
 *   apart, from the padding (defaults: spacing 50, padding 50);
 * - hierarchical: breadth-first levels from the nodes no connection points to, each level a row
 *   from the padding, nodes their width + 2 gaps apart, rows their tallest node + 3 gaps apart (gap
 *   max(30, spacing)); a level's row wraps into another row of the level when a node would end past
 *   the canvas's right edge (x 100000), unless it is the row's first; a direct caller's connection
 *   to no node places that end as a node of the default size;
 * - radial: the node with the most connections (incoming and outgoing) at (600 + padding,
 *   500 + padding), the others on rings by breadth-first distance over connections either way, the
 *   unreached on one ring past the last; each ring's nodes evenly spaced on its circle from the top,
 *   clockwise; ring 1's radius at least 300, 1.5 x its width + the gap (30) and the corner distance
 *   hypot(W + 30, H + 30) of the two rings' largest node, a later ring at least the previous radius
 *   + max(H + 60, 150, that distance); every ring wide enough for its nodes: n (W + 60) / 2pi, and
 *   for two or more the corner distance of its own largest node between neighbours;
 * - timeline: one row at padding + 100, each node its width + max(30, spacing) after the last,
 *   wrapping below the row's tallest node + the gap when a node would end past x 100000, unless it is
 *   the row's first;
 * - an empty canvas: no positions.
 */
class LayoutDeterministicPositionsTest extends TestCase
{
    private LayoutService $layout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->layout = new LayoutService();
    }

    #[Test]
    public function grid_columns_and_rows_of_zero_size_nodes_are_zero_wide_and_tall(): void
    {
        $nodes = [$this->node('a', 0, 0), $this->node('b', 0, 0), $this->node('c', 0, 0), $this->node('d', 0, 0)];

        $this->assertPositions(['a' => [50, 50], 'b' => [100, 50], 'c' => [50, 100], 'd' => [100, 100]], $this->layout->calculateGridLayout($nodes));
    }

    #[Test]
    public function grid_places_nodes_by_their_order_not_by_their_array_keys(): void
    {
        // OQ-07: the same nodes as a list and keyed [5, 9, 12] (an array_filter result, say) give the same grid.
        // The code before placed a node by its key (column key % columns, the rows that occur stacked):
        // keyed [5, 9, 12] it put a in column 1 of the first row, b in column 1 of the second and c in
        // column 0 of the third, a at (300, 50) - the keyed assertion is the one that fails on it; a text
        // key was a TypeError (string % int), a 500
        $list = [$this->node('a', 100, 40), $this->node('b', 300, 80), $this->node('c', 200, 60)];
        $keyed = [5 => $list[0], 9 => $list[1], 12 => $list[2]];

        // two columns: a and b in the first row, c below a
        $expected = ['a' => [50, 50], 'b' => [300, 50], 'c' => [50, 180]];
        $this->assertPositions($expected, $this->layout->calculateGridLayout($list), 'as a list');
        $this->assertPositions($expected, $this->layout->calculateGridLayout($keyed), 'keyed [5, 9, 12]');
        $this->assertPositions($expected, $this->layout->calculateGridLayout(['x' => $list[0], 7 => $list[1], 0 => $list[2]]), 'keyed by text and out of order');
        // a lone node under key 5 is the first cell (it was before too: one column, and its row the only
        // one that occurs; kept as a pin)
        $this->assertPositions(['a' => [50, 50]], $this->layout->calculateGridLayout([5 => $list[0]]));
    }

    #[Test]
    public function hierarchical_levels_are_breadth_first_from_the_nodes_nothing_points_to(): void
    {
        // listed with a child first; d is reached twice (from b and from c) and e only through d
        $nodes = [$this->node('b'), $this->node('a'), $this->node('c'), $this->node('d'), $this->node('e')];
        $connections = [$this->edge('a', 'b'), $this->edge('a', 'c'), $this->edge('b', 'd'), $this->edge('c', 'd'), $this->edge('d', 'e')];

        // defaults: gap 50, so nodes 200 + 100 apart in a row and rows 100 + 150 apart
        $this->assertPositions([
            'a' => [50, 50], 'b' => [50, 300], 'c' => [350, 300], 'd' => [50, 550], 'e' => [50, 800],
        ], $this->layout->calculateHierarchicalLayout($nodes, $connections));
    }

    #[Test]
    public function hierarchical_gap_is_at_least_30(): void
    {
        $nodes = [$this->node('a'), $this->node('b'), $this->node('c')];

        $this->assertPositions(['a' => [50, 50], 'b' => [50, 240], 'c' => [310, 240]],
            $this->layout->calculateHierarchicalLayout($nodes, [$this->edge('a', 'b'), $this->edge('a', 'c')], 200, 100, 10, 50));
    }

    #[Test]
    public function hierarchical_rows_wrap_at_the_canvas_edge_below_the_rows_tallest_node(): void
    {
        $nodes = [
            $this->node('r', 200, 0), $this->node('p', 60000, 100), $this->node('q', 39850, 100),
            $this->node('t', 200, 0), $this->node('s', 100000, 0),
        ];
        $connections = [$this->edge('r', 'p'), $this->edge('r', 'q'), $this->edge('r', 't'), $this->edge('t', 's')];

        // r's level is 0 tall; q ends exactly on the edge (60150 + 39850) and stays in p's row; t starts a
        // second row of the level, 100 + 150 below; s is wider than the canvas but first in its row
        $this->assertPositions([
            'r' => [50, 50], 'p' => [50, 200], 'q' => [60150, 200], 't' => [50, 450], 's' => [50, 600],
        ], $this->layout->calculateHierarchicalLayout($nodes, $connections));
    }

    #[Test]
    public function hierarchical_places_a_direct_callers_connection_end_that_is_no_node_at_the_default_size(): void
    {
        $positions = $this->attempt(fn (): array => $this->layout->calculateHierarchicalLayout(
            [$this->node('r'), $this->node('b')], [$this->edge('r', 'g'), $this->edge('r', 'b')]));

        $this->assertPositions(['r' => [50, 50], 'g' => [50, 300], 'b' => [350, 300]], $positions);
    }

    #[Test]
    public function every_layout_of_no_nodes_is_empty(): void
    {
        $this->assertSame([], $this->attempt(fn (): array => $this->layout->calculateHierarchicalLayout([], [])));
        $this->assertSame([], $this->attempt(fn (): array => $this->layout->calculateRadialLayout([], [])));
    }

    #[Test]
    public function radial_centre_and_rings_follow_connections_either_way(): void
    {
        // h: one out (to a), two in (from b, c) = 3, the most; a: two in = 2; d reaches h only through a
        $nodes = [$this->node('a'), $this->node('b'), $this->node('c'), $this->node('d'), $this->node('h')];
        $connections = [$this->edge('h', 'a'), $this->edge('b', 'h'), $this->edge('c', 'h'), $this->edge('d', 'a')];

        $r1 = 330.0; // 1.5 x 200 + 30
        $r2 = $r1 + hypot(230, 130);
        $this->assertPositions([
            'h' => [650, 550],
            'a' => [650, 550 - $r1],
            'b' => [650 + $r1 * cos(M_PI / 6), 550 + $r1 / 2],
            'c' => [650 - $r1 * cos(M_PI / 6), 550 + $r1 / 2],
            'd' => [650, 550 - $r2],
        ], $this->layout->calculateRadialLayout($nodes, $connections));
    }

    #[Test]
    public function radial_ring_radii_for_narrow_tall_and_for_small_nodes(): void
    {
        // a path a-b-c-d-e of 10 x 200 nodes: b is the first with the most; ring 1 at 300, the
        // next rings 200 + 60 further each
        $tall = array_map(fn (string $id): array => $this->node($id, 10, 200), ['a', 'b', 'c', 'd', 'e']);
        $path = [$this->edge('a', 'b'), $this->edge('b', 'c'), $this->edge('c', 'd'), $this->edge('d', 'e')];
        $this->assertPositions([
            'b' => [650, 550], 'c' => [650, 250], 'a' => [650, 850], 'd' => [650, -10], 'e' => [650, -270],
        ], $this->layout->calculateRadialLayout($tall, $path));

        // 50 x 50 nodes: ring 2 is 150 past ring 1
        $small = array_map(fn (string $id): array => $this->node($id, 50, 50), ['a', 'b', 'c', 'd']);
        $this->assertPositions([
            'b' => [650, 550], 'c' => [650, 250], 'a' => [650, 850], 'd' => [650, 100],
        ], $this->layout->calculateRadialLayout($small, array_slice($path, 0, 3)));

        // 200 x 0 nodes: ring 2 is the corner distance hypot(230, 30) past ring 1
        $flat = array_map(fn (string $id): array => $this->node($id, 200, 0), ['a', 'b', 'c', 'd']);
        $this->assertPositions([
            'b' => [650, 550], 'c' => [650, 220], 'a' => [650, 880], 'd' => [650, 550 - 330 - hypot(230, 30)],
        ], $this->layout->calculateRadialLayout($flat, array_slice($path, 0, 3)));
    }

    #[Test]
    public function radial_ring_of_forty_is_wide_enough_for_its_nodes(): void
    {
        // 200 x 10: the arc per node, 200 + 60, decides
        $this->assertRing(40 * 260 / (2 * M_PI), 200, 10);
        // 200 x 100: the corner distance between neighbours decides
        $this->assertRing(hypot(230, 130) / (2 * sin(M_PI / 40)), 200, 100);
        // 0 x 0: the arc per node, 0 + 60, decides
        $this->assertRing(40 * 60 / (2 * M_PI), 0, 0);
    }

    #[Test]
    public function radial_places_a_direct_callers_connection_end_that_is_no_node_at_the_default_size(): void
    {
        $positions = $this->attempt(fn (): array => $this->layout->calculateRadialLayout([$this->node('a'), $this->node('b')], [$this->edge('a', 'g')]));

        $this->assertPositions(['a' => [650, 550], 'g' => [650, 220], 'b' => [650, 550 - 330 - hypot(230, 130)]], $positions);
    }

    #[Test]
    public function radial_places_a_lone_node_at_the_centre(): void
    {
        // "If only one node, place at center", with no connection or a link from the record to itself
        // (calculateLayout() passes on only the connections between the nodes it is given)
        foreach ([[], [$this->edge('a', 'a')]] as $connections) {
            $this->assertPositions(['a' => [650, 550]],
                $this->attempt(fn (): array => $this->layout->calculateRadialLayout([$this->node('a')], $connections)), json_encode($connections) ?: '');
        }
    }

    #[Test]
    public function timeline_defaults_and_its_gap_of_at_least_30(): void
    {
        $this->assertPositions(['a' => [50, 150], 'b' => [300, 150]], $this->layout->calculateTimelineLayout([$this->node('a'), $this->node('b')]));
        $this->assertPositions(['a' => [50, 150], 'b' => [280, 150]], $this->layout->calculateTimelineLayout([$this->node('a'), $this->node('b')], 200, 100, 10, 50));
    }

    #[Test]
    public function timeline_wraps_at_the_canvas_edge_below_the_rows_tallest_node(): void
    {
        // p is wider than the canvas but first in its row; r ends exactly on the edge (60100 + 39900)
        $nodes = [$this->node('p', 100000, 0), $this->node('q', 60000, 0), $this->node('r', 39900, 0), $this->node('t', 200, 0)];

        $this->assertPositions(['p' => [50, 150], 'q' => [50, 200], 'r' => [60100, 200], 't' => [50, 250]], $this->layout->calculateTimelineLayout($nodes));
    }

    private function assertRing(float $radius, float $width, float $height): void
    {
        $nodes = [$this->node('hub', $width, $height)];
        $connections = [];
        $expected = ['hub' => [650, 550]];
        for ($i = 0; $i < 40; $i++) {
            $nodes[] = $this->node("leaf{$i}", $width, $height);
            $connections[] = $this->edge('hub', "leaf{$i}");
            $angle = -M_PI / 2 + $i * 2 * M_PI / 40;
            $expected["leaf{$i}"] = [650 + $radius * cos($angle), 550 + $radius * sin($angle)];
        }
        $this->assertPositions($expected, $this->layout->calculateRadialLayout($nodes, $connections), "ring of 40 {$width} x {$height}");
    }

    /** @return array<string, mixed> */
    private function node(string $id, ?float $width = null, ?float $height = null): array
    {
        $node = ['record_id' => $id, 'x' => 0, 'y' => 0];
        if ($width !== null) {
            $node['width'] = $width;
        }
        if ($height !== null) {
            $node['height'] = $height;
        }

        return $node;
    }

    /** @return array{from_node_id: string, to_node_id: string} */
    private function edge(string $from, string $to): array
    {
        return ['from_node_id' => $from, 'to_node_id' => $to];
    }

    /**
     * The layout's positions, or null when it threw (a PHP warning is an ErrorException here, as in
     * the application): the input is one the method must take.
     *
     * @param callable(): array<string, array{x: float, y: float}> $layout
     * @return array<string, array{x: float, y: float}>|null
     */
    private function attempt(callable $layout): ?array
    {
        try {
            return $layout();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, array{float|int, float|int}> $expected
     * @param array<array-key, array{x: float, y: float}>|null $actual
     */
    private function assertPositions(array $expected, ?array $actual, string $context = ''): void
    {
        $this->assertNotNull($actual, "the layout gave positions {$context}");
        ksort($expected);
        ksort($actual);
        $this->assertSame(array_keys($expected), array_keys($actual), "the nodes placed {$context}");
        foreach ($expected as $id => [$x, $y]) {
            $this->assertEqualsWithDelta($x, $actual[$id]['x'], 1e-6, "{$id}.x {$context}");
            $this->assertEqualsWithDelta($y, $actual[$id]['y'], 1e-6, "{$id}.y {$context}");
        }
    }
}
