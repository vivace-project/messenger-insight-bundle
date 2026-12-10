<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Read;

/**
 * Keyset cursor of the execution list [tech-decisions/TD-090]: position (finished_at with milliseconds, id), direction,
 * the filter hash and the sort order, protected by an HMAC with a key derived from the application secret. Integrity
 * is no authorization: every list request is authorized on its own. A cursor of another filter, another sort order,
 * a manipulated or a malformed cursor is rejected (InvalidCursor).
 *
 * @internal
 */
final readonly class KeysetCursor
{
    public const string SORT = 'finished_at_desc_id_desc';
    public const string AFTER = 'after';
    public const string BEFORE = 'before';
    private const int MAX_LENGTH = 512;

    private string $key;

    public function __construct(string $secret)
    {
        // a key of its own for this purpose, derived from the application secret
        $this->key = hash_hmac('sha256', 'vivace_messenger_insight.keyset_cursor', $secret, true);
    }

    public function encode(string $finishedAt, int $id, string $direction, string $filterHash, string $sort = self::SORT): string
    {
        $payload = self::base64(json_encode(['f' => $finishedAt, 'i' => $id, 'd' => $direction, 'h' => $filterHash, 's' => $sort], \JSON_THROW_ON_ERROR));

        return $payload.'.'.self::base64(hash_hmac('sha256', $payload, $this->key, true));
    }

    /**
     * @return array{finishedAt: string, id: int, direction: string}
     *
     * @throws InvalidCursor
     */
    public function decode(string $cursor, string $filterHash, string $sort = self::SORT): array
    {
        if (\strlen($cursor) > self::MAX_LENGTH || 1 !== preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/D', $cursor, $m)) {
            throw new InvalidCursor('Malformed cursor.');
        }
        $mac = self::unbase64($m[2]);
        if (null === $mac || !hash_equals(hash_hmac('sha256', $m[1], $this->key, true), $mac)) {
            throw new InvalidCursor('Cursor integrity check failed.');
        }
        $json = self::unbase64($m[1]);
        try {
            $data = null === $json ? null : json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!\is_array($data) || !\is_string($data['f'] ?? null) || !\is_int($data['i'] ?? null) || !\in_array($data['d'] ?? null, [self::AFTER, self::BEFORE], true)) {
            throw new InvalidCursor('Malformed cursor.');
        }
        if (($data['s'] ?? null) !== $sort || ($data['h'] ?? null) !== $filterHash) {
            throw new InvalidCursor('Cursor of another filter or sort order.');
        }
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/D', $data['f']) || $data['i'] < 1) {
            throw new InvalidCursor('Malformed cursor.');
        }

        return ['finishedAt' => $data['f'], 'id' => $data['i'], 'direction' => $data['d']];
    }

    private static function base64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Strict and canonical: one encoding per value (unused trailing bits must be zero), so that a cursor has exactly
     * one valid form.
     */
    private static function unbase64(string $text): ?string
    {
        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return false === $raw || self::base64($raw) !== $text ? null : $raw;
    }
}
