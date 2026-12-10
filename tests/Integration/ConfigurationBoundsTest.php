<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * Defensive configuration bounds and capture limits (only lowerable): every bound is accepted
 * exactly at the limit and rejected immediately outside, early at container build with a traceable message; no silent
 * saturation.
 */
final class ConfigurationBoundsTest extends InsightTestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, int, int}>
     */
    public static function bounds(): iterable
    {
        // [path as nested config with %s for the value, minimum, maximum]
        yield 'report total size' => [['tracking' => ['report_max_bytes' => '%s']], 16_384, 262_144];
        yield 'connect timeout' => [['journal' => ['timeouts' => ['connect' => '%s']]], 1, 10];
        yield 'read timeout' => [['journal' => ['timeouts' => ['read' => '%s']]], 1, 30];
        yield 'lock wait' => [['journal' => ['timeouts' => ['lock_wait' => '%s']]], 1, 10];
        yield 'breaker failure threshold' => [['journal' => ['circuit_breaker' => ['failure_threshold' => '%s']]], 1, 10];
        yield 'breaker cooldown' => [['journal' => ['circuit_breaker' => ['cooldown' => '%s']]], 1, 300];
        yield 'journal retries' => [['journal' => ['retry' => ['max_retries' => '%s']]], 0, 1];
        yield 'error message limit' => [['limits' => ['error_message_bytes' => '%s']], 1, 8_192];
        yield 'error details limit' => [['limits' => ['error_details_bytes' => '%s']], 1, 32_768];
        yield 'stack trace frames' => [['limits' => ['stacktrace_frames' => '%s']], 1, 20];
        yield 'handler result limit' => [['limits' => ['handler_result_bytes' => '%s']], 1, 16_384];
        yield 'handler details limit' => [['limits' => ['handler_details_bytes' => '%s']], 1, 131_072];
        yield 'payload limit' => [['limits' => ['payload_bytes' => '%s']], 1, 65_536];
    }

    /**
     * @param array<string, mixed> $path
     */
    #[DataProvider('bounds')]
    public function testBoundsAreAcceptedAtTheLimitAndRejectedOutside(array $path, int $min, int $max): void
    {
        foreach ([$min, $max] as $valid) {
            $this->bootApp(['insight' => self::with($path, $valid), 'no_schema' => true]);
            self::assertTrue($this->container()->has('vivace_messenger_insight.journal.recorder'), 'accepted: '.$valid);
        }
        foreach ([$min - 1, $max + 1] as $invalid) {
            try {
                $this->bootApp(['insight' => self::with($path, $invalid), 'no_schema' => true]);
                self::fail('rejected: '.$invalid);
            } catch (InvalidConfigurationException $e) {
                self::assertMatchesRegularExpression('/Should be (greater|less) than or equal to/', $e->getMessage(), 'traceable message');
            }
        }
    }

    public function testDefaultsMatchTd111AndTd108(): void
    {
        $this->bootApp(['no_schema' => true]);
        $breaker = $this->service('vivace_messenger_insight.journal.circuit_breaker');
        \assert($breaker instanceof CircuitBreaker);
        $limits = $this->service('vivace_messenger_insight.limits');
        \assert($limits instanceof Limits);
        self::assertSame([8_192, 32_768, 20, 16_384, 131_072, 65_536], [$limits->errorMessageBytes, $limits->errorDetailsBytes, $limits->stacktraceFrames, $limits->handlerResultBytes, $limits->handlerDetailsBytes, $limits->payloadBytes]);
    }

    /**
     * @param array<string, mixed> $path
     *
     * @return array<string, mixed>
     */
    private static function with(array $path, int $value): array
    {
        $result = [];
        foreach ($path as $key => $item) {
            $nested = [];
            if (\is_array($item)) {
                foreach ($item as $k => $v) {
                    $nested[(string) $k] = $v;
                }
            }
            $result[$key] = \is_array($item) ? self::with($nested, $value) : $value;
        }

        return $result;
    }
}
