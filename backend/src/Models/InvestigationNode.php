<?php

namespace NewSolari\Investigations\Models;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Models\EntityTypeRegistry;
use NewSolari\Core\Entity\Traits\SoftDeleteCascade;
use NewSolari\Core\Entity\Traits\SoftDeletes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use NewSolari\Investigations\Support\EntityText;

/**
 * InvestigationNode model - represents an entity placed on the investigation canvas.
 *
 * Each node links to an entity from a mini-app (Person, Place, Event, etc.)
 * and stores its position and visual styling on the canvas.
 *
 * Security:
 * - Access controlled via parent Investigation
 * - Entity access checked separately when viewing details
 */
class InvestigationNode extends Model
{
    use SoftDeletes;
    use SoftDeleteCascade;

    /**
     * A node's delete soft-deletes its connections through their model, inside its own deletion
     * (SoftDeleteCascade), so core's DeletionLedger records them as taken by the node and the
     * node's restore() brings exactly those back (the owner's answer W4-10, CORE-RESTORE's exact
     * restore; INVEST-2, 2026-12-06; verification/coverage/investigations.md INVS-13). destroyNode()
     * soft-deleted them with a raw update after the node's delete: nothing recorded them, and a
     * restored node came back with none of its connections. A connection deleted on its own before
     * (already deleted: not in these relations) is not taken, and stays deleted.
     *
     * @var list<string>
     */
    protected static array $cascadeOnDelete = ['outgoingConnections', 'incomingConnections'];

    /**
     * The table associated with the model.
     */
    protected $table = 'investigation_nodes';

    /**
     * The primary key for the model.
     */
    protected $primaryKey = 'record_id';

    /**
     * The "type" of the primary key ID.
     */
    protected $keyType = 'string';

    /**
     * Indicates if the IDs are auto-incrementing.
     */
    public $incrementing = false;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'record_id',
        'investigation_id',
        'entity_type',
        'entity_id',
        'x',
        'y',
        'width',
        'height',
        'z_index',
        'style',
        'label_override',
        'notes',
        'tags',
        'is_pinned',
        'is_collapsed',
        'partition_id',
        'deleted',
        'deleted_by',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'record_id' => 'string',
        'investigation_id' => 'string',
        'entity_type' => 'string',
        'entity_id' => 'string',
        'x' => 'float',
        'y' => 'float',
        'width' => 'float',
        'height' => 'float',
        'z_index' => 'integer',
        'style' => 'array',
        'label_override' => 'string',
        'notes' => 'string',
        'tags' => 'array',
        'is_pinned' => 'boolean',
        'is_collapsed' => 'boolean',
        'partition_id' => 'string',
        'deleted' => 'boolean',
        'deleted_by' => 'string',
    ];

    /**
     * @var array<string, string>
     */
    protected $validations = [
        'record_id' => 'nullable|string|max:36',
        'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
        'investigation_id' => 'required|string|max:36|exists:investigations,record_id',
        'entity_type' => 'required|string|max:50',
        'entity_id' => 'required|string|max:36',
        'x' => 'required|numeric',
        'y' => 'required|numeric',
        'width' => 'nullable|numeric|min:0',
        'height' => 'nullable|numeric|min:0',
        'z_index' => 'nullable|integer|min:0',
        'style' => 'nullable|array',
        'label_override' => 'nullable|string|max:255',
        'notes' => 'nullable|string',
        'tags' => 'nullable|array',
        'is_pinned' => 'boolean',
        'is_collapsed' => 'boolean',
        'deleted' => 'boolean',
        'deleted_by' => 'nullable|string|max:36|exists:identity_users,record_id',
    ];

    /**
     * Default node dimensions by entity type.
     */
    public const DEFAULT_DIMENSIONS = [
        'person' => ['width' => 180, 'height' => 80],
        'entity' => ['width' => 200, 'height' => 80],
        'place' => ['width' => 180, 'height' => 80],
        'event' => ['width' => 200, 'height' => 100],
        'note' => ['width' => 160, 'height' => 120],
        'task' => ['width' => 180, 'height' => 80],
        'file' => ['width' => 160, 'height' => 60],
        'hypothesis' => ['width' => 200, 'height' => 100],
        'motive' => ['width' => 180, 'height' => 80],
        'blocknote' => ['width' => 180, 'height' => 80],
        'inventory_object' => ['width' => 180, 'height' => 80],
        'default' => ['width' => 180, 'height' => 80],
    ];

    /**
     * The canvas: a node's x and y lie within -POSITION_LIMIT..POSITION_LIMIT (owner's answer
     * W4-20; INVEST-2, 2026-12-06). Every route that stores a node's position refuses one outside
     * it (422: create, restore, update, the positions batch, bulk add), every layout and the mind
     * map keep to it (LayoutService::withinCanvas(); a layout or map that would not fit is a 422,
     * nothing moved), and the SPA clamps a dragged node to the same limit (CANVAS_POSITION_LIMIT
     * in frontend/store.ts; it clamped to 10000, so a node placed past that jumped back when
     * dragged). The columns (investigation_nodes.x / y, decimal(10,2)) would hold
     * +-99,999,999.99.
     */
    public const POSITION_LIMIT = 100000;

    /** The validation rule of a position on the canvas (POSITION_LIMIT). */
    public const POSITION_RULE = 'numeric|between:-'.self::POSITION_LIMIT.','.self::POSITION_LIMIT;

    /**
     * Boot the model.
     */
    protected static function boot()
    {
        parent::boot();

        // Auto-generate UUID for record_id
        static::creating(function ($model) {
            if (empty($model->record_id)) {
                $model->record_id = (string) Str::uuid();
            }
            // Set default dimensions based on entity type
            if (empty($model->width) || empty($model->height)) {
                $dims = self::DEFAULT_DIMENSIONS[$model->entity_type] ?? self::DEFAULT_DIMENSIONS['default'];
                $model->width = $model->width ?? $dims['width'];
                $model->height = $model->height ?? $dims['height'];
            }
        });

        // When deleting a node, also delete its connections
        static::deleting(function ($node) {
            // Connections are deleted via CASCADE on foreign key
        });
    }

    /**
     * Get the investigation this node belongs to.
     *
     * @return BelongsTo<Investigation, $this>
     */
    public function investigation(): BelongsTo
    {
        return $this->belongsTo(Investigation::class, 'investigation_id', 'record_id');
    }

    /**
     * Get connections where this node is the source.
     *
     * @return HasMany<InvestigationConnection, $this>
     */
    public function outgoingConnections(): HasMany
    {
        return $this->hasMany(InvestigationConnection::class, 'from_node_id', 'record_id');
    }

    /**
     * Get connections where this node is the target.
     *
     * @return HasMany<InvestigationConnection, $this>
     */
    public function incomingConnections(): HasMany
    {
        return $this->hasMany(InvestigationConnection::class, 'to_node_id', 'record_id');
    }

    /**
     * Resolve the linked entity from the mini-app.
     */
    public function resolveEntity(): ?BaseEntity
    {
        // registry class if it exists here, else the installed modules' morph map (the registry
        // is empty or stale; see EntityTypeRegistry::resolveModelClass)
        $modelClass = EntityTypeRegistry::resolveModelClass($this->entity_type);
        if (! $modelClass) {
            return null;
        }
        // resolveModelClass() returns a plain string, so find() is untyped: only an entity counts
        $entity = $modelClass::find($this->entity_id);

        return $entity instanceof BaseEntity ? $entity : null;
    }

    /**
     * Get the display label for this node.
     * Uses label_override if set, otherwise extracts from entity.
     * Matches how each mini-app displays its items in list views.
     */
    public function getDisplayLabelAttribute(): string
    {
        if (! empty($this->label_override)) {
            return $this->label_override;
        }

        $entity = $this->resolveEntity();
        if (! $entity) {
            return 'Unknown Entity';
        }

        // For people, use full_name accessor (includes prefix, first, middle, last, suffix)
        if ($this->entity_type === 'person') {
            $fullName = EntityText::filled($entity, 'full_name');
            if ($fullName !== null) {
                return $this->truncateLabel($fullName);
            }
            // Fallback to first + last name if full_name not available
            $firstName = EntityText::filled($entity, 'first_name');
            $lastName = EntityText::filled($entity, 'last_name');
            if ($firstName !== null || $lastName !== null) {
                return $this->truncateLabel(trim(($firstName ?? '') . ' ' . ($lastName ?? '')));
            }
        }

        // Try common label fields in priority order
        $labelFields = ['title', 'name', 'original_filename', 'subject', 'description'];
        foreach ($labelFields as $field) {
            $label = EntityText::filled($entity, $field);
            if ($label !== null) {
                return $this->truncateLabel($label);
            }
        }

        return $entity->record_id;
    }

    /**
     * Truncate a label to a reasonable display length.
     */
    protected function truncateLabel(string $label, int $maxLength = 50): string
    {
        $label = trim($label);
        if (mb_strlen($label) > $maxLength) {
            return mb_substr($label, 0, $maxLength - 3) . '...';
        }
        return $label;
    }

    /**
     * Get the center X position of the node.
     */
    public function getCenterXAttribute(): float
    {
        return (float) $this->x + ((float) $this->width / 2);
    }

    /**
     * Get the center Y position of the node.
     */
    public function getCenterYAttribute(): float
    {
        return (float) $this->y + ((float) $this->height / 2);
    }

    /**
     * Get the bounds of this node (for collision detection, etc.)
     *
     * @return array{left: float, top: float, right: float, bottom: float, width: float, height: float}
     */
    public function getBoundsAttribute(): array
    {
        return [
            'left' => (float) $this->x,
            'top' => (float) $this->y,
            'right' => (float) $this->x + (float) $this->width,
            'bottom' => (float) $this->y + (float) $this->height,
            'width' => (float) $this->width,
            'height' => (float) $this->height,
        ];
    }

    /**
     * Update the position of this node.
     */
    public function updatePosition(float $x, float $y, ?int $zIndex = null): bool
    {
        $this->x = $x;
        $this->y = $y;
        if ($zIndex !== null) {
            $this->z_index = $zIndex;
        }
        return $this->save();
    }

    /**
     * Update the size of this node.
     */
    public function updateSize(float $width, float $height): bool
    {
        $this->width = $width;
        $this->height = $height;
        return $this->save();
    }

    /**
     * Get the effective style (merged with entity type defaults).
     *
     * @return array<string, mixed> the entity type's colours merged with the node's own style
     */
    public function getEffectiveStyleAttribute(): array
    {
        // getEntityTypeVisuals() always has all three colours (a default set for other types).
        // style is stored as sent ('nullable|array'): its named properties override them, a
        // list's numbered entries name nothing and are left out
        $style = [];
        foreach ($this->style ?? [] as $property => $value) {
            if (is_string($property)) {
                $style[$property] = $value;
            }
        }

        return array_merge($this->getEntityTypeVisuals(), $style);
    }

    /**
     * Get visual configuration for this entity type.
     *
     * @return array{backgroundColor: string, borderColor: string, textColor: string}
     */
    protected function getEntityTypeVisuals(): array
    {
        $visuals = [
            'person' => ['backgroundColor' => '#dbeafe', 'borderColor' => '#3b82f6', 'textColor' => '#1e40af'],
            'entity' => ['backgroundColor' => '#ede9fe', 'borderColor' => '#8b5cf6', 'textColor' => '#5b21b6'],
            'place' => ['backgroundColor' => '#d1fae5', 'borderColor' => '#10b981', 'textColor' => '#065f46'],
            'event' => ['backgroundColor' => '#fee2e2', 'borderColor' => '#ef4444', 'textColor' => '#991b1b'],
            'note' => ['backgroundColor' => '#fef3c7', 'borderColor' => '#f59e0b', 'textColor' => '#92400e'],
            'task' => ['backgroundColor' => '#cffafe', 'borderColor' => '#06b6d4', 'textColor' => '#0e7490'],
            'file' => ['backgroundColor' => '#f3f4f6', 'borderColor' => '#6b7280', 'textColor' => '#374151'],
            'hypothesis' => ['backgroundColor' => '#fef9c3', 'borderColor' => '#eab308', 'textColor' => '#854d0e'],
            'motive' => ['backgroundColor' => '#ffedd5', 'borderColor' => '#f97316', 'textColor' => '#9a3412'],
            'blocknote' => ['backgroundColor' => '#e2e8f0', 'borderColor' => '#1e293b', 'textColor' => '#0f172a'],
            'inventory_object' => ['backgroundColor' => '#ecfccb', 'borderColor' => '#84cc16', 'textColor' => '#3f6212'],
        ];

        return $visuals[$this->entity_type] ?? [
            'backgroundColor' => '#f3f4f6',
            'borderColor' => '#d1d5db',
            'textColor' => '#1f2937',
        ];
    }
}
