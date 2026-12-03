<?php

namespace NewSolari\Investigations\Services;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Investigations\Support\EntityText;
use NewSolari\Investigations\Support\StoredNumber;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Service for extracting and processing timeline data from investigation entities.
 *
 * This service handles:
 * - Extracting date fields from linked entities
 * - Sorting events chronologically
 * - Calculating date ranges
 * - Supporting timeline zoom levels
 *
 * The nodes are getVisibleNodesForUser()'s arrays of our stored nodes: read with ArrayShape
 * (DataOrigin::Internal), so a malformed one is a logged 500.
 *
 * @phpstan-type TimelineEvent array{node_id: string, entity_type: string, entity_id: string, date: string, date_field: string, label: string, x: float|null, y: float|null}
 */
class TimelineService
{
    protected InvestigationsPlugin $plugin;

    public function __construct(InvestigationsPlugin $plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * Extract timeline events from an investigation's linked entities.
     *
     * @param Investigation $investigation The investigation to extract events from
     * @param IdentityUserContract $user The user requesting the data (for access filtering)
     * @return array{events: list<TimelineEvent>, count: int, date_range: array{min: string|null, max: string|null, span_days: float|int}} Timeline data including events, count, and date range
     */
    public function extractTimeline(Investigation $investigation, IdentityUserContract $user): array
    {
        $timelineDateFields = $this->plugin->getTimelineDateFields();
        $events = [];

        // Every node with its access flag (getVisibleNodesForUser masks, it does not filter):
        // only records the user may read give events. extractEventsFromNode() resolves the
        // record and copies its title and dates, so a restricted node put the owner's private
        // event on a collaborator's timeline.
        $visibleNodes = $this->plugin->getVisibleNodesForUser($investigation->nodes, $user);

        foreach ($visibleNodes as $node) {
            if (empty($node['can_access'])) {
                continue;
            }
            $nodeEvents = $this->extractEventsFromNode($node, $timelineDateFields);
            $events = array_merge($events, $nodeEvents);
        }

        // Sort by date
        usort($events, fn($a, $b) => strcmp($a['date'], $b['date']));

        // Calculate date range
        $dateRange = $this->calculateDateRange($events);

        return [
            'events' => $events,
            'count' => count($events),
            'date_range' => $dateRange,
        ];
    }

    /**
     * Extract timeline events from a single node.
     *
     * @param array<string, mixed> $node The node data
     * @param array<string, list<string>> $timelineDateFields Mapping of entity types to date fields
     * @return list<TimelineEvent>
     */
    protected function extractEventsFromNode(array $node, array $timelineDateFields): array
    {
        $events = [];
        $entityType = ArrayShape::string($node, 'entity_type');
        $entityId = ArrayShape::string($node, 'entity_id');

        // Get date fields for this entity type
        $dateFields = $timelineDateFields[$entityType] ?? [];
        if (empty($dateFields)) {
            return $events;
        }

        // Resolve the entity to get its data
        $entity = $this->plugin->resolveEntity($entityType, $entityId);
        if (!$entity) {
            return $events;
        }

        // Extract timeline dates
        foreach ($dateFields as $field) {
            $dateValue = isset($entity->{$field}) ? $entity->getAttribute($field) : null;
            // a date cast gives a Carbon, a text column a string; anything else is no date
            if (! $dateValue || ! ($dateValue instanceof \DateTimeInterface || is_string($dateValue) || is_int($dateValue) || is_float($dateValue))) {
                continue;
            }

            $events[] = [
                'node_id' => ArrayShape::string($node, 'record_id'),
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'date' => $this->formatDate($dateValue),
                'date_field' => $field,
                'label' => ArrayShape::stringOrNull($node, 'label_override')
                    ?? EntityText::of($entity, 'name') ?? EntityText::of($entity, 'title') ?? 'Unknown',
                'x' => StoredNumber::orNull($node, 'x'),
                'y' => StoredNumber::orNull($node, 'y'),
            ];
        }

        return $events;
    }

    /**
     * Format a date value to ISO8601 string.
     *
     * @param \DateTimeInterface|string|int|float $dateValue The date value to format
     * @return string ISO8601 formatted date string
     */
    protected function formatDate(\DateTimeInterface|string|int|float $dateValue): string
    {
        if ($dateValue instanceof \DateTimeInterface) {
            // Carbon::instance: a plain \DateTime has no toIso8601String()
            return Carbon::instance($dateValue)->toIso8601String();
        }

        // Try to parse as Carbon if it's a string
        if (is_string($dateValue)) {
            try {
                return Carbon::parse($dateValue)->toIso8601String();
            } catch (\Exception $e) {
                return $dateValue;
            }
        }

        return (string) $dateValue;
    }

    /**
     * Calculate the date range from a list of events.
     *
     * @param list<TimelineEvent> $events Sorted array of events
     * @return array{min: string|null, max: string|null, span_days: float|int}
     */
    protected function calculateDateRange(array $events): array
    {
        if (empty($events)) {
            return [
                'min' => null,
                'max' => null,
                'span_days' => 0,
            ];
        }

        $minDate = $events[0]['date'];
        $maxDate = $events[count($events) - 1]['date'];

        // Calculate span in days
        $spanDays = 0;
        try {
            $start = Carbon::parse($minDate);
            $end = Carbon::parse($maxDate);
            $spanDays = $start->diffInDays($end);
        } catch (\Exception $e) {
            // Ignore parsing errors
        }

        return [
            'min' => $minDate,
            'max' => $maxDate,
            'span_days' => $spanDays,
        ];
    }

    /**
     * Group timeline events by time period for zoom levels.
     *
     * @param list<TimelineEvent> $events The events to group
     * @param string $period The period to group by (day, week, month, year)
     * @return list<array{period: string, start_date: string, end_date: string, events: list<TimelineEvent>, count: int}> Grouped events
     */
    public function groupEventsByPeriod(array $events, string $period = 'day'): array
    {
        $grouped = [];

        foreach ($events as $event) {
            try {
                $date = Carbon::parse($event['date']);

                // a week by its ISO year ('o'), as its number ('W') is ISO: with the calendar year
                // ('Y'), 29-31 December in week 1 of the next year joined January's week 1 (a
                // period that does not contain them), and 1-3 January in week 53 were a group of
                // their own (INVEST 2026-12-02, TimelinePropertyTest)
                $key = match ($period) {
                    'year' => $date->format('Y'),
                    'month' => $date->format('Y-m'),
                    'week' => $date->format('o-W'),
                    'day' => $date->format('Y-m-d'),
                    default => $date->format('Y-m-d'),
                };

                if (!isset($grouped[$key])) {
                    $grouped[$key] = [
                        'period' => $key,
                        'start_date' => $this->getPeriodStart($date, $period),
                        'end_date' => $this->getPeriodEnd($date, $period),
                        'events' => [],
                        'count' => 0,
                    ];
                }

                $grouped[$key]['events'][] = $event;
                $grouped[$key]['count']++;
            } catch (\Exception $e) {
                // Skip events with unparseable dates
                continue;
            }
        }

        return array_values($grouped);
    }

    /**
     * Get the start date for a period.
     */
    protected function getPeriodStart(Carbon $date, string $period): string
    {
        return match ($period) {
            'year' => $date->copy()->startOfYear()->toIso8601String(),
            'month' => $date->copy()->startOfMonth()->toIso8601String(),
            'week' => $date->copy()->startOfWeek()->toIso8601String(),
            'day' => $date->copy()->startOfDay()->toIso8601String(),
            default => $date->copy()->startOfDay()->toIso8601String(),
        };
    }

    /**
     * Get the end date for a period.
     */
    protected function getPeriodEnd(Carbon $date, string $period): string
    {
        return match ($period) {
            'year' => $date->copy()->endOfYear()->toIso8601String(),
            'month' => $date->copy()->endOfMonth()->toIso8601String(),
            'week' => $date->copy()->endOfWeek()->toIso8601String(),
            'day' => $date->copy()->endOfDay()->toIso8601String(),
            default => $date->copy()->endOfDay()->toIso8601String(),
        };
    }

    /**
     * Filter events by date range.
     *
     * @param list<TimelineEvent> $events The events to filter
     * @param string|null $startDate Start date (ISO8601)
     * @param string|null $endDate End date (ISO8601)
     * @return list<TimelineEvent>
     */
    public function filterByDateRange(array $events, ?string $startDate = null, ?string $endDate = null): array
    {
        if (!$startDate && !$endDate) {
            return $events;
        }

        $start = $startDate ? Carbon::parse($startDate) : null;
        $end = $endDate ? Carbon::parse($endDate) : null;

        return array_values(array_filter($events, function ($event) use ($start, $end) {
            try {
                $eventDate = Carbon::parse($event['date']);

                if ($start && $eventDate->lt($start)) {
                    return false;
                }
                if ($end && $eventDate->gt($end)) {
                    return false;
                }

                return true;
            } catch (\Exception $e) {
                return false;
            }
        }));
    }

    /**
     * Get timeline positions for nodes based on their dates.
     * This can be used to position nodes on a timeline layout.
     *
     * @param list<TimelineEvent> $events The timeline events
     * @param float $startX Starting X position
     * @param float $endX Ending X position
     * @return array<array-key, float> x position by node id
     */
    public function calculateTimelinePositions(array $events, float $startX = 50, float $endX = 1000): array
    {
        if (empty($events)) {
            return [];
        }

        $positions = [];
        $dateRange = $this->calculateDateRange($events);

        // span_days is Carbon 3's diffInDays(), a float: `=== 0` never held for events on one day,
        // and the ratio below divided by 0.0 (DivisionByZeroError, not caught as an Exception)
        if (!$dateRange['min'] || !$dateRange['max'] || $dateRange['span_days'] <= 0) {
            // All events on same day, space evenly
            $spacing = ($endX - $startX) / max(1, count($events) - 1);
            foreach ($events as $index => $event) {
                $positions[$event['node_id']] = $startX + ($index * $spacing);
            }
            return $positions;
        }

        try {
            $minDate = Carbon::parse($dateRange['min']);
            $totalSpan = $dateRange['span_days'];
            $xRange = $endX - $startX;

            foreach ($events as $event) {
                $eventDate = Carbon::parse($event['date']);
                $daysFromStart = $minDate->diffInDays($eventDate);
                $ratio = $daysFromStart / $totalSpan;
                $positions[$event['node_id']] = $startX + ($ratio * $xRange);
            }
        } catch (\Exception $e) {
            // Fallback to even spacing
            $spacing = ($endX - $startX) / max(1, count($events) - 1);
            foreach ($events as $index => $event) {
                $positions[$event['node_id']] = $startX + ($index * $spacing);
            }
        }

        return $positions;
    }
}
