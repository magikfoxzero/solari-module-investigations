<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * How the force-directed layout draws stars and rings, and spot checks of the simulation that draws
 * every other component (default 200 x 100 records unless a case says otherwise, measured between
 * record centres).
 *
 * A star (one hub linked to each of its leaves, and no other link) and a ring (every record linked to
 * exactly two others: one cycle) are drawn by geometry at every size (LayoutService::regularShape();
 * owner, DECISIONS-8C item 9, 2026-12-13: the simulation drew stars of 10 or more leaves and rings of
 * 6, 7 and 9 or more records unevenly, some rings with crossings - REVIEW8-INVFIX). Checked here:
 * - a star of 2 to 20 leaves: the hub in the middle of its leaves, the leaves at one distance from it,
 *   evenly around it (the hub listed first and linked to its leaves, or listed last and linked from
 *   them);
 * - a ring of 3 to 20 records: a regular polygon - every record at one distance from the middle, every
 *   link one length, no two links crossing (the records listed in the ring's order and linked onwards,
 *   or listed out of it and linked backwards);
 * - where, exactly (to the 0.01 the positions are rounded to): the first leaf (a ring: the first record
 *   listed) at 12 o'clock, the others clockwise in the order listed (a ring: towards the first record's
 *   neighbour listed first), at the radius regularShape() documents for the widest and tallest stored
 *   size (each at least 0);
 * - a link that adds no link - a record's link to itself, a link listed twice or both ways - changes
 *   nothing.
 * The simulation's spot check is a spider (a hub with legs of two records) at the sizes it draws with
 * margin, 2, 3, 5, 6 and 8 legs (at 4 and 9 legs it does not: an observation, not a promise;
 * d8c-e/probe_other.php): the hub in the middle of the legs' ends, the inner and the outer records each
 * at one distance from it, evenly around. A record's link to itself pulls nothing there either.
 * "One distance" within 2% and "evenly around" within 10 degrees of 360 / n: the bounds the simulation
 * was held to (it stops once it has cooled, not at an exact equilibrium).
 */
class LayoutForceShapesTest extends TestCase
{
    private LayoutService $layout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->layout = new LayoutService();
    }

    /** @return array<string, array{int, int}> the number of leaves, the hub's node number */
    public static function stars(): array
    {
        $stars = [];
        foreach (range(2, 20) as $leaves) {
            $stars["{$leaves} leaves, the hub listed first"] = [$leaves, 0];
            $stars["{$leaves} leaves, the hub listed last, linked from its leaves"] = [$leaves, $leaves];
        }

        return $stars;
    }

    #[Test]
    #[DataProvider('stars')]
    public function a_star_has_its_hub_in_the_middle_and_its_leaves_evenly_around_it(int $leafCount, int $hub): void
    {
        $leaves = array_values(array_diff(range(0, $leafCount), [$hub]));
        // listed last, the hub is linked from its leaves: a link counts whichever way it goes
        $spokes = array_map(static fn (int $leaf): array => $hub === 0 ? [$hub, $leaf] : [$leaf, $hub], $leaves);
        $centres = $this->centres($leafCount + 1, $spokes);
        $hubCentre = $centres["n{$hub}"];
        $leafCentres = array_map(static fn (int $leaf): array => $centres["n{$leaf}"], $leaves);

        $middle = [array_sum(array_column($leafCentres, 0)) / $leafCount, array_sum(array_column($leafCentres, 1)) / $leafCount];
        $this->assertLessThan(5.0, hypot($hubCentre[0] - $middle[0], $hubCentre[1] - $middle[1]), 'the hub in the middle');

        $this->assertOneLength(array_map(static fn (array $c): float => hypot($c[0] - $hubCentre[0], $c[1] - $hubCentre[1]), $leafCentres),
            'leaves at one distance from the hub');
        $this->assertEvenlyAround($leafCentres, $hubCentre, 'leaves evenly around the hub');
    }

    /** @return array<string, array{list<int>, bool}> the ring's node numbers in its order, whether linked backwards */
    public static function rings(): array
    {
        $rings = [];
        foreach (range(3, 20) as $n) {
            $rings["{$n} records in the ring's order"] = [range(0, $n - 1), false];
            // listed 0, 1, 2, ... but linked 0-2-4-...-1-3-...-0, each link from the later record to the earlier
            $even = array_filter(range(0, $n - 1), static fn (int $i): bool => $i % 2 === 0);
            $rings["{$n} records listed out of the ring's order"] = [[...$even, ...array_diff(range(0, $n - 1), $even)], true];
        }

        return $rings;
    }

    /** @param list<int> $ring */
    #[Test]
    #[DataProvider('rings')]
    public function a_ring_is_drawn_as_a_regular_polygon(array $ring, bool $backwards): void
    {
        $n = count($ring);
        $edges = $this->ringEdges($ring, $backwards);
        $centres = $this->centres($n, $edges);

        $middle = [array_sum(array_column($centres, 0)) / $n, array_sum(array_column($centres, 1)) / $n];
        $this->assertOneLength(array_map(static fn (array $c): float => hypot($c[0] - $middle[0], $c[1] - $middle[1]), array_values($centres)),
            'every record at one distance from the middle');
        $this->assertOneLength(array_map(static fn (array $e): float => hypot(
            $centres["n{$e[0]}"][0] - $centres["n{$e[1]}"][0], $centres["n{$e[0]}"][1] - $centres["n{$e[1]}"][1]), $edges), 'every link one length');

        $crossing = [];
        foreach ($edges as $k => [$a, $b]) {
            foreach ($edges as $l => [$c, $d]) {
                if ($l > $k && array_intersect([$a, $b], [$c, $d]) === []
                    && $this->cross($centres["n{$a}"], $centres["n{$b}"], $centres["n{$c}"], $centres["n{$d}"])) {
                    $crossing[] = "{$a}-{$b} x {$c}-{$d}";
                }
            }
        }
        $this->assertSame([], $crossing, 'no two links cross');
    }

    /**
     * Where regularShape() puts a star's leaves or a ring's records: around the hub's centre (a ring:
     * the middle), the k-th of n at -90 + 360 k / n degrees (clockwise, the y axis pointing down), at
     * the radius it documents: with S = hypot(W + 100, H + 100), W x H the widest and tallest stored
     * size (each at least 0), a ring's radius is S / (2 sin(pi / n)) and a star's S / min(1, 2 sin(pi / n)).
     *
     * @return array<string, array{int, list<array{int, int}>, array<int, array{float, float}>, ?int, list<int>, float}>
     *         the number of records, the links, the stored sizes (none: 200 x 100), the hub (a ring: none),
     *         the records round the circle in their order, S
     */
    public static function placements(): array
    {
        $s = hypot(300.0, 200.0);

        return [
            'a star of 2 leaves (a path of three), the hub listed between them' => [3, [[1, 0], [1, 2]], [], 1, [0, 2], $s],
            'a star of 3 leaves' => [4, [[0, 1], [0, 2], [0, 3]], [], 0, [1, 2, 3], $s],
            'a star of 6 leaves' => [7, array_map(static fn (int $l): array => [0, $l], range(1, 6)), [], 0, range(1, 6), $s],
            'a star of 7 leaves, further out for its leaves' => [8, array_map(static fn (int $l): array => [0, $l], range(1, 7)), [], 0, range(1, 7), $s],
            'a star of 12 leaves, the hub listed last' => [13, array_map(static fn (int $l): array => [$l, 12], range(0, 11)), [], 12, range(0, 11), $s],
            'a star of 5 leaves, one 800 x 600, the hub 50 x 30' => [6, array_map(static fn (int $l): array => [0, $l], range(1, 5)),
                [0 => [50.0, 30.0], 3 => [800.0, 600.0]], 0, range(1, 5), hypot(900.0, 700.0)],
            'a star of 3 leaves, every record 0 x 0' => [4, [[0, 1], [0, 2], [0, 3]],
                array_fill(0, 4, [0.0, 0.0]), 0, [1, 2, 3], hypot(100.0, 100.0)],
            // the columns are signed decimal(10,2) with no CHECK: a raw insert can store a width below 0
            'a star of 4 leaves, every width -500 (a raw insert): W counts as 0' => [5, array_map(static fn (int $l): array => [0, $l], range(1, 4)),
                array_fill(0, 5, [-500.0, 100.0]), 0, range(1, 4), hypot(100.0, 200.0)],
            'a ring of 3' => [3, [[0, 1], [1, 2], [2, 0]], [], null, [0, 1, 2], $s],
            'a ring of 4' => [4, [[0, 1], [1, 2], [2, 3], [3, 0]], [], null, [0, 1, 2, 3], $s],
            // 0's links: to 3 listed first, but 2 is the neighbour listed first
            'a ring of 4 whose first record is linked first to its neighbour listed later' => [4, [[0, 3], [3, 1], [1, 2], [2, 0]], [], null, [0, 2, 1, 3], $s],
            'a ring of 9 listed out of its order' => [9, [[2, 0], [4, 2], [6, 4], [8, 6], [1, 8], [3, 1], [5, 3], [7, 5], [0, 7]], [], null,
                [0, 2, 4, 6, 8, 1, 3, 5, 7], $s],
            'a ring of 5, one 800 x 600 and one 0 x 0' => [5, [[0, 1], [1, 2], [2, 3], [3, 4], [4, 0]],
                [0 => [800.0, 600.0], 1 => [0.0, 0.0]], null, [0, 1, 2, 3, 4], hypot(900.0, 700.0)],
        ];
    }

    /**
     * @param list<array{int, int}> $edges
     * @param array<int, array{float, float}> $sizes
     * @param list<int> $circle
     */
    #[Test]
    #[DataProvider('placements')]
    public function stars_and_rings_are_placed_clockwise_from_12_o_clock_at_the_documented_radius(
        int $n, array $edges, array $sizes, ?int $hub, array $circle, float $side): void
    {
        $centres = $this->centres($n, $edges, $sizes);
        $count = count($circle);
        $radius = $hub === null ? $side / (2 * sin(M_PI / $count)) : $side / min(1.0, 2 * sin(M_PI / $count));
        $middle = $hub === null
            ? [array_sum(array_column($centres, 0)) / $n, array_sum(array_column($centres, 1)) / $n]
            : $centres["n{$hub}"];

        foreach ($circle as $k => $record) {
            $angle = -M_PI / 2 + 2 * M_PI * $k / $count;
            $this->assertEqualsWithDelta([$middle[0] + $radius * cos($angle), $middle[1] + $radius * sin($angle)], $centres["n{$record}"], 0.02,
                "n{$record}, number {$k} clockwise from 12 o'clock, radius {$radius}: ".json_encode($centres));
        }
    }

    #[Test]
    public function a_link_that_adds_no_link_changes_nothing(): void
    {
        // A star or a ring is recognised by who is linked to whom: a link listed twice or both ways is one
        // link, and a record's link to itself none (the simulation: it pulls nothing, wherever it is listed).
        $spokes = array_map(static fn (int $leaf): array => [0, $leaf], range(1, 6));
        $plain = $this->centres(7, $spokes);
        foreach ([
            'a link to itself listed first' => [[0, 0], ...$spokes],
            'a link to itself listed last' => [...$spokes, [0, 0]],
            'a leaf\'s link to itself' => [...$spokes, [3, 3]],
            'a spoke listed twice' => [...$spokes, [0, 4]],
            'a spoke listed both ways' => [...$spokes, [4, 0]],
        ] as $case => $edges) {
            $this->assertSame($plain, $this->centres(7, $edges), "a star of 6: {$case}");
        }

        $sides = $this->ringEdges(range(0, 4), false);
        $plain = $this->centres(5, $sides);
        foreach (['a link to itself' => [...$sides, [2, 2]], 'a side listed both ways' => [...$sides, [1, 0]]] as $case => $edges) {
            $this->assertSame($plain, $this->centres(5, $edges), "a ring of 5: {$case}");
        }

        // the simulation's spider: the hub already has the most links, so the order the simulation starts
        // the records in, by number of links, stays too
        $legs = $this->spiderEdges(3);
        $plain = $this->centres(7, $legs);
        foreach (['listed first' => [[0, 0], ...$legs], 'listed last' => [...$legs, [0, 0]]] as $case => $edges) {
            $this->assertSame($plain, $this->centres(7, $edges), "a spider of 3 legs, the hub's link to itself {$case}");
        }
    }

    /** @return array<string, array{int}> the number of legs */
    public static function spiders(): array
    {
        return ['2 legs (a path of five)' => [2], '3 legs' => [3], '5 legs' => [5], '6 legs' => [6], '8 legs' => [8]];
    }

    #[Test]
    #[DataProvider('spiders')]
    public function the_simulation_draws_a_spider_of_2_3_5_6_or_8_legs_with_its_hub_in_the_middle_and_its_legs_evenly_around_it(int $legs): void
    {
        $centres = $this->centres(1 + 2 * $legs, $this->spiderEdges($legs));
        $hub = $centres['n0'];
        $inner = array_map(static fn (int $j): array => $centres['n'.(1 + $j)], range(0, $legs - 1));
        $outer = array_map(static fn (int $j): array => $centres['n'.(1 + $legs + $j)], range(0, $legs - 1));

        $middle = [array_sum(array_column($outer, 0)) / $legs, array_sum(array_column($outer, 1)) / $legs];
        $this->assertLessThan(5.0, hypot($hub[0] - $middle[0], $hub[1] - $middle[1]), 'the hub in the middle of the legs\' ends');
        foreach (['inner' => $inner, 'outer' => $outer] as $which => $ring) {
            $this->assertOneLength(array_map(static fn (array $c): float => hypot($c[0] - $hub[0], $c[1] - $hub[1]), $ring),
                "the {$which} records at one distance from the hub");
            $this->assertEvenlyAround($ring, $hub, "the {$which} records evenly around the hub");
        }
    }

    /** @param list<float> $lengths */
    private function assertOneLength(array $lengths, string $context): void
    {
        $mean = array_sum($lengths) / count($lengths);
        $this->assertGreaterThan(0.0, $mean, $context);
        foreach ($lengths as $length) {
            $this->assertEqualsWithDelta($mean, $length, 0.02 * $mean, "{$context}: ".json_encode($lengths));
        }
    }

    /**
     * @param list<array{float, float}> $points
     * @param array{float, float} $around
     */
    private function assertEvenlyAround(array $points, array $around, string $context): void
    {
        $angles = array_map(static fn (array $c): float => rad2deg(atan2($c[1] - $around[1], $c[0] - $around[0])), $points);
        sort($angles);
        $angles[] = $angles[0] + 360;
        for ($i = 0; $i < count($points); $i++) {
            $this->assertEqualsWithDelta(360 / count($points), $angles[$i + 1] - $angles[$i], 10.0, "{$context}: ".json_encode($angles));
        }
    }

    /**
     * @param list<int> $ring node numbers in the ring's order
     * @return list<array{int, int}>
     */
    private function ringEdges(array $ring, bool $backwards): array
    {
        $edges = [];
        foreach ($ring as $k => $node) {
            $next = $ring[($k + 1) % count($ring)];
            $edges[] = $backwards ? [$next, $node] : [$node, $next];
        }

        return $edges;
    }

    /**
     * A hub (node 0) with $legs legs of two records: leg j is 0 - (1 + j) - (1 + $legs + j).
     *
     * @return list<array{int, int}>
     */
    private function spiderEdges(int $legs): array
    {
        $edges = [];
        for ($j = 0; $j < $legs; $j++) {
            $edges[] = [0, 1 + $j];
            $edges[] = [1 + $j, 1 + $legs + $j];
        }

        return $edges;
    }

    /**
     * @param list<array{int, int}> $edges node numbers
     * @param array<int, array{float, float}> $sizes node number => its stored width and height (none: no stored size, 200 x 100)
     * @return array<string, array{float, float}> node id => its centre in the force layout
     */
    private function centres(int $n, array $edges, array $sizes = []): array
    {
        $nodes = [];
        for ($i = 0; $i < $n; $i++) {
            $nodes[] = ['record_id' => "n{$i}", 'x' => 0, 'y' => 0] + (isset($sizes[$i]) ? ['width' => $sizes[$i][0], 'height' => $sizes[$i][1]] : []);
        }
        $connections = array_map(static fn (array $e): array => ['from_node_id' => "n{$e[0]}", 'to_node_id' => "n{$e[1]}"], $edges);
        $centres = [];
        foreach ($this->layout->calculateForceDirectedLayout($nodes, $connections) as $id => $position) {
            [$width, $height] = $sizes[(int) substr((string) $id, 1)] ?? [200.0, 100.0];
            $centres[$id] = [$position['x'] + $width / 2, $position['y'] + $height / 2];
        }
        $this->assertCount($n, $centres);

        return $centres;
    }

    /** whether segments pq and rs cross (properly) */
    private function cross(array $p, array $q, array $r, array $s): bool
    {
        $o = static fn (array $a, array $b, array $c): float => ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);

        return $o($p, $q, $r) * $o($p, $q, $s) < 0 && $o($r, $s, $p) * $o($r, $s, $q) < 0;
    }
}
