<?php

namespace NewSolari\Investigations\Support;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;

/** What an AI mind map's nodes become when the map is applied to a case. */
final class MindMapRecord
{
    /**
     * AI node type => the model and entity type of its record, and the route that creates one (POST),
     * whose gates say who may.
     */
    private const KINDS = [
        'person' => [
            'class' => \NewSolari\People\Models\Person::class,
            'entity_type' => 'person',
            'create_route' => 'api/people',
        ],
        'place' => [
            'class' => \NewSolari\Places\Models\Place::class,
            'entity_type' => 'place',
            'create_route' => 'api/places',
        ],
        'organization' => [
            'class' => \NewSolari\Entities\Models\Entity::class,
            'entity_type' => 'entity',
            'create_route' => 'api/entities',
        ],
        'event' => [
            'class' => \NewSolari\Events\Models\Event::class,
            'entity_type' => 'event',
            'create_route' => 'api/events',
        ],
        'hypothesis' => [
            'class' => \NewSolari\Hypotheses\Models\Hypothesis::class,
            'entity_type' => 'hypothesis',
            'create_route' => 'api/hypotheses',
        ],
        'idea' => [
            'class' => \NewSolari\Hypotheses\Models\Hypothesis::class,
            'entity_type' => 'hypothesis',
            'create_route' => 'api/hypotheses',
        ],
        'motive' => [
            'class' => \NewSolari\Motives\Models\Motive::class,
            'entity_type' => 'motive',
            'create_route' => 'api/motives',
        ],
        'object' => [
            'class' => \NewSolari\InventoryObjects\Models\InventoryObject::class,
            'entity_type' => 'inventory_object',
            'create_route' => 'api/inventory-objects',
        ],
        'inventory_object' => [
            'class' => \NewSolari\InventoryObjects\Models\InventoryObject::class,
            'entity_type' => 'inventory_object',
            'create_route' => 'api/inventory-objects',
        ],
        // Default fallback types map to Note
        'concept' => [
            'class' => \NewSolari\Notes\Models\Note::class,
            'entity_type' => 'note',
            'create_route' => 'api/notes',
        ],
        'note' => [
            'class' => \NewSolari\Notes\Models\Note::class,
            'entity_type' => 'note',
            'create_route' => 'api/notes',
        ],
    ];

    /**
     * The kind of record a mind map's node of this AI type becomes for $user: its app's, when they may
     * create one there (CreateRoute: what the app's own create route asks), else a note, as for a type
     * that has no app; null when they may not create notes either. The map asked for the right to change
     * the case only, so its editor got people, events and places made in apps they had no right to
     * create in, or that are off in the partition (2026-12-24).
     *
     * @return array{class: class-string<BaseEntity>, entity_type: string, create_route: string}|null
     */
    public static function kindFor(string $aiType, IdentityUserContract $user, string $partitionId): ?array
    {
        $note = self::KINDS['note'];
        foreach ([self::KINDS[$aiType] ?? $note, $note] as $kind) {
            if (class_exists($kind['class']) && CreateRoute::isOpen($kind['create_route'], $user, $partitionId)) {
                return $kind;
            }
        }

        return null;
    }
}
