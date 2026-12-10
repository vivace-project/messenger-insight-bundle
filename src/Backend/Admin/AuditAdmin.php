<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Admin;

use Vivace\AdminBundle\Admin\AbstractAdmin;
use Vivace\AdminBundle\Datagrid\DatagridInterface;
use Vivace\AdminBundle\Datagrid\ListMapper;
use Vivace\AdminBundle\FieldDescription\FieldDescriptionInterface;
use Vivace\AdminBundle\Route\RouteCollectionInterface;
use Vivace\MessengerInsightBundle\Audit\AuditEntry;

/**
 * The native, read-only admin of the administrative audit: list, detail and the audited CSV/JSON export; no
 * create, edit, delete or batch routes; the list uses the slim keyset projection of the execution list.
 *
 * @extends AbstractAdmin<AuditEntry>
 */
final class AuditAdmin extends AbstractAdmin
{
    public const string ROUTE_NAME = 'vivace_messenger_insight_audit';
    public const string ROUTE_PATTERN = 'messenger-insight/audit';

    protected function generateBaseRouteName(bool $isChildAdmin = false): string
    {
        return self::ROUTE_NAME;
    }

    protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
    {
        return self::ROUTE_PATTERN;
    }

    protected function configureRoutes(RouteCollectionInterface $collection): void
    {
        $collection->clearExcept(['list']);
        $collection->add('detail', '{entry}/detail', [], ['entry' => '[0-9a-fA-F-]{36}'], [], '', [], ['GET']);
        // audit-first CSV/JSON export of the filtered audit list; the admin stays read-only
        $collection->add('export', 'export', [], [], [], '', [], ['POST']);
    }

    protected function getAccessMapping(): array
    {
        return ['detail' => 'VIEW', 'export' => 'EXPORT'];
    }

    protected function configureDefaultSortValues(array &$sortValues): void
    {
        $sortValues[DatagridInterface::SORT_BY] = 'createdAt';
        $sortValues[DatagridInterface::SORT_ORDER] = 'DESC';
        $sortValues[DatagridInterface::PER_PAGE] = 50;
    }

    /**
     * Fields of the native datagrid (compatibility fallback only): the UTC millisecond timestamps with an explicit field
     * type and format [tech-decisions/TD-018]; the product list renders its own keyset table.
     */
    protected function configureListFields(ListMapper $list): void
    {
        $list->add('createdAt', FieldDescriptionInterface::TYPE_DATETIME, ['format' => 'Y-m-d H:i:s.v', 'label' => 'audit.created_at']);
    }

    public function getPerPageOptions(): array
    {
        return ExecutionAdmin::PAGE_SIZES;
    }

    /**
     * No native export of the admin: the product export is audited and limited.
     */
    public function getExportFormats(): array
    {
        return [];
    }
}
