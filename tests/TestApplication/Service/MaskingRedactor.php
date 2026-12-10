<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\TestApplication\Service;

use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Tests\TestApplication\Message\CaptureMessage;

/**
 * Test redactor: masks "SECRET-..." tokens in strings, the property/key "secret" and throws for the message id
 * "redactor-fails" (the affected data must be omitted, never stored unfiltered).
 */
final class MaskingRedactor implements DataRedactorInterface
{
    public int $calls = 0;

    public function redact(mixed $data, CaptureContext $context): mixed
    {
        ++$this->calls;
        if ($data instanceof CaptureMessage) {
            if ('redactor-fails' === $data->id) {
                throw new \RuntimeException('redactor failure SECRET-redactor');
            }

            return ['id' => $data->id, 'secret' => '***', 'data' => $this->mask($data->data)];
        }

        return $this->mask($data);
    }

    private function mask(mixed $data): mixed
    {
        if (\is_string($data)) {
            if (str_contains($data, 'REDACTOR-FAIL')) {
                throw new \RuntimeException('redactor failure on a string');
            }

            return preg_replace('/SECRET-[A-Za-z0-9]+/', '***', $data);
        }
        if (\is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                $result[$key] = 'secret' === $key ? '***' : $this->mask($value);
            }

            return $result;
        }

        return $data;
    }
}
