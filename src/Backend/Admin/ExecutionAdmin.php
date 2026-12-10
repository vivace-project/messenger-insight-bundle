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
use Vivace\MessengerInsightBundle\Journal\Execution;

/**
 * The native admin of the execution journal [tech-decisions/TD-089]: native routes, roles, security handler,
 * breadcrumbs, layout and navigation; the list is an own keyset listAction on the slim DBAL projection, the detail a
 * separate authorized query. Routes address an execution by its execution id (no ORM entity is loaded). The native
 * datagrid is no list path; should the Vivace admin use it, it runs with the simple pager (no COUNT) and at most 100 rows.
 *
 * @extends AbstractAdmin<Execution>
 */
final class ExecutionAdmin extends AbstractAdmin
{
    public const string ROUTE_NAME = 'vivace_messenger_insight_execution';
    public const string ROUTE_PATTERN = 'messenger-insight/executions';
    public const array PAGE_SIZES = [25, 50, 100];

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
        $uuid = ['execution' => '[0-9a-fA-F-]{36}'];
        $collection->clearExcept(['list']);
        $collection->add('detail', '{execution}/detail', [], $uuid, [], '', [], ['GET']);
        $collection->add('failures', '{execution}/failures', [], $uuid, [], '', [], ['GET']);
        // GET shows the confirmation, POST deletes (CSRF)
        $collection->add('remove', '{execution}/delete', [], $uuid, [], '', [], ['GET', 'POST']);
        $collection->add('batch_remove', 'batch-delete', [], [], [], '', [], ['POST']);
        // audit-first export of the filtered list (POST with CSRF; a limit page before a limited export)
        $collection->add('export', 'export', [], [], [], '', [], ['POST']);
    }

    protected function getAccessMapping(): array
    {
        return ['detail' => 'VIEW', 'failures' => 'VIEW', 'remove' => 'DELETE', 'batch_remove' => 'DELETE', 'export' => 'EXPORT'];
    }

    protected function configureDefaultSortValues(array &$sortValues): void
    {
        $sortValues[DatagridInterface::SORT_BY] = 'finishedAt';
        $sortValues[DatagridInterface::SORT_ORDER] = 'DESC';
        $sortValues[DatagridInterface::PER_PAGE] = 50;
    }

    /**
     * Fields of the native datagrid (compatibility fallback only): the UTC millisecond timestamps with an explicit field
     * type and format [tech-decisions/TD-018]; the product list renders its own keyset table.
     */
    protected function configureListFields(ListMapper $list): void
    {
        $list->add('finishedAt', FieldDescriptionInterface::TYPE_DATETIME, ['format' => 'Y-m-d H:i:s.v', 'label' => 'field.finished_at']);
    }

    public function getPerPageOptions(): array
    {
        return self::PAGE_SIZES;
    }

    /**
     * No native export of the admin (it would load entities through the datagrid): the product export reads the slim
     * projection in keyset batches and is audited.
     */
    public function getExportFormats(): array
    {
        return [];
    }
}
