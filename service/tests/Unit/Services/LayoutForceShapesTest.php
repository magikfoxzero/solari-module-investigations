<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The force-directed layout's "evenly spaced web-like distribution" (calculateForceDirectedLayout()'s
 * docblock), on the two shapes where that has one meaning (default 200 x 100 nodes, measured between
 * node centres). These are spot checks at the sizes where the layout holds the shape with margin, not
 * a promise for every size:
 * - a star of 3 to 8 leaves: the hub in the middle of its leaves, the leaves at one distance from it,
 *   evenly around it (whether the hub is listed first or last). The layout holds this within 0.23% of
 *   the distance. At 9 leaves it reaches 1.77% against the 2% bound, a margin too thin to tell a
 *   regression from a retune, so 9 is not checked; from 10 leaves on the leaves are not at one
 *   distance (31% to 40% at 10 to 12);
 * - a ring of 3, 4, 5 or 8 nodes: drawn as a regular polygon - every node at one distance from the
 *   middle, every connection one length, no two connections crossing (within 0.43%). Rings of 6, 7
 *   and 9 to 16 nodes are not drawn regular (some with crossings).
 * The sizes left out are an owner's question (BACKLOG, REVIEW8-INVFIX 2026-12-13).
 * "One distance" within 2% (the simulation stops once it has cooled, not at an exact equilibrium);
 * "evenly around" within 10 degrees of 360 / n. And a record's link to itself pulls nothing.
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
        foreach (range(3, 8) as $leaves) {
            $stars["{$leaves} leaves, the hub listed first"] = [$leaves, 0];
            $stars["{$leaves} leaves, the hub listed last"] = [$leaves, $leaves];
        }

        return $stars;
    }

    #[Test]
    #[DataProvider('stars')]
    public function a_star_of_3_to_8_leaves_has_its_hub_in_the_middle_and_its_leaves_evenly_around_it(int $leafCount, int $hub): void
    {
        $leaves = array_values(array_diff(range(0, $leafCount), [$hub]));
        $centres = $this->centres($leafCount + 1, array_map(static fn (int $leaf): array => [$hub, $leaf], $leaves));
        $hubCentre = $centres["n{$hub}"];
        $leafCentres = array_map(static fn (int $leaf): array => $centres["n{$leaf}"], $leaves);

        $middle = [array_sum(array_column($leafCentres, 0)) / $leafCount, array_sum(array_column($leafCentres, 1)) / $leafCount];
        $this->assertLessThan(5.0, hypot($hubCentre[0] - $middle[0], $hubCentre[1] - $middle[1]), 'the hub in the middle');

        $this->assertOneLength(array_map(static fn (array $c): float => hypot($c[0] - $hubCentre[0], $c[1] - $hubCentre[1]), $leafCentres),
            'leaves at one distance from the hub');

        $angles = array_map(static fn (array $c): float => rad2deg(atan2($c[1] - $hubCentre[1], $c[0] - $hubCentre[0])), $leafCentres);
        sort($angles);
        $angles[] = $angles[0] + 360;
        for ($i = 0; $i < $leafCount; $i++) {
            $this->assertEqualsWithDelta(360 / $leafCount, $angles[$i + 1] - $angles[$i], 10.0, 'leaves evenly around the hub '.json_encode($angles));
        }
    }

    /** @return array<string, array{int}> the number of nodes */
    public static function rings(): array
    {
        return ['3 nodes' => [3], '4 nodes' => [4], '5 nodes' => [5], '8 nodes' => [8]];
    }

    #[Test]
    #[DataProvider('rings')]
    public function a_ring_of_3_4_5_or_8_nodes_is_drawn_as_a_regular_polygon(int $n): void
    {
        $edges = array_map(static fn (int $i): array => [$i, ($i + 1) % $n], range(0, $n - 1));
        $centres = $this->centres($n, $edges);

        $middle = [array_sum(array_column($centres, 0)) / $n, array_sum(array_column($centres, 1)) / $n];
        $this->assertOneLength(array_map(static fn (array $c): float => hypot($c[0] - $middle[0], $c[1] - $middle[1]), $centres),
            'every node at one distance from the middle');
        $this->assertOneLength(array_map(static fn (array $e): float => hypot(
            $centres["n{$e[0]}"][0] - $centres["n{$e[1]}"][0], $centres["n{$e[0]}"][1] - $centres["n{$e[1]}"][1]), $edges), 'every connection one length');

        $crossing = [];
        foreach ($edges as $k => [$a, $b]) {
            foreach ($edges as $l => [$c, $d]) {
                if ($l > $k && array_intersect([$a, $b], [$c, $d]) === []
                    && $this->cross($centres["n{$a}"], $centres["n{$b}"], $centres["n{$c}"], $centres["n{$d}"])) {
                    $crossing[] = "{$a}-{$b} x {$c}-{$d}";
                }
            }
        }
        $this->assertSame([], $crossing, 'no two connections cross');
    }

    #[Test]
    public function a_link_from_a_record_to_itself_pulls_nothing(): void
    {
        // A link has no length to pull a record to when both ends are the record: the star is drawn exactly
        // as without the hub's link to itself, wherever that link is listed (the hub already has the most
        // links, so the order the simulation starts the records in, by number of links, stays too).
        $spokes = array_map(static fn (int $leaf): array => [0, $leaf], range(1, 6));
        $plain = $this->centres(7, $spokes);
        foreach (['listed first' => [[0, 0], ...$spokes], 'listed last' => [...$spokes, [0, 0]]] as $case => $edges) {
            $this->assertSame($plain, $this->centres(7, $edges), $case);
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
     * @param list<array{int, int}> $edges
     * @return array<string, array{float, float}> node id => its centre in the force layout
     */
    private function centres(int $n, array $edges): array
    {
        $nodes = array_map(static fn (int $i): array => ['record_id' => "n{$i}", 'x' => 0, 'y' => 0], range(0, $n - 1));
        $connections = array_map(static fn (array $e): array => ['from_node_id' => "n{$e[0]}", 'to_node_id' => "n{$e[1]}"], $edges);
        $centres = [];
        foreach ($this->layout->calculateForceDirectedLayout($nodes, $connections) as $id => $position) {
            $centres[$id] = [$position['x'] + 100, $position['y'] + 50];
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
