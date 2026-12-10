<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Security;

/**
 * The roles of the backend. The roles of the admins vivace_messenger_insight.admin.execution and
 * vivace_messenger_insight.admin.audit follow the native role naming of the Vivace admin with the prefixes
 * ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_ and ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_; the collective role ROLE_MESSENGER_INSIGHT_ADMIN
 * contains every role including the payload and the audit roles. Roles never re-enable a function that is disabled by
 * configuration or by a missing safe capability.
 */
final class InsightRoles
{
    public const string VIEW = 'ROLE_MESSENGER_INSIGHT_VIEW';
    public const string EXECUTION_LIST = 'ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_LIST';
    public const string EXECUTION_VIEW = 'ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_VIEW';
    public const string EXECUTION_DELETE = 'ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_DELETE';
    public const string EXECUTION_EXPORT = 'ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_EXPORT';
    public const string PAYLOAD = 'ROLE_MESSENGER_INSIGHT_PAYLOAD';
    public const string RETRY = 'ROLE_MESSENGER_INSIGHT_RETRY';
    public const string REMOVE = 'ROLE_MESSENGER_INSIGHT_REMOVE';
    public const string TRIGGER = 'ROLE_MESSENGER_INSIGHT_TRIGGER';
    public const string PAUSE = 'ROLE_MESSENGER_INSIGHT_PAUSE';
    public const string AUDIT_LIST = 'ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_LIST';
    public const string AUDIT_VIEW = 'ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_VIEW';
    public const string AUDIT_EXPORT = 'ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_EXPORT';
    public const string ADMIN = 'ROLE_MESSENGER_INSIGHT_ADMIN';

    public const string EXECUTION_ADMIN_CODE = 'vivace_messenger_insight.admin.execution';
    public const string AUDIT_ADMIN_CODE = 'vivace_messenger_insight.admin.audit';

    /**
     * Every role of the collective role.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::VIEW, self::EXECUTION_LIST, self::EXECUTION_VIEW, self::EXECUTION_DELETE, self::EXECUTION_EXPORT, self::PAYLOAD, self::RETRY, self::REMOVE, self::TRIGGER, self::PAUSE, self::AUDIT_LIST, self::AUDIT_VIEW, self::AUDIT_EXPORT];
    }
}
