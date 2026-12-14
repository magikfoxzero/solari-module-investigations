<?php

namespace NewSolari\Investigations\Support;

use NewSolari\Core\Entity\BaseEntity;

/**
 * An attribute of a linked record as text, for node labels, the timeline and what the AI gets.
 * The record is any of the linkable models, so its attributes are untyped here (a magic property
 * or getAttribute() is mixed): text as it is, numbers as their digits, a date as 'Y-m-d H:i:s'
 * (what interpolating a Carbon gave), an array (a JSON cast) as JSON, and null for anything else
 * — instead of interpolating whatever it was ("Array to string conversion", a 500, for a cast
 * column) or passing it where a string is required (a TypeError).
 */
final class EntityText
{
    /**
     * The attribute as text, or null when the record has none (isset(): a missing attribute is
     * null, never an exception, as the `isset($entity->x)` checks this replaces).
     */
    public static function of(BaseEntity $entity, string $attribute): ?string
    {
        if (! isset($entity->{$attribute})) {
            return null;
        }
        $value = $entity->getAttribute($attribute);

        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_array($value)) {
            $json = json_encode($value);

            return $json === false ? null : $json;
        }

        return null;
    }

    /**
     * As of(), but null for empty text too (the `! empty($entity->x)` checks).
     */
    public static function filled(BaseEntity $entity, string $attribute): ?string
    {
        $text = self::of($entity, $attribute);

        return $text === null || $text === '' || $text === '0' ? null : $text;
    }

    /**
     * A date-only column (a `date` cast: an event's start_date and end_date, a task's due_date) as
     * its day, 'Y-m-d', for what the AI gets (owner, 2026-12-12): of() gives its midnight. Anything
     * else as of().
     */
    public static function day(BaseEntity $entity, string $attribute): ?string
    {
        $value = isset($entity->{$attribute}) ? $entity->getAttribute($attribute) : null;

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : self::of($entity, $attribute);
    }
}
