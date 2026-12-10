<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Transport;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * An application transport that Insight cannot classify (no native class): it records the sent envelopes in
 * this process; a test can make a send block, fail or run a hook (e.g. a concurrent lock owner during the send).
 */
final class RecordingTransport implements TransportInterface
{
    /** @var array<string, list<Envelope>> */
    public static array $sent = [];
    /** @var array<string, float> seconds a send blocks */
    public static array $delay = [];
    /** @var array<string, bool> */
    public static array $fail = [];
    /** @var array<string, \Closure(Envelope): void> */
    public static array $hook = [];

    private int $gets = 0;

    /**
     * @param int $failGet the first n receive calls fail (TransportException), e.g. to start a native cooldown
     * @param int $deliver after the failures, this many receive calls deliver one ActionMessage each
     */
    public function __construct(
        private readonly string $name,
        private readonly int $failGet = 0,
        private int $deliver = 0,
    ) {
    }

    /**
     * @return list<Envelope>
     */
    public static function sentTo(string $name): array
    {
        return self::$sent[$name] ?? [];
    }

    public static function reset(): void
    {
        self::$sent = self::$delay = self::$fail = self::$hook = [];
    }

    public function get(): iterable
    {
        if (++$this->gets <= $this->failGet) {
            throw new TransportException('recording transport '.$this->name.' cannot be read');
        }
        if ($this->deliver > 0) {
            --$this->deliver;

            return [new Envelope(new \Vivace\MessengerInsightBundle\Tests\TestApplication\Message\ActionMessage($this->name.'-'.$this->gets))];
        }

        return [];
    }

    public function ack(Envelope $envelope): void
    {
    }

    public function reject(Envelope $envelope): void
    {
    }

    public function send(Envelope $envelope): Envelope
    {
        if (isset(self::$hook[$this->name])) {
            (self::$hook[$this->name])($envelope);
        }
        if (isset(self::$delay[$this->name])) {
            usleep((int) (self::$delay[$this->name] * 1_000_000));
        }
        if (self::$fail[$this->name] ?? false) {
            throw new TransportException('recording transport '.$this->name.' refuses the send');
        }
        self::$sent[$this->name][] = $envelope;

        return $envelope;
    }
}
