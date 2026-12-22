<?php

namespace NewSolari\Investigations\Services;

use NewSolari\Core\Support\ArrayShape;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Support\StoredNumber;

/**
 * Service for calculating node positions using various layout algorithms.
 *
 * Supported layouts:
 * - Grid: Arranges nodes in a square grid pattern
 * - Hierarchical: Tree structure based on connection depth
 * - Radial: Concentric circles from center node
 * - Timeline: Horizontal arrangement by date/order
 * - Force-directed: Physics simulation with spring forces (a star or a ring: by geometry)
 * - Freeform: Preserves existing positions
 *
 * Node arrays are our stored nodes (their x/y/width/height read with StoredNumber, a logged 500
 * if malformed); options are the caller's validated numbers.
 *
 * Every layout spaces the nodes by each node's stored width and height (owner's answer W4-20;
 * INVEST-2, 2026-12-06): grid, timeline, hierarchical and radial sized every node by the
 * node_width / node_height options (radial by a fixed 200 x 100), so a resized node (the API
 * takes up to 800 x 600) overlapped its neighbours. A node without a stored size counts as
 * DEFAULT_NODE_WIDTH x DEFAULT_NODE_HEIGHT. The options are padding and spacing (optionNames());
 * node_width, node_height, min_gap, canvas_width and canvas_height went, as nothing read them
 * once the sizes are the stored ones (every stored node has one).
 *
 * The positions a layout gives are meant for the canvas, x and y within
 * +-InvestigationNode::POSITION_LIMIT: the timeline's row and a hierarchical level's row wrap at
 * its right edge, and withinCanvas() tells whether a result fits (applyLayout() refuses one that
 * does not, 422, nothing moved). The timeline passed the edge from about 334 default nodes and a
 * hierarchical level from about 250, and the routes then refused (updateNode) or skipped
 * (updateNodePositions) those nodes' moves.
 *
 * @phpstan-type LayoutNode array{record_id: string, ...<string, mixed>}
 * @phpstan-type LayoutConnection array{from_node_id: string, to_node_id: string, ...<string, mixed>}
 * @phpstan-type Position array{x: float, y: float}
 * @phpstan-type SizedPosition array{x: float, y: float, width: float, height: float}
 * @phpstan-type Bounds array{minX: float, minY: float, maxX: float, maxY: float, width: float, height: float}
 */
class LayoutService
{
    /**
     * The size a node without a stored one counts as: investigation_nodes.width / height's column
     * defaults (200 x 100). Every stored node has a size (the columns are NOT NULL and a new node
     * gets its entity type's), so only a caller that passes none meets these.
     */
    public const DEFAULT_NODE_WIDTH = 200.0;

    public const DEFAULT_NODE_HEIGHT = 100.0;

    /**
     * Default layout parameters: the padding before the first node and the spacing between nodes
     * (each layout keeps at least max(30, spacing) between nodes; radial and force-directed keep
     * their own gaps, 30 and 50).
     *
     * @var array<string, float>
     */
    protected array $defaults = [
        'padding' => 50.0,
        'spacing' => 100.0,
    ];

    /**
     * Calculate node positions based on layout algorithm.
     *
     * @param string $layoutType The layout algorithm to use
     * @param list<LayoutNode> $nodes Array of node data
     * @param list<LayoutConnection> $connections Array of connection data
     * @param array<string, float> $options Layout options (optionNames(): padding, spacing; any other key is not read)
     * @return array<string, Position> Node positions keyed by record_id
     */
    public function calculateLayout(string $layoutType, array $nodes, array $connections, array $options = []): array
    {
        if (empty($nodes)) {
            return [];
        }

        // Only connections between the nodes given: the hierarchical and radial layouts walk the
        // connections and placed an end that is not one of these nodes as a node of its own (a
        // position, and a node_count, for a node not on the canvas; INVEST 2026-12-02)
        $nodeIds = [];
        foreach ($nodes as $node) {
            $nodeIds[$node['record_id']] = true;
        }
        $connections = array_values(array_filter($connections,
            fn (array $connection): bool => isset($nodeIds[$connection['from_node_id']], $nodeIds[$connection['to_node_id']])));

        // Merge options with defaults; each node's size is its stored one (the defaults for none)
        $opts = array_merge($this->defaults, $options);
        $padding = $opts['padding'];
        $spacing = $opts['spacing'];
        $nodeWidth = self::DEFAULT_NODE_WIDTH;
        $nodeHeight = self::DEFAULT_NODE_HEIGHT;

        return match ($layoutType) {
            Investigation::LAYOUT_GRID => $this->calculateGridLayout($nodes, $nodeWidth, $nodeHeight, $spacing, $padding),
            Investigation::LAYOUT_HIERARCHICAL => $this->calculateHierarchicalLayout($nodes, $connections, $nodeWidth, $nodeHeight, $spacing, $padding),
            Investigation::LAYOUT_RADIAL => $this->calculateRadialLayout($nodes, $connections, $padding, $nodeWidth, $nodeHeight),
            Investigation::LAYOUT_TIMELINE => $this->calculateTimelineLayout($nodes, $nodeWidth, $nodeHeight, $spacing, $padding),
            Investigation::LAYOUT_FORCE => $this->calculateForceDirectedLayout($nodes, $connections),
            default => $this->preservePositions($nodes),
        };
    }

    /**
     * Preserve existing node positions (freeform layout).
     *
     * @param list<LayoutNode> $nodes
     * @return array<string, Position>
     */
    public function preservePositions(array $nodes): array
    {
        $positions = [];
        foreach ($nodes as $node) {
            $positions[$node['record_id']] = [
                'x' => StoredNumber::of($node, 'x', 0.0),
                'y' => StoredNumber::of($node, 'y', 0.0),
            ];
        }
        return $positions;
    }

    /**
     * A node's stored width and height (StoredNumber: a malformed one is a logged 500), and
     * $defaultWidth / $defaultHeight where it has none.
     *
     * @param LayoutNode $node
     * @return array{float, float}
     */
    protected function nodeSize(array $node, float $defaultWidth, float $defaultHeight): array
    {
        return [StoredNumber::of($node, 'width', $defaultWidth), StoredNumber::of($node, 'height', $defaultHeight)];
    }

    /**
     * Calculate grid layout positions.
     * Arranges nodes in a square grid pattern with guaranteed minimum gap: each column as wide
     * as its widest node and each row as tall as its tallest (stored sizes; $nodeWidth /
     * $nodeHeight for a node without one), max(30, spacing) between them. Every cell was the
     * node_width x node_height option, so a larger node overlapped its neighbours (W4-20).
     *
     * @param array<array-key, LayoutNode> $nodes placed in their order, whatever their keys (OQ-07)
     * @return array<string, Position>
     */
    public function calculateGridLayout(
        array $nodes,
        float $nodeWidth = self::DEFAULT_NODE_WIDTH,
        float $nodeHeight = self::DEFAULT_NODE_HEIGHT,
        float $spacing = 50,
        float $padding = 50
    ): array {
        $positions = [];
        $nodeCount = count($nodes);

        if ($nodeCount === 0) {
            return $positions;
        }

        // Ensure minimum gap of 30px between nodes
        $minGap = max(30, $spacing);
        $columns = max(1, (int) ceil(sqrt($nodeCount)));

        $columnWidths = array_fill(0, $columns, 0.0);
        $rowHeights = [];
        foreach (array_values($nodes) as $index => $node) {
            [$width, $height] = $this->nodeSize($node, $nodeWidth, $nodeHeight);
            $col = $index % $columns;
            $row = intdiv($index, $columns);
            $columnWidths[$col] = max($columnWidths[$col], $width);
            $rowHeights[$row] = max($rowHeights[$row] ?? 0.0, $height);
        }

        // each column starts past the widest node of the one before, each row past the tallest
        $columnX = [];
        $x = $padding;
        foreach ($columnWidths as $col => $width) {
            $columnX[$col] = $x;
            $x += $width + $minGap;
        }
        $rowY = [];
        $y = $padding;
        foreach ($rowHeights as $row => $height) {
            $rowY[$row] = $y;
            $y += $height + $minGap;
        }

        foreach (array_values($nodes) as $index => $node) {
            $positions[$node['record_id']] = [
                'x' => $columnX[$index % $columns],
                'y' => $rowY[intdiv($index, $columns)],
            ];
        }

        return $positions;
    }

    /**
     * Calculate hierarchical layout positions.
     * Places nodes in levels based on connection depth using BFS. Each node takes its stored
     * width (+ 2 gaps) in its level's row, a row wraps at the canvas's right edge into another
     * row of the level, and each row is as tall as its tallest node (+ 3 gaps): W4-20 - every
     * node was the node_width x node_height option, and a level of about 250 default nodes ran
     * past the canvas.
     *
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @return array<string, Position>
     */
    public function calculateHierarchicalLayout(
        array $nodes,
        array $connections,
        float $nodeWidth = self::DEFAULT_NODE_WIDTH,
        float $nodeHeight = self::DEFAULT_NODE_HEIGHT,
        float $spacing = 50,
        float $padding = 50
    ): array {
        $positions = [];

        if (empty($nodes)) {
            return $positions;
        }

        // Build adjacency lists
        $incoming = [];
        $outgoing = [];
        foreach ($connections as $conn) {
            $outgoing[$conn['from_node_id']][] = $conn['to_node_id'];
            $incoming[$conn['to_node_id']][] = $conn['from_node_id'];
        }

        // Find root nodes (no incoming connections)
        $roots = [];
        foreach ($nodes as $node) {
            if (empty($incoming[$node['record_id']])) {
                $roots[] = $node['record_id'];
            }
        }

        // If no roots found, use first node
        if (empty($roots)) {
            $roots[] = $nodes[0]['record_id'];
        }

        // BFS to assign levels
        $levels = [];
        $visited = [];
        $queue = [];
        foreach ($roots as $root) {
            $queue[] = ['id' => $root, 'level' => 0];
        }

        // The queue is read from its head index, never shifted: array_shift() moves every
        // element left, so a wide level made the walk quadratic (as the max() below once per
        // node left over; FIXUP-6, 2026-12-02: 3.1 s for 50,000 nodes, 0.4 s for 20,000). The
        // same nodes in the same order, so the same positions.
        for ($head = 0; $head < count($queue); $head++) {
            $current = $queue[$head];
            $nodeId = $current['id'];
            $level = $current['level'];

            if (isset($visited[$nodeId])) {
                continue;
            }
            $visited[$nodeId] = true;
            $levels[$level][] = $nodeId;

            foreach ($outgoing[$nodeId] ?? [] as $childId) {
                if (!isset($visited[$childId])) {
                    $queue[] = ['id' => $childId, 'level' => $level + 1];
                }
            }
        }

        // Add unvisited nodes to the last level (adding to it leaves it the last)
        $maxLevel = max(array_keys($levels)); // the BFS always placed a root at level 0
        foreach ($nodes as $node) {
            if (!isset($visited[$node['record_id']])) {
                $levels[$maxLevel][] = $node['record_id'];
            }
        }

        $sizes = [];
        foreach ($nodes as $node) {
            $sizes[$node['record_id']] = $this->nodeSize($node, $nodeWidth, $nodeHeight);
        }

        // Calculate positions with generous spacing for connections
        // Ensure minimum 30px gap between nodes
        $minGap = max(30, $spacing);
        $horizontalGap = $minGap * 2; // More room for horizontal connections
        $verticalGap = $minGap * 3; // More room for vertical connections

        ksort($levels);
        $y = $padding;
        foreach ($levels as $nodeIds) {
            $x = $padding;
            $rowHeight = 0.0;
            foreach ($nodeIds as $nodeId) {
                [$width, $height] = $sizes[$nodeId] ?? [$nodeWidth, $nodeHeight]; // (a direct caller's connection to no node)
                // the row ends at the canvas's right edge: the level goes on in a row below
                if ($x > $padding && $x + $width > InvestigationNode::POSITION_LIMIT) {
                    $x = $padding;
                    $y += $rowHeight + $verticalGap;
                    $rowHeight = 0.0;
                }
                $positions[$nodeId] = ['x' => $x, 'y' => $y];
                $x += $width + $horizontalGap;
                $rowHeight = max($rowHeight, $height);
            }
            $y += $rowHeight + $verticalGap;
        }

        return $positions;
    }

    /**
     * Calculate radial layout positions.
     * Places nodes in concentric circles from a center node.
     * Uses BFS to organize nodes by connection depth from center.
     *
     * Spacing comes from each ring's largest stored node ($nodeWidth / $nodeHeight for a node
     * without a size; W4-20: every node was taken as 200 x 100). Nodes the centre's component does
     * not reach share one ring past the last (each had a ring of its own, one node at the top of
     * each: a column of rings that left the canvas from about 375 such nodes).
     *
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @return array<string, Position>
     */
    public function calculateRadialLayout(
        array $nodes,
        array $connections,
        float $padding = 50,
        float $nodeWidth = self::DEFAULT_NODE_WIDTH,
        float $nodeHeight = self::DEFAULT_NODE_HEIGHT
    ): array {
        $positions = [];
        $nodeCount = count($nodes);

        if ($nodeCount === 0) {
            return $positions;
        }

        $centerX = 600 + $padding;
        $centerY = 500 + $padding;
        $minGap = 30;

        $sizes = [];
        foreach ($nodes as $node) {
            $sizes[$node['record_id']] = $this->nodeSize($node, $nodeWidth, $nodeHeight);
        }

        // Build connection maps
        $incoming = [];
        $outgoing = [];
        foreach ($connections as $conn) {
            $incoming[$conn['to_node_id']][] = $conn['from_node_id'];
            $outgoing[$conn['from_node_id']][] = $conn['to_node_id'];
        }

        // Find center node (node with most total connections)
        $centerNode = null;
        $maxConnections = -1;
        foreach ($nodes as $node) {
            $connCount = count($incoming[$node['record_id']] ?? []) + count($outgoing[$node['record_id']] ?? []);
            if ($connCount > $maxConnections) {
                $centerNode = $node['record_id'];
                $maxConnections = $connCount;
            }
        }

        // ($nodes is not empty, so the loop above always picked one: the node with the most
        // connections, else the first)

        // If only one node, place at center
        if ($nodeCount === 1) {
            $positions[$nodes[0]['record_id']] = ['x' => $centerX, 'y' => $centerY];
            return $positions;
        }

        // BFS to organize nodes by ring (distance from center)
        $rings = [];
        $visited = [$centerNode => true];
        $queue = [['id' => $centerNode, 'ring' => 0]];

        // read from its head index, never shifted (as the hierarchical layout's: array_shift()
        // made a wide ring quadratic; FIXUP-6). The same nodes in the same order.
        for ($head = 0; $head < count($queue); $head++) {
            $current = $queue[$head];
            $nodeId = $current['id'];
            $ring = $current['ring'];

            $rings[$ring][] = $nodeId;

            // Add connected nodes to next ring
            $connected = array_merge(
                $outgoing[$nodeId] ?? [],
                $incoming[$nodeId] ?? []
            );

            foreach ($connected as $connId) {
                if (!isset($visited[$connId])) {
                    $visited[$connId] = true;
                    $queue[] = ['id' => $connId, 'ring' => $ring + 1];
                }
            }
        }

        // Add any unvisited nodes on one ring past the last (W4-20: each had a ring of its own,
        // as FIXUP-6 kept it while making the walk linear - one node at the top of each ring, a
        // column that left the canvas from about 375 such nodes)
        $unreached = [];
        foreach ($nodes as $node) {
            if (!isset($visited[$node['record_id']])) {
                $unreached[] = $node['record_id'];
            }
        }
        if ($unreached !== []) {
            $rings[] = $unreached; // the BFS rings are 0..k: this one is k + 1
        }

        // Place center node
        $positions[$centerNode] = ['x' => $centerX, 'y' => $centerY];

        // Each ring's largest node (stored sizes)
        $ringWidth = [];
        $ringHeight = [];
        foreach ($rings as $ring => $nodeIds) {
            $ringWidth[$ring] = 0.0;
            $ringHeight[$ring] = 0.0;
            foreach ($nodeIds as $nodeId) {
                [$width, $height] = $sizes[$nodeId] ?? [$nodeWidth, $nodeHeight];
                $ringWidth[$ring] = max($ringWidth[$ring], $width);
                $ringHeight[$ring] = max($ringHeight[$ring], $height);
            }
        }

        // Two nodes no larger than W x H at least hypot(W + minGap, H + minGap) apart (top-left
        // to top-left, as placed) are $minGap apart on one axis at least: closer on both axes is
        // closer than that corner. So, with W x H the larger node of each pair:
        //  - neighbours in ring k: a chord 2r * sin(pi / n), at least $ownDistance (ring k's W x H);
        //  - ring k from ring k - 1: r_k >= r_(k-1) + $minDistance (the two rings' W x H; the
        //    centre is ring 0, r_0 = 0, and r_1 >= $minDistance);
        //  - rings i < j - 1: r_j - r_i >= s_(i+1) + s_j, each at least the hypot of its own ring's
        //    node, and a + b >= hypot(a, b) covers the larger of the two nodes on each axis.
        // Rings were a fixed 160 apart (less than a node's width: the nodes at 3 and 9 o'clock of
        // consecutive rings overlapped), and a ring pushed out by its node count could land on the
        // next ring (INVEST 2026-12-02, LayoutPropertyTest); every node was 200 x 100 (W4-20).
        ksort($rings);
        $previousRadius = 0.0;
        foreach ($rings as $ring => $nodeIds) {
            if ($ring === 0) continue; // Skip center node

            $width = max($ringWidth[$ring - 1], $ringWidth[$ring]);
            $height = max($ringHeight[$ring - 1], $ringHeight[$ring]);
            $minDistance = hypot($width + $minGap, $height + $minGap);

            // Calculate radius for this ring: past the previous ring
            $radius = $ring === 1
                ? max(300, $width * 1.5 + $minGap, $minDistance) // Start with adequate radius
                : $previousRadius + max($height + $minGap * 2, 150, $minDistance); // Space between rings

            // Ensure radius is large enough so neighbours in the ring keep the distance (and
            // the arc length 2*PI*r / n is > the node's width + two gaps, as before)
            $nodesInRing = count($nodeIds);
            $requiredRadius = ($nodesInRing * ($ringWidth[$ring] + $minGap * 2)) / (2 * M_PI);
            if ($nodesInRing > 1) {
                $ownDistance = hypot($ringWidth[$ring] + $minGap, $ringHeight[$ring] + $minGap);
                $requiredRadius = max($requiredRadius, $ownDistance / (2 * sin(M_PI / $nodesInRing)));
            }
            $radius = max($radius, $requiredRadius);
            $previousRadius = $radius;

            $angleStep = (2 * M_PI) / $nodesInRing;
            $startAngle = -M_PI / 2; // Start at top

            foreach ($nodeIds as $index => $nodeId) {
                $angle = $startAngle + ($index * $angleStep);
                $positions[$nodeId] = [
                    'x' => $centerX + $radius * cos($angle),
                    'y' => $centerY + $radius * sin($angle),
                ];
            }
        }

        return $positions;
    }

    /**
     * Calculate timeline layout positions.
     * Arranges nodes horizontally with guaranteed minimum gap: each node takes its stored width
     * (+ the gap), and the row goes on to the canvas's right edge, then wraps into a row below
     * its tallest node (W4-20: every node was node_width wide, and the row ran past the canvas
     * from about 334 default nodes).
     *
     * @param list<LayoutNode> $nodes
     * @return array<string, Position>
     */
    public function calculateTimelineLayout(
        array $nodes,
        float $nodeWidth = self::DEFAULT_NODE_WIDTH,
        float $nodeHeight = self::DEFAULT_NODE_HEIGHT,
        float $spacing = 50,
        float $padding = 50
    ): array {
        $positions = [];
        $minGap = max(30, $spacing);
        $x = $padding;
        $y = $padding + 100;
        $rowHeight = 0.0;

        foreach ($nodes as $node) {
            [$width, $height] = $this->nodeSize($node, $nodeWidth, $nodeHeight);
            if ($x > $padding && $x + $width > InvestigationNode::POSITION_LIMIT) {
                $x = $padding;
                $y += $rowHeight + $minGap;
                $rowHeight = 0.0;
            }
            $positions[$node['record_id']] = ['x' => $x, 'y' => $y];
            $x += $width + $minGap;
            $rowHeight = max($rowHeight, $height);
        }

        return $positions;
    }

    /**
     * Calculate force-directed layout positions.
     * Uses Fruchterman-Reingold inspired physics simulation optimized for:
     * 1. Evenly spaced web-like distribution (a star or a ring exactly: regularShape()'s geometry, see below)
     * 2. No node overlapping
     * 3. Minimal connection crossings
     * 4. Separate constellations for disconnected components
     *
     * Each node keeps its stored size in the gap (repulsion, enforceMinimumGap(), separateBySweep());
     * a node without one, and the simulation's start area, count DEFAULT_NODE_WIDTH x DEFAULT_NODE_HEIGHT
     * (it was the node_width / node_height options, which no longer exist). The geometry is skipped when
     * $byGeometry is false, or when the arranged drawing leaves the canvas (withinCanvas()): then every
     * component as the simulation draws it, the drawing before D8C-E, so what fitted still fits.
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @return array<string, Position>
     */
    public function calculateForceDirectedLayout(
        array $nodes,
        array $connections,
        bool $byGeometry = true
    ): array {
        $positions = [];
        $nodeCount = count($nodes);
        if ($nodeCount === 0) {
            return $positions;
        }

        // Node dimensions (for a node without a stored size)
        $nodeWidth = self::DEFAULT_NODE_WIDTH;
        $nodeHeight = self::DEFAULT_NODE_HEIGHT;
        $minGap = 50.0; // Comfortable gap between nodes

        // Build adjacency data
        $adjacency = [];
        foreach ($nodes as $node) {
            $adjacency[$node['record_id']] = [];
        }
        foreach ($connections as $conn) {
            $from = $conn['from_node_id'];
            $to = $conn['to_node_id'];
            if (isset($adjacency[$from]) && isset($adjacency[$to])) {
                $adjacency[$from][] = $to;
                $adjacency[$to][] = $from;
            }
        }

        // Find connected components using BFS
        $components = $this->findConnectedComponents($nodes, $adjacency);

        // Lay out each component separately: a star or a ring by geometry, any other by the simulation
        $componentPositions = [];
        $componentBounds = [];
        $geometric = []; // per component: regularShape()'s drawing, or null
        foreach ($components as $componentIndex => $componentNodeIds) {
            // Get nodes for this component
            $componentNodes = array_filter($nodes, function ($node) use ($componentNodeIds) {
                return in_array($node['record_id'], $componentNodeIds, true); // strict: "1" is not "01"
            });
            $componentNodes = array_values($componentNodes);

            // Get connections within this component
            $componentConnections = array_filter($connections, function ($conn) use ($componentNodeIds) {
                return in_array($conn['from_node_id'], $componentNodeIds, true)
                    && in_array($conn['to_node_id'], $componentNodeIds, true);
            });
            $componentConnections = array_values($componentConnections);

            $geometric[$componentIndex] = $byGeometry ? $this->regularShape($componentNodes, $componentConnections, $nodeWidth, $nodeHeight, $minGap) : null;
            $compPositions = $geometric[$componentIndex] ?? $this->layoutSingleComponent(
                $componentNodes,
                $componentConnections,
                $nodeWidth,
                $nodeHeight,
                $minGap
            );

            // Calculate bounds of this component
            $bounds = $this->calculateComponentBounds($compPositions, $componentNodes, $nodeWidth, $nodeHeight);
            $componentPositions[$componentIndex] = $compPositions;
            $componentBounds[$componentIndex] = $bounds;
        }

        // Arrange components so they don't overlap
        $arrangedPositions = $this->arrangeComponents(
            $componentPositions,
            $componentBounds,
            $minGap * 3 // Larger gap between constellations
        );

        // Normalize all positions to start near origin
        $minX = PHP_FLOAT_MAX;
        $minY = PHP_FLOAT_MAX;
        foreach ($arrangedPositions as $pos) {
            $minX = min($minX, $pos['x']);
            $minY = min($minY, $pos['y']);
        }

        $offsetX = 100 - $minX;
        $offsetY = 100 - $minY;

        foreach ($nodes as $node) {
            $id = $node['record_id'];
            $positions[$id] = [
                'x' => round($arrangedPositions[$id]['x'] + $offsetX, 2),
                'y' => round($arrangedPositions[$id]['y'] + $offsetY, 2),
            ];
        }
        $fits = array_filter($geometric) === [] || $this->withinCanvas($positions); // else as the docblock says
        return $fits ? $positions : $this->calculateForceDirectedLayout($nodes, $connections, false);
    }

    /**
     * Find connected components in the graph using BFS.
     *
     * @return list<list<string>> Array of arrays, each containing node IDs in a component
     * @param list<LayoutNode> $nodes
     * @param array<string, list<string>> $adjacency
     */
    protected function findConnectedComponents(array $nodes, array $adjacency): array
    {
        $visited = [];
        $components = [];

        foreach ($nodes as $node) {
            $nodeId = $node['record_id'];

            if (isset($visited[$nodeId])) {
                continue;
            }

            // BFS to find all nodes in this component
            $component = [];
            $queue = [$nodeId];
            $visited[$nodeId] = true;

            while (!empty($queue)) {
                $current = array_shift($queue);
                $component[] = $current;

                foreach ($adjacency[$current] ?? [] as $neighbor) {
                    if (!isset($visited[$neighbor])) {
                        $visited[$neighbor] = true;
                        $queue[] = $neighbor;
                    }
                }
            }

            $components[] = $component;
        }

        // Sort components by size (largest first) for better arrangement
        usort($components, function ($a, $b) {
            return count($b) - count($a);
        });

        return $components;
    }

    /**
     * Layout a single connected component using force-directed algorithm.
     *
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @return array<string, SizedPosition>
     */
    protected function layoutSingleComponent(
        array $nodes,
        array $connections,
        float $nodeWidth,
        float $nodeHeight,
        float $minGap
    ): array {
        $nodeCount = count($nodes);

        if ($nodeCount === 0) {
            return [];
        }

        // Single node - place at origin
        if ($nodeCount === 1) {
            return [
                $nodes[0]['record_id'] => [
                    'x' => 0.0,
                    'y' => 0.0,
                    'width' => StoredNumber::of($nodes[0], 'width', $nodeWidth),
                    'height' => StoredNumber::of($nodes[0], 'height', $nodeHeight),
                ]
            ];
        }

        // Calculate optimal area for this component (the spread the simulation starts from, by the
        // default size; the gap is enforced afterwards with each node's stored size)
        $optimalArea = $nodeCount * ($nodeWidth + $minGap) * ($nodeHeight + $minGap) * 2.5;
        $optimalSize = sqrt($optimalArea);
        $width = max(800, $optimalSize);
        $height = max(600, $optimalSize * 0.75);

        // Fruchterman-Reingold parameters
        $iterations = 400;
        $k = sqrt(($width * $height) / $nodeCount) * 0.85;
        $temperature = $width / 8;
        $cooling = 0.95;

        $centerX = $width / 2;
        $centerY = $height / 2;
        $centerGravity = 0.08; // Gentle pull toward component center

        // Build degree map
        $degree = [];
        foreach ($nodes as $node) {
            $degree[$node['record_id']] = 0;
        }
        foreach ($connections as $conn) {
            if (isset($degree[$conn['from_node_id']])) {
                $degree[$conn['from_node_id']]++;
            }
            if (isset($degree[$conn['to_node_id']])) {
                $degree[$conn['to_node_id']]++;
            }
        }

        // Sort nodes by degree for initial placement
        $sortedNodes = $nodes;
        usort($sortedNodes, function ($a, $b) use ($degree) {
            return ($degree[$b['record_id']] ?? 0) - ($degree[$a['record_id']] ?? 0);
        });

        // Initialize positions in golden angle spiral
        $nodePositions = [];
        $placed = 0;

        foreach ($sortedNodes as $node) {
            $id = $node['record_id'];

            if ($placed === 0) {
                $x = $centerX;
                $y = $centerY;
            } else {
                $radius = 100 + ($placed * 40);
                $angle = $placed * 2.39996; // Golden angle
                $x = $centerX + $radius * cos($angle);
                $y = $centerY + $radius * sin($angle);
            }

            $nodePositions[$id] = [
                'x' => $x,
                'y' => $y,
                'dx' => 0.0,
                'dy' => 0.0,
                'width' => StoredNumber::of($node, 'width', $nodeWidth),
                'height' => StoredNumber::of($node, 'height', $nodeHeight),
            ];
            $placed++;
        }

        // Run force simulation
        for ($iter = 0; $iter < $iterations; $iter++) {
            // Reset displacements
            foreach ($nodePositions as &$pos) {
                $pos['dx'] = 0.0;
                $pos['dy'] = 0.0;
            }
            unset($pos);

            // Repulsive forces between all pairs
            foreach ($nodes as $i => $node1) {
                $id1 = $node1['record_id'];
                $pos1 = &$nodePositions[$id1];

                foreach ($nodes as $j => $node2) {
                    if ($i >= $j) continue;

                    $id2 = $node2['record_id'];
                    $pos2 = &$nodePositions[$id2];

                    $dx = $pos1['x'] - $pos2['x'];
                    $dy = $pos1['y'] - $pos2['y'];
                    $dist = sqrt($dx * $dx + $dy * $dy);

                    if ($dist < 0.01) {
                        $dx = (mt_rand() / mt_getrandmax() - 0.5) * 10;
                        $dy = (mt_rand() / mt_getrandmax() - 0.5) * 10;
                        $dist = sqrt($dx * $dx + $dy * $dy);
                    }

                    $minDist = (($pos1['width'] + $pos2['width']) / 2 + $minGap);
                    $repulsion = ($k * $k) / $dist;

                    if ($dist < $minDist) {
                        $repulsion *= 3.0 * ($minDist / $dist);
                    }

                    $fx = ($dx / $dist) * $repulsion;
                    $fy = ($dy / $dist) * $repulsion;

                    $pos1['dx'] += $fx;
                    $pos1['dy'] += $fy;
                    $pos2['dx'] -= $fx;
                    $pos2['dy'] -= $fy;
                }
                unset($pos2);
            }
            unset($pos1);

            // Attractive forces for connected nodes
            foreach ($connections as $conn) {
                $from = $conn['from_node_id'];
                $to = $conn['to_node_id'];

                if (!isset($nodePositions[$from]) || !isset($nodePositions[$to])) {
                    continue;
                }

                $pos1 = &$nodePositions[$from];
                $pos2 = &$nodePositions[$to];

                $dx = $pos1['x'] - $pos2['x'];
                $dy = $pos1['y'] - $pos2['y'];
                $dist = sqrt($dx * $dx + $dy * $dy);

                if ($dist < 0.01) continue;

                $idealDist = $k * 0.7;
                $minConnDist = (($pos1['width'] + $pos2['width']) / 2 + $minGap);

                if ($dist > $minConnDist) {
                    $attraction = ($dist * $dist) / $k;

                    if ($dist < $idealDist) {
                        $attraction *= 0.3;
                    }

                    $fx = ($dx / $dist) * $attraction;
                    $fy = ($dy / $dist) * $attraction;

                    $pos1['dx'] -= $fx;
                    $pos1['dy'] -= $fy;
                    $pos2['dx'] += $fx;
                    $pos2['dy'] += $fy;
                }

                unset($pos1, $pos2);
            }

            // Center gravity for this component
            foreach ($nodePositions as $id => &$pos) {
                $dx = $centerX - $pos['x'];
                $dy = $centerY - $pos['y'];
                $dist = sqrt($dx * $dx + $dy * $dy);

                if ($dist > 0.01) {
                    $pos['dx'] += $dx * $centerGravity;
                    $pos['dy'] += $dy * $centerGravity;
                }
            }
            unset($pos);

            // Apply displacements
            foreach ($nodePositions as $id => &$pos) {
                $disp = sqrt($pos['dx'] * $pos['dx'] + $pos['dy'] * $pos['dy']);

                if ($disp > 0.01) {
                    $limitedDisp = min($disp, $temperature);
                    $pos['x'] += ($pos['dx'] / $disp) * $limitedDisp;
                    $pos['y'] += ($pos['dy'] / $disp) * $limitedDisp;
                }
            }
            unset($pos);

            $temperature *= $cooling;

            // False positive: PHPStan stops widening the loop's float range after a few passes
            // (it infers >= 81.45 = 100 * 0.95^4). $width >= 800, so the temperature starts at
            // >= 100 and is 100 * 0.95^k after k passes: below 0.5 from k = 104, of 400.
            // @phpstan-ignore smaller.alwaysFalse
            if ($temperature < 0.5) {
                break;
            }
        }

        // Post-processing: enforce minimum gaps within component
        $this->enforceMinimumGap($nodePositions, $nodes, $minGap);

        return $nodePositions;
    }

    /**
     * Calculate bounding box for a component.
     *
     * @param array<string, array{x: float, y: float, width?: float, height?: float}> $positions sizes default to $defaultWidth / $defaultHeight
     * @param list<LayoutNode> $nodes
     * @return Bounds
     */
    protected function calculateComponentBounds(
        array $positions,
        array $nodes,
        float $defaultWidth,
        float $defaultHeight
    ): array {
        $minX = PHP_FLOAT_MAX;
        $minY = PHP_FLOAT_MAX;
        // -PHP_FLOAT_MAX, not PHP_FLOAT_MIN: that is the smallest POSITIVE float, so the bounds
        // of anything entirely at negative coordinates ended at ~0
        $maxX = -PHP_FLOAT_MAX;
        $maxY = -PHP_FLOAT_MAX;

        foreach ($nodes as $node) {
            $id = $node['record_id'];
            if (!isset($positions[$id])) continue;

            $x = $positions[$id]['x'];
            $y = $positions[$id]['y'];
            $w = $positions[$id]['width'] ?? $defaultWidth;
            $h = $positions[$id]['height'] ?? $defaultHeight;

            $minX = min($minX, $x);
            $minY = min($minY, $y);
            $maxX = max($maxX, $x + $w);
            $maxY = max($maxY, $y + $h);
        }

        return [
            'minX' => $minX,
            'minY' => $minY,
            'maxX' => $maxX,
            'maxY' => $maxY,
            'width' => $maxX - $minX,
            'height' => $maxY - $minY,
        ];
    }

    /**
     * Arrange multiple components so they don't overlap.
     * Uses a simple row-based packing algorithm.
     *
     * @param array<int, array<string, SizedPosition>> $componentPositions
     * @param array<int, Bounds> $componentBounds
     * @return array<string, Position>
     */
    protected function arrangeComponents(
        array $componentPositions,
        array $componentBounds,
        float $componentGap
    ): array {
        $allPositions = [];
        $numComponents = count($componentPositions);

        if ($numComponents === 0) {
            return $allPositions;
        }

        // Single component - just normalize to origin
        if ($numComponents === 1) {
            $compPositions = reset($componentPositions);
            $bounds = reset($componentBounds);
            if ($bounds === false) {
                return $allPositions; // one component without bounds: nothing to place
            }

            foreach ($compPositions as $nodeId => $pos) {
                $allPositions[$nodeId] = [
                    'x' => $pos['x'] - $bounds['minX'],
                    'y' => $pos['y'] - $bounds['minY'],
                ];
            }
            return $allPositions;
        }

        // Multiple components - arrange in rows
        // Calculate ideal row width based on total area
        $totalWidth = 0;
        $maxHeight = 0;
        foreach ($componentBounds as $bounds) {
            $totalWidth += $bounds['width'] + $componentGap;
            $maxHeight = max($maxHeight, $bounds['height']);
        }

        // Target roughly square arrangement
        $targetRowWidth = sqrt($totalWidth * $maxHeight) * 1.5;

        // Pack components into rows
        $currentX = 0;
        $currentY = 0;
        $rowHeight = 0;
        $componentIndex = 0;

        foreach ($componentPositions as $compIndex => $compPositions) {
            $bounds = $componentBounds[$compIndex];

            // Check if we need to start a new row
            if ($currentX > 0 && $currentX + $bounds['width'] > $targetRowWidth) {
                $currentX = 0;
                $currentY += $rowHeight + $componentGap;
                $rowHeight = 0;
            }

            // Calculate offset to move component to current position
            $offsetX = $currentX - $bounds['minX'];
            $offsetY = $currentY - $bounds['minY'];

            // Apply offset to all nodes in this component
            foreach ($compPositions as $nodeId => $pos) {
                $allPositions[$nodeId] = [
                    'x' => $pos['x'] + $offsetX,
                    'y' => $pos['y'] + $offsetY,
                ];
            }

            // Update position for next component
            $currentX += $bounds['width'] + $componentGap;
            $rowHeight = max($rowHeight, $bounds['height']);
            $componentIndex++;
        }

        return $allPositions;
    }

    /**
     * Post-processing to enforce minimum gap between all nodes.
     * Uses iterative axis-aligned separation to push overlapping nodes apart.
     * Runs until no overlaps remain.
     *
     * @param array<string, SizedPosition> $nodePositions
     * @param list<LayoutNode> $nodes
     */
    protected function enforceMinimumGap(array &$nodePositions, array $nodes, float $minGap): void
    {
        $maxIterations = 100; // More iterations to ensure complete separation

        for ($iter = 0; $iter < $maxIterations; $iter++) {
            $hasOverlap = false;

            foreach ($nodes as $i => $node1) {
                $id1 = $node1['record_id'];

                foreach ($nodes as $j => $node2) {
                    if ($i >= $j) continue; // Only check each pair once

                    $id2 = $node2['record_id'];

                    // Get current positions and dimensions (copies, written back below)
                    $p1 = $nodePositions[$id1];
                    $p2 = $nodePositions[$id2];
                    $x1 = $p1['x'];
                    $y1 = $p1['y'];
                    $w1 = $p1['width'];
                    $h1 = $p1['height'];

                    $x2 = $p2['x'];
                    $y2 = $p2['y'];
                    $w2 = $p2['width'];
                    $h2 = $p2['height'];

                    // Calculate required separation on each axis
                    // Node 1 right edge + gap should be <= Node 2 left edge (or vice versa)
                    // Node 1 bottom edge + gap should be <= Node 2 top edge (or vice versa)

                    // Calculate the gap between nodes on each axis
                    $gapX = max($x2 - ($x1 + $w1), $x1 - ($x2 + $w2));
                    $gapY = max($y2 - ($y1 + $h1), $y1 - ($y2 + $h2));

                    // If either gap is >= minGap, nodes don't overlap
                    if ($gapX >= $minGap || $gapY >= $minGap) {
                        continue;
                    }

                    // Nodes are overlapping or too close
                    $hasOverlap = true;

                    // Calculate how much to push apart on each axis
                    $pushNeededX = $minGap - $gapX;
                    $pushNeededY = $minGap - $gapY;

                    // Determine push direction based on center positions
                    $centerX1 = $x1 + $w1 / 2;
                    $centerY1 = $y1 + $h1 / 2;
                    $centerX2 = $x2 + $w2 / 2;
                    $centerY2 = $y2 + $h2 / 2;

                    // Push along the axis with less overlap (easier to resolve)
                    // This reduces line crossings by preferring horizontal or vertical separation
                    if ($pushNeededX <= $pushNeededY) {
                        // Push horizontally
                        $pushAmount = ($pushNeededX / 2) + 1;
                        if ($centerX1 < $centerX2) {
                            $p1['x'] -= $pushAmount;
                            $p2['x'] += $pushAmount;
                        } else {
                            $p1['x'] += $pushAmount;
                            $p2['x'] -= $pushAmount;
                        }
                    } else {
                        // Push vertically
                        $pushAmount = ($pushNeededY / 2) + 1;
                        if ($centerY1 < $centerY2) {
                            $p1['y'] -= $pushAmount;
                            $p2['y'] += $pushAmount;
                        } else {
                            $p1['y'] += $pushAmount;
                            $p2['y'] -= $pushAmount;
                        }
                    }
                    $nodePositions[$id1] = $p1;
                    $nodePositions[$id2] = $p2;
                }
            }

            if (!$hasOverlap) {
                break;
            }
        }

        // The pushes above stop after $maxIterations passes: with tens of nodes of the sizes the API
        // allows (up to 800 x 600) pairs were left closer than the gap (INVEST 2026-12-02,
        // LayoutPropertyTest). What they leave is separated for sure.
        if ($hasOverlap) {
            $this->separateBySweep($nodePositions, $minGap);
        }
    }

    /**
     * enforceMinimumGap()'s last resort: in order of x, each node is moved right past every node
     * before it that it is still too close to on both axes. A node placed is never moved again, and
     * a node only moves right past one it was too close to, so it ends at least $minGap from every
     * node before it on one axis, and the sweep ends (at most one move per earlier node).
     *
     * @param array<string, SizedPosition> $nodePositions
     */
    protected function separateBySweep(array &$nodePositions, float $minGap): void
    {
        $order = array_keys($nodePositions);
        usort($order, fn (string $a, string $b): int => [$nodePositions[$a]['x'], $a] <=> [$nodePositions[$b]['x'], $b]);

        $placed = [];
        foreach ($order as $id) {
            $p = $nodePositions[$id];
            do {
                $moved = false;
                foreach ($placed as $other) {
                    $q = $nodePositions[$other];
                    $gapX = max($p['x'] - ($q['x'] + $q['width']), $q['x'] - ($p['x'] + $p['width']));
                    $gapY = max($p['y'] - ($q['y'] + $q['height']), $q['y'] - ($p['y'] + $p['height']));
                    if ($gapX < $minGap && $gapY < $minGap) {
                        $p['x'] = $q['x'] + $q['width'] + $minGap + 1; // + 1 as the pushes above
                        $moved = true;
                    }
                }
            } while ($moved);
            $nodePositions[$id] = $p;
            $placed[] = $id;
        }
    }

    /**
     * Calculate canvas bounds from nodes and drawings.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $drawings
     * @return array{left: float|int, top: float|int, right: float|int, bottom: float|int, width: float|int, height: float|int}
     */
    public function calculateCanvasBounds(array $nodes, array $drawings = []): array
    {
        $minX = PHP_FLOAT_MAX;
        $minY = PHP_FLOAT_MAX;
        // -PHP_FLOAT_MAX, not PHP_FLOAT_MIN: that is the smallest POSITIVE float, so the bounds
        // of anything entirely at negative coordinates ended at ~0
        $maxX = -PHP_FLOAT_MAX;
        $maxY = -PHP_FLOAT_MAX;

        foreach ($nodes as $i => $node) {
            $x = StoredNumber::of($node, 'x', 0.0, "nodes.{$i}");
            $y = StoredNumber::of($node, 'y', 0.0, "nodes.{$i}");
            $width = StoredNumber::of($node, 'width', self::DEFAULT_NODE_WIDTH, "nodes.{$i}");
            $height = StoredNumber::of($node, 'height', self::DEFAULT_NODE_HEIGHT, "nodes.{$i}");

            $minX = min($minX, $x);
            $minY = min($minY, $y);
            $maxX = max($maxX, $x + $width);
            $maxY = max($maxY, $y + $height);
        }

        // a drawing's bounds: InvestigationDrawing::getBoundsAttribute(), null for no points
        foreach ($drawings as $i => $drawing) {
            $bounds = ArrayShape::objectOrNull($drawing, 'bounds');
            if ($bounds !== null) {
                $minX = min($minX, StoredNumber::of($bounds, 'left', $minX, "drawings.{$i}.bounds"));
                $minY = min($minY, StoredNumber::of($bounds, 'top', $minY, "drawings.{$i}.bounds"));
                $maxX = max($maxX, StoredNumber::of($bounds, 'right', $maxX, "drawings.{$i}.bounds"));
                $maxY = max($maxY, StoredNumber::of($bounds, 'bottom', $maxY, "drawings.{$i}.bounds"));
            }
        }

        // Handle empty canvas
        if ($minX === PHP_FLOAT_MAX) {
            return [
                'left' => 0,
                'top' => 0,
                'right' => 1000,
                'bottom' => 800,
                'width' => 1000,
                'height' => 800,
            ];
        }

        return [
            'left' => $minX,
            'top' => $minY,
            'right' => $maxX,
            'bottom' => $maxY,
            'width' => $maxX - $minX,
            'height' => $maxY - $minY,
        ];
    }

    /**
     * The options calculateLayout() takes (each a number): padding and spacing. node_width,
     * node_height, min_gap, canvas_width and canvas_height went (W4-20): the sizes are each
     * node's stored one, and nothing read the other three. applyLayout() reads these names only;
     * any other field of the request is ignored, as every route of the module takes the fields it
     * knows ($request->only() / the validator's validated()).
     *
     * @return list<string>
     */
    public function optionNames(): array
    {
        return array_keys($this->defaults);
    }

    /**
     * The range each option takes: padding and spacing that keep every layout's positions finite
     * (INVEST 2026-12-02: "1e400" was INF). Whether a canvas fits with them is withinCanvas()'s.
     *
     * @var array<string, array{int, int}>
     */
    private const OPTION_RANGES = [
        'padding' => [0, 10000],
        'spacing' => [0, 2000],
    ];

    /**
     * Whether every position lies on the canvas: x and y within
     * +-InvestigationNode::POSITION_LIMIT, the range every route takes for a node's position.
     * applyLayout() refuses a layout that does not fit (422, nothing moved): its positions were
     * stored past that range, so the routes then refused or skipped those nodes' moves (W4-20).
     * NAN and INF are off the canvas too.
     *
     * @param array<array-key, Position> $positions
     */
    public function withinCanvas(array $positions): bool
    {
        $limit = InvestigationNode::POSITION_LIMIT;
        foreach ($positions as $position) {
            // negated: a comparison with NAN is false, so NAN is off the canvas
            if (! (abs($position['x']) <= $limit && abs($position['y']) <= $limit)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The validation rules of calculateLayout()'s options, as applyLayout() checks the request's
     * (each optional). Any number was taken: "1e400" is numeric and became INF (positions that
     * JSON cannot encode, a 500), and a large one gave positions past decimal(10,2), a database
     * error on MySQL (a 500; INVEST 2026-12-02).
     *
     * @return array<string, string>
     */
    public function optionRules(): array
    {
        $rules = [];
        foreach ($this->optionNames() as $name) {
            [$min, $max] = self::OPTION_RANGES[$name] ?? [0, 0];
            $rules[$name] = "nullable|numeric|between:{$min},{$max}";
        }

        return $rules;
    }

    /**
     * The most nodes a layout takes in one request, for the layouts whose cost needs a bound
     * (FIXUP-6, 2026-12-02; INVEST's "Not proved": a 1000-node canvas took minutes of a worker,
     * which any user who may update an investigation could ask for again and again).
     *
     * Force-directed is quadratic per pass: every pair repels in each of its passes (until its
     * temperature falls below 0.5: about 100 to 160 passes), then enforceMinimumGap() checks every
     * pair in each of up to 100 passes, and separateBySweep() may move a node past each one before
     * it. Measured on this machine (2026-12-02, the layout alone, one connected canvas, under the
     * load of other test runs; verification/coverage/investigations.md INVS-09): 100 nodes 0.15-0.25
     * s, 150 nodes 0.3-0.6 s, 200 nodes 0.65-1.2 s, 300 nodes 2.1-3.7 s (each pair costs every pass:
     * 1000 nodes would be about ten times 300's). The cap is 200: about a second at worst, and a
     * canvas of 200 records is past what a force layout keeps readable. Unconnected nodes cost
     * almost nothing (300 of them: 6 ms), but the cap counts every node of the canvas.
     *
     * The other layouts take no cap: one pass over the nodes and connections (grid, timeline and
     * freeform 0.1 s for 50,000 nodes; hierarchical and radial, once their walks were made
     * linear, FIXUP-6: see calculateHierarchicalLayout()).
     *
     * @var array<string, int>
     */
    public const MAX_NODES = [
        Investigation::LAYOUT_FORCE => 200,
    ];

    /**
     * The most nodes $layoutType takes in one request (MAX_NODES), or null when it takes any
     * number. applyLayout() refuses a canvas past it (422).
     */
    public function maxNodes(string $layoutType): ?int
    {
        return self::MAX_NODES[$layoutType] ?? null;
    }

    /**
     * Get valid layout types.
     *
     * @return list<string>
     */
    public function getValidLayoutTypes(): array
    {
        return Investigation::VALID_LAYOUTS;
    }

    /**
     * Check if a layout type is valid.
     */
    public function isValidLayoutType(string $layoutType): bool
    {
        return in_array($layoutType, $this->getValidLayoutTypes());
    }

    /**
     * The force-directed layout's drawing of a component that is exactly a star or exactly a ring
     * (owner, DECISIONS-8C item 9, 2026-12-13): placed by geometry, as the simulation did not draw
     * every size evenly (stars of 10 or more leaves 31% to 40% off one spoke length, the hub up to
     * 9.4 px off the middle; rings of 6, 7 and 9 or more records not regular, some with crossings;
     * REVIEW8-INVFIX). Null for any other component: the simulation (layoutSingleComponent()) lays
     * it out. (At the end of the class so that no line cited above it moves.)
     *
     * The links count as a simple graph: a pair linked twice, or both ways, is one link, and a
     * record's link to itself is none (it pulls nothing in the simulation either).
     * - A star: every record but one (the hub) has exactly one link, and there is at least one such
     *   leaf; the component is connected, so each leaf is linked to the hub and to nothing else. Two
     *   records linked to each other are no star (both have one link: no hub). The hub's centre in
     *   the middle, the leaves' centres evenly on a circle around it: the first leaf listed at the
     *   top (12 o'clock), the others clockwise in the order listed.
     * - A ring: every record has exactly two links; connected, that is one cycle of at least three.
     *   The centres a regular polygon in the ring's order: the first record listed at the top, then
     *   clockwise towards its neighbour listed first.
     *
     * Spacing: with W x H the component's widest and tallest stored sizes (each at least 0) and
     * S = hypot(W + 2 gap, H + 2 gap), every side of a ring is S long, and every spoke of a star is
     * S long unless its leaves need a larger circle to stay S apart (from 7 leaves: the radius is
     * S / (2 sin(pi / n)) for n leaves). Two records no larger than W x H whose centres are at least
     * hypot(W + gap, H + gap) apart are the gap apart on one axis (closer on both axes is closer than
     * that corner), so every two records keep the gap with a gap to spare, and enforceMinimumGap()
     * would have nothing to do. S is about 361 for 200 x 100 records; the simulation's spokes were
     * 336 to 366 and its rings' sides 327 to 337 where it drew them evenly (d8c-e/probe_scale.php).
     * At force-directed's cap (MAX_NODES, 200) of 800 x 600 records the radius is under 36,300: alone, the
     * component stays on the canvas; beside others it may not (calculateForceDirectedLayout() falls back).
     *
     * Each record is found by its place in the order listed (the walk round a ring compares places, not
     * record ids, which PHP turns into integers when numeric); a record listed twice gets null.
     *
     * @param list<LayoutNode> $nodes the component's records
     * @param list<LayoutConnection> $connections the component's links (both ends among $nodes)
     * @return array<string, SizedPosition>|null
     */
    protected function regularShape(array $nodes, array $connections, float $nodeWidth, float $nodeHeight, float $minGap): ?array
    {
        $ids = [];
        $place = [];
        $sizes = [];
        $linked = [];
        $widest = 0.0;
        $tallest = 0.0;
        foreach ($nodes as $i => $node) {
            $ids[$i] = $node['record_id'];
            $place[$node['record_id']] = $i;
            $sizes[$i] = $this->nodeSize($node, $nodeWidth, $nodeHeight);
            $linked[$i] = [];
            $widest = max($widest, $sizes[$i][0]);
            $tallest = max($tallest, $sizes[$i][1]);
        }
        foreach ($connections as $conn) {
            $from = $place[$conn['from_node_id']];
            $to = $place[$conn['to_node_id']];
            if ($from !== $to) {
                $linked[$from][$to] = true;
                $linked[$to][$from] = true;
            }
        }
        $side = hypot($widest + 2 * $minGap, $tallest + 2 * $minGap);

        $leaves = array_keys(array_filter($linked, fn (array $others): bool => count($others) === 1));
        $hubs = array_keys(array_filter($linked, fn (array $others): bool => count($others) !== 1));
        if (count($hubs) === 1 && $leaves !== []) {
            $centre = $hubs[0];
            $circle = $leaves;
            // the spoke S, or more where neighbouring leaves (2r sin(pi / n) apart) need it
            $radius = $side / min(1.0, 2 * sin(M_PI / count($circle)));
        } elseif (array_filter($linked, fn (array $others): bool => count($others) !== 2) === []) {
            $centre = null;
            $circle = [0];
            [$one, $other] = array_keys($linked[0]);
            $next = min($one, $other); // clockwise towards the first record's neighbour listed first
            while ($next !== 0) {
                $circle[] = $next;
                [$one, $other] = array_keys($linked[$next]);
                $next = $one === $circle[count($circle) - 2] ? $other : $one; // the neighbour not just left
            }
            $radius = $side / (2 * sin(M_PI / count($circle)));
        } else {
            return null;
        }

        // centres around (0, 0); arrangeComponents() moves the component to its place
        $positions = [];
        if ($centre !== null) {
            [$width, $height] = $sizes[$centre];
            $positions[$ids[$centre]] = ['x' => -$width / 2, 'y' => -$height / 2, 'width' => $width, 'height' => $height];
        }
        foreach ($circle as $k => $i) {
            $angle = -M_PI / 2 + 2 * M_PI * $k / count($circle);
            [$width, $height] = $sizes[$i];
            $positions[$ids[$i]] = [
                'x' => $radius * cos($angle) - $width / 2,
                'y' => $radius * sin($angle) - $height / 2,
                'width' => $width,
                'height' => $height,
            ];
        }

        return count($positions) === count($nodes) ? $positions : null; // a record listed twice: the simulation
    }
}
