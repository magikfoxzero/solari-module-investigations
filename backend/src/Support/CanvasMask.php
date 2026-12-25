<?php

namespace NewSolari\Investigations\Support;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Collection;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;

/**
 * A case's canvas as one user may see and change it. Whoever may open or edit a case still learns
 * nothing about a record on it that they may not read:
 *
 *  - a node whose record they may not read keeps its place, size, type and ids ("Restricted Entity"),
 *    not its label, notes or tags (core's MetaAppBase::getVisibleNodesForUser());
 *  - a connection keeps what draws it, and what was written about the relationship (CONNECTION_TEXT)
 *    only when they may read the records at both ends;
 *  - what they are not shown they may not write either (writable()), nor take off the case (removable()).
 *
 * Every success answer of the module goes through answer() (AnswersWithMaskedCanvas), and the AI gets
 * its connections from here: a route answers with the node, connection or case itself, never with its
 * toArray(). InvestigationMaskedOnEveryRouteTest asks every route of the module for what is hidden.
 */
final class CanvasMask
{
    /** What is written on a node about its record. */
    public const NODE_TEXT = ['label_override', 'notes', 'tags'];

    /** What is written on a connection about the relationship of its two ends. */
    public const CONNECTION_TEXT = ['relationship_type', 'relationship_label', 'sentiment', 'weight', 'notes'];

    /** @var array<string, bool> node id => whether the user may read its record */
    private array $readable = [];

    public function __construct(private InvestigationsPlugin $plugin, private IdentityUserContract $user) {}

    /** $value with every node, connection and case in it as this user may see it; the rest as it is. */
    public function answer(mixed $value): mixed
    {
        if ($value instanceof Paginator) {
            $value = $value->items();
        }
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        return match (true) {
            is_array($value) => array_map($this->answer(...), $value),
            $value instanceof InvestigationNode => $this->nodes([$value])[0],
            $value instanceof InvestigationConnection => $this->connections([$value])[0],
            $value instanceof Investigation => $this->investigation($value),
            default => $value,
        };
    }

    /**
     * The nodes as arrays, each with display_label, can_access and display_mode.
     *
     * @param  iterable<InvestigationNode>  $nodes
     * @return list<array<string, mixed>>
     */
    public function nodes(iterable $nodes): array
    {
        $copies = [];
        foreach ($nodes as $node) {
            $copies[] = $node->withoutRelations();
        }
        $masked = array_values($this->plugin->getVisibleNodesForUser(new Collection($copies), $this->user));
        foreach ($masked as $node) {
            $this->readable[ArrayShape::string($node, 'record_id')] = ! empty($node['can_access']);
        }

        return $masked;
    }

    /**
     * The connections as arrays; with $withProperties the graph's drawing and relationship properties too.
     *
     * @param  iterable<InvestigationConnection>  $connections
     * @return list<array<string, mixed>>
     */
    public function connections(iterable $connections, bool $withProperties = false): array
    {
        $masked = [];
        foreach ($connections as $connection) {
            $connection = $connection->withoutRelations(); // a copy, never saved
            if (! $this->canRead($connection)) {
                $connection->forceFill(array_fill_keys(self::CONNECTION_TEXT, null));
            }
            $masked[] = ArrayShape::asObject($connection->toArray()) + ($withProperties ? [
                'visual_properties' => $connection->visual_properties,
                'relationship_properties' => $connection->relationship_properties,
            ] : []);
        }

        return $masked;
    }

    /**
     * The case as an array, with those of its nodes and connections that are loaded.
     *
     * @return array<string, mixed>
     */
    public function investigation(Investigation $investigation): array
    {
        $data = ArrayShape::asObject($investigation->withoutRelation('nodes')->withoutRelation('connections')->toArray());
        if ($investigation->relationLoaded('nodes')) {
            $data['nodes'] = $this->nodes($investigation->nodes); // before the connections: their ends are known then
        }
        if ($investigation->relationLoaded('connections')) {
            $data['connections'] = $this->connections($investigation->connections);
        }

        return $data;
    }

    /** Whether the user may read the node's record, or the records at both ends of the connection. */
    public function canRead(InvestigationNode|InvestigationConnection $row): bool
    {
        if ($row instanceof InvestigationNode) {
            return $this->readable[$row->record_id] ??= $this->plugin->canUserAccessLinkedEntity($row->entity_type, $row->entity_id, $this->user);
        }
        foreach ([$row->from_node_id, $row->to_node_id] as $end) {
            // an end that is no live node is no record they may read
            if (! ($this->readable[$end] ??= ($node = InvestigationNode::find($end)) !== null && $this->canRead($node))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the user, who may edit the case, may take the node or connection off it: one whose text they
     * may not read is not theirs to throw away unseen. The case's owner and the administrators always may:
     * the node of a deleted record is no one's to read, and somebody must be able to remove it.
     */
    public function removable(Investigation $investigation, InvestigationNode|InvestigationConnection $row): bool
    {
        return $this->canRead($row) || $this->plugin->canUserChangePrivacy($investigation, $this->user);
    }

    /**
     * What of $fields the user may write to this row; null when they wrote text (NODE_TEXT,
     * CONNECTION_TEXT) where they may not read it. An empty value is what they are shown there: sent back
     * with a move, it says nothing and is left out, and it does not wipe what they cannot see.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>|null
     */
    public function writable(InvestigationNode|InvestigationConnection $row, array $fields): ?array
    {
        if ($this->canRead($row)) {
            return $fields;
        }
        foreach ($row instanceof InvestigationNode ? self::NODE_TEXT : self::CONNECTION_TEXT as $name) {
            if (! in_array($fields[$name] ?? null, [null, '', []], true)) {
                return null;
            }
            unset($fields[$name]);
        }

        return $fields;
    }
}
