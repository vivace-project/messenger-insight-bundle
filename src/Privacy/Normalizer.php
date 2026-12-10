<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Privacy;

/**
 * Budgeted structural normalization into JSON-compatible data:
 *  - byte, element and depth budgets are applied during the traversal: every value is admitted with the exact size
 *    of its JSON encoding (same flags as the final encoding), the traversal of a container stops as soon as the next
 *    entry no longer fits; the cost of the truncation marker is reserved before entries are added;
 *  - large strings are cut on the raw bytes before they are encoded (at most the remaining budget is inspected and
 *    encoded), never on the encoded form; valid UTF-8 only, otherwise a binary hint;
 *  - large arrays are iterated lazily without copies; objects: JsonSerializable result, dates (RFC 3339 with ms),
 *    enums, otherwise "@class" plus initialized declared properties (and dynamic ones of stdClass /
 *    AllowDynamicProperties classes, iterated lazily); Closures, Generators and resources as type hint only;
 *  - cycles: objects on the current path become {"@ref":"cycle"}; recursive arrays (references) end at the depth limit;
 *  - truncation marks: "@truncated": true in a cut map/object, {"@truncated": true} as last element of a cut list,
 *    "..." at the end of a cut string, {"@truncated": "depth", ...} at the depth limit;
 *  - the final encoding is checked against the limit; when not even a minimal value or marker fits, the data is
 *    omitted ([null, true]).
 * Not bounded by Insight: application code that is called on the way (JsonSerializable::jsonSerialize(), the
 * redactor and resolvers before the normalization) can allocate and run without Insight's limits; only its result is
 * traversed within the budgets.
 *
 * @internal
 */
final class Normalizer
{
    public const string TRUNCATED = '@truncated';
    /** The encoding DBAL's JsonType stores (escaped unicode and slashes): every limit holds for the stored bytes. */
    private const int JSON_FLAGS = \JSON_PRESERVE_ZERO_FRACTION;
    private const string ELLIPSIS = '...';
    private const int LIST_MARKER = 20; // ,{"@truncated":true}
    private const int MAP_MARKER = 18; // ,"@truncated":true
    private const int DOCUMENT_RESERVE = 28; // {"value":} + ,"@truncated":true

    private bool $truncated = false;
    private int $elements;
    /** @var \SplObjectStorage<object, null> */
    private readonly \SplObjectStorage $path;
    /** @var array<class-string, array{0: list<\ReflectionProperty>, 1: bool}> */
    private static array $classes = [];

    private function __construct(
        private readonly int $maxDepth,
        int $maxBytes,
    ) {
        $this->elements = intdiv(max(0, $maxBytes), 2) + 16; // every admitted element costs at least two bytes
        $this->path = new \SplObjectStorage();
    }

    /**
     * @return array{0: mixed, 1: bool} [normalized value, truncated]; [null, true]: omitted, nothing fits the limit
     */
    public static function normalize(mixed $value, int $maxDepth, int $maxBytes): array
    {
        $normalizer = new self($maxDepth, $maxBytes);
        [$result, $cost] = $normalizer->value($value, 0, $maxBytes);
        if ($cost < 0) {
            return [null, true];
        }
        $encoded = self::encode($result);
        if (null === $encoded || \strlen($encoded) > $maxBytes) {
            return [null, true]; // defensive: the admitted costs are exact, this only guards a broken assumption
        }

        return [$result, $normalizer->truncated];
    }

    /**
     * Normalization as a JSON document of at most $maxBytes including the root marker (payload, error details): maps
     * get "@truncated": true at the root when anything was cut, scalars are wrapped as {"value": ...}, lists stay lists
     * (marked inside). Null when nothing fits or the value itself is null.
     *
     * @return array{0: array<mixed>|null, 1: bool}
     */
    public static function normalizeDocument(mixed $value, int $maxDepth, int $maxBytes): array
    {
        [$result, $truncated] = self::normalize($value, $maxDepth, $maxBytes - self::DOCUMENT_RESERVE);
        if (null === $result) {
            return [null, $truncated];
        }
        if (!\is_array($result)) {
            $result = ['value' => $result];
        }
        if ($truncated && !array_is_list($result)) {
            $result[self::TRUNCATED] = true;
        }
        $encoded = self::encode($result);

        return null === $encoded || \strlen($encoded) > $maxBytes ? [null, true] : [$result, $truncated];
    }

    public static function encode(mixed $value): ?string
    {
        try {
            return json_encode($value, self::JSON_FLAGS | \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Cuts a UTF-8 string to at most $bytes bytes without breaking a character.
     */
    public static function cutBytes(string $value, int $bytes): string
    {
        if (\strlen($value) <= $bytes) {
            return $value;
        }

        return mb_strcut($value, 0, max(0, $bytes), 'UTF-8');
    }

    /**
     * @return array{0: mixed, 1: int} [value, exact encoded cost]; cost -1: nothing fits $available
     */
    private function value(mixed $value, int $depth, int $available): array
    {
        if (null === $value || \is_bool($value) || \is_int($value) || \is_float($value)) {
            if (\is_float($value) && !is_finite($value)) {
                $value = (string) $value;
            }

            return $this->scalar($value, $available);
        }
        if (\is_string($value)) {
            return $this->string($value, $available);
        }
        if (\is_array($value)) {
            if ($depth >= $this->maxDepth) {
                return $this->marker([self::TRUNCATED => 'depth', '@type' => 'array', 'count' => \count($value)], $available);
            }

            return $this->container($value, array_is_list($value), [], $depth, $available);
        }
        if (\is_object($value)) {
            return $this->object($value, $depth, $available);
        }

        return $this->scalar(['@type' => get_debug_type($value)], $available); // resources: type hint only
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private function scalar(mixed $value, int $available): array
    {
        $cost = \strlen(self::encode($value) ?? 'null');
        if ($cost > $available) {
            $this->truncated = true;

            return [null, -1];
        }

        return [$value, $cost];
    }

    /**
     * @param array<mixed> $marker
     *
     * @return array{0: mixed, 1: int}
     */
    private function marker(array $marker, int $available): array
    {
        $this->truncated = true;
        $cost = \strlen(self::encode($marker) ?? '');

        return $cost <= $available ? [$marker, $cost] : [null, -1];
    }

    /**
     * Raw bytes are cut to the budget before validation and encoding: at most $available (+ one character) bytes of a
     * large string are inspected.
     *
     * @return array{0: mixed, 1: int}
     */
    private function string(string $value, int $available): array
    {
        $length = \strlen($value);
        $head = $length > $available ? mb_strcut($value, 0, max(0, $available), 'UTF-8') : $value;
        if (!mb_check_encoding($head, 'UTF-8')) {
            return $this->scalar(['@type' => 'binary', 'bytes' => $length], $available);
        }
        if ($length <= $available) {
            $cost = \strlen(self::encode($value) ?? '');
            if ($cost <= $available) {
                return [$value, $cost];
            }
        }
        $this->truncated = true;
        $keep = \strlen($head) - \strlen(self::ELLIPSIS) - 2;
        for ($round = 0; $round < 12 && $keep > 0; ++$round) {
            $cut = mb_strcut($head, 0, $keep, 'UTF-8').self::ELLIPSIS;
            $cost = \strlen(self::encode($cut) ?? '');
            if ($cost <= $available) {
                return [$cut, $cost];
            }
            $keep = min($keep - 1, intdiv($keep * $available, $cost) - 1); // escape expansion: shrink proportionally
        }
        $cost = \strlen(self::encode(self::ELLIPSIS) ?? '');

        return $cost <= $available ? [self::ELLIPSIS, $cost] : [null, -1];
    }

    /**
     * Lists and maps (also object properties): entries are admitted while they fit, the marker cost is reserved.
     *
     * @param iterable<int|string, mixed> $entries
     * @param array<string, mixed>        $head    entries placed first and always kept (e.g. "@class")
     *
     * @return array{0: mixed, 1: int}
     */
    private function container(iterable $entries, bool $isList, array $head, int $depth, int $available): array
    {
        $reserve = $isList ? self::LIST_MARKER : self::MAP_MARKER;
        $result = [];
        $used = 2;
        foreach ($head as $key => $item) {
            $cost = \strlen(self::encode($key) ?? '""') + 1 + \strlen(self::encode($item) ?? 'null') + ([] === $result ? 0 : 1);
            $result[$key] = $item;
            $used += $cost;
        }
        if ($used + $reserve > $available) {
            return $this->marker([] === $head ? [self::TRUNCATED => true] : [self::TRUNCATED => true] + $head, $available);
        }
        $cut = false;
        foreach ($entries as $key => $item) {
            if (--$this->elements < 0) {
                $cut = true;
                break;
            }
            $separator = [] === $result ? 0 : 1;
            if (!$isList && \strlen((string) $key) + 3 > $available - $used - $reserve - $separator) {
                $cut = true; // the key alone cannot fit: never encoded, never shortened (no key collisions)
                break;
            }
            if (!$isList && \is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                $key = mb_scrub($key, 'UTF-8'); // the journal's JSON columns only accept valid UTF-8
            }
            if (!$isList && \array_key_exists($key, $result)) {
                $cut = true; // never overwrite an entry (scrubbed key or a reserved "@" key): left out, marked
                continue;
            }
            $keyCost = $isList ? 0 : \strlen(self::encode((string) $key) ?? '""') + 1;
            $room = $available - $used - $reserve - $separator - $keyCost;
            if ($room < 1) {
                $cut = true;
                break;
            }
            [$normalized, $cost] = $this->value($item, $depth + 1, $room);
            if ($cost < 0) {
                $cut = true;
                break;
            }
            if ($isList) {
                $result[] = $normalized;
            } else {
                $result[$key] = $normalized;
            }
            $used += $separator + $keyCost + $cost;
        }
        if ($cut) {
            $this->truncated = true;
            if ($isList) {
                $used += ([] === $result ? 0 : 1) + self::LIST_MARKER - 1;
                $result[] = [self::TRUNCATED => true];
            } else {
                $used += ([] === $result ? 0 : 1) + self::MAP_MARKER - 1;
                $result[self::TRUNCATED] = true;
            }
        }

        return [$result, $used];
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private function object(object $value, int $depth, int $available): array
    {
        if ($value instanceof \DateTimeInterface) {
            return $this->scalar($value->format(\DATE_RFC3339_EXTENDED), $available);
        }
        if ($value instanceof \BackedEnum) {
            return $this->value($value->value, $depth, $available);
        }
        if ($value instanceof \UnitEnum) {
            return $this->scalar($value->name, $available);
        }
        if ($value instanceof \Closure || $value instanceof \Generator) {
            return $this->scalar(['@type' => get_debug_type($value)], $available);
        }
        if ($this->path->offsetExists($value)) {
            return $this->scalar(['@ref' => 'cycle', '@class' => $value::class], $available);
        }
        if ($depth >= $this->maxDepth) {
            return $this->marker([self::TRUNCATED => 'depth', '@class' => $value::class], $available);
        }
        if (self::isUninitializedLazy($value)) {
            // never initialize a lazy object (e.g. a Doctrine entity proxy): that would load it on the business
            // connection inside the handler context
            return $this->scalar(['@class' => $value::class, '@lazy' => 'uninitialized'], $available);
        }
        $this->path->offsetSet($value, null);
        try {
            if ($value instanceof \JsonSerializable) {
                return $this->value($value->jsonSerialize(), $depth, $available); // application code, see class doc
            }

            return $this->container($this->properties($value), false, ['@class' => $value::class], $depth, $available);
        } catch (\Throwable) {
            return $this->scalar(['@class' => $value::class, '@type' => 'unnormalizable'], $available);
        } finally {
            $this->path->offsetUnset($value);
        }
    }

    /**
     * Uninitialized lazy object without triggering its initialization: PHP 8.4 native lazy ghosts and proxies,
     * Doctrine persistence proxies and Symfony VarExporter lazy objects.
     */
    private static function isUninitializedLazy(object $value): bool
    {
        if ((new \ReflectionClass($value))->isUninitializedLazyObject($value)) {
            return true;
        }
        if ($value instanceof \Doctrine\Persistence\Proxy) {
            return !$value->__isInitialized();
        }

        return $value instanceof \Symfony\Component\VarExporter\LazyObjectInterface && !$value->isLazyObjectInitialized();
    }

    /**
     * Initialized declared instance properties (reflection cached per class), then dynamic properties of stdClass and
     * AllowDynamicProperties classes; lazily, so the traversal can stop at the budget.
     *
     * @return \Generator<string, mixed>
     */
    private function properties(object $value): \Generator
    {
        $class = $value::class;
        if (!isset(self::$classes[$class])) {
            $reflection = new \ReflectionClass($class);
            $declared = array_values(array_filter($reflection->getProperties(), static fn (\ReflectionProperty $p): bool => !$p->isStatic()));
            $dynamic = $value instanceof \stdClass || [] !== $reflection->getAttributes(\AllowDynamicProperties::class);
            self::$classes[$class] = [$declared, $dynamic];
        }
        [$declared, $dynamic] = self::$classes[$class];
        $names = [];
        foreach ($declared as $property) {
            $names[$property->getName()] = true;
            if ($property->isInitialized($value)) {
                yield $property->getName() => $property->getValue($value);
            }
        }
        if ($dynamic) {
            // accessible (public) properties; for stdClass without declared properties PHP shares the property table
            // (copy on write) instead of copying it; declared ones were handled above
            foreach (get_object_vars($value) as $name => $item) {
                if (!isset($names[$name])) {
                    yield $name => $item;
                }
            }
        }
    }
}
