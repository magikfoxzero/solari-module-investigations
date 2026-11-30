<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Services\TimelineService;
use Tests\TestCase;

/**
 * TimelineService::calculateTimelinePositions() spaced events evenly when they all fall on one
 * day by testing span_days === 0, but span_days is Carbon 3's diffInDays(), a float: the test
 * never held, and the ratio divided by 0.0 — a DivisionByZeroError, which its catch (\Exception)
 * does not catch (found 2026-11-29 while typing the service for PHPStan level 6).
 */
class TimelinePositionsSameDayTest extends TestCase
{
    public function test_events_on_one_day_are_spaced_evenly(): void
    {
        $service = new TimelineService(new InvestigationsPlugin);

        $positions = $service->calculateTimelinePositions([
            ['node_id' => 'a', 'date' => '2026-04-01T09:00:00+00:00'],
            ['node_id' => 'b', 'date' => '2026-04-01T09:00:00+00:00'],
            ['node_id' => 'c', 'date' => '2026-04-01T09:00:00+00:00'],
        ], 0.0, 100.0);

        $this->assertEquals(['a' => 0.0, 'b' => 50.0, 'c' => 100.0], $positions);
    }
}
