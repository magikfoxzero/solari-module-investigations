<?php

namespace Tests\Unit\Property;

use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Services\LayoutService;
use Tests\TestCase;
use Tests\Unit\Property\Support\SeededRandom;

/**
 * LayoutService's math for every layout type (INVS-03, verification/coverage/investigations.md),
 * over generated canvases: one node, no connections, every node in one spot, self-loops, duplicate
 * and reversed connections, disconnected components, stored sizes from 0 to the API's 800 x 600
 * (mixed on one canvas; sometimes none: 200 x 100), options in the range applyLayout() takes
 * (LayoutService::optionRules(): padding and spacing).
 *
 *  - every node gets exactly one position, and nothing else does (also with connections whose end
 *    is not a node on the canvas: before 2026-12-02 the hierarchical and radial layouts placed such
 *    an end as a node of its own);
 *  - every coordinate is a finite float a decimal(10,2) column stores (|v| < 1e8);
 *  - every layout keeps its gap with each node's own stored size (owner's answer W4-20; INVEST-2,
 *    2026-12-06): force-directed enforceMinimumGap()'s 50 (to the 0.01 the positions are rounded
 *    to); grid, timeline and hierarchical max(30, spacing); radial 30. Grid, timeline and
 *    hierarchical sized every cell by the node_width x node_height options and radial took every
 *    node as 200 x 100, so a larger node overlapped its neighbours (before 2026-12-02 radial's
 *    rings were also 160 px apart for 200 px wide nodes);
 *  - every position is on the canvas (x and y within +-100000) for canvases of up to 200 nodes
 *    in each layout's stated domain (W4-20; the timeline passed it from about 334 default nodes);
 *  - deterministic: the same canvas gives the same positions, whatever mt_rand's state (the
 *    force-directed layout draws from mt_rand only when two nodes coincide within 0.01 px);
 *  - freeform / preservePositions() changes nothing;
 *  - calculateCanvasBounds() is the smallest box holding every node and every drawing.
 */
class LayoutPropertyTest extends TestCase
{
    /** decimal(10,2): the largest magnitude investigation_nodes.x / y store */
    private const STORABLE = 99999999.99;

    /** the canvas: a node's x and y within +-100000 (InvestigationNode::POSITION_LIMIT, W4-20) */
    private const CANVAS = 100000.0;

    /** the size a node without a stored one counts as (the columns' defaults) */
    private const DEFAULT_SIZE = [200.0, 100.0];

    /** the option ranges applyLayout() takes (LayoutService::optionRules()) */
    private const OPTION_RANGES = [
        'padding' => [0.0, 10000.0],
        'spacing' => [0.0, 2000.0],
    ];

    private LayoutService $layout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->layout = new LayoutService();
    }

    public function test_every_node_gets_exactly_one_finite_storable_position_in_every_layout(): void
    {
        $r = SeededRandom::fromEnvironment(1);
        $iterations = SeededRandom::iterations(60);
        $placed = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $this->canvas($r, $i, maxNodes: 24);
            foreach ($this->layout->getValidLayoutTypes() as $type) {
                $positions = $this->layout->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                $this->assertOnePositionPerNode($positions, $canvas, "{$type}, iteration {$i} (seed {$r->seed})");
                $placed += count($positions);
            }
        }
        $this->assertGreaterThan($iterations * 6, $placed, 'non-vacuous: nodes were placed');
    }

    public function test_connections_whose_end_is_not_on_the_canvas_give_no_position(): void
    {
        $r = SeededRandom::fromEnvironment(2);
        $iterations = SeededRandom::iterations(40);
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $this->canvas($r, $i, maxNodes: 16, dangling: true);
            foreach ($this->layout->getValidLayoutTypes() as $type) {
                $positions = $this->layout->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                $this->assertOnePositionPerNode($positions, $canvas, "{$type} with connections to nodes not on the canvas, iteration {$i} (seed {$r->seed})");
            }
        }
    }

    public function test_force_directed_keeps_the_minimum_gap_with_each_nodes_own_size(): void
    {
        $r = SeededRandom::fromEnvironment(3);
        $iterations = SeededRandom::iterations(60);
        $pairs = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $this->canvas($r, $i, maxNodes: 24);
            $positions = $this->layout->calculateLayout(Investigation::LAYOUT_FORCE, $canvas['nodes'], $canvas['connections'], $canvas['options']);
            $pairs += $this->assertGap($positions, $canvas['nodes'], self::DEFAULT_SIZE, 50.0, 0.011, "force-directed, iteration {$i} (seed {$r->seed})");
        }
        $this->assertGreaterThan($iterations, $pairs, 'non-vacuous: pairs were compared');
    }

    /**
     * Grid, timeline and hierarchical keep max(30, spacing) between every two nodes with each
     * node's own stored size, mixed on one canvas (W4-20: every cell was node_width x node_height).
     * Fixed first, so it holds by construction at normal iterations: one large node among small
     * ones (its row and column neighbours, its level, the next node in the row).
     */
    public function test_grid_timeline_and_hierarchical_keep_their_gap_with_each_nodes_stored_size(): void
    {
        $r = SeededRandom::fromEnvironment(4);
        $iterations = SeededRandom::iterations(100);
        foreach ([Investigation::LAYOUT_GRID, Investigation::LAYOUT_TIMELINE, Investigation::LAYOUT_HIERARCHICAL] as $type) {
            // non-vacuous by construction: the fixed case has three sizes
            [$nodes, $connections] = $this->star(8, 1, ['spoke-0-1' => [800.0, 600.0], 'center' => [50.0, 30.0]]);
            $this->assertSame(3, $this->sizeCount($nodes));
            $positions = $this->layout->calculateLayout($type, $nodes, $connections);
            $this->assertGap($positions, $nodes, self::DEFAULT_SIZE, 100.0, 1e-6, "{$type}, one 800 x 600 node in a star of 8");
            for ($i = 0; $i < $iterations; $i++) {
                $canvas = $this->canvas($r, $i, maxNodes: 40);
                $positions = $this->layout->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                $this->assertGap($positions, $canvas['nodes'], self::DEFAULT_SIZE, max(30.0, $canvas['options']['spacing'] ?? 100.0), 1e-6,
                    "{$type}, iteration {$i} (seed {$r->seed})");
            }
        }
    }

    /**
     * Radial keeps its 30 px with each node's own stored size (W4-20: it took every node as
     * 200 x 100), mixed on one canvas. Fixed first: the stars that overlapped before 2026-12-02 (a
     * star whose spokes each have a leaf: two rings at one angle; two rings of 13, both pushed to
     * the radius their count needs), with one 800 x 600 node in a ring and as the centre.
     */
    public function test_radial_keeps_its_gap_with_each_nodes_stored_size(): void
    {
        $r = SeededRandom::fromEnvironment(5);
        $iterations = SeededRandom::iterations(100);
        $mixed = 0;
        foreach ([[4, 1], [8, 1], [13, 1], [30, 2], [4, 2], [13, 2]] as [$spokes, $depth]) {
            foreach ([[], ['spoke-0-1' => [800.0, 600.0]], ['center' => [800.0, 600.0], "spoke-1-{$depth}" => [50.0, 30.0]]] as $sizes) {
                [$nodes, $connections] = $this->star($spokes, $depth, $sizes);
                $positions = $this->layout->calculateLayout(Investigation::LAYOUT_RADIAL, $nodes, $connections);
                $this->assertGap($positions, $nodes, self::DEFAULT_SIZE, 30.0, 1e-6,
                    "radial star of {$spokes} spokes, {$depth} deep, sizes ".SeededRandom::show($sizes));
                $mixed += $this->sizeCount($nodes) > 1 ? 1 : 0;
            }
        }
        // non-vacuous by construction: twelve of the fixed stars have rings of mixed sizes
        $this->assertSame(12, $mixed);
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $this->canvas($r, $i, maxNodes: 60);
            $positions = $this->layout->calculateLayout(Investigation::LAYOUT_RADIAL, $canvas['nodes'], $canvas['connections'], $canvas['options']);
            $this->assertGap($positions, $canvas['nodes'], self::DEFAULT_SIZE, 30.0, 1e-6, "radial, iteration {$i} (seed {$r->seed})");
        }
    }

    /**
     * Every position a layout gives is on the canvas, x and y within +-100000 (W4-20;
     * InvestigationNode::POSITION_LIMIT, the range every route takes for a node's position; a
     * layout that does not fit is refused by applyLayout(), InvestigationCanvasBoundsTest), for
     * canvases of up to 200 nodes (force-directed's cap, INVS-09) in the domain each layout is
     * stated for:
     *  - grid and timeline: any stored size the API allows (800 x 600) and any options in range (a
     *    grid of 200 is 15 columns of at most 800 + 2000 from a padding of at most 10000; the
     *    timeline's row wraps at the right edge: 32 nodes a row at worst, 7 rows of 600 + 2000);
     *  - hierarchical: nodes no taller than 120 (the tallest entity type's default) with spacing up
     *    to 100 (the default): at most 200 rows of 120 + 3 x 100 below a padding of 10000, each
     *    row wrapped at the right edge;
     *  - radial: nodes no larger than 200 x 120 (every entity type's default fits), any options:
     *    a ring is at most hypot(230, 150) past the previous plus what its node count needs (under
     *    69 per node), so every radius stays under 70,000 around a centre within 10,600 of the
     *    origin;
     *  - force-directed: canvases of 200 nodes of any size (no bound proved: its sweep could line
     *    nodes up; applyLayout() refuses a result off the canvas).
     * Fixed first, at 200 nodes and each domain's largest sizes and options: a chain (one node per
     * level / ring), a star (one wide level / ring), nodes without connections (radial's last
     * ring); then generated canvases growing to 200 nodes.
     */
    public function test_every_position_is_on_the_canvas_for_canvases_of_up_to_200_nodes(): void
    {
        $r = SeededRandom::fromEnvironment(10);
        $domains = [
            Investigation::LAYOUT_GRID => [800.0, 600.0, 2000.0],
            Investigation::LAYOUT_TIMELINE => [800.0, 600.0, 2000.0],
            Investigation::LAYOUT_HIERARCHICAL => [800.0, 120.0, 100.0],
            Investigation::LAYOUT_RADIAL => [200.0, 120.0, 2000.0],
        ];
        $iterations = SeededRandom::iterations(20);
        $largest = 0;
        foreach ($domains as $type => [$maxWidth, $maxHeight, $maxSpacing]) {
            $options = ['padding' => 10000.0, 'spacing' => $maxSpacing];
            foreach (['chain', 'star', 'none'] as $shape) {
                [$nodes, $connections] = $this->shaped($shape, 200, $maxWidth, $maxHeight);
                $positions = $this->layout->calculateLayout($type, $nodes, $connections, $options);
                $this->assertOnCanvas($positions, count($nodes), "{$type}, a {$shape} of 200 nodes of {$maxWidth} x {$maxHeight}, options ".SeededRandom::show($options));
                $largest++;
            }
            for ($i = 0; $i < $iterations; $i++) {
                $canvas = $this->canvas($r, $i, maxNodes: 200, maxSize: [$maxWidth, $maxHeight], maxSpacing: $maxSpacing,
                    exactly: $i === 0 ? 200 : $r->int(1, min(200, 10 + intdiv(($i + 1) * 200, $iterations))));
                $positions = $this->layout->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                $this->assertOnCanvas($positions, count($canvas['nodes']), "{$type}, iteration {$i} (seed {$r->seed}), ".count($canvas['nodes']).' nodes, options '.SeededRandom::show($canvas['options']));
            }
        }
        // force-directed at its cap, any sizes (about a second each): a star and a chain of 200
        // nodes of 800 x 600, and in deep mode four generated canvases of 200
        foreach (['star', 'chain'] as $shape) {
            [$nodes, $connections] = $this->shaped($shape, 200, 800.0, 600.0);
            $positions = $this->layout->calculateLayout(Investigation::LAYOUT_FORCE, $nodes, $connections);
            $this->assertOnCanvas($positions, 200, "force-directed, a {$shape} of 200 nodes of 800 x 600");
            $largest++;
        }
        for ($i = 0; $i < (SeededRandom::deep() ? 4 : 0); $i++) {
            $canvas = $this->canvas($r, 1000, maxNodes: 200, exactly: 200);
            $positions = $this->layout->calculateLayout(Investigation::LAYOUT_FORCE, $canvas['nodes'], $canvas['connections'], $canvas['options']);
            $this->assertOnCanvas($positions, 200, "force-directed, generated canvas {$i} (seed {$r->seed})");
        }
        $this->assertSame(14, $largest, 'non-vacuous: every layout took the largest canvases of its domain');
    }

    public function test_every_layout_is_deterministic(): void
    {
        $r = SeededRandom::fromEnvironment(6);
        $iterations = SeededRandom::iterations(30);
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $this->canvas($r, $i, maxNodes: 20);
            foreach ($this->layout->getValidLayoutTypes() as $type) {
                mt_srand(1);
                $first = $this->layout->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                mt_srand(987654321);
                $second = (new LayoutService())->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                $this->assertSame($first, $second, "{$type} twice on one canvas, iteration {$i} (seed {$r->seed})");
            }
        }
        mt_srand();
    }

    public function test_freeform_and_preserve_positions_change_nothing(): void
    {
        $r = SeededRandom::fromEnvironment(7);
        $iterations = SeededRandom::iterations(100);
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $this->canvas($r, $i, maxNodes: 30);
            $expected = [];
            foreach ($canvas['nodes'] as $node) {
                $expected[$node['record_id']] = ['x' => (float) ($node['x'] ?? 0.0), 'y' => (float) ($node['y'] ?? 0.0)];
            }
            $context = "iteration {$i} (seed {$r->seed})";
            $this->assertSame($expected, $this->layout->preservePositions($canvas['nodes']), "preservePositions, {$context}");
            $this->assertSame($expected, $this->layout->calculateLayout(Investigation::LAYOUT_FREEFORM, $canvas['nodes'], $canvas['connections'], $canvas['options']),
                "freeform, {$context}");
        }
    }

    public function test_canvas_bounds_are_the_smallest_box_holding_every_node_and_drawing(): void
    {
        $r = SeededRandom::fromEnvironment(8);
        $iterations = SeededRandom::iterations(100);
        $nonEmpty = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $canvas = $r->chance(10) ? ['nodes' => []] : $this->canvas($r, $i, maxNodes: 20);
            $nodes = $canvas['nodes'];
            $drawings = [];
            for ($d = $r->int(0, 4); $d > 0; $d--) {
                $drawing = new InvestigationDrawing(['points' => $this->points($r)]);
                $drawings[] = ['record_id' => $r->uuid(), 'bounds' => $drawing->bounds];
            }

            $boxes = [];
            foreach ($nodes as $node) {
                $x = (float) ($node['x'] ?? 0.0);
                $y = (float) ($node['y'] ?? 0.0);
                $boxes[] = [$x, $y, $x + (float) ($node['width'] ?? 200.0), $y + (float) ($node['height'] ?? 100.0)];
            }
            foreach ($drawings as $drawing) {
                if ($drawing['bounds'] !== null) {
                    $boxes[] = [$drawing['bounds']['left'], $drawing['bounds']['top'], $drawing['bounds']['right'], $drawing['bounds']['bottom']];
                }
            }

            $bounds = $this->layout->calculateCanvasBounds($nodes, $drawings);
            $context = 'iteration '.$i.' (seed '.$r->seed.'): '.SeededRandom::show($boxes);
            if ($boxes === []) {
                $this->assertSame(['left' => 0, 'top' => 0, 'right' => 1000, 'bottom' => 800, 'width' => 1000, 'height' => 800], $bounds, $context);

                continue;
            }
            $nonEmpty++;
            $this->assertEquals(min(array_column($boxes, 0)), $bounds['left'], "left, {$context}");
            $this->assertEquals(min(array_column($boxes, 1)), $bounds['top'], "top, {$context}");
            $this->assertEquals(max(array_column($boxes, 2)), $bounds['right'], "right, {$context}");
            $this->assertEquals(max(array_column($boxes, 3)), $bounds['bottom'], "bottom, {$context}");
            $this->assertEquals($bounds['right'] - $bounds['left'], $bounds['width'], "width, {$context}");
            $this->assertEquals($bounds['bottom'] - $bounds['top'], $bounds['height'], "height, {$context}");
            foreach ($boxes as [$left, $top, $right, $bottom]) {
                $this->assertTrue($bounds['left'] <= $left && $bounds['top'] <= $top && $right <= $bounds['right'] && $bottom <= $bounds['bottom'],
                    "a node or drawing outside the bounds, {$context}");
            }
        }
        $this->assertGreaterThan($iterations / 2, $nonEmpty, 'non-vacuous');
    }

    /**
     * Large canvases, every layout (force-directed is capped at 200 nodes and O(400 n^2), so it
     * gets the largest size that stays in seconds): the same properties, each node's own stored
     * size (the gap at the first size: it compares every pair). Past 200 nodes a layout may not
     * fit the canvas (applyLayout() refuses it); its positions are still storable.
     */
    public function test_huge_canvases(): void
    {
        $r = SeededRandom::fromEnvironment(9);
        $sizes = SeededRandom::deep() ? [1000, 2000] : [400, 1000];
        foreach ($sizes as $k => $n) {
            $canvas = $this->canvas($r, 1000, maxNodes: $n, exactly: $n);
            foreach ([Investigation::LAYOUT_GRID, Investigation::LAYOUT_TIMELINE, Investigation::LAYOUT_HIERARCHICAL, Investigation::LAYOUT_RADIAL, Investigation::LAYOUT_FREEFORM] as $type) {
                $positions = $this->layout->calculateLayout($type, $canvas['nodes'], $canvas['connections'], $canvas['options']);
                $this->assertOnePositionPerNode($positions, $canvas, "{$type}, {$n} nodes");
                if ($k === 0 && $type !== Investigation::LAYOUT_FREEFORM) {
                    $gap = $type === Investigation::LAYOUT_RADIAL ? 30.0 : max(30.0, $canvas['options']['spacing'] ?? 100.0);
                    $this->assertGap($positions, $canvas['nodes'], self::DEFAULT_SIZE, $gap, 1e-6, "{$type}, {$n} nodes");
                }
            }
            [$nodes, $connections] = $this->star(intdiv($n, 4), 3);
            $positions = $this->layout->calculateLayout(Investigation::LAYOUT_RADIAL, $nodes, $connections);
            $this->assertGap($positions, $nodes, self::DEFAULT_SIZE, 30.0, 1e-6, "radial star of ".intdiv($n, 4).' spokes, 3 deep');
        }
        $n = SeededRandom::deep() ? 120 : 70;
        $canvas = $this->canvas($r, 1000, maxNodes: $n, exactly: $n);
        $positions = $this->layout->calculateLayout(Investigation::LAYOUT_FORCE, $canvas['nodes'], $canvas['connections'], $canvas['options']);
        $this->assertOnePositionPerNode($positions, $canvas, "force-directed, {$n} nodes");
        $this->assertGap($positions, $canvas['nodes'], self::DEFAULT_SIZE, 50.0, 0.011, "force-directed, {$n} nodes");
    }

    /**
     * Every position within the canvas (x and y within +-100000), and one for each of the $count
     * nodes.
     *
     * @param  array<array-key, array{x: float, y: float}>  $positions
     */
    private function assertOnCanvas(array $positions, int $count, string $context): void
    {
        $this->assertCount($count, $positions, $context);
        foreach ($positions as $id => $position) {
            $this->assertTrue(abs($position['x']) <= self::CANVAS && abs($position['y']) <= self::CANVAS,
                "{$id} at ".SeededRandom::show($position).' is off the canvas (x and y within +-100000): '.$context);
        }
    }

    /**
     * How many different stored sizes the nodes have (a node without one: the default).
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    private function sizeCount(array $nodes): int
    {
        $sizes = [];
        foreach ($nodes as $node) {
            $sizes[SeededRandom::show([$node['width'] ?? self::DEFAULT_SIZE[0], $node['height'] ?? self::DEFAULT_SIZE[1]])] = true;
        }

        return count($sizes);
    }

    /**
     * $n nodes of $width x $height: a chain (each connected to the next), a star (the first to
     * every other) or none connected.
     *
     * @return array{list<array{record_id: string, width: float, height: float}>, list<array{from_node_id: string, to_node_id: string}>}
     */
    private function shaped(string $shape, int $n, float $width, float $height): array
    {
        $nodes = [];
        $connections = [];
        for ($k = 0; $k < $n; $k++) {
            $nodes[] = ['record_id' => "n{$k}", 'width' => $width, 'height' => $height];
            if ($k > 0 && $shape !== 'none') {
                $connections[] = ['from_node_id' => $shape === 'chain' ? 'n'.($k - 1) : 'n0', 'to_node_id' => "n{$k}"];
            }
        }

        return [$nodes, $connections];
    }

    /**
     * @param  array<array-key, mixed>  $positions
     * @param  array{nodes: list<array<string, mixed>>, connections: list<array{from_node_id: string, to_node_id: string}>, options: array<string, float>}  $canvas
     */
    private function assertOnePositionPerNode(array $positions, array $canvas, string $context): void
    {
        $ids = array_map(fn (array $n): string => $n['record_id'], $canvas['nodes']);
        $keys = array_map('strval', array_keys($positions));
        sort($ids);
        sort($keys);
        $this->assertSame($ids, $keys, "exactly the nodes get a position: {$context}");
        foreach ($positions as $id => $position) {
            $this->assertIsArray($position, $context);
            $this->assertSame(['x', 'y'], array_keys($position), "{$id}: {$context}");
            foreach ($position as $axis => $value) {
                $this->assertIsFloat($value, "{$id}.{$axis}: {$context}");
                $this->assertTrue(is_finite($value) && abs($value) <= self::STORABLE, "{$id}.{$axis} = ".SeededRandom::show($value).": {$context}");
            }
        }
    }

    /**
     * Every two nodes at least $gap apart on one axis (each node's box: its position and its stored
     * size, $default where it has none). Returns the number of pairs compared.
     *
     * @param  array<array-key, array{x: float, y: float}>  $positions
     * @param  list<array<string, mixed>>  $nodes
     * @param  array{float, float}  $default
     */
    private function assertGap(array $positions, array $nodes, array $default, float $gap, float $tolerance, string $context): int
    {
        $boxes = [];
        foreach ($nodes as $node) {
            $p = $positions[$node['record_id']];
            $boxes[$node['record_id']] = [$p['x'], $p['y'], (float) ($node['width'] ?? $default[0]), (float) ($node['height'] ?? $default[1])];
        }
        $ids = array_keys($boxes);
        $pairs = 0;
        for ($a = 0; $a < count($ids); $a++) {
            for ($b = $a + 1; $b < count($ids); $b++) {
                [$x1, $y1, $w1, $h1] = $boxes[$ids[$a]];
                [$x2, $y2, $w2, $h2] = $boxes[$ids[$b]];
                $gapX = max($x2 - ($x1 + $w1), $x1 - ($x2 + $w2));
                $gapY = max($y2 - ($y1 + $h1), $y1 - ($y2 + $h2));
                $this->assertTrue($gapX >= $gap - $tolerance || $gapY >= $gap - $tolerance,
                    "nodes {$ids[$a]} and {$ids[$b]} closer than {$gap} on both axes (gaps {$gapX}, {$gapY}; boxes "
                    .SeededRandom::show($boxes[$ids[$a]]).' and '.SeededRandom::show($boxes[$ids[$b]])."): {$context}");
                $pairs++;
            }
        }

        return $pairs;
    }

    /**
     * A generated canvas as applyLayout() hands it over: each node's id, position and size (floats,
     * as the model casts them; sometimes missing: 200 x 100), each connection's ends. Sizes up to
     * the API's 800 x 600, or up to $maxSize; spacing up to $maxSpacing.
     *
     * @param  array{float, float}|null  $maxSize
     * @return array{nodes: list<array<string, mixed>>, connections: list<array{from_node_id: string, to_node_id: string}>, options: array<string, float>}
     */
    private function canvas(SeededRandom $r, int $iteration, int $maxNodes, bool $dangling = false, ?int $exactly = null, ?array $maxSize = null, float $maxSpacing = 2000.0): array
    {
        $options = [];
        foreach (self::OPTION_RANGES as $name => [$min, $max]) {
            if ($r->chance(40)) {
                $options[$name] = $r->float($min, $name === 'spacing' ? min($max, $maxSpacing) : $max);
            }
        }
        [$maxWidth, $maxHeight] = $maxSize ?? [800.0, 600.0];

        $n = $exactly ?? match (true) {
            $r->chance(12) => 1,
            $r->chance(10) => 2,
            default => $r->int(3, max(3, min($maxNodes, 3 + intdiv(($iteration + 1) * $maxNodes, 40)))),
        };
        $spot = $r->chance(15) ? [$r->float(-100000, 100000), $r->float(-100000, 100000)] : null;
        $nodes = [];
        $ids = [];
        for ($k = 0; $k < $n; $k++) {
            $id = $r->uuid();
            $ids[] = $id;
            $node = ['record_id' => $id];
            if ($spot !== null) {
                [$node['x'], $node['y']] = $spot;
            } elseif (! $r->chance(5)) {
                $node['x'] = $r->float(-100000, 100000);
                $node['y'] = $r->float(-100000, 100000);
            }
            if (! $r->chance(15)) {
                $node['width'] = $r->chance(5) ? 0.0 : $r->float(min(50.0, $maxWidth), $maxWidth);
                $node['height'] = $r->chance(5) ? 0.0 : $r->float(min(30.0, $maxHeight), $maxHeight);
            }
            $nodes[] = $node;
        }

        $edges = [];
        $edge = function (string $from, string $to) use (&$edges): void {
            $edges[] = ['from_node_id' => $from, 'to_node_id' => $to];
        };
        $shape = $n === 1 ? $r->pick(['none', 'self']) : $r->pick(['none', 'random', 'star', 'chain', 'cycle', 'forest', 'complete', 'tree']);
        switch ($shape) {
            case 'self':
                $edge($ids[0], $ids[0]);
                break;
            case 'random':
                for ($m = $r->int(1, 2 * $n); $m > 0; $m--) {
                    $edge($r->pick($ids), $r->pick($ids));
                }
                break;
            case 'star':
                $center = $r->pick($ids);
                foreach ($ids as $id) {
                    if ($id !== $center) {
                        $r->chance(50) ? $edge($center, $id) : $edge($id, $center);
                    }
                }
                break;
            case 'chain':
            case 'cycle':
                for ($k = 0; $k + 1 < $n; $k++) {
                    $edge($ids[$k], $ids[$k + 1]);
                }
                if ($shape === 'cycle') {
                    $edge($ids[$n - 1], $ids[0]);
                }
                break;
            case 'tree':
                for ($k = 1; $k < $n; $k++) {
                    $edge($ids[$r->int(0, $k - 1)], $ids[$k]);
                }
                break;
            case 'forest':
                // components of consecutive ids, each a chain or a star; some nodes alone
                $k = 0;
                while ($k < $n) {
                    $size = $r->int(1, max(1, intdiv($n, 2)));
                    $group = array_slice($ids, $k, $size);
                    $k += $size;
                    for ($g = 1; $g < count($group); $g++) {
                        $edge($r->chance(50) ? $group[$g - 1] : $group[0], $group[$g]);
                    }
                }
                break;
            case 'complete':
                $limit = min($n, 10);
                for ($a = 0; $a < $limit; $a++) {
                    for ($b = $a + 1; $b < $limit; $b++) {
                        $edge($ids[$a], $ids[$b]);
                    }
                }
                break;
        }
        // duplicates (also reversed) and self-loops, as the canvas can hold them
        if ($edges !== [] && $r->chance(20)) {
            $copy = $r->pick($edges);
            $r->chance(50) ? $edge($copy['from_node_id'], $copy['to_node_id']) : $edge($copy['to_node_id'], $copy['from_node_id']);
        }
        if ($r->chance(15)) {
            $self = $r->pick($ids);
            $edge($self, $self);
        }
        if ($dangling) {
            for ($d = $r->int(1, 3); $d > 0; $d--) {
                $gone = $r->uuid();
                match ($r->int(0, 2)) {
                    0 => $edge($r->pick($ids), $gone),
                    1 => $edge($gone, $r->pick($ids)),
                    default => $edge($gone, $r->uuid()),
                };
            }
        }

        return ['nodes' => $nodes, 'connections' => $r->shuffle($edges), 'options' => $options];
    }

    /**
     * A star of $spokes spokes, each a chain of $depth nodes from the centre: ring k of the radial
     * layout holds $spokes nodes at the same angles as ring k - 1. Nodes 200 x 100, but those
     * named in $sizes.
     *
     * @param  array<string, array{float, float}>  $sizes
     * @return array{list<array{record_id: string, width: float, height: float}>, list<array{from_node_id: string, to_node_id: string}>}
     */
    private function star(int $spokes, int $depth, array $sizes = []): array
    {
        $size = fn (string $id): array => $sizes[$id] ?? self::DEFAULT_SIZE;
        $nodes = [['record_id' => 'center', 'width' => $size('center')[0], 'height' => $size('center')[1]]];
        $connections = [];
        for ($s = 0; $s < $spokes; $s++) {
            $previous = 'center';
            for ($d = 1; $d <= $depth; $d++) {
                $id = "spoke-{$s}-{$d}";
                $nodes[] = ['record_id' => $id, 'width' => $size($id)[0], 'height' => $size($id)[1]];
                $connections[] = ['from_node_id' => $previous, 'to_node_id' => $id];
                $previous = $id;
            }
        }

        return [$nodes, $connections];
    }

    /**
     * A drawing's points as the API stores them: numbers or numeric text, some entries without a
     * coordinate (left out of the bounds), sometimes none at all.
     *
     * @return list<mixed>
     */
    private function points(SeededRandom $r): array
    {
        $points = [];
        for ($p = $r->int(0, 6); $p > 0; $p--) {
            $point = ['x' => $r->float(-100000, 100000), 'y' => $r->float(-100000, 100000)];
            if ($r->chance(20)) {
                $point['x'] = (string) $point['x'];
            }
            if ($r->chance(10)) {
                unset($point[$r->pick(['x', 'y'])]);
            }
            $points[] = $point;
        }

        return $points;
    }
}
