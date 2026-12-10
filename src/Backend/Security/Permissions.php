<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Security;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Read\ReadAccess;

/**
 * Server-side authorization of every backend page, fragment, block, detail and action. A hidden button or a missing
 * menu entry is no protection; request values are never a proof of rights. The actor of an action comes from the
 * authenticated user.
 *
 * @internal
 */
final class Permissions
{
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorization,
        private readonly TokenStorageInterface $tokens,
        private readonly bool $livePayloadAllowed,
    ) {
    }

    public function granted(string $role): bool
    {
        try {
            return $this->authorization->isGranted($role);
        } catch (\Throwable) {
            return false; // no security context: no access
        }
    }

    /**
     * @throws AccessDeniedException
     */
    public function require(string ...$roles): void
    {
        foreach ($roles as $role) {
            if (!$this->granted($role)) {
                throw new AccessDeniedException();
            }
        }
    }

    /**
     * Rights of a journal read: the stored payload needs the payload right in addition to the execution view right.
     */
    public function readAccess(): ReadAccess
    {
        return $this->granted(InsightRoles::PAYLOAD) && $this->granted(InsightRoles::EXECUTION_VIEW) ? ReadAccess::withPayload() : ReadAccess::withoutPayload();
    }

    /**
     * Live payloads of transport messages: the payload right and the global switch (a role never re-enables it).
     */
    public function livePayload(): bool
    {
        return $this->livePayloadAllowed && $this->granted(InsightRoles::PAYLOAD) && $this->granted(InsightRoles::VIEW);
    }

    /**
     * The trusted context of a backend action: the identifier of the authenticated user.
     *
     * @throws AccessDeniedException without an authenticated user
     */
    public function actionContext(?string $reason = null): ActionContext
    {
        $user = $this->tokens->getToken()?->getUser();
        if (null === $user || '' === $user->getUserIdentifier()) {
            throw new AccessDeniedException();
        }

        return new ActionContext(mb_substr($user->getUserIdentifier(), 0, ActionContext::MAX_LENGTH), ActionSource::Backend, $reason);
    }
}
