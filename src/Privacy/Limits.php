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
 * Capture limits from the configuration (configuration "limits"). Defaults are the decided values; the
 * configuration may only lower them.
 *
 * @internal
 */
final readonly class Limits
{
    public function __construct(
        public int $labelLength = 500,
        public int $maxTags = 10,
        public int $tagLength = 64,
        public int $payloadBytes = 65536,
        public int $handlerResultBytes = 16384,
        public int $handlerDetailsBytes = 131072,
        public int $errorMessageBytes = 8192,
        public int $stacktraceFrames = 20,
        public int $normalizationDepth = 3,
        public int $errorDetailsBytes = 32768,
    ) {
    }

    /**
     * @param array<string, int> $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(
            $config['label_length'] ?? 500,
            $config['max_tags'] ?? 10,
            $config['tag_length'] ?? 64,
            $config['payload_bytes'] ?? 65536,
            $config['handler_result_bytes'] ?? 16384,
            $config['handler_details_bytes'] ?? 131072,
            $config['error_message_bytes'] ?? 8192,
            $config['stacktrace_frames'] ?? 20,
            $config['normalization_depth'] ?? 3,
            $config['error_details_bytes'] ?? 32768,
        );
    }
}
