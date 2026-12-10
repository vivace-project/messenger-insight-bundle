<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Audit;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Administrative history, read only: entries are no editable records, the backend neither edits nor
 * deletes single entries (deletion only through the audit retention). Lists are always bounded.
 */
final class AuditRepository
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $actionId): ?AuditEntry
    {
        if (!Uuid::isValid($actionId)) {
            return null;
        }

        return $this->entityManager->getRepository(AuditEntry::class)->findOneBy(['actionId' => Uuid::fromString($actionId)]);
    }

    /**
     * Latest entries, newest first.
     *
     * @return list<AuditEntry>
     */
    public function latest(int $limit = self::DEFAULT_LIMIT): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException(\sprintf('The audit list limit must be between 1 and %d.', self::MAX_LIMIT));
        }

        return array_values($this->entityManager->getRepository(AuditEntry::class)->findBy([], ['id' => 'DESC'], $limit));
    }
}
