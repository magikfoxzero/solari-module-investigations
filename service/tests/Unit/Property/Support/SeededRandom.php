<?php

namespace Tests\Unit\Property\Support;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeded randomness for the investigations service's property tests. Eris is not a dependency of
 * this service (core's PropertyTestCase needs it), so the properties draw their inputs from this
 * generator, with the switches of core's PropertyTestCase (verification/README.md, "Property-based
 * tests"; as push-notifications' tests/Property/Support/SeededRandom.php):
 *
 *  - PBT_SEED=<n> / ERIS_SEED=<n> another fixed seed, PBT_SEED=random a fresh one (default 20261129);
 *  - PBT_ITERATIONS=N deep mode: a property of the standard 100 iterations runs N times, any other
 *    in proportion, never fewer than in normal mode.
 *
 * No shrinking: a failure names the seed, the iteration and the input it was given; inputs grow
 * with the iteration number, so the first failure is usually a small one.
 */
final class SeededRandom
{
    public const DEFAULT_SEED = 20261129;

    public const STANDARD_ITERATIONS = 100;

    private Randomizer $randomizer;

    public function __construct(public readonly int $seed)
    {
        $this->randomizer = new Randomizer(new Mt19937($seed));
    }

    /** The seed the environment asks for (PBT_SEED / ERIS_SEED, "random"), else DEFAULT_SEED; $salt separates properties. */
    public static function fromEnvironment(int $salt = 0): self
    {
        $raw = getenv('ERIS_SEED') ?: getenv('PBT_SEED') ?: (string) self::DEFAULT_SEED;
        $seed = $raw === 'random' ? random_int(1, PHP_INT_MAX >> 1) : abs((int) $raw);

        return new self(($seed + $salt) & 0x7FFFFFFF);
    }

    /** The iteration count of a property whose normal-mode count is $normal (scaled in deep mode). */
    public static function iterations(int $normal): int
    {
        $deep = (int) (getenv('PBT_ITERATIONS') ?: 0);
        if ($deep <= 0) {
            return $normal;
        }

        return max($normal, (int) ceil($normal * $deep / self::STANDARD_ITERATIONS));
    }

    /** Whether the run is in deep mode (PBT_ITERATIONS set). */
    public static function deep(): bool
    {
        return (int) (getenv('PBT_ITERATIONS') ?: 0) > 0;
    }

    public function int(int $min, int $max): int
    {
        return $this->randomizer->getInt($min, $max);
    }

    /** A float in [$min, $max], sometimes exactly an end or a whole number. */
    public function float(float $min, float $max): float
    {
        $pick = $this->int(0, 9);
        if ($pick === 2 && ceil($min) <= floor($max)) {
            return (float) $this->int((int) ceil($min), (int) floor($max));
        }

        return match ($pick) {
            0 => $min,
            1 => $max,
            default => $min + ($max - $min) * $this->randomizer->getFloat(0.0, 1.0),
        };
    }

    /** True with the given chance (percent). */
    public function chance(int $percent): bool
    {
        return $this->randomizer->getInt(1, 100) <= $percent;
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        return $items[$this->randomizer->getInt(0, count($items) - 1)];
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    public function shuffle(array $items): array
    {
        return $this->randomizer->shuffleArray($items);
    }

    /** A version-4-shaped UUID drawn from this generator (reproducible, unlike Str::uuid()). */
    public function uuid(): string
    {
        $hex = bin2hex($this->randomizer->getBytes(16));

        return sprintf('%s-%s-4%s-%s%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 13, 3),
            dechex(8 + $this->int(0, 3)), substr($hex, 17, 3), substr($hex, 20, 12));
    }

    /** A value as exact, readable text for assertion messages. */
    public static function show(mixed $value): string
    {
        if (is_float($value)) {
            return is_nan($value) ? 'NAN' : (is_infinite($value) ? ($value > 0 ? 'INF' : '-INF') : var_export($value, true));
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = var_export($k, true).' => '.self::show($v);
            }

            return '['.implode(', ', $parts).']';
        }
        if (is_string($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return var_export($value, true);
    }
}
