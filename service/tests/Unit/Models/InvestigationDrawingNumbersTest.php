<?php

namespace Tests\Unit\Models;

use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Investigations\Models\InvestigationDrawing;
use Tests\TestCase;

/**
 * A drawing's visual properties give its size and thickness as numbers (MUT8-INV, wave 8,
 * 2026-12-12): the columns' decimal:1 casts read them as text ("5.0"), which the canvas would get
 * as strings; a drawing without a size draws at 2, one without a thickness has none.
 */
class InvestigationDrawingNumbersTest extends TestCase
{
    public function test_size_and_thickness_are_floats_not_the_casts_text(): void
    {
        $drawing = (new InvestigationDrawing)->forceFill(['tool' => 'line', 'size' => 5, 'thickness' => 2.5, 'line_style' => 'dashed']);
        $properties = $drawing->visual_properties;

        $this->assertSame('5.0', $drawing->size, 'the cast reads text');
        $this->assertSame(5.0, $properties['size']);
        $this->assertSame(2.5, $properties['thickness']);
        $this->assertSame('8,4', $properties['strokeDashArray']);
    }

    public function test_a_drawing_whose_points_lie_past_the_float_range_is_refused_as_malformed_data(): void
    {
        // the API keeps x and y on the canvas; the JSON column holds what a raw insert puts there, and a
        // stored "1e999" reads as INF: no box can be drawn round it, and it is no number (OQ-06)
        $drawing = (new InvestigationDrawing)->forceFill(['tool' => 'line', 'points' => [['x' => '1e999', 'y' => '1e999']]]);

        try {
            $drawing->bounds;
            $this->fail('no refusal');
        } catch (MalformedDataException $e) {
            $this->assertSame('points.0.x', $e->path);
        }
        $this->expectException(MalformedDataException::class);
        $drawing->center;
    }

    public function test_without_a_size_it_draws_at_2_and_without_a_thickness_it_has_none(): void
    {
        $properties = (new InvestigationDrawing)->forceFill(['tool' => 'pencil'])->visual_properties;

        $this->assertSame(2.0, $properties['size']);
        $this->assertNull($properties['thickness']);
        $this->assertSame('none', $properties['strokeDashArray']);
    }
}
