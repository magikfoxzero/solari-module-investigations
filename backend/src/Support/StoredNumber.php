<?php

namespace NewSolari\Investigations\Support;

use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;

/**
 * A number from the canvas data we store: node and drawing coordinates, sizes, canvas_state,
 * the node arrays the layout gets. An int or a float, or numeric text: the API checks these
 * fields with `numeric`, which takes "12.5", and stores what it was sent, and a decimal cast
 * reads back as text — so ArrayShape::number() (ints and floats only) would refuse stored values
 * the API accepted. Anything else is our stored data malformed: MalformedDataException
 * (DataOrigin::Internal, a logged 500), never a cast that silently turns "abc" into 0 and an
 * array into 1.
 */
final class StoredNumber
{
    /**
     * The number at $key, or null when it is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     * @param  string  $path  where $data is, for the exception ('' for the key alone)
     *
     * @throws MalformedDataException
     */
    public static function orNull(array $data, string|int $key, string $path = ''): ?float
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new MalformedDataException(DataOrigin::Internal, $path === '' ? (string) $key : $path.'.'.$key, 'a number', get_debug_type($value));
    }

    /**
     * The number at $key, or $default when it is missing or null.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws MalformedDataException
     */
    public static function of(array $data, string|int $key, float $default, string $path = ''): float
    {
        return self::orNull($data, $key, $path) ?? $default;
    }
}
