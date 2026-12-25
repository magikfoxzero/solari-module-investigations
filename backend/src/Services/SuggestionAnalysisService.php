<?php

namespace NewSolari\Investigations\Services;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\GraphemeText;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Support\CanvasMask;
use NewSolari\Investigations\Support\EntityText;
use NewSolari\Investigations\Support\StoredNumber;
use NewSolari\AIService\Contracts\AIServiceInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Service for AI-powered analysis of investigation canvas to find:
 * - Duplicate entities (exact matches and semantic duplicates)
 * - Missing connections (database relationships and AI-suggested)
 *
 * The nodes are getVisibleNodesForUser()'s arrays of our stored nodes: their fields are read
 * with ArrayShape / StoredNumber (DataOrigin::Internal, a logged 500 if malformed).
 *
 * @phpstan-type NodeRef array{record_id: string, entity_type: string, entity_id: string, display_label: string, x: float, y: float}
 * @phpstan-type DuplicateSuggestion array{keepNode: NodeRef, duplicateNode: NodeRef, connectionCount: int, confidence: float, reason: string}
 * @phpstan-type ConnectionSuggestion array{fromNode: NodeRef, toNode: NodeRef, relationshipType: string, relationshipLabel: string, confidence: float, reason: string}
 */
class SuggestionAnalysisService
{
    protected InvestigationsPlugin $plugin;

    // The interface, not ClaudeAIService: the container may bind HttpAIService (TypeError otherwise)
    protected AIServiceInterface $aiService;

    /** @var array<string, int> Cached connection counts by node ID */
    protected array $connectionCounts = [];

    public function __construct(InvestigationsPlugin $plugin, AIServiceInterface $aiService)
    {
        $this->plugin = $plugin;
        $this->aiService = $aiService;
    }

    /**
     * Analyze an investigation for duplicates and missing connections.
     *
     * @return array{suggestions: list<array<string, mixed>>, summary: array{exactDuplicates: int, semanticDuplicates: int, databaseConnections: int, aiConnections: int, total: int}}
     */
    public function analyze(Investigation $investigation, IdentityUserContract $user): array
    {
        $investigation->load(['nodes', 'connections']);

        // Build connection counts cache for all nodes
        $this->buildConnectionCountsCache($investigation);

        // the canvas as this user may see it: what an answer names and what the AI is sent
        $mask = new CanvasMask($this->plugin, $user);
        $visibleNodes = $mask->nodes($investigation->nodes);
        $existingConnections = $this->getExistingConnectionPairs($investigation);

        // Duplicates and connections are collected apart (the duplicate checks look at the one,
        // the connection checks at the other) and joined in the same order as before
        $duplicates = [];
        $connections = [];

        // Find exact duplicates (same entity_id on canvas multiple times)
        $exactDuplicates = $this->findExactDuplicates($visibleNodes);
        foreach ($exactDuplicates as $dup) {
            $duplicates[] = $dup + ['type' => 'exact_duplicate'];
        }

        // Find semantic duplicates using AI
        if (count($visibleNodes) >= 2) {
            $semanticDuplicates = $this->findSemanticDuplicates($visibleNodes);
            foreach ($semanticDuplicates as $dup) {
                // Skip if already identified as exact duplicate
                if ($this->isDuplicatePairAlreadySuggested($duplicates, $dup['keepNode']['record_id'], $dup['duplicateNode']['record_id'])) {
                    continue;
                }
                $duplicates[] = $dup + ['type' => 'semantic_duplicate'];
            }
        }

        // Find missing database connections (one suggestion a pair: two relationship rows between
        // two records, of two types or in both directions, were two suggestions of one connection,
        // and accept-connection refuses the second as existing)
        $dbConnections = $this->findMissingDatabaseConnections($visibleNodes, $existingConnections, $investigation->partition_id);
        foreach ($dbConnections as $conn) {
            if ($this->isConnectionAlreadySuggested($connections, $conn['fromNode']['record_id'], $conn['toNode']['record_id'])) {
                continue;
            }
            $connections[] = $conn + ['type' => 'database_connection'];
        }

        // Find AI-suggested connections
        if (count($visibleNodes) >= 2) {
            $canvasConnections = array_map(static fn (array $conn): array => [
                'from' => ArrayShape::string($conn, 'from_node_id'),
                'to' => ArrayShape::string($conn, 'to_node_id'),
                'type' => ArrayShape::stringOrNull($conn, 'relationship_type') ?? 'related',
            ], $mask->connections($investigation->connections));
            $aiConnections = $this->findAISuggestedConnections($visibleNodes, $existingConnections, $canvasConnections);
            foreach ($aiConnections as $conn) {
                // Skip if connection already suggested
                if ($this->isConnectionAlreadySuggested($connections, $conn['fromNode']['record_id'], $conn['toNode']['record_id'])) {
                    continue;
                }
                $connections[] = $conn + ['type' => 'ai_connection'];
            }
        }

        $suggestions = [...$duplicates, ...$connections];

        // Sort by confidence (highest first)
        usort($suggestions, fn ($a, $b) => $b['confidence'] <=> $a['confidence']);

        // Add unique IDs
        foreach ($suggestions as &$suggestion) {
            $suggestion['id'] = (string) Str::uuid();
        }

        $exactDuplicates = count(array_filter($suggestions, fn ($s) => $s['type'] === 'exact_duplicate'));
        $semanticDuplicates = count(array_filter($suggestions, fn ($s) => $s['type'] === 'semantic_duplicate'));
        $databaseConnections = count(array_filter($suggestions, fn ($s) => $s['type'] === 'database_connection'));
        $aiConnections = count(array_filter($suggestions, fn ($s) => $s['type'] === 'ai_connection'));

        return [
            'suggestions' => $suggestions,
            'summary' => [
                'exactDuplicates' => $exactDuplicates,
                'semanticDuplicates' => $semanticDuplicates,
                'databaseConnections' => $databaseConnections,
                'aiConnections' => $aiConnections,
                'total' => count($suggestions),
            ],
        ];
    }

    /**
     * Find exact duplicates (same entity_id appearing multiple times on canvas).
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return list<DuplicateSuggestion>
     */
    protected function findExactDuplicates(array $nodes): array
    {
        $duplicates = [];

        // Group nodes by entity_id
        $byEntityId = [];
        foreach ($nodes as $node) {
            $byEntityId[self::entityKey($node)][] = $node;
        }

        // Find groups with more than one node
        foreach ($byEntityId as $entityKey => $group) {
            if (count($group) < 2) {
                continue;
            }

            // Use first node as "keep", mark others as duplicates
            $keepNode = $group[0];
            $keepConnectionCount = $this->countNodeConnections(self::nodeId($keepNode), $nodes);

            for ($i = 1; $i < count($group); $i++) {
                $duplicateNode = $group[$i];
                $dupConnectionCount = $this->countNodeConnections(self::nodeId($duplicateNode), $nodes);

                // Prefer to keep the node with more connections
                if ($dupConnectionCount > $keepConnectionCount) {
                    [$keepNode, $duplicateNode] = [$duplicateNode, $keepNode];
                    [$keepConnectionCount, $dupConnectionCount] = [$dupConnectionCount, $keepConnectionCount];
                }

                $duplicates[] = [
                    'keepNode' => $this->formatNodeForResponse($keepNode),
                    'duplicateNode' => $this->formatNodeForResponse($duplicateNode),
                    'connectionCount' => $dupConnectionCount,
                    'confidence' => 1.0,
                    'reason' => 'Exact duplicate: same entity appears multiple times on canvas',
                ];
            }
        }

        return $duplicates;
    }

    /**
     * Find semantic duplicates using AI analysis.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return list<DuplicateSuggestion>
     */
    protected function findSemanticDuplicates(array $nodes): array
    {
        $duplicates = [];

        $entities = $this->entitiesForAI($nodes);
        $readable = self::readable($nodes);

        try {
            $aiResult = $this->aiService->detectSemanticDuplicates($entities);

            foreach ($aiResult['duplicates'] as $dup) {
                // nodes whose record the user may read (restricted nodes all look alike to the AI:
                // "Restricted Entity" of one type), and two of them: a pair of one node, accepted,
                // merged the node into itself and deleted it with every connection it had
                $node1 = $this->findNodeById($readable, $dup['id1']);
                $node2 = $this->findNodeById($readable, $dup['id2']);

                if (!$node1 || !$node2 || $dup['id1'] === $dup['id2']) {
                    continue;
                }

                // Determine which to keep (prefer one with more connections)
                $conn1 = $this->countNodeConnections(self::nodeId($node1), $nodes);
                $conn2 = $this->countNodeConnections(self::nodeId($node2), $nodes);

                if ($conn2 > $conn1) {
                    [$node1, $node2] = [$node2, $node1];
                    [$conn1, $conn2] = [$conn2, $conn1];
                }

                $duplicates[] = [
                    'keepNode' => $this->formatNodeForResponse($node1),
                    'duplicateNode' => $this->formatNodeForResponse($node2),
                    'connectionCount' => $conn2,
                    'confidence' => self::confidenceOr($dup['confidence'], 0.8),
                    'reason' => self::textOr($dup['reason'], 'AI detected these entities may refer to the same thing'),
                ];
            }
        } catch (\Exception $e) {
            Log::warning('AI semantic duplicate detection failed', ['error' => $e->getMessage()]);
        }

        return $duplicates;
    }

    /**
     * Find missing connections from database relationships.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<string, true> $existingConnections
     * @return list<ConnectionSuggestion>
     */
    protected function findMissingDatabaseConnections(array $nodes, array $existingConnections, string $partitionId): array
    {
        $connections = [];
        // Records the user may read only: $nodes are getVisibleNodesForUser()'s, restricted ones
        // included (masked, can_access false), and a relationship between two records is shown
        // with its type and label - for restricted records it was suggested anyway.
        $nodes = array_values(array_filter($nodes, fn ($node) => ! empty($node['can_access'])));

        // Build entity lookup
        $nodeByEntityKey = [];
        foreach ($nodes as $node) {
            $nodeByEntityKey[self::entityKey($node)] = $node;
        }

        // Get all entity IDs on canvas
        $entityPairs = [];
        foreach ($nodes as $node) {
            $entityPairs[] = [
                'type' => ArrayShape::string($node, 'entity_type'),
                'id' => ArrayShape::string($node, 'entity_id'),
            ];
        }

        // Query relationships between entities on canvas
        // (entity_relationships columns are source_type/source_id/target_type/target_id)
        $relationships = EntityRelationship::where('partition_id', $partitionId)
            ->where(function ($query) use ($entityPairs) {
                foreach ($entityPairs as $entity) {
                    $query->orWhere(function ($q) use ($entity) {
                        $q->where('source_type', $entity['type'])
                            ->where('source_id', $entity['id']);
                    });
                    $query->orWhere(function ($q) use ($entity) {
                        $q->where('target_type', $entity['type'])
                            ->where('target_id', $entity['id']);
                    });
                }
            })
            ->get();

        foreach ($relationships as $rel) {
            $sourceKey = $rel->source_type . ':' . $rel->source_id;
            $targetKey = $rel->target_type . ':' . $rel->target_id;

            $sourceNode = $nodeByEntityKey[$sourceKey] ?? null;
            $targetNode = $nodeByEntityKey[$targetKey] ?? null;

            // Both entities must be on canvas, and two of them (a record related to itself is no
            // connection to suggest)
            if (!$sourceNode || !$targetNode || self::nodeId($sourceNode) === self::nodeId($targetNode)) {
                continue;
            }

            // Skip if connection already exists
            $pairKey = $this->getPairKey(self::nodeId($sourceNode), self::nodeId($targetNode));
            if (isset($existingConnections[$pairKey])) {
                continue;
            }

            // entity_relationships has no relationship_label column (core's create_core_tables), so
            // `$rel->relationship_label ?? ...` was always the fallback: the type's words
            $connections[] = [
                'fromNode' => $this->formatNodeForResponse($sourceNode),
                'toNode' => $this->formatNodeForResponse($targetNode),
                'relationshipType' => self::fit($rel->relationship_type ?? 'related_to', self::TYPE_LENGTH),
                'relationshipLabel' => self::fit(ucfirst(str_replace('_', ' ', $rel->relationship_type ?? 'Related To')), self::LABEL_LENGTH),
                'confidence' => 1.0,
                'reason' => 'Existing relationship found in database',
            ];
        }

        return $connections;
    }

    /**
     * Find AI-suggested connections based on content analysis.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<string, true> $existingConnections
     * @param list<array{from: string, to: string, type: string}> $existingForAI the canvas's connections, as the AI gets them
     * @return list<ConnectionSuggestion>
     */
    protected function findAISuggestedConnections(array $nodes, array $existingConnections, array $existingForAI): array
    {
        $connections = [];

        $entities = $this->entitiesForAI($nodes);
        $readable = self::readable($nodes);

        try {
            $aiResult = $this->aiService->suggestMissingConnections($entities, $existingForAI);

            foreach ($aiResult['suggestions'] as $suggestion) {
                // readable nodes, two of them (as findSemanticDuplicates(); accept-connection
                // refuses a self-connection)
                $fromNode = $this->findNodeById($readable, $suggestion['fromId']);
                $toNode = $this->findNodeById($readable, $suggestion['toId']);

                if (!$fromNode || !$toNode || $suggestion['fromId'] === $suggestion['toId']) {
                    continue;
                }

                // Skip if connection already exists
                $pairKey = $this->getPairKey(self::nodeId($fromNode), self::nodeId($toNode));
                if (isset($existingConnections[$pairKey])) {
                    continue;
                }

                $connections[] = [
                    'fromNode' => $this->formatNodeForResponse($fromNode),
                    'toNode' => $this->formatNodeForResponse($toNode),
                    'relationshipType' => self::fit(self::textOr($suggestion['type'], 'associated_with'), self::TYPE_LENGTH),
                    'relationshipLabel' => self::fit(self::textOr($suggestion['label'], 'Associated With'), self::LABEL_LENGTH),
                    'confidence' => self::confidenceOr($suggestion['confidence'], 0.7),
                    'reason' => self::textOr($suggestion['reason'], 'AI suggests these entities may be connected'),
                ];
            }
        } catch (\Exception $e) {
            Log::warning('AI connection suggestion failed', ['error' => $e->getMessage()]);
        }

        return $connections;
    }

    /**
     * $value, or $default when it is empty. The AI service normalises the model's JSON
     * (ai-service Support/AIResults): a field the model left out comes back as '' (text) or 0.0
     * (number), never missing, so the `?? default` these replace never applied — a suggestion
     * without a type was offered as relationship type '' and an unlabelled one with label ''.
     */
    private static function textOr(string $value, string $default): string
    {
        // blank is empty too: accept-connection gets it trimmed to nothing
        return trim($value) !== '' ? $value : $default;
    }

    /**
     * $confidence, or $default when the model gave none (AIResults: 0.0; it is asked for >= 0.7).
     * AIResults::confidence() keeps a confidence finite and within [0, 1] (ai-service AI-04: a
     * model's 95 was shown as 9500%, and "1e400", INF once read, could not be encoded, a 500), so
     * this is within (0, 1] (SuggestionNarrowingPropertyTest).
     */
    private static function confidenceOr(float $confidence, float $default): float
    {
        return $confidence > 0.0 ? $confidence : $default;
    }

    /** accept-connection's limits ('relationshipType' max:50, 'relationshipLabel' max:100): a suggestion past them could not be accepted (a 422) */
    private const TYPE_LENGTH = 50;

    private const LABEL_LENGTH = 100;

    /** $text cut to $length code points, between whole characters. */
    private static function fit(string $text, int $length): string
    {
        return GraphemeText::cut($text, $length);
    }

    /**
     * The nodes whose record the user may read (getVisibleNodesForUser()'s can_access): the only
     * ones a suggestion may name, as findMissingDatabaseConnections() already had it.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private static function readable(array $nodes): array
    {
        return array_values(array_filter($nodes, fn (array $node): bool => ! empty($node['can_access'])));
    }

    /**
     * Merge two nodes: delete the duplicate and transfer its connections to the kept node.
     *
     * $check throws to refuse the merge. It gets the connections of the deleted node, all of which move or
     * are dropped, once they are locked: what is written on them stays as it is until the merge is stored,
     * so a right it finds covers every text that moves or goes (one asked before could be withdrawn, and the
     * text written after that, by the time they move).
     *
     * @param (\Closure(Collection<int, InvestigationConnection>): void)|null $check
     * @return array{transferredConnections: int}
     */
    public function mergeNodes(Investigation $investigation, string $keepNodeId, string $deleteNodeId, ?\Closure $check = null): array
    {
        // a node merged into itself: every connection of it found itself as the existing one and
        // was deleted, then the node (acceptDuplicateSuggestion() refuses it first, a 422)
        if ($keepNodeId === $deleteNodeId) {
            throw new \InvalidArgumentException('A node cannot be merged into itself');
        }

        $transferredCount = 0;

        \NewSolari\Core\Database\WriteLock::transaction(InvestigationNode::class, function () use ($investigation, $keepNodeId, $deleteNodeId, $check, &$transferredCount) {
            // Get connections involving the node to delete: first, and locked (MySQL's snapshot is taken after it)
            $connections = InvestigationConnection::where('investigation_id', $investigation->record_id)
                ->where(function ($q) use ($deleteNodeId) {
                    $q->where('from_node_id', $deleteNodeId)
                        ->orWhere('to_node_id', $deleteNodeId);
                })
                ->lockForUpdate()->get();
            if ($check !== null) {
                $check($connections);
            }

            // Get the node to delete
            $deleteNode = InvestigationNode::where('record_id', $deleteNodeId)
                ->where('investigation_id', $investigation->record_id)
                ->first();

            if (!$deleteNode) {
                throw new \Exception('Node to delete not found');
            }

            // Transfer connections to the kept node
            foreach ($connections as $conn) {
                $newFromId = $conn->from_node_id === $deleteNodeId ? $keepNodeId : $conn->from_node_id;
                $newToId = $conn->to_node_id === $deleteNodeId ? $keepNodeId : $conn->to_node_id;

                // Skip self-connections
                if ($newFromId === $newToId) {
                    $conn->delete();
                    continue;
                }

                // Check if connection already exists
                $exists = InvestigationConnection::where('investigation_id', $investigation->record_id)
                    ->where(function ($q) use ($newFromId, $newToId) {
                        $q->where(function ($q2) use ($newFromId, $newToId) {
                            $q2->where('from_node_id', $newFromId)
                                ->where('to_node_id', $newToId);
                        })->orWhere(function ($q2) use ($newFromId, $newToId) {
                            $q2->where('from_node_id', $newToId)
                                ->where('to_node_id', $newFromId);
                        });
                    })
                    ->exists();

                if ($exists) {
                    // Delete duplicate connection
                    $conn->delete();
                } else {
                    // Transfer connection
                    $conn->from_node_id = $newFromId;
                    $conn->to_node_id = $newToId;
                    $conn->save();
                    $transferredCount++;
                }
            }

            // Delete the duplicate node
            $deleteNode->delete();
        });

        return ['transferredConnections' => $transferredCount];
    }

    /**
     * Get existing connection pairs for quick lookup.
     *
     * @return array<string, true>
     */
    protected function getExistingConnectionPairs(Investigation $investigation): array
    {
        $pairs = [];
        foreach ($investigation->connections as $conn) {
            $key = $this->getPairKey($conn->from_node_id, $conn->to_node_id);
            $pairs[$key] = true;
        }

        return $pairs;
    }

    /**
     * Get a consistent key for a node pair (order-independent).
     */
    protected function getPairKey(string $id1, string $id2): string
    {
        return $id1 < $id2 ? "{$id1}:{$id2}" : "{$id2}:{$id1}";
    }

    /**
     * Build a cache of connection counts for all nodes in the investigation.
     */
    protected function buildConnectionCountsCache(Investigation $investigation): void
    {
        $this->connectionCounts = [];

        foreach ($investigation->connections as $conn) {
            $fromId = $conn->from_node_id;
            $toId = $conn->to_node_id;

            $this->connectionCounts[$fromId] = ($this->connectionCounts[$fromId] ?? 0) + 1;
            $this->connectionCounts[$toId] = ($this->connectionCounts[$toId] ?? 0) + 1;
        }
    }

    /**
     * Count connections for a node using the cached counts.
     *
     * @param array<int, array<string, mixed>> $nodes
     */
    protected function countNodeConnections(string $nodeId, array $nodes): int
    {
        return $this->connectionCounts[$nodeId] ?? 0;
    }

    /**
     * The nodes as the AI analysis gets them. $nodes come from getVisibleNodesForUser(), which
     * MASKS a node whose record the user may not read (can_access false, "Restricted Entity")
     * rather than dropping it: such a node keeps its place, but its record's text is not sent.
     * It was, and the AI's duplicate/connection reasons came back to the user built from the
     * owner's private record.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return list<array{id: string, type: string, label: string, content: string}>
     */
    protected function entitiesForAI(array $nodes): array
    {
        $entities = [];
        foreach ($nodes as $node) {
            $entityType = ArrayShape::string($node, 'entity_type');
            $entity = ! empty($node['can_access']) ? $this->resolveNodeEntity($node) : null;
            $entities[] = [
                'id' => self::nodeId($node),
                'type' => $entityType,
                'label' => self::nodeLabel($node),
                'content' => $entity ? $this->extractEntityContent($entity, $entityType) : '',
            ];
        }

        return $entities;
    }

    /**
     * Resolve the entity linked to a node.
     *
     * @param array<string, mixed> $node
     */
    protected function resolveNodeEntity(array $node): ?BaseEntity
    {
        $id = $node['record_id'] ?? null;
        $nodeModel = is_string($id) ? InvestigationNode::find($id) : null; // find() of an array is a Collection

        return $nodeModel?->resolveEntity();
    }

    /**
     * Extract content from an entity for AI analysis.
     */
    protected function extractEntityContent(BaseEntity $entity, string $type): string
    {
        $content = [];
        $field = fn (string $attribute): ?string => EntityText::filled($entity, $attribute);

        // Common fields (content: an array cast is sent as its JSON, as before)
        foreach (['title', 'name', 'description', 'content', 'notes'] as $attribute) {
            $content[] = $field($attribute);
        }

        // Type-specific fields, from each kind's own columns (owner, 2026-12-12: `address`,
        // `occupation` and `organization` are no record's columns), an event's dates as their day
        $labelled = match ($type) {
            'person' => ['' => $field('full_name')],
            'place' => ['Address: ' => $field('street_address'), 'Address line 2: ' => $field('street_address_2'),
                'City: ' => $field('city'), 'State: ' => $field('state'), 'Postal code: ' => $field('postal_code'),
                'Country: ' => $field('country')],
            'event' => ['Start date: ' => EntityText::day($entity, 'start_date'), 'Start time: ' => $field('start_time'),
                'End date: ' => EntityText::day($entity, 'end_date'), 'End time: ' => $field('end_time'),
                'Location: ' => $field('location')],
            default => [],
        };
        foreach ($labelled as $label => $text) {
            $content[] = $text === null ? null : $label.$text;
        }

        return implode("\n", array_filter($content, fn (?string $text): bool => $text !== null));
    }

    /**
     * Format a node for API response.
     *
     * @param array<string, mixed> $node
     * @return NodeRef
     */
    protected function formatNodeForResponse(array $node): array
    {
        return [
            'record_id' => self::nodeId($node),
            'entity_type' => ArrayShape::string($node, 'entity_type'),
            'entity_id' => ArrayShape::string($node, 'entity_id'),
            'display_label' => self::nodeLabel($node),
            'x' => StoredNumber::of($node, 'x', 0.0),
            'y' => StoredNumber::of($node, 'y', 0.0),
        ];
    }

    /**
     * A node's record_id.
     *
     * @param array<string, mixed> $node
     */
    private static function nodeId(array $node): string
    {
        return ArrayShape::string($node, 'record_id');
    }

    /**
     * 'entity_type:entity_id' of a node: the record it links to.
     *
     * @param array<string, mixed> $node
     */
    private static function entityKey(array $node): string
    {
        return ArrayShape::string($node, 'entity_type').':'.ArrayShape::string($node, 'entity_id');
    }

    /**
     * A node's label: its display_label (getVisibleNodesForUser(), masked for a restricted
     * node), else its label_override, else 'Unknown'.
     *
     * @param array<string, mixed> $node
     */
    private static function nodeLabel(array $node): string
    {
        return ArrayShape::stringOrNull($node, 'display_label') ?? ArrayShape::stringOrNull($node, 'label_override') ?? 'Unknown';
    }

    /**
     * Find a node by its record_id.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, mixed>|null
     */
    protected function findNodeById(array $nodes, string $id): ?array
    {
        foreach ($nodes as $node) {
            if ($node['record_id'] === $id) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Check if a duplicate pair is already suggested.
     *
     * @param list<DuplicateSuggestion> $suggestions
     */
    protected function isDuplicatePairAlreadySuggested(array $suggestions, string $id1, string $id2): bool
    {
        foreach ($suggestions as $suggestion) {
            $keepId = $suggestion['keepNode']['record_id'];
            $dupId = $suggestion['duplicateNode']['record_id'];
            if (($keepId === $id1 && $dupId === $id2) || ($keepId === $id2 && $dupId === $id1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a connection is already suggested.
     *
     * @param list<ConnectionSuggestion> $suggestions
     */
    protected function isConnectionAlreadySuggested(array $suggestions, string $fromId, string $toId): bool
    {
        foreach ($suggestions as $suggestion) {
            $suggFromId = $suggestion['fromNode']['record_id'];
            $suggToId = $suggestion['toNode']['record_id'];
            if (($suggFromId === $fromId && $suggToId === $toId) || ($suggFromId === $toId && $suggToId === $fromId)) {
                return true;
            }
        }

        return false;
    }
}
