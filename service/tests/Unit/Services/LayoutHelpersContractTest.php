<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Services\LayoutService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The force-directed layout's helpers, by what their code documents (protected: called through
 * ReflectionMethod, as the module's other unit tests call protected helpers):
 * - layoutSingleComponent(): "Single node - place at origin" with its stored size; no nodes, no
 *   positions; a connection to a node not in the component is no force (it moves nothing);
 * - calculateForceDirectedLayout(): a connection to a node not given changes nothing, also inside a
 *   connected component;
 * - arrangeComponents(): "Single component - just normalize to origin" (its box's corner at (0, 0));
 *   several are packed in rows from (0, 0), the first in the first row however wide; one component
 *   without bounds: nothing to place;
 * - calculateComponentBounds(): the box of the nodes that have a position (one without is left out).
 */
class LayoutHelpersContractTest extends TestCase
{
    #[Test]
    public function a_single_node_component_is_at_the_origin_with_its_stored_size(): void
    {
        $this->assertSame(['a' => ['x' => 0.0, 'y' => 0.0, 'width' => 150.0, 'height' => 70.0]],
            $this->attempt(fn (): array => $this->helper('layoutSingleComponent', [['record_id' => 'a', 'width' => 150, 'height' => 70]], [], 200.0, 100.0, 50.0)));
        $this->assertSame([], $this->attempt(fn (): array => $this->helper('layoutSingleComponent', [], [], 200.0, 100.0, 50.0)));
    }

    #[Test]
    public function a_connection_to_a_node_outside_the_component_is_no_force(): void
    {
        $nodes = [['record_id' => 'a'], ['record_id' => 'b']];

        $without = $this->helper('layoutSingleComponent', $nodes, [$this->edge('a', 'b')], 200.0, 100.0, 50.0);
        $with = $this->attempt(fn (): array => $this->helper('layoutSingleComponent', $nodes, [$this->edge('a', 'ghost'), $this->edge('a', 'b')], 200.0, 100.0, 50.0));

        $this->assertSame($without, $with);
    }

    #[Test]
    public function a_connection_to_a_node_not_given_changes_nothing_in_a_connected_component(): void
    {
        $layout = new LayoutService();
        $nodes = [['record_id' => 'a'], ['record_id' => 'b'], ['record_id' => 'c']];
        $path = [$this->edge('a', 'b'), $this->edge('b', 'c')];

        $this->assertSame($layout->calculateForceDirectedLayout($nodes, $path),
            $layout->calculateForceDirectedLayout($nodes, [...$path, $this->edge('c', 'ghost')]));
    }

    #[Test]
    public function a_single_component_is_moved_to_the_origin(): void
    {
        $component = ['a' => $this->box(50, 70, 200, 100), 'b' => $this->box(300, 20, 200, 150)];
        $bounds = ['minX' => 50.0, 'minY' => 20.0, 'maxX' => 500.0, 'maxY' => 170.0, 'width' => 450.0, 'height' => 150.0];

        $this->assertSame(['a' => ['x' => 0.0, 'y' => 50.0], 'b' => ['x' => 250.0, 'y' => 0.0]],
            $this->helper('arrangeComponents', [0 => $component], [0 => $bounds], 150.0));
    }

    #[Test]
    public function components_are_packed_from_the_origin_and_the_first_stays_in_the_first_row(): void
    {
        // the first is wider than the target row (1.5 x sqrt(2500 x 100) = 750): still the first row's;
        // the second goes 100 + 150 below it
        $components = [0 => ['wide' => $this->box(10, 10, 2000, 100)], 1 => ['small' => $this->box(0, 0, 200, 100)]];
        $bounds = [
            0 => ['minX' => 10.0, 'minY' => 10.0, 'maxX' => 2010.0, 'maxY' => 110.0, 'width' => 2000.0, 'height' => 100.0],
            1 => ['minX' => 0.0, 'minY' => 0.0, 'maxX' => 200.0, 'maxY' => 100.0, 'width' => 200.0, 'height' => 100.0],
        ];

        $this->assertSame(['wide' => ['x' => 0.0, 'y' => 0.0], 'small' => ['x' => 0.0, 'y' => 250.0]],
            $this->helper('arrangeComponents', $components, $bounds, 150.0));
    }

    #[Test]
    public function one_component_without_bounds_places_nothing(): void
    {
        $this->assertSame([], $this->attempt(fn (): array => $this->helper('arrangeComponents', [0 => ['a' => $this->box(5, 5, 200, 100)]], [], 150.0)));
    }

    #[Test]
    public function a_node_without_a_position_is_left_out_of_the_bounds(): void
    {
        $positions = ['a' => $this->box(0, 0, 100, 50), 'c' => $this->box(300, 200, 100, 50)];
        $nodes = [['record_id' => 'a'], ['record_id' => 'b'], ['record_id' => 'c']];

        $this->assertSame(['minX' => 0.0, 'minY' => 0.0, 'maxX' => 400.0, 'maxY' => 250.0, 'width' => 400.0, 'height' => 250.0],
            $this->helper('calculateComponentBounds', $positions, $nodes, 200.0, 100.0));
    }

    /** @return array{x: float, y: float, width: float, height: float} */
    private function box(float $x, float $y, float $width, float $height): array
    {
        return ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height];
    }

    /** @return array{from_node_id: string, to_node_id: string} */
    private function edge(string $from, string $to): array
    {
        return ['from_node_id' => $from, 'to_node_id' => $to];
    }

    /** a protected method of a new LayoutService, called with these arguments */
    private function helper(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod(LayoutService::class, $method))->invoke(new LayoutService(), ...$arguments);
    }

    /**
     * The helper's answer, or null when it threw (a PHP warning is an ErrorException here, as in the
     * application): the input is one it must take.
     */
    private function attempt(callable $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable) {
            return null;
        }
    }
}
