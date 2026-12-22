<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * How the force-directed layout arranges its constellations (calculateForceDirectedLayout(): "4.
 * Separate constellations for disconnected components"; arrangeComponents(): row-based packing):
 * - each connected component is laid out on its own, the largest first; an unconnected node is a
 *   component of one, at its own corner;
 * - the components go in rows, 150 apart (three times the 50 gap), left to right; a component
 *   starts a new row, 150 below the row's tallest, when it would end past the target row width
 *   1.5 x sqrt(total width x tallest height), the total width counting each component's width + 150,
 *   unless it is the row's first;
 * - the whole is moved so that its top-left corner is at (100, 100), every coordinate rounded to
 *   2 decimals, whatever the stored sizes (negative ones the columns hold included); a row is never
 *   less than 0 tall;
 * - a connection to a node not given changes nothing.
 */
class LayoutForceConstellationsTest extends TestCase
{
    private LayoutService $layout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->layout = new LayoutService();
    }

    #[Test]
    public function unconnected_nodes_are_packed_in_rows_from_100_100_rounded_to_two_decimals(): void
    {
        // total width 350.123 + 3 x 350, tallest 100.456: the target row is 1.5 x sqrt(1400.123 x 100.456)
        // = 562.55, so two nodes a row (b ends at 550.123, c would end at 900.123)
        $nodes = [$this->node('a', 200.123, 100.456), $this->node('b'), $this->node('c'), $this->node('d')];

        $this->assertSame([
            'a' => ['x' => 100.0, 'y' => 100.0],
            'b' => ['x' => 450.12, 'y' => 100.0],
            'c' => ['x' => 100.0, 'y' => 350.46],
            'd' => ['x' => 450.0, 'y' => 350.46],
        ], $this->layout->calculateForceDirectedLayout($nodes, []));
    }

    #[Test]
    public function a_component_ending_exactly_on_the_target_row_width_stays_in_the_row(): void
    {
        // total width 350 + 400 + 850 = 1600, tallest 100: the target is 1.5 x sqrt(160000) = 600, and b
        // ends at 350 + 250 = 600
        $nodes = [$this->node('a'), $this->node('b', 250), $this->node('c', 700)];

        $this->assertSame([
            'a' => ['x' => 100.0, 'y' => 100.0],
            'b' => ['x' => 450.0, 'y' => 100.0],
            'c' => ['x' => 100.0, 'y' => 350.0],
        ], $this->layout->calculateForceDirectedLayout($nodes, []));
    }

    #[Test]
    public function the_largest_component_comes_first_and_the_others_follow_it_in_their_order(): void
    {
        $nodes = [$this->node('c'), $this->node('a'), $this->node('b'), $this->node('d')];

        $positions = $this->layout->calculateForceDirectedLayout($nodes, [$this->edge('a', 'b')]);

        $this->assertSame(['c', 'a', 'b', 'd'], array_keys($positions));
        // the pair's box, as placed: its corner at (100, 100)
        $left = min($positions['a']['x'], $positions['b']['x']);
        $top = min($positions['a']['y'], $positions['b']['y']);
        $right = max($positions['a']['x'], $positions['b']['x']) + 200;
        $bottom = max($positions['a']['y'], $positions['b']['y']) + 100;
        $this->assertSame([100.0, 100.0], [$left, $top], 'the pair first, at the corner');
        // c next: right of the pair in its row, or the first of the next row
        $this->assertNextComponent($positions['c'], $right + 150, 100.0, 100.0, $bottom + 150, 'c after the pair');
        // d after c: right of c in its row, or the first of the next row
        $sameRow = abs($positions['d']['y'] - $positions['c']['y']) <= 0.02 && abs($positions['d']['x'] - ($positions['c']['x'] + 350)) <= 0.02;
        $nextRow = $positions['d']['x'] === 100.0 && $positions['d']['y'] > $positions['c']['y'];
        $this->assertTrue($sameRow || $nextRow, 'd after c: '.json_encode($positions));
    }

    #[Test]
    public function a_connection_to_a_node_not_given_changes_nothing(): void
    {
        $nodes = [$this->node('a'), $this->node('b')];

        // the target row is 1.5 x sqrt(700 x 100) = 396.86: b goes below a
        $expected = ['a' => ['x' => 100.0, 'y' => 100.0], 'b' => ['x' => 100.0, 'y' => 350.0]];
        $this->assertSame($expected, $this->layout->calculateForceDirectedLayout($nodes, []));
        $this->assertSame($expected, $this->layout->calculateForceDirectedLayout($nodes, [$this->edge('b', 'ghost')]));
    }

    /**
     * The stored sizes the API refuses but the columns hold (decimal(10,2), signed, no CHECK; a raw
     * insert): with a negative width the components after it are placed left of the row's start. A
     * size that is not finite is no row: SQLite can store one, but StoredNumber::of() refuses it (OQ-06).
     *
     * @return array<string, array{0: list<array<string, mixed>>, 1?: list<array{from_node_id: string, to_node_id: string}>}>
     */
    public static function storedSizes(): array
    {
        $node = fn (string $id, ?float $width = null, ?float $height = null): array => array_filter(
            ['record_id' => $id, 'x' => 0, 'y' => 0, 'width' => $width, 'height' => $height], fn ($v): bool => $v !== null);

        return [
            'the default size' => [[$node('a'), $node('b'), $node('c')]],
            'zero sizes' => [[$node('a', 0, 0), $node('b', 0, 0), $node('c', 0, 0)]],
            'negative widths' => [[$node('a', -500), $node('b', -500), $node('c')]],
            'negative heights' => [[$node('a', null, -100), $node('b', null, -100), $node('c')]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array{from_node_id: string, to_node_id: string}> $connections
     */
    #[Test]
    #[DataProvider('storedSizes')]
    public function the_top_left_corner_is_at_100_100_whatever_the_stored_sizes(array $nodes, array $connections = []): void
    {
        $positions = $this->layout->calculateForceDirectedLayout($nodes, $connections);

        $this->assertSame([100.0, 100.0], [$this->lowest($positions, 'x'), $this->lowest($positions, 'y')], var_export($positions, true));
    }

    #[Test]
    public function a_row_is_never_less_than_0_tall(): void
    {
        // stored heights below 0 (a raw insert): the tallest counts as 0, so the target row is 0 wide and
        // each component starts a row of its own, each 0 + 150 below the last
        $nodes = [$this->node('a', null, -100), $this->node('b', null, -100), $this->node('c', null, -100)];

        $positions = $this->layout->calculateForceDirectedLayout($nodes, []);

        $this->assertSame([100.0, 100.0, 100.0], array_column($positions, 'x'), 'each the first of its row');
        $this->assertSame([150.0, 150.0], [$positions['b']['y'] - $positions['a']['y'], $positions['c']['y'] - $positions['b']['y']], 'the rows 150 apart');
    }

    /**
     * the smallest coordinate on one axis that is a number (INF where none is)
     *
     * @param array<string, array{x: float, y: float}> $positions
     */
    private function lowest(array $positions, string $axis): float
    {
        $numbers = array_filter(array_column($positions, $axis), is_finite(...));

        return $numbers === [] ? INF : min($numbers);
    }

    /** @param array{x: float, y: float} $position */
    private function assertNextComponent(array $position, float $inRowX, float $inRowY, float $nextRowX, float $nextRowY, string $context): void
    {
        $inRow = abs($position['x'] - $inRowX) <= 0.02 && abs($position['y'] - $inRowY) <= 0.02;
        $nextRow = abs($position['x'] - $nextRowX) <= 0.02 && abs($position['y'] - $nextRowY) <= 0.02;
        $this->assertTrue($inRow || $nextRow, "{$context}: at ".json_encode($position)
            ." - expected ({$inRowX}, {$inRowY}) or ({$nextRowX}, {$nextRowY})");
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
}
