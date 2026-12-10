<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Security;

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Vivace\AdminBundle\Admin\AdminInterface;
use Vivace\AdminBundle\Security\Handler\SecurityHandlerInterface;

/**
 * The security handler of the two admins, independent of the application's global vivace_admin.security.handler (a
 * no-op handler would leave the journal unprotected). It checks like the native role handler of the Vivace admin, an
 * attribute such as LIST as a role of the admin or the role ALL of the admin, but with the role names of the bundle
 * (ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_* and ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_*), which do not follow the admin
 * codes. The collective role grants every action.
 *
 * @internal
 */
final class InsightSecurityHandler implements SecurityHandlerInterface
{
    private const array BASE_ROLES = [
        InsightRoles::EXECUTION_ADMIN_CODE => 'ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_%s',
        InsightRoles::AUDIT_ADMIN_CODE => 'ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_%s',
    ];

    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    /**
     * @param AdminInterface<object>                     $admin
     * @param string|Expression|array<string|Expression> $attributes
     */
    public function isGranted(AdminInterface $admin, $attributes, ?object $object = null): bool
    {
        $baseRole = $this->getBaseRole($admin);
        $roles = [];
        $all = false;
        foreach (\is_array($attributes) ? $attributes : [$attributes] as $attribute) {
            if (\is_string($attribute) && !str_starts_with($attribute, 'ROLE_')) {
                $attribute = \sprintf($baseRole, $attribute);
                $all = true;
            }
            $roles[] = $attribute;
        }
        if ($all) {
            $roles[] = \sprintf($baseRole, 'ALL');
        }

        try {
            if ($this->authorizationChecker->isGranted(InsightRoles::ADMIN)) {
                return true;
            }
            foreach (array_unique($roles, \SORT_REGULAR) as $role) {
                if ($this->authorizationChecker->isGranted($role, $object)) {
                    return true;
                }
            }
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        }

        return false;
    }

    /**
     * @param AdminInterface<object> $admin
     */
    public function getBaseRole(AdminInterface $admin): string
    {
        return self::BASE_ROLES[$admin->getCode()] ?? \sprintf('ROLE_%s_%%s', str_replace('.', '_', strtoupper($admin->getCode())));
    }

    /**
     * @param AdminInterface<object> $admin
     *
     * @return array<string, string[]>
     */
    public function buildSecurityInformation(AdminInterface $admin): array
    {
        return [];
    }

    /**
     * @param AdminInterface<object> $admin
     */
    public function createObjectSecurity(AdminInterface $admin, object $object): void
    {
    }

    /**
     * @param AdminInterface<object> $admin
     */
    public function deleteObjectSecurity(AdminInterface $admin, object $object): void
    {
    }
}
