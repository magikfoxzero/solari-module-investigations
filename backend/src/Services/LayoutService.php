<?php

namespace NewSolari\Investigations\Services;

use NewSolari\Core\Support\ArrayShape;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Support\StoredNumber;

/**
 * Service for calculating node positions using various layout algorithms.
 *
 * Supported layouts:
 * - Grid: Arranges nodes in a square grid pattern
 * - Hierarchical: Tree structure based on connection depth
 * - Radial: Concentric circles from center node
 * - Timeline: Horizontal arrangement by date/order
 * - Force-directed: Physics simulation with spring forces
 * - Freeform: Preserves existing positions
 *
 * Node arrays are our stored nodes (their x/y/width/height read with StoredNumber, a logged 500
 * if malformed); options are the caller's validated numbers.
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
     * Default layout parameters.
     * Minimum gap ensures nodes never touch.
     *
     * @var array<string, float>
     */
    protected array $defaults = [
        'padding' => 50.0,
        'node_width' => 200.0,
        'node_height' => 100.0,
        'spacing' => 100.0,
        'min_gap' => 30.0, // Minimum 30px between nodes
        'canvas_width' => 2000.0, // Larger canvas for more room
        'canvas_height' => 1500.0,
    ];

    /**
     * Calculate node positions based on layout algorithm.
     *
     * @param string $layoutType The layout algorithm to use
     * @param list<LayoutNode> $nodes Array of node data
     * @param list<LayoutConnection> $connections Array of connection data
     * @param array<string, float> $options Layout options (optionNames(): padding, node_width, etc.)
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

        // Merge options with defaults
        $opts = array_merge($this->defaults, $options);
        $padding = $opts['padding'];
        $nodeWidth = $opts['node_width'];
        $nodeHeight = $opts['node_height'];
        $spacing = $opts['spacing'];

        return match ($layoutType) {
            Investigation::LAYOUT_GRID => $this->calculateGridLayout($nodes, $nodeWidth, $nodeHeight, $spacing, $padding),
            Investigation::LAYOUT_HIERARCHICAL => $this->calculateHierarchicalLayout($nodes, $connections, $nodeWidth, $nodeHeight, $spacing, $padding),
            Investigation::LAYOUT_RADIAL => $this->calculateRadialLayout($nodes, $connections, $padding),
            Investigation::LAYOUT_TIMELINE => $this->calculateTimelineLayout($nodes, $nodeWidth, $nodeHeight, $spacing, $padding),
            Investigation::LAYOUT_FORCE => $this->calculateForceDirectedLayout($nodes, $connections, $opts),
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
     * Calculate grid layout positions.
     * Arranges nodes in a square grid pattern with guaranteed minimum gap.
     *
     * @param list<LayoutNode> $nodes
     * @return array<string, Position>
     */
    public function calculateGridLayout(
        array $nodes,
        float $nodeWidth = 200,
        float $nodeHeight = 100,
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
        $cellWidth = $nodeWidth + $minGap;
        $cellHeight = $nodeHeight + $minGap;

        foreach ($nodes as $index => $node) {
            $col = $index % $columns;
            $row = (int) floor($index / $columns);

            $positions[$node['record_id']] = [
                'x' => $padding + ($col * $cellWidth),
                'y' => $padding + ($row * $cellHeight),
            ];
        }

        return $positions;
    }

    /**
     * Calculate hierarchical layout positions.
     * Places nodes in levels based on connection depth using BFS.
     *
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @return array<string, Position>
     */
    public function calculateHierarchicalLayout(
        array $nodes,
        array $connections,
        float $nodeWidth = 200,
        float $nodeHeight = 100,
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

        // Calculate positions with generous spacing for connections
        // Ensure minimum 30px gap between nodes
        $minGap = max(30, $spacing);
        $horizontalSpacing = $nodeWidth + $minGap * 2; // More room for horizontal connections
        $levelHeight = $nodeHeight + $minGap * 3; // More room for vertical connections

        foreach ($levels as $level => $nodeIds) {
            // Center nodes within their level
            $levelWidth = count($nodeIds) * $horizontalSpacing;
            $startX = $padding;

            foreach ($nodeIds as $index => $nodeId) {
                $positions[$nodeId] = [
                    'x' => $startX + ($index * $horizontalSpacing),
                    'y' => $padding + ($level * $levelHeight),
                ];
            }
        }

        return $positions;
    }

    /**
     * Calculate radial layout positions.
     * Places nodes in concentric circles from a center node.
     * Uses BFS to organize nodes by connection depth from center.
     *
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @return array<string, Position>
     */
    public function calculateRadialLayout(
        array $nodes,
        array $connections,
        float $padding = 50
    ): array {
        $positions = [];
        $nodeCount = count($nodes);

        if ($nodeCount === 0) {
            return $positions;
        }

        $centerX = 600 + $padding;
        $centerY = 500 + $padding;
        $minGap = 30;
        $nodeWidth = 200;
        $nodeHeight = 100;

        // Calculate minimum radius to prevent overlap
        // For n nodes in a circle, arc length between nodes should be > node width + gap
        $minArcLength = $nodeWidth + $minGap * 2;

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

        // Add any unvisited nodes past the last ring, each on a ring of its own (as before: the
        // last ring's number was looked up again for every such node - max() over every ring, so
        // quadratic in them, 6.8 s for 50,000 unconnected nodes; now counted on; FIXUP-6)
        $maxRing = max(array_keys($rings)); // the BFS always placed the center in ring 0
        foreach ($nodes as $node) {
            if (!isset($visited[$node['record_id']])) {
                $maxRing++;
                $rings[$maxRing][] = $node['record_id'];
            }
        }

        // Place center node
        $positions[$centerNode] = ['x' => $centerX, 'y' => $centerY];

        // Two nodes (of the size assumed here) at least $minDistance apart, centre to centre, are
        // $minGap apart on one axis at least: closer on both axes is closer than the corner
        // (nodeWidth + minGap, nodeHeight + minGap). Every ring is that far from the previous one
        // and every two neighbours in a ring are (a chord of 2r * sin(pi / n)). Rings were a fixed
        // 160 apart (less than a node's width: the nodes at 3 and 9 o'clock of consecutive rings
        // overlapped), and a ring pushed out by its node count could land on the next ring
        // (INVEST 2026-12-02, LayoutPropertyTest).
        $minDistance = hypot($nodeWidth + $minGap, $nodeHeight + $minGap);

        // Place nodes in concentric rings
        $baseRadius = max(300, $nodeWidth * 1.5 + $minGap, $minDistance); // Start with adequate radius
        $ringSpacing = max($nodeHeight + $minGap * 2, 150, $minDistance); // Space between rings

        ksort($rings);
        $previousRadius = 0.0;
        foreach ($rings as $ring => $nodeIds) {
            if ($ring === 0) continue; // Skip center node

            // Calculate radius for this ring: past the previous ring
            $radius = $ring === 1 ? $baseRadius : $previousRadius + $ringSpacing;

            // Ensure radius is large enough so neighbours in the ring keep the distance (and
            // the arc length 2*PI*r / n is > minArcLength, as before)
            $nodesInRing = count($nodeIds);
            $requiredRadius = ($nodesInRing * $minArcLength) / (2 * M_PI);
            if ($nodesInRing > 1) {
                $requiredRadius = max($requiredRadius, $minDistance / (2 * sin(M_PI / $nodesInRing)));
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
     * Arranges nodes horizontally with guaranteed minimum gap.
     *
     * @param list<LayoutNode> $nodes
     * @return array<string, Position>
     */
    public function calculateTimelineLayout(
        array $nodes,
        float $nodeWidth = 200,
        float $nodeHeight = 100,
        float $spacing = 50,
        float $padding = 50
    ): array {
        $positions = [];
        $minGap = max(30, $spacing);
        $timelineY = $padding + 100;
        $startX = $padding;
        $cellWidth = $nodeWidth + $minGap;

        foreach ($nodes as $index => $node) {
            $positions[$node['record_id']] = [
                'x' => $startX + ($index * $cellWidth),
                'y' => $timelineY,
            ];
        }

        return $positions;
    }

    /**
     * Calculate force-directed layout positions.
     * Uses Fruchterman-Reingold inspired physics simulation optimized for:
     * 1. Evenly spaced web-like distribution
     * 2. No node overlapping
     * 3. Minimal connection crossings
     * 4. Separate constellations for disconnected components
     *
     * @param list<LayoutNode> $nodes
     * @param list<LayoutConnection> $connections
     * @param array<string, float> $options
     * @return array<string, Position>
     */
    public function calculateForceDirectedLayout(
        array $nodes,
        array $connections,
        array $options = []
    ): array {
        $positions = [];
        $nodeCount = count($nodes);

        if ($nodeCount === 0) {
            return $positions;
        }

        // Node dimensions
        $nodeWidth = $options['node_width'] ?? 200.0;
        $nodeHeight = $options['node_height'] ?? 100.0;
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

        // Lay out each component separately
        $componentPositions = [];
        $componentBounds = [];

        foreach ($components as $componentIndex => $componentNodeIds) {
            // Get nodes for this component
            $componentNodes = array_filter($nodes, function ($node) use ($componentNodeIds) {
                return in_array($node['record_id'], $componentNodeIds);
            });
            $componentNodes = array_values($componentNodes);

            // Get connections within this component
            $componentConnections = array_filter($connections, function ($conn) use ($componentNodeIds) {
                return in_array($conn['from_node_id'], $componentNodeIds)
                    && in_array($conn['to_node_id'], $componentNodeIds);
            });
            $componentConnections = array_values($componentConnections);

            // Lay out this component
            $compPositions = $this->layoutSingleComponent(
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

        return $positions;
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

        // Calculate optimal area for this component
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
            $width = StoredNumber::of($node, 'width', 200.0, "nodes.{$i}");
            $height = StoredNumber::of($node, 'height', 100.0, "nodes.{$i}");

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
     * The options calculateLayout() takes (each a number).
     *
     * @return list<string>
     */
    public function optionNames(): array
    {
        return array_keys($this->defaults);
    }

    /**
     * The range each option takes: a node no larger than the API lets one be (updateNode:
     * width 50-800, height 30-600), and padding and spacing that keep every layout's positions
     * finite and inside investigation_nodes.x / y (decimal(10,2)) for any canvas of a few
     * thousand nodes. min_gap and the canvas size are taken but no layout reads them.
     *
     * @var array<string, array{int, int}>
     */
    private const OPTION_RANGES = [
        'padding' => [0, 10000],
        'node_width' => [50, 800],
        'node_height' => [30, 600],
        'spacing' => [0, 2000],
        'min_gap' => [0, 1000],
        'canvas_width' => [100, 100000],
        'canvas_height' => [100, 100000],
    ];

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
}
