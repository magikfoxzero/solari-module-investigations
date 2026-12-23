<?php

namespace NewSolari\Investigations\Controllers;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\GraphemeText;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Support\EntityText;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Exceptions\AIServiceException;
use NewSolari\AIService\Exceptions\UnsupportedFileException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

use NewSolari\Core\Http\BaseController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class InvestigationAIController extends BaseController
{
    protected ?InvestigationsPlugin $plugin = null;
    protected ?AIServiceInterface $aiService = null;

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
     * Get the Claude AI service instance.
     */
    protected function getAIService(): AIServiceInterface
    {
        if (!$this->aiService) {
            $this->aiService = app(AIServiceInterface::class);
        }
        return $this->aiService;
    }

    /**
     * Validate user and investigation access.
     *
     * @return array{user: IdentityUserContract, investigation: Investigation}|JsonResponse
     */
    protected function validateAccess(Request $request, string $investigationId): array|JsonResponse
    {
        $user = $this->getAuthenticatedUser($request);

        $plugin = $this->getPlugin();
        if (!$plugin->checkUserPermission($user, 'investigations.update')) {
            return $this->errorResponse('Permission denied', 403);
        }

        $investigation = Investigation::find($investigationId);
        if (!$investigation) {
            return $this->errorResponse('Investigation not found', 404);
        }

        if (!$plugin->checkDataAccess($investigation, $user, 'update')) {
            return $this->errorResponse('Access denied to this investigation', 403);
        }

        return ['user' => $user, 'investigation' => $investigation];
    }

    /**
     * Summarize a selected node's content.
     */
    public function summarizeNode(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $validator = Validator::make($request->all(), [
                'node_id' => 'required|string|max:36',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $investigation = $access['investigation'];
            $nodeId = $request->input('node_id');

            // Find the node
            $node = $investigation->nodes()->where('record_id', $nodeId)->first();
            if (!$node) {
                return $this->errorResponse('Node not found', 404);
            }

            // Get the linked entity content - only of a record the caller may read: the node is
            // on a canvas they can edit, the record behind it may be someone else's private one
            $plugin = $this->getPlugin();
            $entity = $plugin->resolveEntity($node->entity_type, $node->entity_id);

            if (!$entity) {
                return $this->errorResponse('Entity not found', 404);
            }
            if (! $plugin->canUserAccessLinkedEntity($node->entity_type, $node->entity_id, $access['user'])) {
                return $this->errorResponse('Permission denied: you cannot view this node\'s record', 403);
            }

            // Extract text content from the entity
            $content = $this->extractEntityContent($entity, $node->entity_type);

            if (empty($content)) {
                return $this->successResponse([
                    'summary' => 'No content available to summarize.',
                    'keyPoints' => [],
                ]);
            }

            $aiService = $this->getAIService();
            $result = $aiService->summarizeText($content);

            return $this->successResponse($result);
        } catch (AIServiceException $e) {
            Log::error('AI summarize node failed', [
                'error' => $e->getMessage(),
                'user_message' => $e->userMessage,
                'retryable' => $e->isRetryable,
                'investigation_id' => $id,
            ]);
            return $this->errorResponse($e->userMessage, 503);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('AI summarize node failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to summarize node. Please try again.', 500);
        }
    }

    /**
     * Summarize an uploaded file.
     */
    public function summarizeFile(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $validator = Validator::make($request->all(), [
                'file' => 'required|file|max:20480', // 20MB max
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $file = $request->file('file');

            // Validate file type
            $allowedMimes = [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                'application/pdf',
                'text/plain', 'text/markdown', 'text/csv',
                'application/json', 'application/xml', 'text/xml',
            ];

            if (!in_array($file->getMimeType(), $allowedMimes)) {
                return $this->errorResponse('Unsupported file type', 422);
            }

            $aiService = $this->getAIService();
            $result = $aiService->summarizeFile($file);

            return $this->successResponse($result);
        } catch (UnsupportedFileException $e) {
            // content is not what the file claims to be: the client's file, never retryable
            return $this->errorResponse($e->userMessage, 422);
        } catch (AIServiceException $e) {
            Log::error('AI summarize file failed', [
                'error' => $e->getMessage(),
                'user_message' => $e->userMessage,
                'retryable' => $e->isRetryable,
                'investigation_id' => $id,
            ]);
            return $this->errorResponse($e->userMessage, 503);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('AI summarize file failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to summarize file. Please try again.', 500);
        }
    }

    /**
     * Summarize the entire investigation canvas.
     */
    public function summarizeInvestigation(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $investigation = $access['investigation'];

            // Get all nodes with their entity content (readable records only: nodeContentFor)
            $nodes = $investigation->nodes()->get();
            $connections = $investigation->connections()->get();

            $nodeData = [];
            foreach ($nodes as $node) {
                $nodeData[] = [
                    'id' => $node->record_id,
                    'type' => $node->entity_type,
                    'content' => $this->nodeContentFor($node, $access['user']),
                ];
            }

            $connectionData = [];
            foreach ($connections as $conn) {
                $connectionData[] = [
                    'from' => $conn->from_node_id,
                    'to' => $conn->to_node_id,
                    'relationshipType' => $conn->relationship_type ?? 'related',
                ];
            }

            if (empty($nodeData)) {
                return $this->successResponse([
                    'overview' => 'This investigation canvas is empty.',
                    'totalNodes' => 0,
                    'totalConnections' => 0,
                    'mainThemes' => [],
                    'suggestions' => ['Add entities to the canvas to begin your investigation.'],
                ]);
            }

            $aiService = $this->getAIService();
            $result = $aiService->summarizeInvestigation($nodeData, $connectionData);

            return $this->successResponse($result);
        } catch (AIServiceException $e) {
            Log::error('AI summarize investigation failed', [
                'error' => $e->getMessage(),
                'user_message' => $e->userMessage,
                'retryable' => $e->isRetryable,
                'investigation_id' => $id,
            ]);
            return $this->errorResponse($e->userMessage, 503);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('AI summarize investigation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to summarize investigation. Please try again.', 500);
        }
    }

    /**
     * Analyze correlations and patterns in the investigation.
     */
    public function analyzeCorrelations(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $investigation = $access['investigation'];

            // Get all nodes with their entity content (readable records only: nodeContentFor)
            $nodes = $investigation->nodes()->get();
            $connections = $investigation->connections()->get();

            if ($nodes->count() < 2) {
                return $this->errorResponse('At least 2 nodes are required for correlation analysis', 422);
            }

            $nodeData = [];
            foreach ($nodes as $node) {
                $content = $this->nodeContentFor($node, $access['user']);
                $tags = [];
                // a restricted node's tags are masked like its record (getVisibleNodesForUser)
                if (! $this->getPlugin()->canUserAccessLinkedEntity($node->entity_type, $node->entity_id, $access['user'])) {
                    $tags = [];
                } elseif (is_array($node->tags)) {
                    // tags is cast to 'array' (InvestigationNode): never the raw JSON string. The
                    // AI service takes a list of strings ('tags.*' => 'string' on write).
                    $tags = array_values(array_filter($node->tags, 'is_string'));
                }

                $nodeData[] = [
                    'id' => $node->record_id,
                    'type' => $node->entity_type,
                    'content' => $content,
                    'tags' => $tags,
                ];
            }

            $connectionData = [];
            foreach ($connections as $conn) {
                $connectionData[] = [
                    'from' => $conn->from_node_id,
                    'to' => $conn->to_node_id,
                    'relationshipType' => $conn->relationship_type ?? 'related',
                ];
            }

            $aiService = $this->getAIService();
            $result = $aiService->analyzeCorrelations($nodeData, $connectionData);

            return $this->successResponse($result);
        } catch (AIServiceException $e) {
            Log::error('AI analyze correlations failed', [
                'error' => $e->getMessage(),
                'user_message' => $e->userMessage,
                'retryable' => $e->isRetryable,
                'investigation_id' => $id,
            ]);
            return $this->errorResponse($e->userMessage, 503);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('AI analyze correlations failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to analyze correlations. Please try again.', 500);
        }
    }

    /**
     * Generate a mind map from an uploaded document.
     */
    public function generateMindMap(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $validator = Validator::make($request->all(), [
                'file' => 'required|file|max:20480', // 20MB max
                'detail_level' => 'nullable|string|in:brief,standard,comprehensive',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $file = $request->file('file');
            // a form's empty field is null here (ConvertEmptyStringsToNull), which 'nullable'
            // lets through: input('detail_level', 'standard') passed that null to
            // generateMindMap(string), a TypeError (500)
            $detailLevel = $request->filled('detail_level') ? $request->string('detail_level')->toString() : 'standard';

            // Validate file type
            // Note: .doc/.docx not supported - would require additional libraries to extract text
            $allowedMimes = [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                'application/pdf',
                'text/plain', 'text/markdown', 'text/csv',
                'application/json', 'application/xml', 'text/xml',
            ];

            if (!in_array($file->getMimeType(), $allowedMimes)) {
                return $this->errorResponse('Unsupported file type', 422);
            }

            $aiService = $this->getAIService();
            $result = $aiService->generateMindMap($file, $detailLevel);

            return $this->successResponse($result);
        } catch (UnsupportedFileException $e) {
            // content is not what the file claims to be: the client's file, never retryable
            return $this->errorResponse($e->userMessage, 422);
        } catch (AIServiceException $e) {
            Log::error('AI generate mind map failed', [
                'error' => $e->getMessage(),
                'user_message' => $e->userMessage,
                'retryable' => $e->isRetryable,
                'investigation_id' => $id,
            ]);
            return $this->errorResponse($e->userMessage, 503);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('AI generate mind map failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to generate mind map. Please try again.', 500);
        }
    }

    /**
     * Entity type mapping from AI node types to app entity types.
     * Maps AI-generated types to model classes and entity_type keys.
     */
    protected const ENTITY_TYPE_MAP = [
        'person' => [
            'class' => \NewSolari\People\Models\Person::class,
            'entity_type' => 'person',
        ],
        'place' => [
            'class' => \NewSolari\Places\Models\Place::class,
            'entity_type' => 'place',
        ],
        'organization' => [
            'class' => \NewSolari\Entities\Models\Entity::class,
            'entity_type' => 'entity',
        ],
        'event' => [
            'class' => \NewSolari\Events\Models\Event::class,
            'entity_type' => 'event',
        ],
        'hypothesis' => [
            'class' => \NewSolari\Hypotheses\Models\Hypothesis::class,
            'entity_type' => 'hypothesis',
        ],
        'idea' => [
            'class' => \NewSolari\Hypotheses\Models\Hypothesis::class,
            'entity_type' => 'hypothesis',
        ],
        'motive' => [
            'class' => \NewSolari\Motives\Models\Motive::class,
            'entity_type' => 'motive',
        ],
        'object' => [
            'class' => \NewSolari\InventoryObjects\Models\InventoryObject::class,
            'entity_type' => 'inventory_object',
        ],
        'inventory_object' => [
            'class' => \NewSolari\InventoryObjects\Models\InventoryObject::class,
            'entity_type' => 'inventory_object',
        ],
        // Default fallback types map to Note
        'concept' => [
            'class' => \NewSolari\Notes\Models\Note::class,
            'entity_type' => 'note',
        ],
        'note' => [
            'class' => \NewSolari\Notes\Models\Note::class,
            'entity_type' => 'note',
        ],
    ];

    /**
     * Apply generated mind map results by creating entities and adding them to the canvas.
     * Supports incremental updates - reuses existing nodes when content matches.
     * Creates appropriate entity types based on AI node classification.
     */
    public function applyMindMap(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $validator = Validator::make($request->all(), [
                // lists (the mind map's nodes and connections): read with ArrayShape below
                'nodes' => 'required|list',
                'nodes.*.id' => 'required|string',
                'nodes.*.content' => 'required|string|max:500',
                'nodes.*.type' => 'required|string',
                'nodes.*.description' => 'nullable|string|max:2000',
                'nodes.*.tags' => 'nullable|array',
                'nodes.*.startDate' => 'nullable|date_format:Y-m-d',
                'nodes.*.endDate' => 'nullable|date_format:Y-m-d',
                'connections' => 'nullable|list',
                'connections.*.fromId' => 'required|string',
                'connections.*.toId' => 'required|string',
                'connections.*.label' => 'nullable|string|max:100',
                'connections.*.relationshipType' => 'nullable|string|in:positive,negative,neutral',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $investigation = $access['investigation'];
            $user = $access['user'];
            // validated: the shapes the rules checked (a failure would be a 422, never happens)
            $validated = ArrayShape::asObject($validator->validated(), DataOrigin::Input);
            $nodes = ArrayShape::objectList($validated, 'nodes', DataOrigin::Input);
            $connections = isset($validated['connections']) ? ArrayShape::objectList($validated, 'connections', DataOrigin::Input) : [];

            // Get existing nodes on this canvas to check for duplicates and calculate positions
            $existingNodes = $investigation->nodes()->get();
            $existingConnections = $investigation->connections()->get();

            // Build a map of existing node titles to their investigation node IDs - from records
            // the caller may read only (canUserAccessLinkedEntity, the rule show() masks nodes by).
            // Every node's record used to count: a submitted title equal to a restricted record's
            // title came back as a reused node, which told the caller what that record is called.
            $plugin = $this->getPlugin();
            $existingTitleMap = [];
            foreach ($existingNodes as $existingNode) {
                // Use resolveEntity() method since there's no eager-loadable relationship
                $entity = $plugin->canUserAccessLinkedEntity($existingNode->entity_type, $existingNode->entity_id, $user)
                    ? $existingNode->resolveEntity()
                    : null;
                if ($entity) {
                    // Check for full_name (Person), title (Note/Event), or name (most entities)
                    $title = EntityText::of($entity, 'full_name') ?? EntityText::of($entity, 'title')
                        ?? EntityText::of($entity, 'name') ?? $existingNode->label_override ?? '';
                    $normalizedTitle = strtolower(trim($title));
                    if (!empty($normalizedTitle)) {
                        $existingTitleMap[$normalizedTitle] = $existingNode->record_id;
                    }
                }
                // A node whose record the caller may not read (or that resolves no record: masked
                // the same way) is not matched by its label_override either: getVisibleNodesForUser()
                // masks that label, and a submitted title equal to it came back as a reused node,
                // which told the caller what the restricted node is labelled (INVEST 2026-12-02,
                // MindMapApplyPropertyTest)
            }

            // Calculate starting position based on existing nodes to avoid overlap: 150 below the
            // lowest bottom edge, each node's y + its stored height (W4-20: the highest y + 250,
            // so the map's first row overlapped a node taller than 250 there). The same start as
            // before for nodes 100 high, and 350 on an empty canvas.
            $bottom = 200.0;
            foreach ($existingNodes as $existingNode) {
                $bottom = max($bottom, $existingNode->y + $existingNode->height);
            }
            $startY = $bottom + 150; // Start below existing nodes with some padding

            // The map's rows (4 nodes, 200 apart) stay on the canvas (W4-20): the nodes it can
            // create are at most its titles not on the canvas yet (matched as the loop below
            // matches them; a record that cannot be created makes one fewer), so its last row is
            // known before anything is made. Past the canvas's bottom edge (InvestigationNode::
            // POSITION_LIMIT) the map is refused, nothing made: it was stored past the range every
            // route takes for a position, and those nodes' moves were then refused or skipped.
            $newTitles = [];
            foreach ($nodes as $node) {
                $title = strtolower(trim(ArrayShape::string($node, 'content', DataOrigin::Input)));
                if (! isset($existingTitleMap[$title])) {
                    $newTitles[$title] = true;
                }
            }
            $limit = InvestigationNode::POSITION_LIMIT;
            if ($newTitles !== [] && $startY + intdiv(count($newTitles) - 1, 4) * 200 > $limit) {
                return $this->errorResponse(
                    "The mind map does not fit on the canvas below its nodes (y up to {$limit}). Move nodes up or remove some first.",
                    422
                );
            }

            // The map's writes are one transaction: a failure midway (a node or connection that
            // cannot be stored: the 500 below) keeps nothing - no record, node or connection of
            // this map. Each write went in on its own, and such a failure kept what the map had
            // created up to it (INVEST 2026-12-02; FIXUP-6). Every write here is this service's
            // database: the records are created through their modules' models in process
            // (createEntityFromNodeData()), no other service is called. An entity that cannot be
            // created is still skipped (its insert fails on its own, the transaction goes on).
            /** @var array{list<array{id: string, entity_type: string, entity_id: string, title: string}>, list<array{id: string, title: string, reused: true}>, list<array{id: string, from: string, to: string}>, int} $applied */
            $applied = \NewSolari\Core\Database\WriteLock::transaction(InvestigationNode::class, function () use ($nodes, $connections, $investigation, $user, $existingConnections, $existingTitleMap, $startY): array {
                $createdNodes = [];
                $reusedNodes = [];
                $nodeIdMap = []; // Map from generated ID to actual node record_id
                $newNodeIndex = 0;

                // Process each node - reuse existing or create new
                foreach ($nodes as $node) {
                    $nodeData = [
                        'id' => ArrayShape::string($node, 'id', DataOrigin::Input),
                        'content' => ArrayShape::string($node, 'content', DataOrigin::Input),
                        'type' => ArrayShape::string($node, 'type', DataOrigin::Input),
                        'description' => ArrayShape::stringOrNull($node, 'description', DataOrigin::Input) ?? '',
                        'startDate' => ArrayShape::stringOrNull($node, 'startDate', DataOrigin::Input),
                        'endDate' => ArrayShape::stringOrNull($node, 'endDate', DataOrigin::Input),
                    ];
                    $normalizedContent = strtolower(trim($nodeData['content']));

                    // Check if a node with this title already exists on the canvas
                    if (isset($existingTitleMap[$normalizedContent])) {
                        // Reuse existing node
                        $nodeIdMap[$nodeData['id']] = $existingTitleMap[$normalizedContent];
                        $reusedNodes[] = [
                            'id' => $existingTitleMap[$normalizedContent],
                            'title' => $nodeData['content'],
                            'reused' => true,
                        ];
                    } else {
                        // Create appropriate entity based on AI node type
                        $entityResult = $this->createEntityFromNodeData($nodeData, $user, $investigation);
                        if ($entityResult === null) {
                            continue; // Skip if entity creation failed
                        }

                        // Calculate position in a grid layout starting from startY
                        $row = intdiv($newNodeIndex, 4);
                        $col = $newNodeIndex % 4;
                        $posX = 100 + ($col * 300);
                        $posY = $startY + ($row * 200);

                        // Add the entity as a node to the investigation
                        $investigationNode = $investigation->nodes()->create([
                            'entity_type' => $entityResult['entity_type'],
                            'entity_id' => $entityResult['entity_id'],
                            'x' => $posX,
                            'y' => $posY,
                            'tags' => isset($node['tags']) ? ArrayShape::array($node, 'tags', DataOrigin::Input) : [],
                            'partition_id' => $investigation->partition_id,
                        ]);

                        $nodeIdMap[$nodeData['id']] = $investigationNode->record_id;
                        $existingTitleMap[$normalizedContent] = $investigationNode->record_id;
                        $createdNodes[] = [
                            'id' => $investigationNode->record_id,
                            'entity_type' => $entityResult['entity_type'],
                            'entity_id' => $entityResult['entity_id'],
                            'title' => $nodeData['content'],
                        ];
                        $newNodeIndex++;
                    }
                }

                // Build a set of existing connections to avoid duplicates: a pair in either direction,
                // as accept-connection counts a connection as existing (the reverse of an existing one
                // was created as a second connection of the pair)
                $existingConnectionSet = [];
                foreach ($existingConnections as $conn) {
                    $existingConnectionSet[self::pairKey($conn->from_node_id, $conn->to_node_id)] = true;
                }

                // Create connections between nodes (only if they don't already exist)
                $createdConnections = [];
                $skippedConnections = 0;
                foreach ($connections as $connData) {
                    $fromNodeId = $nodeIdMap[ArrayShape::string($connData, 'fromId', DataOrigin::Input)] ?? null;
                    $toNodeId = $nodeIdMap[ArrayShape::string($connData, 'toId', DataOrigin::Input)] ?? null;

                    if ($fromNodeId && $toNodeId) {
                        $connectionKey = self::pairKey($fromNodeId, $toNodeId);

                        // Check if connection already exists; and no node to itself (a map connection
                        // from a node to itself, or between two map nodes that reuse one canvas node),
                        // which storeConnection() and accept-connection refuse
                        if ($fromNodeId === $toNodeId || isset($existingConnectionSet[$connectionKey])) {
                            $skippedConnections++;
                            continue;
                        }

                        $connection = $investigation->connections()->create([
                            'from_node_id' => $fromNodeId,
                            'to_node_id' => $toNodeId,
                            // the label (max 100) into relationship_type, a varchar(64): a longer one
                            // was a database error on MySQL, a 500 for the whole map
                            'relationship_type' => GraphemeText::cut(ArrayShape::stringOrNull($connData, 'label', DataOrigin::Input) ?? 'related', 64),
                            'sentiment' => $connData['relationshipType'] ?? 'neutral',
                            'style' => 'solid',
                            'path_type' => 'curved',
                            'arrow_type' => 'forward',
                            'partition_id' => $investigation->partition_id,
                        ]);

                        $existingConnectionSet[$connectionKey] = true;
                        $createdConnections[] = [
                            'id' => $connection->record_id,
                            'from' => $fromNodeId,
                            'to' => $toNodeId,
                        ];
                    }
                }

                return [$createdNodes, $reusedNodes, $createdConnections, $skippedConnections];
            });
            [$createdNodes, $reusedNodes, $createdConnections, $skippedConnections] = $applied;

            return $this->successResponse([
                'nodesCreated' => count($createdNodes),
                'nodesReused' => count($reusedNodes),
                'connectionsCreated' => count($createdConnections),
                'connectionsSkipped' => $skippedConnections,
                'nodes' => $createdNodes,
                'reusedNodes' => $reusedNodes,
                'connections' => $createdConnections,
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('AI apply mind map failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to apply mind map. Please try again.', 500);
        }
    }

    /**
     * Create an entity from AI node data based on the node type.
     * Returns array with entity_type and entity_id, or null on failure.
     *
     * @param array{content: string, type: string, description: string, startDate: string|null, endDate: string|null, ...} $nodeData The AI-generated node data (applyMindMap() validated it)
     * @param IdentityUserContract $user The current user
     * @param Investigation $investigation The case: the record is stored in its partition and names it as its source
     * @return array{entity_type: string, entity_id: string}|null
     */
    protected function createEntityFromNodeData(array $nodeData, IdentityUserContract $user, Investigation $investigation): ?array
    {
        $aiType = strtolower($nodeData['type']);
        $content = $nodeData['content'];
        $description = $nodeData['description'];

        // Map AI type to entity config, fallback to note
        $entityConfig = self::ENTITY_TYPE_MAP[$aiType] ?? self::ENTITY_TYPE_MAP['note'];
        $modelClass = $entityConfig['class'];
        $entityType = $entityConfig['entity_type'];

        // Check if model class exists
        if (!class_exists($modelClass)) {
            // Fallback to Note if entity type not available
            $modelClass = \NewSolari\Notes\Models\Note::class;
            $entityType = 'note';
            if (!class_exists($modelClass)) {
                return null;
            }
        }

        try {
            $entity = new $modelClass();

            // The columns each type's table has (checked against the schema 2026-11-29), set with
            // forceFill() as the one-by-one assignments did (no $fillable filter). $entity is one
            // of eight models here, so property writes could not be checked per model.
            $owned = [
                'partition_id' => $investigation->partition_id, // the case's, not the caller's home: it is text of the case (INVS-36)
                'created_by' => $user->getRecordId(),
                'source_plugin' => 'investigations-meta-app',
                'source_record_id' => $investigation->record_id,
            ];
            switch ($entityType) {
                case 'person':
                    // Parse name into first/last - simple split on first space
                    $nameParts = explode(' ', $content, 2);
                    $entity->forceFill($owned + [
                        'first_name' => $nameParts[0],
                        'last_name' => $nameParts[1] ?? $nameParts[0], // Use first name as last if only one word
                        'notes' => $description,
                    ]);
                    break;

                case 'entity': // Organization
                    $entity->forceFill($owned + ['name' => $content, 'description' => $description, 'entity_type' => 'organization']);
                    break;

                case 'event':
                    // Use AI-extracted dates if available, otherwise default to today
                    $today = now()->format('Y-m-d');
                    $startDate = !empty($nodeData['startDate']) ? $nodeData['startDate'] : $today;
                    $endDate = !empty($nodeData['endDate']) ? $nodeData['endDate'] : $startDate;
                    $entity->forceFill($owned + ['title' => $content, 'description' => $description, 'start_date' => $startDate, 'end_date' => $endDate]);
                    break;

                case 'place':
                case 'hypothesis':
                case 'motive':
                case 'inventory_object':
                    $entity->forceFill($owned + ['name' => $content, 'description' => $description]);
                    break;

                case 'note':
                default:
                    $entity->forceFill($owned + ['title' => $content, 'content' => $description]);
                    break;
            }

            $entity->save();

            return [
                'entity_type' => $entityType,
                'entity_id' => $entity->record_id,
            ];
        } catch (\Exception $e) {
            Log::warning('Failed to create entity from AI node', [
                'type' => $entityType,
                'content' => $content,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /** The key of a connection's pair of nodes, the same in either direction. */
    private static function pairKey(string $a, string $b): string
    {
        return strcmp($a, $b) < 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }

    /**
     * What the AI gets for a node: its record's text when the caller may read that record
     * (canUserAccessLinkedEntity, the rule show() masks nodes by), else "Restricted Entity" (the
     * label show() gives such a node). Every node's record went to the AI before, and the
     * summary / correlations it returned to a collaborator were built from the owner's private
     * records.
     *
     */
    protected function nodeContentFor(InvestigationNode $node, IdentityUserContract $user): string
    {
        $plugin = $this->getPlugin();
        if (! $plugin->canUserAccessLinkedEntity($node->entity_type, $node->entity_id, $user)) {
            return 'Restricted Entity';
        }
        $entity = $plugin->resolveEntity($node->entity_type, $node->entity_id);

        return $entity ? $this->extractEntityContent($entity, $node->entity_type) : ($node->label_override ?? 'Unknown');
    }

    /**
     * Extract content from an entity based on its type: "<Label>: <value>" for each attribute
     * the record has (EntityText: its value as text, whatever the model casts it to).
     */
    protected function extractEntityContent(BaseEntity $entity, string $entityType): string
    {
        $content = [];
        $add = function (string $label, ?string $text) use (&$content): void {
            if ($text !== null) {
                $content[] = "{$label}: {$text}";
            }
        };
        $of = static fn (string $attribute): ?string => EntityText::of($entity, $attribute);

        // Common fields
        $add('Name', $of('name'));
        $add('Title', $of('title'));
        $add('Description', $of('description'));
        $add('Content', $of('content'));
        $add('Notes', $of('notes'));

        // Type-specific fields: each kind's own columns (the common fields above carry the rest)
        switch ($entityType) {
            case 'person':
                $firstName = EntityText::of($entity, 'first_name');
                $lastName = EntityText::of($entity, 'last_name');
                if ($firstName !== null && $lastName !== null) {
                    $content[] = "Full Name: {$firstName} {$lastName}";
                }
                break;

            case 'place':
                $add('Address', $of('street_address'));
                $add('Address line 2', $of('street_address_2'));
                $add('City', $of('city'));
                $add('State', $of('state'));
                $add('Postal code', $of('postal_code'));
                $add('Country', $of('country'));
                break;

            case 'event': // the dates as their day, the times as stored
                $add('Start date', EntityText::day($entity, 'start_date'));
                $add('Start time', $of('start_time'));
                $add('End date', EntityText::day($entity, 'end_date'));
                $add('End time', $of('end_time'));
                $add('Location', $of('location'));
                break;

            case 'file':
                $add('File', $of('original_filename'));
                $add('Type', $of('file_type'));
                break;

            case 'hypothesis':
                $add('Status', $of('status'));
                break;

            case 'task':
                $add('Status', $of('status'));
                $add('Priority', $of('priority'));
                $add('Due', EntityText::day($entity, 'due_date'));
                break;
        }

        return implode("\n", $content);
    }

    /**
     * Analyze investigation for duplicate entities and missing connections.
     * Uses both exact matching and AI-powered semantic analysis.
     */
    public function analyzeSuggestions(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $investigation = $access['investigation'];
            $user = $access['user'];

            // Get the suggestion analysis service
            $suggestionService = new \NewSolari\Investigations\Services\SuggestionAnalysisService(
                $this->getPlugin(),
                $this->getAIService()
            );

            $result = $suggestionService->analyze($investigation, $user);

            return $this->successResponse($result);
        } catch (AIServiceException $e) {
            Log::warning('AI suggestion analysis failed', [
                'error' => $e->getMessage(),
                'user_message' => $e->userMessage,
            ]);
            return $this->errorResponse($e->userMessage, $e->isRetryable ? 503 : 400);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Suggestion analysis failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to analyze suggestions. Please try again.', 500);
        }
    }

    /**
     * Accept a duplicate suggestion by merging two nodes.
     * Transfers connections from the deleted node to the kept node.
     */
    public function acceptDuplicateSuggestion(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $validator = Validator::make($request->all(), [
                'keepNodeId' => 'required|string|max:36',
                'deleteNodeId' => 'required|string|max:36',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $investigation = $access['investigation'];
            // strings: validated above
            $keepNodeId = $request->string('keepNodeId')->toString();
            $deleteNodeId = $request->string('deleteNodeId')->toString();

            // A node merged into itself was deleted with every connection it had ("merged
            // successfully"): an AI answer naming one node twice was offered, and the SPA accepts
            // what it is offered (INVEST 2026-12-02, SuggestionNarrowingPropertyTest)
            if ($keepNodeId === $deleteNodeId) {
                return $this->errorResponse('Cannot merge a node with itself', 422);
            }

            // Verify both nodes exist in this investigation
            $keepNode = $investigation->nodes()->where('record_id', $keepNodeId)->first();
            $deleteNode = $investigation->nodes()->where('record_id', $deleteNodeId)->first();

            if (!$keepNode) {
                return $this->errorResponse('Node to keep not found', 404);
            }
            if (!$deleteNode) {
                return $this->errorResponse('Node to delete not found', 404);
            }

            // Get the suggestion analysis service for merge operation
            $suggestionService = new \NewSolari\Investigations\Services\SuggestionAnalysisService(
                $this->getPlugin(),
                $this->getAIService()
            );

            $result = $suggestionService->mergeNodes($investigation, $keepNodeId, $deleteNodeId);

            return $this->successResponse([
                'transferredConnections' => $result['transferredConnections'],
                'message' => 'Nodes merged successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Accept duplicate suggestion failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to merge nodes. Please try again.', 500);
        }
    }

    /**
     * Accept a connection suggestion by creating a new connection.
     */
    public function acceptConnectionSuggestion(Request $request, string $id): JsonResponse
    {
        try {
            $access = $this->validateAccess($request, $id);
            if ($access instanceof JsonResponse) {
                return $access;
            }

            $validator = Validator::make($request->all(), [
                'fromNodeId' => 'required|string|max:36',
                'toNodeId' => 'required|string|max:36',
                'relationshipType' => 'nullable|string|max:50',
                'relationshipLabel' => 'nullable|string|max:100',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, ['errors' => $validator->errors()]);
            }

            $investigation = $access['investigation'];
            // strings: validated above (the two nullable ones fall back when empty)
            $fromNodeId = $request->string('fromNodeId')->toString();
            $toNodeId = $request->string('toNodeId')->toString();
            $relationshipType = $request->filled('relationshipType') ? $request->string('relationshipType')->toString() : 'related_to';
            $relationshipLabel = $request->filled('relationshipLabel') ? $request->string('relationshipLabel')->toString() : 'Related To';

            // Prevent self-connections
            if ($fromNodeId === $toNodeId) {
                return $this->errorResponse('Cannot create a connection from a node to itself', 422);
            }

            // Verify both nodes exist in this investigation
            $fromNode = $investigation->nodes()->where('record_id', $fromNodeId)->first();
            $toNode = $investigation->nodes()->where('record_id', $toNodeId)->first();

            if (!$fromNode) {
                return $this->errorResponse('Source node not found', 404);
            }
            if (!$toNode) {
                return $this->errorResponse('Target node not found', 404);
            }

            // Check if connection already exists
            $exists = $investigation->connections()
                ->where(function ($query) use ($fromNodeId, $toNodeId) {
                    $query->where(function ($q) use ($fromNodeId, $toNodeId) {
                        $q->where('from_node_id', $fromNodeId)
                            ->where('to_node_id', $toNodeId);
                    })->orWhere(function ($q) use ($fromNodeId, $toNodeId) {
                        $q->where('from_node_id', $toNodeId)
                            ->where('to_node_id', $fromNodeId);
                    });
                })
                ->exists();

            if ($exists) {
                return $this->errorResponse('Connection already exists between these nodes', 409);
            }

            // Create the connection, in the case's partition: a system user works on the cases of
            // other partitions than their home, where it was stored (2026-12-22, INVS-36)
            $connection = $investigation->connections()->create([
                'from_node_id' => $fromNodeId,
                'to_node_id' => $toNodeId,
                'relationship_type' => $relationshipType,
                'relationship_label' => $relationshipLabel,
                'style' => 'solid',
                'path_type' => 'curved',
                'arrow_type' => 'forward',
                'partition_id' => $investigation->partition_id,
            ]);

            return $this->successResponse([
                'connection' => $connection->toArray(),
                'message' => 'Connection created successfully',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Accept connection suggestion failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'investigation_id' => $id,
            ]);
            return $this->errorResponse('Failed to create connection. Please try again.', 500);
        }
    }
}
