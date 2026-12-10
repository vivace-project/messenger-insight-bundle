<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vivace\MessengerInsightBundle\Privacy\Normalizer;

enum NormalizerStatus: string
{
    case Open = 'open';
}

final class NormalizerNode
{
    public ?self $next = null;

    public function __construct(public string $name, private readonly string $hidden = 'h')
    {
    }

    public function hidden(): string
    {
        return $this->hidden;
    }
}

/**
 * Bounded normalization: depth, cycles, byte limit with valid JSON and recognizable truncation.
 */
final class NormalizerTest extends TestCase
{
    public function testScalarsDatesEnumsAndObjects(): void
    {
        [$value, $truncated] = Normalizer::normalize([
            'int' => 1, 'float' => 1.5, 'inf' => \INF, 'bool' => true, 'null' => null,
            'date' => new \DateTimeImmutable('2026-12-01 10:00:00.123', new \DateTimeZone('UTC')),
            'enum' => NormalizerStatus::Open,
            'closure' => static fn (): int => 1,
            'binary' => "\xff\xfe",
            'object' => new NormalizerNode('a'),
        ], 3, 65536);
        self::assertFalse($truncated);
        self::assertIsArray($value);
        self::assertSame('INF', $value['inf']);
        self::assertSame('2026-12-01T10:00:00.123+00:00', $value['date']);
        self::assertSame('open', $value['enum']);
        self::assertSame(['@type' => 'Closure'], $value['closure']);
        self::assertSame(['@type' => 'binary', 'bytes' => 2], $value['binary']);
        $object = $value['object'];
        self::assertIsArray($object);
        self::assertSame(NormalizerNode::class, $object['@class']);
        self::assertSame('h', $object['hidden'], 'non-public properties are part of an opted-in payload');
        self::assertNotNull(Normalizer::encode($value));
    }

    public function testDepthLimitAndCycles(): void
    {
        $a = new NormalizerNode('a');
        $a->next = $a;
        [$value] = Normalizer::normalize($a, 3, 65536);
        self::assertIsArray($value);
        self::assertSame(['@ref' => 'cycle', '@class' => NormalizerNode::class], $value['next']);

        [$value, $truncated] = Normalizer::normalize(['l1' => ['l2' => ['l3' => ['l4' => 1]]]], 3, 65536);
        self::assertTrue($truncated);
        self::assertIsArray($value);
        self::assertSame(['l1' => ['l2' => ['l3' => [Normalizer::TRUNCATED => 'depth', '@type' => 'array', 'count' => 1]]]], $value);
    }

    public function testByteLimitKeepsValidJsonAndMarksTheCut(): void
    {
        $data = ['items' => array_fill(0, 500, str_repeat('x', 100)), 'name' => 'n'];
        [$value, $truncated] = Normalizer::normalize($data, 3, 4096);
        self::assertTrue($truncated);
        $json = Normalizer::encode($value);
        self::assertNotNull($json);
        self::assertLessThanOrEqual(4096, \strlen($json));
        self::assertNotNull(json_decode($json, true), 'valid JSON, never cut bytes');
        self::assertStringContainsString(Normalizer::TRUNCATED, $json);
    }

    public function testCutBytesKeepsUtf8Valid(): void
    {
        $cut = Normalizer::cutBytes(str_repeat('ä', 10), 5);
        self::assertTrue(mb_check_encoding($cut, 'UTF-8'));
        self::assertLessThanOrEqual(5, \strlen($cut));
    }
}
