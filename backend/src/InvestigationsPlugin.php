<?php

namespace NewSolari\Investigations;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Core\Plugin\MetaAppBase;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Core\Support\ValidationRules;
use Illuminate\Support\Collection;

/**
 * Investigations Meta-App Plugin.
 *
 * Provides canvas-based investigation functionality for linking and visualizing
 * entities from mini-apps with timeline, mind mapping, and real-time collaboration.
 */
class InvestigationsPlugin extends MetaAppBase
{
    /**
     * InvestigationsPlugin constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->pluginId = 'investigations-meta-app';
        $this->pluginName = 'Investigations';
        $this->description = 'Canvas-based investigation tool for linking and visualizing entities';
        $this->version = '1.0.0';

        $this->permissions = [
            'investigations.create',
            'investigations.read',
            'investigations.update',
            'investigations.delete',
            'investigations.manage',
            'investigations.export',
        ];

        $this->miniAppDependencies = [
            'people-mini-app',
            'places-mini-app',
            'events-mini-app',
            'entities-mini-app',
            'notes-mini-app',
            'tasks-mini-app',
            'files-mini-app',
            'hypotheses-mini-app',
            'motives-mini-app',
            'blocknotes-mini-app',
            'inventory-objects-mini-app',
        ];

        $this->routes = [
            '/api/investigations',
            '/api/investigations/{id}',
            '/api/investigations/search',
            '/api/investigations/export',
            '/api/investigations/stats',
            '/api/investigations/{id}/canvas',
            '/api/investigations/{id}/timeline',
            '/api/investigations/{id}/graph',
            '/api/investigations/{id}/layout',
            '/api/investigations/{id}/nodes',
            '/api/investigations/{id}/nodes/bulk',
            '/api/investigations/{id}/nodes/positions',
            '/api/investigations/{id}/nodes/{nodeId}',
            '/api/investigations/{id}/connections',
            '/api/investigations/{id}/connections/{connId}',
            '/api/investigations/{id}/drawings',
            '/api/investigations/{id}/drawings/batch',
            '/api/investigations/{id}/drawings/{drawingId}',
            '/api/investigations/{id}/relationships/existing',
        ];

        $this->database = [
            'migrations' => [
                'create_investigations_tables',
                'add_mindcanvas_features_to_investigations',
            ],
            'models' => [
                'Investigation',
                'InvestigationNode',
                'InvestigationConnection',
                'InvestigationDrawing',
            ],
        ];
    }

    /**
     * Get the container model class.
     */
    public function getContainerModel(): string
    {
        return Investigation::class;
    }

    /**
     * The records made on a case that can be deleted with it, when its deleter asks for it: the eight
     * types the investigations service installs (service/composer.json), so that it and the webos app
     * do the same. The other types a case makes (tasks, files, tags, blocknotes ...) are always kept
     * (MadeFromRecords; the owner's decision of 2026-12-23).
     *
     * @return list<string>
     */
    protected function deletableMadeFromTypes(): array
    {
        return ['entities', 'events', 'hypotheses', 'inventory_objects', 'motives', 'notes', 'people', 'places'];
    }

    /**
     * Get container data validation rules.
     *
     * @return array<string, string>
     */
    public function getValidationRules(): array
    {
        return [
            'record_id' => 'sometimes|string|max:36',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            // the stored statuses (Investigation::STATUS_*, the column's default 'open'). "Active"
            // is not one: it is the statistics' open + in_progress (getStatistics())
            'status' => 'nullable|string|in:open,in_progress,on_hold,closed,archived',
            'priority' => ValidationRules::priority('4-level'),
            'case_number' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'canvas_state' => 'nullable|array',
            'default_layout' => 'nullable|string|in:freeform,grid,timeline,hierarchical,radial,force-directed',
            'is_public' => 'boolean',
            // a string column (varchar 255, no cast): the SPA sends the tag list as JSON text,
            // '["fraud","harbour"]', and null to clear it. There was no rule, so the controllers'
            // validated() dropped tags and none were ever saved.
            'tags' => 'nullable|string|max:255',
            'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
            'created_by' => 'sometimes|string|max:36|exists:identity_users,record_id',
            'updated_by' => 'nullable|string|max:36|exists:identity_users,record_id',
        ];
    }

    /**
     * Get the list of entity types that can be linked to investigations.
     * 11 types (no blocknote).
     *
     * @return list<string>
     */
    public function getLinkableEntityTypes(): array
    {
        return [
            'person',
            'entity',
            'place',
            'event',
            'note',
            'task',
            'file',
            'hypothesis',
            'motive',
            'inventory_object',
            'tag',
        ];
    }

    /**
     * Get timeline date fields for each linkable entity type.
     * Simplified to only show events with start_date and end_date.
     *
     * @return array<string, list<string>> entity type => its date fields
     */
    public function getTimelineDateFields(): array
    {
        return [
            'person' => [],
            'entity' => [],
            'place' => [],
            'event' => ['start_date', 'end_date'],
            'note' => [],
            'task' => [],
            'file' => [],
            'hypothesis' => [],
            'motive' => [],
            'inventory_object' => [],
            'tag' => [],
        ];
    }

    /**
     * Get visual configuration for each linkable entity type.
     *
     * @return array<string, array{icon: string, color: string, backgroundColor: string, borderColor: string}>
     */
    public function getEntityVisualConfig(): array
    {
        return [
            'person' => [
                'icon' => 'user',
                'color' => '#3b82f6',
                'backgroundColor' => '#dbeafe',
                'borderColor' => '#3b82f6',
            ],
            'entity' => [
                'icon' => 'building',
                'color' => '#8b5cf6',
                'backgroundColor' => '#ede9fe',
                'borderColor' => '#8b5cf6',
            ],
            'place' => [
                'icon' => 'map-pin',
                'color' => '#10b981',
                'backgroundColor' => '#d1fae5',
                'borderColor' => '#10b981',
            ],
            'event' => [
                'icon' => 'calendar',
                'color' => '#ef4444',
                'backgroundColor' => '#fee2e2',
                'borderColor' => '#ef4444',
            ],
            'note' => [
                'icon' => 'file-text',
                'color' => '#f59e0b',
                'backgroundColor' => '#fef3c7',
                'borderColor' => '#f59e0b',
            ],
            'task' => [
                'icon' => 'check-square',
                'color' => '#06b6d4',
                'backgroundColor' => '#cffafe',
                'borderColor' => '#06b6d4',
            ],
            'file' => [
                'icon' => 'paperclip',
                'color' => '#6b7280',
                'backgroundColor' => '#f3f4f6',
                'borderColor' => '#6b7280',
            ],
            'hypothesis' => [
                'icon' => 'lightbulb',
                'color' => '#eab308',
                'backgroundColor' => '#fef9c3',
                'borderColor' => '#eab308',
            ],
            'motive' => [
                'icon' => 'target',
                'color' => '#f97316',
                'backgroundColor' => '#ffedd5',
                'borderColor' => '#f97316',
            ],
            'inventory_object' => [
                'icon' => 'package',
                'color' => '#84cc16',
                'backgroundColor' => '#ecfccb',
                'borderColor' => '#84cc16',
            ],
            'tag' => [
                'icon' => 'tag',
                'color' => '#ec4899',
                'backgroundColor' => '#fce7f3',
                'borderColor' => '#ec4899',
            ],
        ];
    }

    /**
     * Get integration routes.
     *
     * @return list<string>
     */
    public function getIntegrationRoutes(): array
    {
        return $this->routes;
    }

    /**
     * Initialize integration logic.
     */
    protected function initializeIntegrationLogic(): void
    {
        // Integration logic is handled through the MetaAppBase methods
        // and the specific services (TimelineService, LayoutService)
    }

    /**
     * Apply search filter to investigation query.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<covariant \NewSolari\Core\Entity\BaseEntity>  $query
     */
    protected function applySearchFilter($query, string $searchTerm): void
    {
        // Escape LIKE special characters to prevent pattern injection
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchTerm);
        $query->where(function ($q) use ($escaped) {
            $q->where('title', 'LIKE', '%' . $escaped . '%')
              ->orWhere('description', 'LIKE', '%' . $escaped . '%')
              ->orWhere('case_number', 'LIKE', '%' . $escaped . '%')
              ->orWhere('status', 'LIKE', '%' . $escaped . '%')
              ->orWhere('priority', 'LIKE', '%' . $escaped . '%');
        });
    }

    /**
     * Get investigations with additional related data.
     *
     * @return \Illuminate\Database\Eloquent\Builder<covariant \NewSolari\Core\Entity\BaseEntity> core's container query (getContainerQuery() builds it from a class-string)
     * @param array<string, mixed> $filters
     */
    public function getInvestigationsQuery(IdentityUserContract $user, array $filters = [], bool $withRelations = false)
    {
        $query = $this->getContainerQuery($user, $filters);

        // Always include node count for display in list view
        $query->withCount('nodes');

        if ($withRelations) {
            $query->with(['nodes', 'connections']);
        }

        // Default sorting
        $query->orderBy('updated_at', 'desc');

        return $query;
    }

    /**
     * Get investigation statistics for the user.
     * Uses aggregate queries to avoid loading all records into memory.
     *
     * @return array<string, mixed>
     */
    public function getStatistics(IdentityUserContract $user): array
    {
        $baseQuery = $this->getContainerQuery($user);

        // Use aggregate queries instead of loading all records
        $total = (clone $baseQuery)->count();
        $byStatus = self::counts((clone $baseQuery)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status'));

        $byPriority = self::counts((clone $baseQuery)
            ->selectRaw('priority, COUNT(*) as count')
            ->groupBy('priority')
            ->pluck('count', 'priority'));

        $byPublic = self::counts((clone $baseQuery)
            ->selectRaw('is_public, COUNT(*) as count')
            ->groupBy('is_public')
            ->pluck('count', 'is_public'));

        // For node/connection counts, we need to count all nodes across all investigations
        // Use a direct query on the nodes table for accuracy
        $investigationIds = (clone $baseQuery)->pluck('record_id');
        $totalNodes = \NewSolari\Investigations\Models\InvestigationNode::whereIn('investigation_id', $investigationIds)->count();
        $totalConnections = \NewSolari\Investigations\Models\InvestigationConnection::whereIn('investigation_id', $investigationIds)->count();

        // "active" is a computed value = open + in_progress
        $openCount = $byStatus[Investigation::STATUS_OPEN] ?? 0;
        $inProgressCount = $byStatus[Investigation::STATUS_IN_PROGRESS] ?? 0;
        $activeCount = $openCount + $inProgressCount;

        return [
            'total' => $total,
            'total_investigations' => $total,
            'by_status' => [
                'open' => $openCount,
                'active' => $activeCount,
                'in_progress' => $inProgressCount,
                'on_hold' => $byStatus[Investigation::STATUS_ON_HOLD] ?? 0,
                'closed' => $byStatus[Investigation::STATUS_CLOSED] ?? 0,
                'archived' => $byStatus[Investigation::STATUS_ARCHIVED] ?? 0,
            ],
            'open_investigations' => $openCount,
            'in_progress_investigations' => $inProgressCount,
            'on_hold_investigations' => $byStatus[Investigation::STATUS_ON_HOLD] ?? 0,
            'closed_investigations' => $byStatus[Investigation::STATUS_CLOSED] ?? 0,
            'archived_investigations' => $byStatus[Investigation::STATUS_ARCHIVED] ?? 0,
            'by_priority' => $byPriority,
            'total_nodes' => $totalNodes,
            'total_connections' => $totalConnections,
            'public_investigations' => $byPublic[1] ?? $byPublic['1'] ?? 0,
            'private_investigations' => $byPublic[0] ?? $byPublic['0'] ?? 0,
        ];
    }

    /**
     * A grouped COUNT(*) (pluck('count', <group>)) as ints: the driver returns an int, or digit
     * text with emulated prepares. Anything else is not a count: a logged 500.
     *
     * @param  Collection<array-key, mixed>  $counts
     * @return array<array-key, int>
     */
    private static function counts(Collection $counts): array
    {
        $ints = [];
        foreach ($counts as $group => $count) {
            if (is_string($count) && ctype_digit($count)) {
                $count = (int) $count;
            }
            if (! is_int($count)) {
                throw new MalformedDataException(DataOrigin::Internal, "count.{$group}", 'an integer', get_debug_type($count));
            }
            $ints[$group] = $count;
        }

        return $ints;
    }

    /**
     * Get node validation rules.
     *
     * @return array<string, string>
     */
    public function getNodeValidationRules(): array
    {
        return [
            'investigation_id' => 'required|string|max:36|exists:investigations,record_id',
            'entity_type' => 'required|string|max:64',
            'entity_id' => 'required|string|max:36',
            // the canvas's positions, as updateNode() / updateNodePositions() / bulk take them: any
            // number was taken on create (and restore), and one past decimal(10,2) was a database
            // error on MySQL (a 500; INVEST 2026-12-02). The canvas: InvestigationNode::POSITION_LIMIT.
            'x' => 'nullable|'.InvestigationNode::POSITION_RULE,
            'y' => 'nullable|'.InvestigationNode::POSITION_RULE,
            'width' => 'nullable|numeric|min:50|max:800',
            'height' => 'nullable|numeric|min:30|max:600',
            'z_index' => 'nullable|integer',
            'style' => 'nullable|array',
            'label_override' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'tags' => 'nullable|array|max:50',
            'tags.*' => 'string|max:100',
            'is_pinned' => 'nullable|boolean',
            'is_collapsed' => 'nullable|boolean',
        ];
    }

    /**
     * Validate node data.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validateNodeData(array $data): array
    {
        $rules = $this->getNodeValidationRules();

        $validator = \Illuminate\Support\Facades\Validator::make($data, $rules);

        if ($validator->fails()) {
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        // Validate entity type is linkable (a string: 'required|string' passed)
        $entityType = ArrayShape::string($data, 'entity_type', DataOrigin::Input);
        if (! in_array($entityType, $this->getLinkableEntityTypes(), true)) {
            // a validation message (the controller shows it); an \InvalidArgumentException's
            // message is exception text to the controller, which no longer echoes one
            throw \Illuminate\Validation\ValidationException::withMessages([
                'entity_type' => ["Entity type '{$entityType}' is not linkable to investigations"],
            ]);
        }

        return self::validatedFields($validator);
    }

    /**
     * A passed validator's validated(): keyed by the rules' attribute names, so every key is a
     * string (Validator::validated() is typed as a bare array).
     *
     * @return array<string, mixed>
     */
    private static function validatedFields(\Illuminate\Contracts\Validation\Validator $validator): array
    {
        return ArrayShape::asObject($validator->validated(), DataOrigin::Input);
    }

    /**
     * Get connection validation rules.
     *
     * @return array<string, string>
     */
    public function getConnectionValidationRules(): array
    {
        $validAnchors = implode(',', InvestigationConnection::VALID_ANCHORS);

        return [
            'investigation_id' => 'required|string|max:36|exists:investigations,record_id',
            'from_node_id' => 'required|string|max:36|exists:investigation_nodes,record_id',
            'to_node_id' => 'required|string|max:36|exists:investigation_nodes,record_id|different:from_node_id',
            'from_side' => "nullable|string|in:{$validAnchors}",
            'to_side' => "nullable|string|in:{$validAnchors}",
            'style' => ValidationRules::lineStyle(),
            'path_type' => 'nullable|string|in:curved,straight,orthogonal',
            'color' => 'nullable|string|max:7|regex:/^#[a-fA-F0-9]{6}$/',
            'thickness' => 'nullable|numeric|min:0.5|max:10',
            'arrow_type' => 'nullable|string|in:none,forward,backward,both',
            'relationship_type' => 'nullable|string|max:64',
            'relationship_label' => 'nullable|string|max:255',
            'sentiment' => 'nullable|string|in:neutral,positive,negative',
            'weight' => 'nullable|integer|min:1|max:10',
            'notes' => 'nullable|string',
        ];
    }

    /**
     * Validate connection data.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validateConnectionData(array $data): array
    {
        $rules = $this->getConnectionValidationRules();

        $validator = \Illuminate\Support\Facades\Validator::make($data, $rules);

        if ($validator->fails()) {
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        return self::validatedFields($validator);
    }

    /** The canvas state's zoom range (the SPA clamps to the same: store.ts setZoom()). */
    public const MIN_ZOOM = 0.1;

    public const MAX_ZOOM = 4;

    /** The largest side a node has (updateNode: width up to 800, height up to 600). */
    public const MAX_NODE_SIDE = 800;

    /** The widest and tallest view the pan has to cover, in screen (CSS) pixels: past any screen. */
    public const VIEW_MARGIN = 10000;

    /**
     * The saved pan (panX / panY) the canvas state takes: every pan the SPA can reach (owner's
     * answer, 2026-12-06; INVEST-2; verification/coverage/investigations.md INVS-15). The SPA draws
     * canvas point c at screen point p + c * z (pan p, zoom z). A pan that shows anything of the
     * canvas puts some content point c - a node's position within +-POSITION_LIMIT plus its size,
     * at most MAX_NODE_SIDE - at some screen point s within a view of at most VIEW_MARGIN pixels:
     * p = s - c * z, so |p| <= MAX_ZOOM * (POSITION_LIMIT + MAX_NODE_SIDE) + VIEW_MARGIN = 413,200.
     * The SPA clamps its pan to the same (CANVAS_PAN_LIMIT). It was +-100000: a view of a node near
     * the edge at zoom 4 (pan about -400000) could not be saved.
     */
    public const PAN_LIMIT = self::MAX_ZOOM * (InvestigationNode::POSITION_LIMIT + self::MAX_NODE_SIDE) + self::VIEW_MARGIN;

    /**
     * Get canvas state validation rules.
     *
     * @return array<string, string>
     */
    public function getCanvasStateValidationRules(): array
    {
        $pan = 'nullable|numeric|between:-'.self::PAN_LIMIT.','.self::PAN_LIMIT;

        return [
            'zoom' => 'nullable|numeric|min:'.self::MIN_ZOOM.'|max:'.self::MAX_ZOOM,
            'panX' => $pan,
            'panY' => $pan,
            'layoutType' => 'nullable|string|in:freeform,grid,timeline,hierarchical,radial,force-directed',
        ];
    }

    /**
     * Validate canvas state data.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validateCanvasStateData(array $data): array
    {
        $rules = $this->getCanvasStateValidationRules();

        $validator = \Illuminate\Support\Facades\Validator::make($data, $rules);

        if ($validator->fails()) {
            throw new \Illuminate\Validation\ValidationException($validator);
        }

        return self::validatedFields($validator);
    }

    /**
     * The partition a case $user creates in this request is stored in, decided as
     * createContainerItem() decides it for the row (storedPartition(): the request's validated
     * partition, else the user's home). The case number is checked against this partition's: it was
     * checked in the home partition, so a system user working in another one was refused numbers free
     * there and got the unique index's 500 for a taken one (2026-12-22, INVS-02).
     */
    public function newInvestigationPartition(IdentityUserContract $user): ?string
    {
        return $this->storedPartition($user, $user->getPartitionId());
    }
}
