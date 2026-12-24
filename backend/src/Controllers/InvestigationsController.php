<?php

namespace NewSolari\Investigations\Controllers;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\Traits\RelationshipControllerTrait;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\GraphemeText;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Core\Support\Pagination;
use NewSolari\Investigations\Events\CanvasStateUpdated;
use NewSolari\Investigations\Events\ConnectionAdded;
use NewSolari\Investigations\Events\ConnectionRemoved;
use NewSolari\Investigations\Events\ConnectionUpdated;
use NewSolari\Investigations\Events\DrawingAdded;
use NewSolari\Investigations\Events\DrawingRemoved;
use NewSolari\Investigations\Events\DrawingUpdated;
use NewSolari\Investigations\Events\NodeAdded;
use NewSolari\Investigations\Events\NodeMoved;
use NewSolari\Investigations\Events\NodeRemoved;
use NewSolari\Investigations\Events\NodeUpdated;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Services\LayoutService;
use NewSolari\Investigations\Services\TimelineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

use NewSolari\Core\Http\BaseController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class InvestigationsController extends BaseController
{
    use RelationshipControllerTrait;

    /**
     * The Investigations plugin instance.
     */
    protected ?InvestigationsPlugin $plugin = null;

    /**
     * Service instances (lazy-loaded).
     */
    protected ?TimelineService $timelineService = null;
    protected ?LayoutService $layoutService = null;

    /**
     * Get the Investigations plugin instance.
     */
    protected function getPlugin(): InvestigationsPlugin
    {
        if (!$this->plugin) {
            $this->plugin = new InvestigationsPlugin();
        }
        return $this->plugin;
    }

    /**
     * Get the TimelineService instance.
     */
    protected function getTimelineService(): TimelineService
    {
        if (!$this->timelineService) {
            $this->timelineService = new TimelineService($this->getPlugin());
        }
        return $this->timelineService;
    }

    /**
     * Get the LayoutService instance.
     */
    protected function getLayoutService(): LayoutService
    {
        if (!$this->layoutService) {
            $this->layoutService = new LayoutService();
        }
        return $this->layoutService;
    }

    /**
     * List investigations with pagination and filtering.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $plugin = $this->getPlugin();
            if (!$plugin->checkUserPermission($user, 'investigations.read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $filters = $this->listFilters($request, ['status', 'priority', 'search', 'is_public', 'folder_id']);
            $perPage = Pagination::perPage($request, 15, 100); // core's rule (`integer|min:1` took a JSON true as 1)
            $withRelations = $request->boolean('with_relations', false);

            // getInvestigationsQuery handles all filters including search
            $query = $plugin->getInvestigationsQuery($user, $filters, $withRelations);

            $investigations = $query->paginate($perPage);

            return $this->successResponse([
                // with_relations: each one's nodes and connections masked as in show()
                'investigations' => array_map(fn (Investigation $investigation) => $this->investigationForUser($investigation, $user), self::investigations($investigations->items())),
                'pagination' => [
                    'current_page' => $investigations->currentPage(),
                    'last_page' => $investigations->lastPage(),
                    'per_page' => $investigations->perPage(),
                    'total' => $investigations->total(),
                ],
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('List investigations failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to list investigations', 500);
        }
    }

    /**
     * The request's canvas_state (create, update) held to PUT /{id}/canvas's rules
     * (InvestigationsPlugin::getCanvasStateValidationRules(): zoom 0.1..4, panX / panY within
     * +-PAN_LIMIT, layoutType a layout), a ValidationException naming canvas_state.<key> (a 422,
     * nothing stored); keys those rules do not know are dropped, as that route drops them. The two
     * routes took any array ('nullable|array'), so the canvas route's rules could be gone round
     * (INVEST-2 round 3, 2026-12-06; INVS-15). The plugin's container rules stay 'nullable|array':
     * nested rules there would reach core's update, which revalidates the stored values field by
     * field.
     *
     * @param  array<string, mixed>  $data  the request's validated fields
     * @return array<string, mixed>
     */
    private function withCanvasState(array $data): array
    {
        if (! isset($data['canvas_state']) || ! is_array($data['canvas_state'])) {
            return $data; // none sent, or null ('nullable|array' let nothing else through)
        }
        $rules = [];
        foreach ($this->getPlugin()->getCanvasStateValidationRules() as $key => $rule) {
            $rules["canvas_state.{$key}"] = $rule;
        }
        $validator = Validator::make(['canvas_state' => $data['canvas_state']], $rules);
        if ($validator->fails()) {
            throw new \Illuminate\Validation\ValidationException($validator);
        }
        $validated = self::validatedFields($validator);
        $data['canvas_state'] = isset($validated['canvas_state']) && is_array($validated['canvas_state']) ? $validated['canvas_state'] : [];

        return $data;
    }

    /**
     * The case number's rules plus: unique among the partition's investigations (deleted ones too,
     * as the index counts them), $ignore aside. A duplicate was the insert's unique-index violation,
     * a 500; the index was instance-wide, so another partition's case number refused this one
     * (2026-11-30, core's TenantIsolationPropertyTest; the index is per partition since
     * 2026_11_30_000001_scope_investigation_case_numbers_to_partition).
     *
     * @param  string|object|list<string|object>  $rules
     * @return list<string|object>
     */
    private static function caseNumberRules(string|object|array $rules, ?string $partitionId, ?string $ignore = null): array
    {
        $list = is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]);
        $unique = \Illuminate\Validation\Rule::unique('investigations', 'case_number')->where('partition_id', $partitionId);
        if ($ignore !== null) {
            $unique->ignore($ignore, 'record_id');
        }
        $list[] = $unique;

        return $list;
    }

    /**
     * Create a new investigation.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $plugin = $this->getPlugin();
            if (!$plugin->checkUserPermission($user, 'investigations.create')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // Get validation rules and make system fields optional (they're auto-populated)
            $rules = $plugin->getValidationRules();
            unset($rules['partition_id'], $rules['created_by']);
            $rules['case_number'] = self::caseNumberRules($rules['case_number'] ?? 'nullable|string|max:100', $plugin->newInvestigationPartition($user));

            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            // the partition: createContainerItem()'s decision (newInvestigationPartition() above), never the data's
            $data = $this->withCanvasState(self::validatedFields($validator));
            $data['created_by'] = $user->getRecordId();

            $investigation = $plugin->createContainerItem($data, $user);

            return $this->successResponse([
                'investigation' => $investigation->toArray(),
                'message' => 'Investigation created successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse('Validation failed', 422, ['errors' => $e->errors()]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Create investigation failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to create investigation', 500);
        }
    }

    /**
     * Get a single investigation with nodes and connections.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::with(['nodes', 'connections', 'drawings', 'creator'])->find($id);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // nodes and connections masked for this user; visible_nodes (what the SPA reads) is
            // the same list as nodes
            $data = $this->investigationForUser($investigation, $user);
            $data['visible_nodes'] = $data['nodes'];

            return $this->successResponse([
                'investigation' => $data,
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Show investigation failed', ['error' => $e->getMessage(), 'id' => $id]);
            return $this->errorResponse('Failed to retrieve investigation', 500);
        }
    }

    /**
     * Update an investigation.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($id);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $rules = $plugin->getValidationRules();
            $rules['title'] = 'sometimes|string|max:255'; // Make title optional for updates
            unset($rules['partition_id'], $rules['created_by']); // Cannot change these
            $rules['case_number'] = self::caseNumberRules($rules['case_number'] ?? 'nullable|string|max:100', $investigation->partitionIdOrNull(), $investigation->record_id);

            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $data = $this->withCanvasState(self::validatedFields($validator));
            $data['updated_by'] = $user->getRecordId();

            // under the case's row lock (MetaAppBase::updateContainerItem() takes none): a case deleted since
            // the read above is refused, nothing written; it was written into the deleted row (DECISIONS-8C)
            DB::transaction(function () use ($plugin, $investigation, $data, $user): void {
                $investigation->lockIfLive() ?? throw new \NewSolari\Core\Entity\RecordGoneException('Investigation not found');
                $plugin->updateContainerItem($investigation, $data, $user);
            });
            // read back after the commit; gone since (deleted by another request, or purged): 404. refresh()
            // found a deleted case (a 200 with it) and threw for a purged one (a 500)
            $fresh = $investigation->freshIfLive();
            if ($fresh === null) {
                return $this->errorResponse('Investigation not found', 404);
            }

            return $this->successResponse([
                'investigation' => $fresh->toArray(),
                'message' => 'Investigation updated successfully',
            ]);
        } catch (\NewSolari\Core\Entity\RecordGoneException) { // deleted before the write, refused at its lock: nothing written
            return $this->errorResponse('Investigation not found', 404); // the body above, not the handler's (DECISIONS-8C)
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse('Validation failed', 422, ['errors' => $e->errors()]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update investigation failed', ['error' => $e->getMessage(), 'id' => $id]);
            return $this->errorResponse('Failed to update investigation', 500);
        }
    }

    /**
     * Delete an investigation. The records made from it are kept; with ?delete_records=1 those of them
     * the user could delete on their own go with it (InvestigationsPlugin::deletableMadeFromTypes()).
     * All or nothing. The answer counts both, of the records this user may see.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            Log::info('Investigation delete requested', ['investigation_id' => $id]);

            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($id);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'delete')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $request->validate(['delete_records' => 'sometimes|boolean']);
            $madeFrom = $request->boolean('delete_records');

            Log::info('Calling deleteContainerItem', [
                'investigation_id' => $id,
                'user_id' => $user->getRecordId(),
            ]);

            $records = $plugin->deleteContainerItem($investigation, $user, $madeFrom);

            Log::info('Investigation deleted successfully', ['investigation_id' => $id]);

            return $this->successResponse([
                'message' => 'Investigation deleted successfully',
                'deleted_id' => $id,
                'records_deleted' => $records['deleted'],
                'records_kept' => $records['kept'],
            ]);
        } catch (\NewSolari\Core\Entity\RecordGoneException) { // deleted by another request since the read above
            return $this->errorResponse('Investigation not found', 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Delete investigation failed', ['error' => $e->getMessage(), 'id' => $id]);
            return $this->errorResponse('Failed to delete investigation', 500);
        }
    }

    /**
     * Search investigations.
     */
    public function search(Request $request): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $plugin = $this->getPlugin();
            if (!$plugin->checkUserPermission($user, 'investigations.read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // core's rule (owner's answer 9): a blank term is a 400 "Search term is required" like
            // every other module's search; it matched LIKE '%%' and listed every investigation.
            // ?q[]=x was a TypeError (500); "0" is a term.
            $query = $this->requiredSearchTermFrom($request);
            if ($query instanceof \Illuminate\Http\JsonResponse) {
                return $query;
            }
            $perPage = Pagination::perPage($request, 15, 100);
            $filters = $this->listFilters($request, ['folder_id']);

            // Escape LIKE special characters to prevent pattern injection
            $escapedQuery = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
            $investigations = $plugin->getInvestigationsQuery($user, $filters)
                ->where(function ($q) use ($escapedQuery) {
                    $q->where('title', 'LIKE', '%' . $escapedQuery . '%')
                      ->orWhere('description', 'LIKE', '%' . $escapedQuery . '%')
                      ->orWhere('case_number', 'LIKE', '%' . $escapedQuery . '%');
                })
                ->paginate($perPage);

            return $this->successResponse([
                'investigations' => $investigations->items(),
                'pagination' => [
                    'current_page' => $investigations->currentPage(),
                    'last_page' => $investigations->lastPage(),
                    'per_page' => $investigations->perPage(),
                    'total' => $investigations->total(),
                ],
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Search investigations failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to search investigations', 500);
        }
    }

    /**
     * Export investigations.
     */
    public function export(Request $request): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $plugin = $this->getPlugin();
            if (!$plugin->checkUserPermission($user, 'investigations.export')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $filters = $this->listFilters($request, ['status', 'priority', 'is_public']);
            // with_relations, like index() and the SPA; export() read only include_relations, so
            // the flag the client sent was ignored. include_relations is still accepted.
            $includeRelations = $request->boolean('with_relations', $request->boolean('include_relations', false));

            // Lower limit when including relations to prevent memory exhaustion
            $maxLimit = $includeRelations ? 500 : 5000;
            $limit = Pagination::perPage($request, 1000, $maxLimit, 'limit'); // core's rule, as per_page

            $investigations = $plugin->getInvestigationsQuery($user, $filters, $includeRelations)
                ->limit($limit)
                ->get();

            return $this->successResponse([
                // with_relations: each one's nodes and connections masked as in show()
                'investigations' => array_map(fn (Investigation $investigation) => $this->investigationForUser($investigation, $user), self::investigations($investigations->all())),
                'count' => $investigations->count(),
                'limit' => $limit,
                'exported_at' => now()->toIso8601String(),
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Export investigations failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to export investigations', 500);
        }
    }

    /**
     * Get investigation statistics.
     */
    public function statistics(Request $request): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $plugin = $this->getPlugin();
            if (!$plugin->checkUserPermission($user, 'investigations.read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $stats = $plugin->getStatistics($user);

            return $this->successResponse(['statistics' => $stats]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Get investigation statistics failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to get statistics', 500);
        }
    }

    /**
     * Update canvas state (zoom, pan, etc.)
     */
    public function updateCanvas(Request $request, string $id): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($id);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // the body is a JSON object (a list body: 422)
            $validated = $plugin->validateCanvasStateData(ArrayShape::asObject($request->all(), DataOrigin::Input));
            // under the case's row lock, merged into the locked row's state: a case deleted since the read above is
            // refused and nothing is written (the state went into the deleted row, a 200), and a state committed
            // meanwhile is merged into, not overwritten by the earlier read's (D8C-R, DECISIONS-8C)
            $investigation = DB::transaction(function () use ($investigation, $validated): Investigation {
                $locked = $investigation->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Investigation not found', 404));
                $locked->updateCanvasState($validated);

                return $locked;
            });

            // Broadcast canvas state updated event (the stored state: an object, as just merged)
            CanvasStateUpdated::dispatch($investigation, $user, ArrayShape::asObject($investigation->canvas_state ?? [], DataOrigin::Internal, 'canvas_state'));

            return $this->successResponse([
                'canvas_state' => $investigation->canvas_state,
                'message' => 'Canvas state updated successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse('Validation failed', 422, ['errors' => $e->errors()]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update canvas state failed', ['error' => $e->getMessage(), 'id' => $id]);
            return $this->errorResponse('Failed to update canvas state', 500);
        }
    }

    // ==================== Node Management ====================

    /**
     * Add a node to the investigation canvas.
     */
    public function storeNode(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // Check if entity already exists on canvas
            $entityType = $request->input('entity_type');
            $entityId = $request->input('entity_id');

            // Validate required fields
            if (empty($entityType) || empty($entityId)) {
                return $this->errorResponse('entity_type and entity_id are required', 400);
            }
            // Text: an entity_id sent as an array reached resolveEntity(string, string), a
            // TypeError (500)
            $types = Validator::make(['entity_type' => $entityType, 'entity_id' => $entityId], [
                'entity_type' => 'string',
                'entity_id' => 'string|max:36',
            ]);
            if ($types->fails() || ! is_string($entityType) || ! is_string($entityId)) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $types->errors()]);
            }

            // Validate entity_type is in the linkable list (prevents injection)
            if (!in_array($entityType, $plugin->getLinkableEntityTypes(), true)) {
                return $this->errorResponse('Invalid entity type', 400);
            }

            // Verify the entity actually exists and user can access it - before the restore branch
            // below too: a restored node is returned with its display_label (the record's title),
            // and restoring used to skip this check, so a collaborator re-adding a removed node
            // read the title of a record they cannot open (TLA+ verification/tla/authz,
            // MCDefectNodeRestore).
            $linkedEntity = $plugin->resolveEntity($entityType, $entityId);
            if (!$linkedEntity) {
                return $this->errorResponse('Entity not found', 404);
            }

            // Check user has access to the entity being linked
            if (!$plugin->canUserAccessLinkedEntity($entityType, $entityId, $user)) {
                return $this->errorResponse('You do not have access to this entity', 403);
            }

            // Check if entity already exists on canvas (including soft-deleted)
            $existingNode = InvestigationNode::withoutGlobalScope('notDeleted')
                ->where('investigation_id', $investigationId)
                ->where('entity_type', $entityType)
                ->where('entity_id', $entityId)
                ->first();

            if ($existingNode) {
                if (!$existingNode->deleted) {
                    // Node exists and is not deleted
                    return $this->errorResponse('Entity already on canvas', 409);
                }

                // Node was soft-deleted, restore it with new position. The position and size
                // are checked as on create (validateNodeData() runs on create only): an array or
                // text there reached the UPDATE, a 500, and a null cleared a NOT NULL column.
                $placementFields = ['x', 'y', 'width', 'height'];
                $placement = Validator::make($request->only($placementFields), array_intersect_key(
                    $plugin->getNodeValidationRules(), array_flip($placementFields)));
                if ($placement->fails()) {
                    return $this->errorResponse('Validation failed', 422, ['errors' => $placement->errors()]);
                }
                // restore() (deleted false, deleted_by cleared, the placement saved with it) brings
                // back exactly the connections the node's deletion took (core's DeletionLedger; a
                // connection deleted on its own before stays deleted). An update of 'deleted' brought
                // back the node alone (W4-10; INVEST-2, 2026-12-06).
                $existingNode->fill([
                    'x' => $request->filled('x') ? $request->float('x') : $existingNode->x,
                    'y' => $request->filled('y') ? $request->float('y') : $existingNode->y,
                    'width' => $request->filled('width') ? $request->float('width') : $existingNode->width,
                    'height' => $request->filled('height') ? $request->float('height') : $existingNode->height,
                ]);
                if (! $existingNode->restore()) {
                    return $this->errorResponse('Failed to add node', 500); // a 'restoring' listener refused
                }

                // Broadcast node added event
                NodeAdded::dispatch($existingNode, $user);

                // Include display_label in response
                $restoredNode = $existingNode->freshIfLive();
                if ($restoredNode === null) {
                    return $this->errorResponse('Node not found', 404); // deleted (or purged) since the restore (DECISIONS-8C)
                }
                $nodeData = $restoredNode->toArray();
                $nodeData['display_label'] = $restoredNode->display_label;

                // restored: the restore may have brought back connections too, which this answer
                // does not carry; the SPA refetches the graph on it (getGraph masks each connection
                // for the viewer), as a collaborator's canvas does on node.added (D-14, 2026-12-06)
                return $this->successResponse([
                    'node' => $nodeData,
                    'restored' => true,
                    'message' => 'Node restored successfully',
                ], 201);
            }

            $data = ArrayShape::asObject($request->all(), DataOrigin::Input); // a JSON object (a list body: 422)
            $data['investigation_id'] = $investigationId;
            $validated = self::withoutNullDefaults($plugin->validateNodeData($data));
            $validated['partition_id'] = $investigation->partition_id;

            $node = InvestigationNode::create($validated);

            // Broadcast node added event
            NodeAdded::dispatch($node, $user);

            // Include display_label in response (accessor not included in toArray by default)
            $nodeData = $node->toArray();
            $nodeData['display_label'] = $node->display_label;

            return $this->successResponse([
                'node' => $nodeData,
                'restored' => false,
                'message' => 'Node added successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse('Validation failed', 422, ['errors' => $e->errors()]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            // An \InvalidArgumentException was answered with its message and 400: any one (a date
            // cast's parse error) showed its text. validateNodeData() refuses with a
            // ValidationException now, the 422 above.
            Log::error('Add node failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to add node', 500);
        }
    }

    /**
     * Update a node's position/style.
     */
    public function updateNode(Request $request, string $investigationId, string $nodeId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $node = InvestigationNode::where('record_id', $nodeId)
                ->where('investigation_id', $investigationId)
                ->first();
            if (!$node) {
                return $this->errorResponse('Node not found', 404);
            }

            $data = $request->only(['x', 'y', 'width', 'height', 'z_index', 'style', 'label_override', 'notes', 'tags', 'is_pinned', 'is_collapsed']);

            // Validate numeric fields have reasonable bounds (a position: on the canvas)
            $validator = Validator::make($data, [
                'x' => 'nullable|'.InvestigationNode::POSITION_RULE,
                'y' => 'nullable|'.InvestigationNode::POSITION_RULE,
                'width' => 'nullable|numeric|min:50|max:800',
                'height' => 'nullable|numeric|min:30|max:600',
                'z_index' => 'nullable|integer|between:0,10000',
                'style' => 'nullable|array',
                'label_override' => 'nullable|string|max:255',
                'notes' => 'nullable|string|max:10000',
                'tags' => 'nullable|array|max:50',
                'tags.*' => 'string|max:100',
                'is_pinned' => 'nullable|boolean',
                'is_collapsed' => 'nullable|boolean',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            // Track if only position changed for more specific event
            $validated = self::withoutNullDefaults(self::validatedFields($validator));
            $positionOnly = count(array_diff(array_keys($validated), ['x', 'y', 'z_index'])) === 0;

            // under the node's row lock, written into the locked row: a node deleted since the read above (on its
            // own or with its case) is refused and nothing is written (the change went into the deleted row, a
            // 200) (D8C-R, DECISIONS-8C); the event and the answer carry the row as saved
            $node = DB::transaction(function () use ($node, $validated): InvestigationNode {
                $locked = $node->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Node not found', 404));
                $locked->fill($validated);
                $locked->save();

                return $locked;
            });

            // Broadcast appropriate event
            if ($positionOnly && (isset($validated['x']) || isset($validated['y']))) {
                NodeMoved::dispatch($node, $user);
            } else {
                NodeUpdated::dispatch($node, $user);
            }

            return $this->successResponse([
                'node' => $node->toArray(),
                'message' => 'Node updated successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update node failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to update node', 500);
        }
    }

    /**
     * Remove a node from the canvas.
     */
    public function destroyNode(Request $request, string $investigationId, string $nodeId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $node = InvestigationNode::where('record_id', $nodeId)
                ->where('investigation_id', $investigationId)
                ->first();
            if (!$node) {
                return $this->errorResponse('Node not found', 404);
            }

            // Get IDs of connections that will be deleted (for broadcasting)
            $affectedConnectionIds = InvestigationConnection::where('investigation_id', $investigationId)
                ->where(function ($query) use ($nodeId) {
                    $query->where('from_node_id', $nodeId)
                          ->orWhere('to_node_id', $nodeId);
                })
                ->get()
                ->map(fn (InvestigationConnection $connection): string => $connection->record_id)
                ->all();

            // Soft delete node with audit trail. Its connections go with it, through their model inside
            // the node's deletion (InvestigationNode::$cascadeOnDelete; deleted_by passed on), so the
            // node's restore brings them back: a raw update after the delete soft-deleted them
            // unrecorded, and a restored node came back without them (W4-10; INVEST-2, 2026-12-06)
            $node->deleted_by = $user->getRecordId();
            $node->delete();

            // Broadcast node removed event
            NodeRemoved::dispatch($nodeId, $investigationId, $user);

            // Broadcast connection removed events for affected connections
            foreach ($affectedConnectionIds as $connectionId) {
                ConnectionRemoved::dispatch($connectionId, $investigationId, $user);
            }

            return $this->successResponse([
                'message' => 'Node removed successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Remove node failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to remove node', 500);
        }
    }

    /**
     * Bulk add multiple entities to the canvas.
     */
    public function bulkStoreNodes(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $entities = $request->input('entities', []);
            if (empty($entities) || !is_array($entities)) {
                return $this->errorResponse('Invalid entities data', 400);
            }

            // Limit batch size to prevent DoS
            if (count($entities) > 100) {
                return $this->errorResponse('Too many entities in batch (max 100)', 400);
            }

            // A position off the canvas is refused, the whole batch with it (W4-20; 422, nothing
            // created): it was clamped to the edge silently, so the node landed somewhere else than
            // asked. A position that is not a number is left out as before (the placement below).
            $limit = InvestigationNode::POSITION_LIMIT;
            foreach ($entities as $index => $entity) {
                foreach (['x', 'y'] as $axis) {
                    // negated: "1e400" is numeric and INF, past any bound
                    if (is_array($entity) && isset($entity[$axis]) && is_numeric($entity[$axis])
                        && ! (abs((float) $entity[$axis]) <= $limit)) {
                        return $this->errorResponse('Validation failed', 422, ['errors' => [
                            "entities.{$index}.{$axis}" => ["The {$axis} of a node must be between -{$limit} and {$limit}."],
                        ]]);
                    }
                }
            }

            $linkableTypes = $plugin->getLinkableEntityTypes();
            $created = [];
            $createdNodes = [];
            $skipped = [];

            \NewSolari\Core\Database\WriteLock::transaction(InvestigationNode::class, function () use ($entities, $investigation, $user, $plugin, $linkableTypes, &$created, &$createdNodes, &$skipped) {
                foreach ($entities as $index => $entity) {
                    // Validate required fields
                    if (! is_array($entity) || !isset($entity['entity_type'], $entity['entity_id'])) {
                        $skipped[] = ['index' => $index, 'reason' => 'Missing entity_type or entity_id'];
                        continue;
                    }

                    $entityType = $entity['entity_type'];
                    $entityId = $entity['entity_id'];
                    // text: an entity_id sent as an array reached hasEntity(string, string), a
                    // TypeError (500) that failed the whole batch
                    if (! is_string($entityType) || ! is_string($entityId)) {
                        $skipped[] = ['index' => $index, 'reason' => 'entity_type and entity_id must be strings'];
                        continue;
                    }

                    // Validate entity type
                    if (!in_array($entityType, $linkableTypes, true)) {
                        $skipped[] = ['index' => $index, 'reason' => 'Invalid entity type'];
                        continue;
                    }

                    // Check if already on canvas
                    if ($investigation->hasEntity($entityType, $entityId)) {
                        $skipped[] = ['index' => $index, 'reason' => 'Entity already on canvas'];
                        continue;
                    }

                    // Verify entity exists
                    $linkedEntity = $plugin->resolveEntity($entityType, $entityId);
                    if (!$linkedEntity) {
                        $skipped[] = ['index' => $index, 'reason' => 'Entity not found'];
                        continue;
                    }

                    // Check user access to linked entity
                    if (!$plugin->canUserAccessLinkedEntity($entityType, $entityId, $user)) {
                        $skipped[] = ['index' => $index, 'reason' => 'Access denied to entity'];
                        continue;
                    }

                    // The position asked for (on the canvas: checked above), else a default one
                    $x = isset($entity['x']) && is_numeric($entity['x'])
                        ? (float) $entity['x']
                        : 100 + (count($created) * 50);
                    $y = isset($entity['y']) && is_numeric($entity['y'])
                        ? (float) $entity['y']
                        : 100 + (count($created) * 50);

                    $node = InvestigationNode::create([
                        'investigation_id' => $investigation->record_id,
                        'entity_type' => $entityType,
                        'entity_id' => $entityId,
                        'x' => $x,
                        'y' => $y,
                        'partition_id' => $investigation->partition_id,
                    ]);

                    $created[] = $node->toArray();
                    $createdNodes[] = $node;
                }
            });

            // Broadcast node added events for all created nodes
            foreach ($createdNodes as $node) {
                NodeAdded::dispatch($node, $user);
            }

            return $this->successResponse([
                'nodes' => $created,
                'skipped' => $skipped,
                'created_count' => count($created),
                'skipped_count' => count($skipped),
                'message' => 'Bulk add completed',
            ], 201);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Bulk add nodes failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to add nodes', 500);
        }
    }

    /**
     * Batch update node positions (for layout operations).
     */
    public function updateNodePositions(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $positions = $request->input('positions', []);
            if (empty($positions) || !is_array($positions)) {
                return $this->errorResponse('Invalid positions data', 400);
            }

            // Limit batch size to prevent DoS
            if (count($positions) > 500) {
                return $this->errorResponse('Too many positions in batch (max 500)', 400);
            }

            // Validate each position entry. A malformed one - not an object, a node id that is not
            // text, an x or y that is not a number, a z_index that is neither a number nor null - is
            // refused, the whole batch with it (D-15, 2026-12-06; 422 naming every bad entry and
            // field, nothing moved), as one off the canvas is (W4-20) and as the drawings batch
            // refuses a point off the canvas (INVEST-2). Such an entry was skipped silently, so the
            // client was told the batch was saved while that node stayed where it was. (They were
            // skipped, not cast, because a node id that is not text was "Array to string
            // conversion", a 500 for the whole batch, and a coordinate that is not a number moved
            // the node to 0, or to 1 for an array.) The SPA sends none: it clamps every move to a
            // finite number on the canvas (store.ts updateNodePosition).
            $limit = InvestigationNode::POSITION_LIMIT;
            $validatedPositions = [];
            $errors = [];
            foreach ($positions as $index => $pos) {
                if (! is_array($pos)) {
                    $errors["positions.{$index}"] = ['A position must be an object with a node_id, an x and a y.'];
                    continue;
                }
                $malformed = [];
                if (! isset($pos['node_id']) || ! is_string($pos['node_id'])) {
                    $malformed["positions.{$index}.node_id"] = ['The node_id of a position must be text.'];
                }
                foreach (['x', 'y'] as $axis) {
                    if (! isset($pos[$axis]) || ! is_numeric($pos[$axis])) {
                        $malformed["positions.{$index}.{$axis}"] = ["The {$axis} of a position must be a number."];
                    }
                }
                // (a JSON number past the integer range, 1e30, too: it has no integer value, and PHP 8.5 warns on the cast below)
                if (isset($pos['z_index']) && (! is_numeric($pos['z_index']) || abs((float) $pos['z_index']) >= PHP_INT_MAX)) {
                    $malformed["positions.{$index}.z_index"] = ['The z_index of a position must be a number.'];
                }
                if ($malformed !== [] || ! isset($pos['node_id'], $pos['x'], $pos['y'])
                    || ! is_numeric($pos['x']) || ! is_numeric($pos['y'])) {
                    $errors += $malformed;
                    continue;
                }

                // Validate bounds
                $x = (float) $pos['x'];
                $y = (float) $pos['y'];
                $zIndex = isset($pos['z_index']) && is_numeric($pos['z_index']) ? (int) $pos['z_index'] : null;

                // A position off the canvas is refused, the whole batch with it (W4-20; 422, nothing
                // moved): it was skipped silently, so the client was told the batch was saved while
                // that node stayed where it was. (negated: "1e400" is numeric and INF)
                if (! (abs($x) <= $limit && abs($y) <= $limit)) {
                    $errors["positions.{$index}"] = ["The x and y of a node must be between -{$limit} and {$limit}."];
                    continue;
                }

                if ($zIndex !== null && ($zIndex < 0 || $zIndex > 10000)) {
                    $zIndex = null;
                }

                $validatedPositions[] = [
                    'node_id' => $pos['node_id'],
                    'x' => $x,
                    'y' => $y,
                    'z_index' => $zIndex,
                ];
            }
            if ($errors !== []) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $errors]);
            }

            $movedNodes = [];

            \NewSolari\Core\Database\WriteLock::transaction(InvestigationNode::class, function () use ($validatedPositions, $investigationId, &$movedNodes) {
                foreach ($validatedPositions as $pos) {
                    $updateData = [
                        'x' => $pos['x'],
                        'y' => $pos['y'],
                    ];
                    // Only update z_index if it was provided (not null)
                    if ($pos['z_index'] !== null) {
                        $updateData['z_index'] = $pos['z_index'];
                    }

                    InvestigationNode::where('record_id', $pos['node_id'])
                        ->where('investigation_id', $investigationId)
                        ->update($updateData);
                    $movedNodes[] = $pos['node_id'];
                }
            });

            // Broadcast NodeMoved events for all updated nodes
            $updatedNodes = InvestigationNode::whereIn('record_id', $movedNodes)
                ->where('investigation_id', $investigationId)
                ->get();
            foreach ($updatedNodes as $node) {
                NodeMoved::dispatch($node, $user);
            }

            return $this->successResponse([
                'message' => 'Node positions updated successfully',
                'updated_count' => count($validatedPositions),
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update node positions failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to update node positions', 500);
        }
    }

    // ==================== Connection Management ====================

    /**
     * Create a connection between two nodes.
     */
    public function storeConnection(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $data = ArrayShape::asObject($request->all(), DataOrigin::Input); // a JSON object (a list body: 422)
            $data['investigation_id'] = $investigationId;

            // Verify both nodes belong to this investigation (security check)
            $fromNodeId = $request->input('from_node_id');
            $toNodeId = $request->input('to_node_id');

            $fromNode = InvestigationNode::where('record_id', $fromNodeId)
                ->where('investigation_id', $investigationId)
                ->first();
            $toNode = InvestigationNode::where('record_id', $toNodeId)
                ->where('investigation_id', $investigationId)
                ->first();

            if (!$fromNode) {
                return $this->errorResponse('Source node not found in this investigation', 400);
            }
            if (!$toNode) {
                return $this->errorResponse('Target node not found in this investigation', 400);
            }
            if ($fromNodeId === $toNodeId) {
                return $this->errorResponse('Cannot connect a node to itself', 400);
            }

            $validated = $plugin->validateConnectionData($data);
            $validated['partition_id'] = $investigation->partition_id;

            $connection = InvestigationConnection::create($validated);

            // Broadcast connection added event
            ConnectionAdded::dispatch($connection, $user);

            return $this->successResponse([
                'connection' => $connection->toArray(),
                'message' => 'Connection created successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->errorResponse('Validation failed', 422, ['errors' => $e->errors()]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Create connection failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to create connection', 500);
        }
    }

    /**
     * Update a connection's style/properties.
     */
    public function updateConnection(Request $request, string $investigationId, string $connectionId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $connection = InvestigationConnection::where('record_id', $connectionId)
                ->where('investigation_id', $investigationId)
                ->first();
            if (!$connection) {
                return $this->errorResponse('Connection not found', 404);
            }

            $data = $request->only([
                'from_side', 'to_side', 'style', 'path_type', 'color', 'thickness', 'arrow_type',
                'relationship_type', 'relationship_label', 'sentiment', 'weight', 'notes'
            ]);

            // Valid anchor positions
            $validAnchors = implode(',', InvestigationConnection::VALID_ANCHORS);

            // Validate connection update fields
            $validator = Validator::make($data, [
                'from_side' => "nullable|string|in:{$validAnchors}",
                'to_side' => "nullable|string|in:{$validAnchors}",
                'style' => 'nullable|string|in:solid,dashed,dotted',
                'path_type' => 'nullable|string|in:curved,straight,orthogonal',
                'color' => 'nullable|string|max:7|regex:/^#[a-fA-F0-9]{6}$/',
                'thickness' => 'nullable|numeric|min:0.5|max:10',
                'arrow_type' => 'nullable|string|in:none,forward,backward,both',
                'relationship_type' => 'nullable|string|max:64',
                'relationship_label' => 'nullable|string|max:255',
                'sentiment' => 'nullable|string|in:neutral,positive,negative',
                'weight' => 'nullable|integer|min:1|max:10',
                'notes' => 'nullable|string|max:10000',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            // under the connection's row lock, written into the locked row: a connection deleted since the read
            // above (on its own, with a node or with its case) is refused and nothing is written (the change went
            // into the deleted row, a 200) (D8C-R, DECISIONS-8C); the event and the answer carry the row as saved
            $validated = self::validatedFields($validator);
            $connection = DB::transaction(function () use ($connection, $validated): InvestigationConnection {
                $locked = $connection->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Connection not found', 404));
                $locked->fill($validated);
                $locked->save();

                return $locked;
            });

            // Broadcast connection updated event
            ConnectionUpdated::dispatch($connection, $user);

            return $this->successResponse([
                'connection' => $connection->toArray(),
                'message' => 'Connection updated successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update connection failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to update connection', 500);
        }
    }

    /**
     * Delete a connection.
     */
    public function destroyConnection(Request $request, string $investigationId, string $connectionId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $connection = InvestigationConnection::where('record_id', $connectionId)
                ->where('investigation_id', $investigationId)
                ->first();
            if (!$connection) {
                return $this->errorResponse('Connection not found', 404);
            }

            // Soft delete with audit trail
            $connection->deleted_by = $user->getRecordId();
            $connection->delete();

            // Broadcast connection removed event
            ConnectionRemoved::dispatch($connectionId, $investigationId, $user);

            return $this->successResponse([
                'message' => 'Connection deleted successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Delete connection failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to delete connection', 500);
        }
    }

    /**
     * Find existing relationships for entities on the canvas.
     */
    public function findExistingRelationships(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::with('nodes')->find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // Get entity IDs for a new entity to check relationships against
            $entityType = $request->input('entity_type');
            $entityId = $request->input('entity_id');

            if (!$entityType || !$entityId || !is_string($entityType) || !is_string($entityId)) {
                return $this->errorResponse('entity_type and entity_id are required', 400);
            }

            // Validate entity_type is in the linkable list
            if (!in_array($entityType, $plugin->getLinkableEntityTypes())) {
                return $this->errorResponse('Invalid entity type', 400);
            }

            // The named record is the one whose relationships are looked up, so, as for a
            // relationship listing (RelationshipControllerTrait::listRelationships), the caller
            // must be able to read it: not found (or in another partition) 404, unreadable 403.
            // This answered with the relationship rows of any id the caller named (2026-11-29).
            // The canvas end of each row is named by type and id only, which the listing keeps
            // for an end it redacts.
            if (! $plugin->resolveEntity($entityType, (string) $entityId)) {
                return $this->errorResponse('Entity not found', 404);
            }
            if (! $plugin->canUserAccessLinkedEntity($entityType, (string) $entityId, $user)) {
                return $this->relationshipEntityUnreadableResponse();
            }

            // Get existing entities on the canvas
            $existingEntities = $investigation->getLinkedEntityIds();

            $relationships = $plugin->findExistingRelationships(
                $existingEntities,
                $entityType,
                (string) $entityId,
                $investigation->partition_id,
                $user
            );

            return $this->successResponse([
                'relationships' => $relationships,
                'count' => count($relationships),
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Find existing relationships failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to find relationships', 500);
        }
    }

    // ==================== Visualization Endpoints ====================

    /**
     * Get timeline data for the investigation.
     * Extracts date-based information from linked entities for timeline visualization.
     */
    public function getTimeline(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::with('nodes')->find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // The options are client input: a date range of arrays reached filterByDateRange(?string)
            // (a TypeError) and an unparsable date Carbon::parse() there (an exception): 500s
            $request->validate([
                'group_by' => 'nullable|string',
                'start_date' => 'nullable|string|date',
                'end_date' => 'nullable|string|date',
            ]);

            // Use TimelineService to extract timeline data
            $timelineData = $this->getTimelineService()->extractTimeline($investigation, $user);

            // Optional: filter by date range - first, so the groups below hold the same events as
            // `events`. The groups were made before the filter, from every event: `grouped` held
            // events outside the range asked for (INVEST 2026-12-02; FIXUP-6). date_range stays the
            // whole timeline's (extractTimeline()).
            $startDate = $request->filled('start_date') ? $request->string('start_date')->toString() : null;
            $endDate = $request->filled('end_date') ? $request->string('end_date')->toString() : null;
            if ($startDate || $endDate) {
                $timelineData['events'] = $this->getTimelineService()->filterByDateRange(
                    $timelineData['events'],
                    $startDate,
                    $endDate
                );
                $timelineData['count'] = count($timelineData['events']);
            }

            // Optional: group by period if requested (the events as filtered)
            $groupBy = $request->string('group_by')->toString();
            if (in_array($groupBy, ['day', 'week', 'month', 'year'], true)) {
                $timelineData['grouped'] = $this->getTimelineService()->groupEventsByPeriod(
                    $timelineData['events'],
                    $groupBy
                );
            }

            return $this->successResponse($timelineData);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Get timeline failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to get timeline data', 500);
        }
    }

    /**
     * Get graph data for the investigation canvas.
     * Returns nodes and connections in a format optimized for graph rendering.
     */
    public function getGraph(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::with(['nodes', 'connections', 'drawings'])->find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'read')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // nodes and connections masked for this user (maskedCanvas())
            [$visibleNodes, $connections] = $this->maskedCanvas($investigation, $user, withProperties: true);
            $visibleNodeIds = array_column($visibleNodes, 'record_id');

            // Filter connections to only include those between visible nodes
            $connections = array_values(array_filter($connections, fn (array $conn) => in_array($conn['from_node_id'], $visibleNodeIds)
                && in_array($conn['to_node_id'], $visibleNodeIds)));

            // Get entity visual config for styling
            $visualConfig = $plugin->getEntityVisualConfig();

            // Enrich nodes with visual configuration
            $enrichedNodes = array_map(function (array $node) use ($visualConfig) {
                $config = $visualConfig[ArrayShape::string($node, 'entity_type')] ?? [
                    'icon' => 'help-circle',
                    'color' => '#6b7280',
                    'backgroundColor' => '#f3f4f6',
                    'borderColor' => '#d1d5db',
                ];
                return array_merge($node, ['visual_config' => $config]);
            }, $visibleNodes);

            // Include drawings
            $drawings = $investigation->drawings->map(function ($drawing) {
                return array_merge($drawing->toArray(), [
                    'visual_properties' => $drawing->visual_properties,
                    'bounds' => $drawing->bounds,
                ]);
            })->values()->all();

            // Calculate canvas bounds using LayoutService
            $bounds = $this->getLayoutService()->calculateCanvasBounds($enrichedNodes, $drawings);

            return $this->successResponse([
                'nodes' => $enrichedNodes,
                'connections' => $connections,
                'drawings' => $drawings,
                'canvas_state' => $investigation->canvas_state,
                'bounds' => $bounds,
                'counts' => [
                    'nodes' => count($enrichedNodes),
                    'connections' => count($connections),
                    'drawings' => count($drawings),
                ],
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Get graph failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to get graph data', 500);
        }
    }

    /**
     * Apply an automatic layout algorithm to nodes.
     */
    public function applyLayout(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::with(['nodes', 'connections'])->find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $layoutService = $this->getLayoutService();
            // client input: a layout_type of null or an array reached isValidLayoutType(string), a
            // TypeError (500); the layout options were the whole body, cast with (float), then
            // any number ("1e400" was INF: a 500), now each in its range (optionRules()). The
            // options are padding and spacing; any other field is ignored, as the module's routes
            // ignore fields they do not know (node_width, node_height, min_gap and canvas_* went:
            // W4-20, LayoutService::optionNames())
            $request->validate([
                'layout_type' => 'nullable|string',
                ...$layoutService->optionRules(),
            ]);
            $layoutType = $request->filled('layout_type') ? $request->string('layout_type')->toString() : 'grid';
            $options = [];
            foreach ($layoutService->optionNames() as $option) {
                if ($request->filled($option)) {
                    $options[$option] = $request->float($option);
                }
            }

            if (!$layoutService->isValidLayoutType($layoutType)) {
                return $this->errorResponse('Invalid layout type. Valid types: ' . implode(', ', $layoutService->getValidLayoutTypes()), 400);
            }

            // A layout whose cost grows with the square of the canvas has a node cap
            // (LayoutService::MAX_NODES): force-directed on a canvas of 1000 nodes took minutes of a
            // worker (INVEST 2026-12-02; FIXUP-6). Past it nothing is computed or moved.
            $maxNodes = $layoutService->maxNodes($layoutType);
            $nodeCount = $investigation->nodes->count();
            if ($maxNodes !== null && $nodeCount > $maxNodes) {
                return $this->errorResponse(
                    "The {$layoutType} layout can arrange at most {$maxNodes} nodes, and this canvas has {$nodeCount}. Choose another layout.",
                    422
                );
            }

            // what the layout reads of the canvas (each node's id, position and size; each
            // connection's ends), with the values toArray() gave it
            $nodes = array_values($investigation->nodes->map(fn (InvestigationNode $node): array => [
                'record_id' => $node->record_id, 'x' => $node->x, 'y' => $node->y, 'width' => $node->width, 'height' => $node->height,
            ])->all());
            $connections = array_values($investigation->connections->map(fn (InvestigationConnection $connection): array => [
                'from_node_id' => $connection->from_node_id, 'to_node_id' => $connection->to_node_id,
            ])->all());

            // Apply layout algorithm using LayoutService
            $newPositions = $layoutService->calculateLayout($layoutType, $nodes, $connections, $options);

            // Every position a layout stores is on the canvas (W4-20): one that needs more room
            // than the canvas has for these nodes is refused, nothing moved. Its positions were
            // stored past the range every route takes, which then refused or skipped those nodes'
            // moves.
            if (! $layoutService->withinCanvas($newPositions)) {
                $limit = InvestigationNode::POSITION_LIMIT;

                return $this->errorResponse(
                    "The {$layoutType} layout needs more room than the canvas has for these nodes (x and y from -{$limit} to {$limit}). Choose another layout or less spacing.",
                    422
                );
            }

            // One transaction under the case's row lock, the case first (its children after it): a case deleted
            // since the read above (with its nodes, by its cascade) is refused and nothing is written (its
            // default_layout was written into the deleted row, a 200) (D8C-R, DECISIONS-8C). The moves are
            // scoped (notDeleted): a node deleted meanwhile is not moved.
            DB::transaction(function () use ($investigation, $newPositions, $investigationId, $layoutType): void {
                $locked = $investigation->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Investigation not found', 404));
                foreach ($newPositions as $nodeId => $position) {
                    InvestigationNode::where('record_id', $nodeId)
                        ->where('investigation_id', $investigationId)
                        ->update([
                            'x' => $position['x'],
                            'y' => $position['y'],
                        ]);
                }

                // the case's default layout, on the locked row
                $locked->default_layout = $layoutType;
                $locked->save();
            });

            // Broadcast NodeMoved events for all repositioned nodes
            $movedNodeIds = array_keys($newPositions);
            $updatedNodes = InvestigationNode::whereIn('record_id', $movedNodeIds)
                ->where('investigation_id', $investigationId)
                ->get();
            foreach ($updatedNodes as $node) {
                NodeMoved::dispatch($node, $user);
            }

            return $this->successResponse([
                'layout' => [
                    'positions' => $newPositions,
                    'layout_type' => $layoutType,
                    'node_count' => count($newPositions),
                ],
                'message' => 'Layout applied successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Apply layout failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to apply layout', 500);
        }
    }

    // ==================== Drawing Management ====================

    /**
     * Add a drawing/annotation to the investigation canvas.
     */
    public function storeDrawing(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            // Valid tools list
            $validTools = implode(',', InvestigationDrawing::VALID_TOOLS);

            $validator = Validator::make($request->all(), [
                'tool' => "required|string|in:{$validTools}",
                'points' => 'required|array|min:1|max:10000',
                'points.*.x' => 'required|'.InvestigationNode::POSITION_RULE, // the canvas
                'points.*.y' => 'required|'.InvestigationNode::POSITION_RULE,
                'color' => 'nullable|string|max:7|regex:/^#[a-fA-F0-9]{6}$/',
                'size' => 'nullable|numeric|min:0.5|max:50',
                'line_style' => 'nullable|string|in:solid,dashed,dotted',
                'thickness' => 'nullable|numeric|min:0.5|max:50',
                'arrow_type' => 'nullable|string|in:none,one-way,two-way',
                'text' => 'nullable|string|max:500',
                'z_index' => 'nullable|integer|between:0,10000',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $data = self::validatedFields($validator);
            $data['investigation_id'] = $investigationId;
            $data['partition_id'] = $investigation->partition_id;

            $drawing = InvestigationDrawing::create($data);

            // Broadcast drawing added event
            DrawingAdded::dispatch($drawing, $user);

            return $this->successResponse([
                'drawing' => $drawing->toArray(),
                'message' => 'Drawing added successfully',
            ], 201);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Add drawing failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $investigationId,
                'request_data' => $request->all(),
            ]);
            return $this->errorResponse('Failed to add drawing', 500); // the exception's text is in the log above
        }
    }

    /**
     * Update a drawing's properties.
     */
    public function updateDrawing(Request $request, string $investigationId, string $drawingId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $drawing = InvestigationDrawing::where('record_id', $drawingId)
                ->where('investigation_id', $investigationId)
                ->first();
            if (!$drawing) {
                return $this->errorResponse('Drawing not found', 404);
            }

            $data = $request->only([
                'points', 'color', 'size', 'line_style', 'thickness', 'arrow_type', 'text', 'z_index'
            ]);

            $validator = Validator::make($data, [
                'points' => 'nullable|array|min:1|max:10000',
                'points.*.x' => 'required_with:points|'.InvestigationNode::POSITION_RULE, // the canvas
                'points.*.y' => 'required_with:points|'.InvestigationNode::POSITION_RULE,
                'color' => 'nullable|string|max:7|regex:/^#[a-fA-F0-9]{6}$/',
                'size' => 'nullable|numeric|min:0.5|max:50',
                'line_style' => 'nullable|string|in:solid,dashed,dotted',
                'thickness' => 'nullable|numeric|min:0.5|max:50',
                'arrow_type' => 'nullable|string|in:none,one-way,two-way',
                'text' => 'nullable|string|max:500',
                'z_index' => 'nullable|integer|between:0,10000',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            // under the drawing's row lock, written into the locked row: a drawing deleted since the read above (on
            // its own or with its case) is refused and nothing is written (the change went into the deleted row, a
            // 200) (D8C-R, DECISIONS-8C); the event and the answer carry the row as saved
            $validated = self::validatedFields($validator);
            $drawing = DB::transaction(function () use ($drawing, $validated): InvestigationDrawing {
                $locked = $drawing->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Drawing not found', 404));
                $locked->fill($validated);
                $locked->save();

                return $locked;
            });

            // Broadcast drawing updated event
            DrawingUpdated::dispatch($drawing, $user);

            return $this->successResponse([
                'drawing' => $drawing->toArray(),
                'message' => 'Drawing updated successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Update drawing failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to update drawing', 500);
        }
    }

    /**
     * Delete a drawing.
     */
    public function destroyDrawing(Request $request, string $investigationId, string $drawingId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $drawing = InvestigationDrawing::where('record_id', $drawingId)
                ->where('investigation_id', $investigationId)
                ->first();
            if (!$drawing) {
                return $this->errorResponse('Drawing not found', 404);
            }

            // Soft delete with audit trail
            $drawing->deleted_by = $user->getRecordId();
            $drawing->delete();

            // Broadcast drawing removed event
            DrawingRemoved::dispatch($drawingId, $investigationId, $user);

            return $this->successResponse([
                'message' => 'Drawing deleted successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Delete drawing failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to delete drawing', 500);
        }
    }

    /**
     * Batch create/update drawings (for performance during drawing sessions).
     */
    public function batchUpdateDrawings(Request $request, string $investigationId): JsonResponse
    {
        try {
            $user = $this->getAuthenticatedUser($request);

            $investigation = Investigation::find($investigationId);
            if (!$investigation) {
                return $this->errorResponse('Investigation not found', 404);
            }

            $plugin = $this->getPlugin();
            if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
                return $this->errorResponse('Permission denied', 403);
            }

            $drawings = $request->input('drawings', []);
            if (empty($drawings) || !is_array($drawings)) {
                return $this->errorResponse('Invalid drawings data', 400);
            }

            // Limit batch size to prevent DoS
            if (count($drawings) > 100) {
                return $this->errorResponse('Too many drawings in batch (max 100)', 400);
            }

            // A drawing with a point off the canvas is refused, the whole batch with it (owner's
            // answer, 2026-12-06; INVEST-2; 422 naming the drawing and the point, nothing stored), as
            // the positions batch and a single drawing's store / update refuse one: it was skipped
            // silently, so the client was told the batch was saved. (negated: "1e400" is numeric
            // and INF.) A point that is not a number still has its drawing skipped, as before.
            $limit = InvestigationNode::POSITION_LIMIT;
            foreach ($drawings as $index => $drawingData) {
                if (! is_array($drawingData) || ! isset($drawingData['points']) || ! is_array($drawingData['points'])
                    || count($drawingData['points']) > 10000) {
                    continue; // skipped below, nothing of it stored
                }
                foreach ($drawingData['points'] as $p => $point) {
                    if (is_array($point) && isset($point['x'], $point['y']) && is_numeric($point['x']) && is_numeric($point['y'])
                        && ! (abs((float) $point['x']) <= $limit && abs((float) $point['y']) <= $limit)) {
                        return $this->errorResponse('Validation failed', 422, ['errors' => [
                            "drawings.{$index}.points.{$p}" => ["The x and y of a drawing's point must be between -{$limit} and {$limit}."],
                        ]]);
                    }
                }
            }

            $validTools = InvestigationDrawing::VALID_TOOLS;
            $validLineStyles = ['solid', 'dashed', 'dotted'];
            $validArrowTypes = ['none', 'one-way', 'two-way'];
            $createdDrawings = [];
            $updatedDrawings = [];

            DB::transaction(function () use ($drawings, $investigationId, $investigation, $validTools, $validLineStyles, $validArrowTypes, &$createdDrawings, &$updatedDrawings) {
                // the case's row lock first (and with it SQLite's write lock, before the finds below): a case
                // deleted since the read above (with its drawings, by its cascade) is refused and nothing is
                // stored (its drawings were created into the deleted case, a 200) (D8C-R, DECISIONS-8C)
                $case = $investigation->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Investigation not found', 404));
                foreach ($drawings as $drawingData) {
                    // Skip invalid entries - validate tool (strict: loosely, true was every tool)
                    if (! is_array($drawingData) || !isset($drawingData['tool']) || !in_array($drawingData['tool'], $validTools, true)) {
                        continue;
                    }

                    // Validate points array exists and has valid structure
                    if (!isset($drawingData['points']) || !is_array($drawingData['points']) || empty($drawingData['points'])) {
                        continue;
                    }

                    // Limit points array size to prevent DoS
                    if (count($drawingData['points']) > 10000) {
                        continue;
                    }

                    // Validate and sanitize points - skip drawings with coordinates that are not
                    // numbers (one off the canvas was refused above)
                    $validPoints = [];
                    $pointsValid = true;
                    foreach ($drawingData['points'] as $point) {
                        if (! is_array($point) || !isset($point['x'], $point['y']) || !is_numeric($point['x']) || !is_numeric($point['y'])) {
                            $pointsValid = false;
                            break;
                        }
                        $validPoints[] = ['x' => (float) $point['x'], 'y' => (float) $point['y']];
                    }
                    if (!$pointsValid) {
                        continue; // (points is not empty, checked above: every point taken is one)
                    }

                    // Validate and sanitize optional fields
                    $color = '#000000';
                    if (isset($drawingData['color']) && is_string($drawingData['color']) && preg_match('/^#[a-fA-F0-9]{6}$/', $drawingData['color'])) {
                        $color = $drawingData['color'];
                    }

                    $size = 2;
                    if (isset($drawingData['size']) && is_numeric($drawingData['size'])) {
                        $size = max(0.5, min(50, (float) $drawingData['size']));
                    }

                    $zIndex = 0;
                    if (isset($drawingData['z_index']) && is_numeric($drawingData['z_index'])) {
                        $zIndex = (int) max(0, min(10000, (float) $drawingData['z_index'])); // clamped first: 1e30 has no integer value
                    }

                    $lineStyle = null;
                    if (isset($drawingData['line_style']) && in_array($drawingData['line_style'], $validLineStyles, true)) {
                        $lineStyle = $drawingData['line_style'];
                    }

                    $thickness = null;
                    if (isset($drawingData['thickness']) && is_numeric($drawingData['thickness'])) {
                        $thickness = max(0.5, min(20, (float) $drawingData['thickness']));
                    }

                    $arrowType = null;
                    if (isset($drawingData['arrow_type']) && in_array($drawingData['arrow_type'], $validArrowTypes, true)) {
                        $arrowType = $drawingData['arrow_type'];
                    }

                    $text = null;
                    if (isset($drawingData['text']) && is_string($drawingData['text'])) {
                        $text = GraphemeText::cut($drawingData['text'], 500);
                    }

                    // Check if updating existing or creating new
                    if (isset($drawingData['record_id']) && is_string($drawingData['record_id'])) {
                        // written under its row lock, into the locked row: a drawing deleted since the find
                        // is never written into; it is taken as one the find did not find (the delete came
                        // first), as a drawing deleted before the batch is (D8C-R, DECISIONS-8C)
                        $drawing = InvestigationDrawing::where('record_id', $drawingData['record_id'])
                            ->where('investigation_id', $investigationId)
                            ->first()?->lockIfLive();

                        if ($drawing) {
                            $drawing->fill([
                                'points' => $validPoints,
                                'color' => $color,
                                'size' => $size,
                                'z_index' => $zIndex,
                            ]);
                            $drawing->save();
                            $updatedDrawings[] = $drawing;
                            continue;
                        }
                    }

                    // Create new drawing
                    $newDrawing = InvestigationDrawing::create([
                        'investigation_id' => $investigationId,
                        'partition_id' => $case->partition_id,
                        'tool' => $drawingData['tool'],
                        'points' => $validPoints,
                        'color' => $color,
                        'size' => $size,
                        'line_style' => $lineStyle,
                        'thickness' => $thickness,
                        'arrow_type' => $arrowType,
                        'text' => $text,
                        'z_index' => $zIndex,
                    ]);
                    $createdDrawings[] = $newDrawing;
                }
            });

            // Broadcast drawing events after transaction commits
            foreach ($createdDrawings as $drawing) {
                DrawingAdded::dispatch($drawing, $user);
            }
            foreach ($updatedDrawings as $drawing) {
                DrawingUpdated::dispatch($drawing, $user);
            }

            return $this->successResponse([
                'message' => 'Drawings processed successfully',
                'created' => count($createdDrawings),
                'updated' => count($updatedDrawings),
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Batch update drawings failed', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to process drawings', 500);
        }
    }

    /**
     * What was written on a connection about the relationship, left out when an end is a node the
     * viewer may not read (maskedCanvas()).
     */
    private const RESTRICTED_CONNECTION_FIELDS = ['relationship_type', 'relationship_label', 'sentiment', 'weight', 'notes'];

    /**
     * The canvas as this user may see it: [nodes, connections], as arrays.
     *
     * Nodes are getVisibleNodesForUser()'s: a node whose record the user may not read keeps its
     * place, size, type and id ("Restricted Entity"), not its notes or tags — and here not its
     * label_override either, which getVisibleNodesForUser() leaves although the display_label it
     * masks IS the label_override when one is set. A connection with such a node at either end
     * keeps what draws it (ends, sides, style, path, colour, thickness, arrows) but not what was
     * written about the relationship (RESTRICTED_CONNECTION_FIELDS): no more than the masked node
     * says. show() returned the raw nodes and connections next to the masked visible_nodes, so a
     * restricted node's notes, tags and label_override were in every response (2026-11-29);
     * index/export with_relations and graph returned them unmasked too.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function maskedCanvas(Investigation $investigation, IdentityUserContract $user, bool $withProperties = false): array
    {
        $nodes = $this->getPlugin()->getVisibleNodesForUser($investigation->nodes, $user);
        $restricted = [];
        foreach ($nodes as $i => $node) {
            if (empty($node['can_access'])) {
                $nodes[$i]['label_override'] = null;
                $restricted[ArrayShape::string($node, 'record_id')] = true; // our stored node's id
            }
        }

        $connections = $investigation->connections->map(function (InvestigationConnection $connection) use ($restricted, $withProperties) {
            if (isset($restricted[(string) $connection->from_node_id]) || isset($restricted[(string) $connection->to_node_id])) {
                // a copy, never saved
                $connection = (clone $connection)->forceFill(array_fill_keys(self::RESTRICTED_CONNECTION_FIELDS, null));
            }
            $data = $connection->toArray();
            if ($withProperties) {
                $data['visual_properties'] = $connection->visual_properties;
                $data['relationship_properties'] = $connection->relationship_properties;
            }

            return $data;
        })->values()->all();

        return [$nodes, $connections];
    }

    /**
     * The results of getInvestigationsQuery() as Investigations. Core's getContainerQuery()
     * builds the query from getContainerModel(), a plain string, so its rows are typed as Model.
     *
     * @param  iterable<mixed>  $rows
     * @return list<Investigation>
     */
    private static function investigations(iterable $rows): array
    {
        $investigations = [];
        foreach ($rows as $row) {
            if (! $row instanceof Investigation) {
                throw new \LogicException('getInvestigationsQuery() returned a '.get_debug_type($row));
            }
            $investigations[] = $row;
        }

        return $investigations;
    }

    /**
     * The list filters the request sends, for getInvestigationsQuery(): core's getContainerQuery()
     * applies each as a where(), and `search` through applySearchFilter(string). Text only, and an
     * empty one is no filter: ?search[]=x, or ?search= (null after ConvertEmptyStringsToNull),
     * reached applySearchFilter() as an array or null, a TypeError (500).
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function listFilters(Request $request, array $names): array
    {
        $request->validate(array_fill_keys($names, 'nullable|string|max:255'));

        $filters = [];
        foreach ($names as $name) {
            if ($request->filled($name)) {
                $filters[$name] = $request->string($name)->toString();
            }
        }

        return $filters;
    }

    /**
     * A passed validator's validated(): keyed by the rules' attribute names, so every key is a
     * string (Validator::validated() is typed as a bare array; this never fails).
     *
     * @return array<string, mixed>
     */
    private static function validatedFields(\Illuminate\Contracts\Validation\Validator $validator): array
    {
        return ArrayShape::asObject($validator->validated(), DataOrigin::Input);
    }

    /** A node's columns that are NOT NULL with a default (investigation_nodes), which the node rules take as null. */
    private const NODE_FIELDS_WITH_DEFAULTS = ['x', 'y', 'width', 'height', 'z_index', 'is_pinned', 'is_collapsed'];

    /**
     * $validated without a null for a NODE_FIELDS_WITH_DEFAULTS field: such a null is "not sent", as
     * the restore in storeNode() reads it (filled()): a new node gets the column's default, a changed
     * one keeps its value. The INSERT or UPDATE of the null was a 500 (2026-12-12, INVS-26).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function withoutNullDefaults(array $validated): array
    {
        foreach (self::NODE_FIELDS_WITH_DEFAULTS as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] === null) {
                unset($validated[$field]);
            }
        }

        return $validated;
    }

    /**
     * The investigation as an array, with its nodes and connections (when loaded) masked for
     * this user: maskedCanvas().
     *
     * @return array<string, mixed>
     */
    private function investigationForUser(Investigation $investigation, IdentityUserContract $user): array
    {
        $data = $investigation->toArray();
        if ($investigation->relationLoaded('nodes') || $investigation->relationLoaded('connections')) {
            if (! $investigation->relationLoaded('nodes')) {
                $investigation->load('nodes'); // the connections' ends must be checked
            }
            [$nodes, $connections] = $this->maskedCanvas($investigation, $user);
            $data['nodes'] = $nodes;
            if ($investigation->relationLoaded('connections')) {
                $data['connections'] = $connections;
            }
        }

        return $data;
    }

    /**
     * Find entity by ID for relationship management.
     * SECURITY: Validates partition access to prevent IDOR attacks.
     */
    protected function findEntity(string $id): ?Investigation
    {
        $entity = Investigation::find($id);

        if (! $entity) {
            return null;
        }

        // SECURITY: Validate entity belongs to user's accessible partitions
        try {
            $user = $this->getAuthenticatedUser(request());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return null; // Unauthenticated - prevent information disclosure
        }
        if (! $this->canAccessEntityPartition($entity, $user)) {
            return null; // Return null to prevent information disclosure
        }

        return $entity;
    }

    /**
     * The route gates of the REST read endpoints, for a caller that doesn't pass through them
     * (channel-auth): module.enabled:investigations, partition.app:investigations-meta-app
     * (enabled, and admin-only apps for admins only) and permission:investigations.read.
     */
    private function canUseInvestigationsApp(IdentityUser $user, string $partitionId): bool
    {
        if (app()->bound(\NewSolari\Core\Module\ModuleRegistry::class)
            && !app(\NewSolari\Core\Module\ModuleRegistry::class)->isEnabled('investigations')) {
            return false;
        }

        $apps = app(\NewSolari\Core\Contracts\PartitionAppServiceContract::class);
        if (!$apps->isEnabled($partitionId, 'investigations-meta-app')) {
            return false;
        }

        $isAdmin = $user->is_system_user || $user->isPartitionAdmin($partitionId);
        if ($apps->isAdminOnly($partitionId, 'investigations-meta-app') && !$isAdmin) {
            return false;
        }

        return $isAdmin || $user->hasPermission('investigations.read');
    }

    /**
     * Channel authorization callback — called by WebSocket service
     * to verify whether a user can access an investigation canvas channel.
     *
     * Protected by service.token middleware (service-to-service auth).
     */
    public function channelAuth(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'user_id' => 'required|string',
                'partition_id' => 'required|string',
                'resource_id' => 'required|string',
            ]);

            // strings: validated above (input() is typed mixed; find() of an array is a Collection)
            $userId = $request->string('user_id')->value();
            $partitionId = $request->string('partition_id')->value();
            $resourceId = $request->string('resource_id')->value();

            $investigation = Investigation::where('record_id', $resourceId)
                ->where('partition_id', $partitionId)
                ->first();

            if (!$investigation) {
                return response()->json(['authorized' => false]);
            }

            $user = IdentityUser::find($userId);
            if (!$user || !$user->is_active) {
                return response()->json(['authorized' => false]);
            }

            // What REST asks before any record check (routes/api.php): the module and the
            // partition's investigations app open to this user, and investigations.read
            // (CheckPermission: system users and the partition's admins bypass it).
            if (!$this->canUseInvestigationsApp($user, $partitionId)) {
                return response()->json(['authorized' => false]);
            }

            if ($investigation->canAccess($user, 'read')) {
                return response()->json([
                    'authorized' => true,
                    'user_info' => ['id' => $userId, 'name' => $user->username ?? 'Unknown'],
                ]);
            }

            return response()->json(['authorized' => false]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (\Exception $e) {
            Log::error('InvestigationsController channelAuth error', [
                'error' => $e->getMessage(),
            ]);

            return response()->json(['authorized' => false]);
        }
    }
}
