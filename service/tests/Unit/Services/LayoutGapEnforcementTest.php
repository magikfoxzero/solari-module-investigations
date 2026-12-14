<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The force-directed layout's post-processing, as its two methods document it (protected helpers,
 * called through ReflectionMethod as the module's other unit tests do):
 *
 * enforceMinimumGap(): two nodes closer than the gap on both axes are pushed apart along the axis
 * that needs the smaller push (horizontally on a tie), each by half the push needed + 1: the one
 * whose centre is left of (above) the other's goes left (up), the other right (down) - on equal
 * centres the first given goes right (down); a pair exactly the gap apart on one axis is apart.
 * Pushes repeat until no pair is too close; being symmetric, they keep the nodes' mean position.
 *
 * separateBySweep(): in order of x (then id), each node moves right to the gap + 1 past every node
 * before it that it is still too close to on both axes, again and again until it is close to none.
 */
class LayoutGapEnforcementTest extends TestCase
{
    #[Test]
    public function a_pair_is_pushed_apart_along_the_axis_needing_less_each_by_half_plus_one(): void
    {
        $cases = [
            'horizontal, first on the left' => [['a' => [0, 0, 100, 100], 'b' => [80, 10, 100, 100]], ['a' => [-36, 0], 'b' => [116, 10]]],
            'horizontal, first on the right' => [['a' => [80, 10, 100, 100], 'b' => [0, 0, 100, 100]], ['a' => [116, 10], 'b' => [-36, 0]]],
            'a tie: horizontal; equal centres: the first goes right' => [['a' => [0, 0, 100, 100], 'b' => [0, 0, 100, 100]], ['a' => [76, 0], 'b' => [-76, 0]]],
            'vertical, first above' => [['a' => [0, 0, 300, 100], 'b' => [20, 80, 300, 100]], ['a' => [0, -36], 'b' => [20, 116]]],
            'vertical, first below' => [['a' => [20, 80, 300, 100], 'b' => [0, 0, 300, 100]], ['a' => [20, 116], 'b' => [0, -36]]],
            'vertical, equal centres: the first goes down' => [['a' => [0, 0, 300, 100], 'b' => [0, 0, 300, 100]], ['a' => [0, 76], 'b' => [0, -76]]],
            'exactly the gap apart horizontally' => [['a' => [0, 0, 100, 100], 'b' => [150, 0, 100, 100]], ['a' => [0, 0], 'b' => [150, 0]]],
            'exactly the gap apart vertically' => [['a' => [0, 0, 100, 100], 'b' => [0, 150, 100, 100]], ['a' => [0, 0], 'b' => [0, 150]]],
        ];
        foreach ($cases as $case => [$boxes, $expected]) {
            $this->assertEqualsWithDelta($expected, $this->enforce($boxes), 1e-9, $case);
        }
    }

    #[Test]
    public function the_direction_follows_the_centres_not_the_corners(): void
    {
        // tall nodes (pushed horizontally); the vertical cases are the same with x and y swapped
        $cases = [
            'centres 50 < 55' => [['a' => [0, 0, 100, 1000], 'b' => [40, 0, 30, 1000]], ['a' => [-56, 0], 'b' => [96, 0]]],
            'centres 150 > 110' => [['a' => [0, 0, 300, 1000], 'b' => [100, 0, 20, 1000]], ['a' => [86, 0], 'b' => [14, 0]]],
            'centres 50 > 40' => [['a' => [0, 0, 100, 1000], 'b' => [10, 0, 60, 1000]], ['a' => [61, 0], 'b' => [-51, 0]]],
            'centres 65 < 70' => [['a' => [0, 0, 130, 1000], 'b' => [40, 0, 60, 1000]], ['a' => [-71, 0], 'b' => [111, 0]]],
        ];
        foreach ($cases as $case => [$boxes, $expected]) {
            $this->assertEqualsWithDelta($expected, $this->enforce($boxes), 1e-9, "horizontal, {$case}");
            $swap = static fn (array $values): array => array_map(static fn (array $v): array => count($v) === 4 ? [$v[1], $v[0], $v[3], $v[2]] : [$v[1], $v[0]], $values);
            $this->assertEqualsWithDelta($swap($expected), $this->enforce($swap($boxes)), 1e-9, "vertical, {$case}");
        }
    }

    #[Test]
    public function pushes_repeat_until_every_pair_is_apart_and_keep_the_mean_position(): void
    {
        // pushing a and b apart brings b too close to c, and moving b back brings it close to a again
        $after = $this->enforce(['a' => [0, 0, 100, 100], 'b' => [80, 0, 100, 100], 'c' => [230, 0, 100, 100]]);

        $this->assertEqualsWithDelta((0 + 80 + 230) / 3, ($after['a'][0] + $after['b'][0] + $after['c'][0]) / 3, 1e-9, 'mean x: '.json_encode($after));
        $this->assertSame([0.0, 0.0, 0.0], [$after['a'][1], $after['b'][1], $after['c'][1]], 'pushed horizontally only');
        $this->assertGreaterThanOrEqual(50.0, $after['b'][0] - ($after['a'][0] + 100), 'a and b apart: '.json_encode($after));
        $this->assertGreaterThanOrEqual(50.0, $after['c'][0] - ($after['b'][0] + 100), 'b and c apart: '.json_encode($after));
    }

    #[Test]
    public function the_sweep_moves_each_node_right_past_every_earlier_one_it_is_too_close_to(): void
    {
        // given out of x order; in x order: wide, pushed, long, last. pushed goes past wide (to 551);
        // last goes past long (to 653), which brings it within 2 of pushed: past pushed too (to 702)
        $after = $this->sweep([
            'long' => [2, 300, 600, 100], 'last' => [3, 240, 100, 100], 'wide' => [0, 0, 500, 100], 'pushed' => [1, 120, 100, 100],
        ]);

        $this->assertEqualsWithDelta(['long' => [2, 300], 'last' => [702, 240], 'wide' => [0, 0], 'pushed' => [551, 120]], $after, 1e-9);
    }

    #[Test]
    public function the_sweep_leaves_a_node_exactly_the_gap_away_on_one_axis(): void
    {
        $this->assertEqualsWithDelta(['a' => [0, 0], 'b' => [150, 0]], $this->sweep(['a' => [0, 0, 100, 100], 'b' => [150, 0, 100, 100]]), 1e-9);
        $this->assertEqualsWithDelta(['a' => [0, 0], 'b' => [10, 150]], $this->sweep(['a' => [0, 0, 100, 100], 'b' => [10, 150, 100, 100]]), 1e-9);
        $this->assertEqualsWithDelta(['a' => [0, 0], 'b' => [151, 20]], $this->sweep(['a' => [0, 0, 100, 100], 'b' => [10, 20, 100, 100]]), 1e-9);
    }

    /**
     * @param array<string, array{float|int, float|int, float|int, float|int}> $boxes id => [x, y, width, height]
     * @return array<string, array{float, float}> id => [x, y] after enforceMinimumGap() with the gap 50
     */
    private function enforce(array $boxes): array
    {
        $positions = $this->positions($boxes);
        $nodes = array_map(static fn (string $id): array => ['record_id' => $id], array_keys($positions));
        $args = [&$positions, $nodes, 50.0];
        (new \ReflectionMethod(LayoutService::class, 'enforceMinimumGap'))->invokeArgs(new LayoutService(), $args);

        return array_map(static fn (array $p): array => [$p['x'], $p['y']], $positions);
    }

    /**
     * @param array<string, array{float|int, float|int, float|int, float|int}> $boxes id => [x, y, width, height]
     * @return array<string, array{float, float}> id => [x, y] after separateBySweep() with the gap 50
     */
    private function sweep(array $boxes): array
    {
        $positions = $this->positions($boxes);
        $args = [&$positions, 50.0];
        (new \ReflectionMethod(LayoutService::class, 'separateBySweep'))->invokeArgs(new LayoutService(), $args);

        return array_map(static fn (array $p): array => [$p['x'], $p['y']], $positions);
    }

    /**
     * @param array<string, array{float|int, float|int, float|int, float|int}> $boxes
     * @return array<string, array{x: float, y: float, width: float, height: float}>
     */
    private function positions(array $boxes): array
    {
        $positions = [];
        foreach ($boxes as $id => [$x, $y, $width, $height]) {
            $positions[$id] = ['x' => (float) $x, 'y' => (float) $y, 'width' => (float) $width, 'height' => (float) $height];
        }

        return $positions;
    }
}
