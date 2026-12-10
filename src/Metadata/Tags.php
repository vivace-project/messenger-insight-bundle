<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Metadata;

/**
 * Tag rules: lowercase letters, digits, dot, hyphen, underscore, colon as hierarchy separator; case
 * sensitive; at most $length characters per tag and $max tags per execution; deterministic deduplication (first
 * occurrence wins). tag_path holds all hierarchical prefixes in delimiter form, e.g. "|schedule|schedule:default|".
 *
 * @internal
 */
final class Tags
{
    private const string PATTERN = '/^[a-z0-9._-]+(?::[a-z0-9._-]+)*$/';

    public static function isValid(string $tag, int $length): bool
    {
        return '' !== $tag && \strlen($tag) <= $length && 1 === preg_match(self::PATTERN, $tag);
    }

    /** Roots of the reserved technical tag ranges; each with its whole subtree. */
    private const array RESERVED = ['mail', 'schedule', 'manual', 'retry:manual'];

    /**
     * Reserved technical tag: a reserved root or any tag below it (otherwise "manual:x" would match a search for
     * "manual" through the tag path). Only the responsible Insight integration produces such tags
     * [tech-decisions/TD-110].
     */
    public static function isReserved(string $tag): bool
    {
        foreach (self::RESERVED as $root) {
            if ($tag === $root || str_starts_with($tag, $root.':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param iterable<mixed> $tags
     *
     * @return array{0: list<string>, 1: int} [valid deduplicated tags within the limit, number of rejected/dropped tags]
     */
    public static function normalize(iterable $tags, int $max, int $length): array
    {
        $result = [];
        $rejected = 0;
        foreach ($tags as $tag) {
            if (!\is_string($tag) || !self::isValid($tag, $length)) {
                ++$rejected;
                continue;
            }
            if (\in_array($tag, $result, true)) {
                continue;
            }
            if (\count($result) >= $max) {
                ++$rejected;
                continue;
            }
            $result[] = $tag;
        }

        return [$result, $rejected];
    }

    /**
     * @param list<string> $tags
     */
    public static function path(array $tags): string
    {
        $prefixes = [];
        foreach ($tags as $tag) {
            $parts = explode(':', $tag);
            for ($i = 1, $n = \count($parts); $i <= $n; ++$i) {
                $prefixes[implode(':', \array_slice($parts, 0, $i))] = true;
            }
        }

        return [] === $prefixes ? '' : '|'.implode('|', array_keys($prefixes)).'|';
    }
}
