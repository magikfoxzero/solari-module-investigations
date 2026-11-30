<?php

namespace NewSolari\Investigations\Events;

use NewSolari\Investigations\Models\InvestigationConnection;

/**
 * What ConnectionAdded and ConnectionUpdated broadcast about a connection: its ids and what
 * draws it (ends, sides, style, path, colour, thickness, arrows), which REST shows every viewer
 * (InvestigationsController::maskedCanvas() keeps exactly these when an end is restricted). Not
 * what was written about the relationship (type, label, sentiment, weight, notes): REST leaves
 * that out per viewer, a broadcast to the whole canvas channel cannot.
 */
final class ConnectionBroadcast
{
    /**
     * @return array<string, string|float|null>
     */
    public static function geometry(InvestigationConnection $connection): array
    {
        return [
            'record_id' => $connection->record_id,
            'investigation_id' => $connection->investigation_id,
            'from_node_id' => $connection->from_node_id,
            'to_node_id' => $connection->to_node_id,
            'from_side' => $connection->from_side,
            'to_side' => $connection->to_side,
            'style' => $connection->style,
            'path_type' => $connection->path_type,
            'color' => $connection->color,
            'thickness' => (float) $connection->thickness,
            'arrow_type' => $connection->arrow_type,
        ];
    }
}
