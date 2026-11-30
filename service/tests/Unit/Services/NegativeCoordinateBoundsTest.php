<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Services\LayoutService;
use Tests\TestCase;

/**
 * Bounds were computed with max(PHP_FLOAT_MIN, ...): PHP_FLOAT_MIN is the smallest POSITIVE float
 * (2.2e-308), not the most negative one, so anything entirely at negative canvas coordinates had
 * its right/bottom edge at ~0 (LayoutService::calculateCanvasBounds / calculateComponentBounds,
 * InvestigationDrawing::bounds; found 2026-11-29 while typing them for PHPStan level 6).
 */
class NegativeCoordinateBoundsTest extends TestCase
{
    public function test_canvas_bounds_of_nodes_at_negative_coordinates(): void
    {
        $bounds = (new LayoutService)->calculateCanvasBounds([
            ['record_id' => 'a', 'x' => -900, 'y' => -700, 'width' => 200, 'height' => 100],
            ['record_id' => 'b', 'x' => -600, 'y' => -500, 'width' => 200, 'height' => 100],
        ]);

        $this->assertEquals(['left' => -900.0, 'top' => -700.0, 'right' => -400.0, 'bottom' => -400.0, 'width' => 500.0, 'height' => 300.0], $bounds);
    }

    public function test_a_drawing_at_negative_coordinates(): void
    {
        $drawing = new InvestigationDrawing(['points' => [['x' => -100, 'y' => -80], ['x' => -40, 'y' => -20]]]);

        $this->assertEquals(['left' => -100.0, 'top' => -80.0, 'right' => -40.0, 'bottom' => -20.0, 'width' => 60.0, 'height' => 60.0], $drawing->bounds);
    }
}
