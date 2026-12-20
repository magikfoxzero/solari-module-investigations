<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The force-directed layout's stars and rings by geometry (LayoutService::regularShape(), DECISIONS-8C
 * item 9) beside other records (D8C-E round 2, REVIEW8C-E):
 * - a drawing that fits the canvas keeps the geometry;
 * - one that does not (arrangeComponents() sizes its rows by the tallest component, and a big star or
 *   ring by geometry is taller than the simulation's) is the simulation's drawing of every component,
 *   the drawing before the change, so a canvas that fitted before still fits (applyLayout() refused it
 *   with a 422 otherwise); one that fits in no way comes back as the simulation draws it, off the canvas,
 *   for applyLayout() to refuse;
 * - records whose ids PHP compares as one number ("1" and "01") are told apart: each component its own.
 * Default record size 200 x 100 unless a case says otherwise.
 */
class LayoutForceGeometryOnTheCanvasTest extends TestCase
{
    private LayoutService $layout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->layout = new LayoutService();
    }

    /** @return array<string, array{list<array<string, mixed>>, list<array{from_node_id: string, to_node_id: string}>}> */
    public static function tooTallBesideOthers(): array
    {
        $big = ['width' => 800.0, 'height' => 600.0];
        $ring = [];
        $sides = [];
        for ($i = 0; $i < 130; $i++) {
            $ring[] = ['record_id' => "r{$i}"] + ($i === 0 ? $big : []);
            $sides[] = ['from_node_id' => "r{$i}", 'to_node_id' => 'r'.(($i + 1) % 130)];
        }
        $star = [['record_id' => 'hub'] + $big];
        $spokes = [];
        for ($i = 1; $i < 130; $i++) {
            $star[] = ['record_id' => "leaf{$i}"] + $big;
            $spokes[] = ['from_node_id' => 'hub', 'to_node_id' => "leaf{$i}"];
        }
        $alone = array_map(static fn (int $i): array => ['record_id' => "single{$i}"] + $big, range(1, 70));

        return [
            'a ring of 130 (one record 800 x 600) and 70 unlinked 800 x 600 records' => [[...$ring, ...$alone], $sides],
            'a star of 129 leaves and 70 unlinked records, all 800 x 600' => [[...$star, ...$alone], $spokes],
        ];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array{from_node_id: string, to_node_id: string}> $connections
     */
    #[Test]
    #[DataProvider('tooTallBesideOthers')]
    public function a_star_or_ring_that_would_take_the_canvas_off_its_limits_is_drawn_by_the_simulation(array $nodes, array $connections): void
    {
        $positions = $this->layout->calculateForceDirectedLayout($nodes, $connections);

        $this->assertCount(200, $positions);
        $this->assertTrue($this->layout->withinCanvas($positions), 'on the canvas: largest coordinate '
            .max(array_map(static fn (array $p): float => max(abs($p['x']), abs($p['y'])), $positions)));
        $this->assertSame($this->layout->calculateForceDirectedLayout($nodes, $connections, false), $positions,
            'the simulation\'s drawing of every component');
    }

    #[Test]
    public function a_ring_beside_other_records_that_fits_keeps_its_geometry(): void
    {
        $nodes = array_map(static fn (int $i): array => ['record_id' => "n{$i}"], range(0, 7));
        $sides = array_map(static fn (int $i): array => ['from_node_id' => "n{$i}", 'to_node_id' => 'n'.(($i + 1) % 5)], range(0, 4));
        $positions = $this->layout->calculateForceDirectedLayout($nodes, $sides);

        $this->assertTrue($this->layout->withinCanvas($positions));
        $side = hypot(300.0, 200.0); // regularShape()'s S for 200 x 100 records
        for ($i = 0; $i < 5; $i++) {
            $p = $positions["n{$i}"];
            $q = $positions['n'.(($i + 1) % 5)];
            $this->assertEqualsWithDelta($side, hypot($q['x'] - $p['x'], $q['y'] - $p['y']), 0.03, "side n{$i}");
        }
    }

    #[Test]
    public function a_canvas_that_fits_in_no_way_comes_back_as_the_simulation_draws_it(): void
    {
        // three records of 250,000 x 250,000 (the columns are decimal(10,2): a raw insert can store it) in a
        // path of three: any two must be 250,050 apart on an axis, so one top-left corner is past 100,000
        $huge = ['width' => 250000.0, 'height' => 250000.0];
        $nodes = [['record_id' => 'a'] + $huge, ['record_id' => 'b'] + $huge, ['record_id' => 'c'] + $huge];
        $path = [['from_node_id' => 'a', 'to_node_id' => 'b'], ['from_node_id' => 'b', 'to_node_id' => 'c']];

        $positions = $this->layout->calculateForceDirectedLayout($nodes, $path);

        $this->assertCount(3, $positions);
        $this->assertFalse($this->layout->withinCanvas($positions));
        $this->assertSame($this->layout->calculateForceDirectedLayout($nodes, $path, false), $positions);
    }

    #[Test]
    public function records_whose_ids_php_compares_as_one_number_are_told_apart(): void
    {
        // "1" == "01" in PHP's loose comparison: two triangles, each its own component and drawn as one
        $nodes = array_map(static fn (string $id): array => ['record_id' => $id], ['1', '2', '3', '01', '02', '03']);
        $sides = [];
        foreach ([['1', '2', '3'], ['01', '02', '03']] as $t) {
            foreach ([[0, 1], [1, 2], [2, 0]] as [$a, $b]) {
                $sides[] = ['from_node_id' => $t[$a], 'to_node_id' => $t[$b]];
            }
        }

        $positions = $this->layout->calculateForceDirectedLayout($nodes, $sides);

        $this->assertSame(['1', '2', '3', '01', '02', '03'], array_map('strval', array_keys($positions)));
        $side = hypot(300.0, 200.0);
        foreach ([['1', '2', '3'], ['01', '02', '03']] as $t) {
            foreach ([[0, 1], [1, 2], [2, 0]] as [$a, $b]) {
                $p = $positions[$t[$a]];
                $q = $positions[$t[$b]];
                $this->assertEqualsWithDelta($side, hypot($q['x'] - $p['x'], $q['y'] - $p['y']), 0.03, "{$t[$a]}-{$t[$b]}");
            }
        }
    }
}
