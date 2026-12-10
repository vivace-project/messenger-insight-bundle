<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Audit;

/**
 * Context of a protected administrative action, mandatory for every mutating call. It must come
 * from a trusted application context: the HTTP actor from the authenticated user on the server side, the CLI a system
 * identifier or an explicit --actor, a direct PHP call trusted application code. Insight records it in the audit; it
 * authorizes nothing - the application (controller, command or calling code) authorizes before calling.
 */
final readonly class ActionContext
{
    public const int MAX_LENGTH = 255;

    public function __construct(
        public string $actorIdentifier,
        public ActionSource $source,
        public ?string $reason = null,
    ) {
        if ('' === trim($actorIdentifier) || mb_strlen($actorIdentifier) > self::MAX_LENGTH || 1 === preg_match('/[\x00-\x1F\x7F]/', $actorIdentifier)) {
            throw new \InvalidArgumentException(\sprintf('The actor identifier must be 1 to %d printable characters.', self::MAX_LENGTH));
        }
        if (null !== $reason && (mb_strlen($reason) > self::MAX_LENGTH || !mb_check_encoding($reason, 'UTF-8'))) {
            throw new \InvalidArgumentException(\sprintf('The reason must be valid UTF-8 with at most %d characters.', self::MAX_LENGTH));
        }
    }
}
