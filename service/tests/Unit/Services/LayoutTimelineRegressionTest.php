<?php

namespace Tests\Unit\Services;

use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Services\LayoutService;
use NewSolari\Investigations\Services\TimelineService;
use Tests\TestCase;

/**
 * The counterexamples LayoutPropertyTest and TimelinePropertyTest found (INVS-03; INVEST,
 * 2026-12-02), kept as plain tests.
 */
class LayoutTimelineRegressionTest extends TestCase
{
    /**
     * @return array{list<array{record_id: string}>, list<array{from_node_id: string, to_node_id: string}>}
     */
    private function star(int $spokes, int $depth): array
    {
        $nodes = [['record_id' => 'center']];
        $connections = [];
        for ($s = 0; $s < $spokes; $s++) {
            $previous = 'center';
            for ($d = 1; $d <= $depth; $d++) {
                $nodes[] = ['record_id' => "s{$s}d{$d}"];
                $connections[] = ['from_node_id' => $previous, 'to_node_id' => "s{$s}d{$d}"];
                $previous = "s{$s}d{$d}";
            }
        }

        return [$nodes, $connections];
    }

    /**
     * Two rings at one angle were 160 apart for 200 px wide nodes (overlapping at 3 and 9 o'clock);
     * two rings of 13 were pushed to one radius by their count (every node on another).
     */
    public function test_radial_rings_keep_nodes_of_200_by_100_thirty_apart(): void
    {
        foreach ([[4, 2], [13, 2]] as [$spokes, $depth]) {
            [$nodes, $connections] = $this->star($spokes, $depth);
            $positions = (new LayoutService())->calculateLayout(Investigation::LAYOUT_RADIAL, $nodes, $connections);
            $ids = array_keys($positions);
            foreach ($ids as $a => $first) {
                foreach (array_slice($ids, $a + 1) as $second) {
                    $dx = abs($positions[$first]['x'] - $positions[$second]['x']);
                    $dy = abs($positions[$first]['y'] - $positions[$second]['y']);
                    $this->assertTrue($dx >= 230 - 1e-6 || $dy >= 130 - 1e-6, "{$spokes} spokes: {$first} and {$second} ({$dx}, {$dy})");
                }
            }
        }
    }

    /** The hierarchical and radial layouts placed a connection's end that is not a node. */
    public function test_a_connection_to_a_node_not_on_the_canvas_gets_no_position(): void
    {
        $nodes = [['record_id' => 'a'], ['record_id' => 'b']];
        $connections = [['from_node_id' => 'a', 'to_node_id' => 'b'], ['from_node_id' => 'b', 'to_node_id' => 'gone']];
        foreach ([Investigation::LAYOUT_HIERARCHICAL, Investigation::LAYOUT_RADIAL] as $type) {
            $this->assertSame(['a', 'b'], array_keys((new LayoutService())->calculateLayout($type, $nodes, $connections)), $type);
        }
    }

    /**
     * enforceMinimumGap() gave up after 100 passes: large nodes side by side were left closer than
     * the gap. Forty nodes of 800 x 600 in one component.
     */
    public function test_force_directed_separates_large_nodes_whatever_the_passes_leave(): void
    {
        $nodes = [];
        $connections = [];
        for ($k = 0; $k < 40; $k++) {
            $nodes[] = ['record_id' => "n{$k}", 'width' => 800.0, 'height' => 600.0];
            if ($k > 0) {
                $connections[] = ['from_node_id' => 'n0', 'to_node_id' => "n{$k}"];
            }
        }
        $positions = (new LayoutService())->calculateLayout(Investigation::LAYOUT_FORCE, $nodes, $connections);
        for ($a = 0; $a < 40; $a++) {
            for ($b = $a + 1; $b < 40; $b++) {
                $dx = abs($positions["n{$a}"]['x'] - $positions["n{$b}"]['x']);
                $dy = abs($positions["n{$a}"]['y'] - $positions["n{$b}"]['y']);
                $this->assertTrue($dx >= 850 - 0.011 || $dy >= 650 - 0.011, "n{$a} and n{$b} ({$dx}, {$dy})");
            }
        }
    }

    /**
     * A week was keyed by calendar year and ISO week: 30 December 2024 (ISO week 1 of 2025) joined
     * the group of 2 January 2024 (week 1 of 2024), whose period does not contain it; 1 January 2027
     * (week 53 of 2026) was a group apart from 31 December 2026.
     */
    public function test_weeks_across_new_year_are_iso_weeks(): void
    {
        $event = fn (string $node, string $date): array => [
            'node_id' => $node, 'entity_type' => 'event', 'entity_id' => $node, 'date' => $date,
            'date_field' => 'start_date', 'label' => $node, 'x' => null, 'y' => null,
        ];
        $groups = (new TimelineService(new InvestigationsPlugin()))->groupEventsByPeriod([
            $event('jan', '2024-01-02T00:00:00+00:00'),
            $event('dec', '2024-12-30T00:00:00+00:00'),
            $event('dec26', '2026-12-31T00:00:00+00:00'),
            $event('jan27', '2027-01-01T00:00:00+00:00'),
        ], 'week');

        $byNode = [];
        foreach ($groups as $group) {
            $byNode[implode(',', array_column($group['events'], 'node_id'))] = [$group['start_date'], $group['end_date']];
        }
        $this->assertSame([
            'jan' => ['2024-01-01T00:00:00+00:00', '2024-01-07T23:59:59+00:00'],
            'dec' => ['2024-12-30T00:00:00+00:00', '2025-01-05T23:59:59+00:00'],
            'dec26,jan27' => ['2026-12-28T00:00:00+00:00', '2027-01-03T23:59:59+00:00'],
        ], $byNode);
    }
}
