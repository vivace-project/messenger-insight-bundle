<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Adds the MySQL/MariaDB-specific physical details to the ORM-generated schema of the Insight tables: utf8mb4 with
 * explicit per-column collation and DATETIME(3) for millisecond columns. Other platforms (SQLite test platform) keep
 * the neutral mapping. The collation is compared by the Doctrine comparator (drift is
 * visible in migration diffs); DATETIME(3) is a column definition the comparator ignores and is verified by the
 * physical schema inspector [tech-decisions/TD-021].
 *
 * Uses the immutable schema editor with GenerateSchemaTableEventArgs::setClassTable() with DBAL 4.5+; with DBAL
 * 4.3/4.4 (no editor yet, no deprecation there) the columns are changed in place. ORM ^3.8 is the lower bound, the
 * former ORM < 3.8 variant (deprecated in-place change with DBAL >= 4.5) no longer exists.
 *
 * @internal
 */
final readonly class SchemaListener
{
    public function __construct(
        private ManagerRegistry $registry,
        private string $entityManager,
    ) {
    }

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $args): void
    {
        $table = $args->getClassTable();
        $name = self::tableName($table);
        if (!isset(SchemaSpecification::COLLATIONS[$name]) || !$this->isMySqlFamily()) {
            return;
        }
        $changes = [];
        foreach (SchemaSpecification::COLLATIONS[$name] as $column => $collation) {
            $changes[$column]['collation'] = $collation;
        }
        foreach (SchemaSpecification::MILLISECONDS[$name] as $column) {
            $changes[$column]['definition'] = true;
        }
        $existing = [];
        foreach ($table->getColumns() as $column) {
            $existing[strtolower(self::columnName($column))] = $column;
        }

        // version switch by reflection: the schema editor of DBAL 4.5 (Schema::edit, the marker ORM itself
        // checks; Table::edit alone exists earlier, in DBAL 4.3) together with setClassTable of ORM 3.8, which ORM
        // refuses below DBAL 4.5. Lower bounds [tech-decisions/TD-107]: ORM 3.8, DBAL 4.3.
        if ((new \ReflectionClass(Schema::class))->hasMethod('edit')) {
            $editor = $table->edit();
            foreach ($changes as $column => $change) {
                if (!isset($existing[$column])) {
                    continue;
                }
                $notNull = $existing[$column]->getNotnull();
                $editor->modifyColumnByUnquotedName($column, static function (ColumnEditor $columnEditor) use ($change, $notNull): void {
                    if (isset($change['collation'])) {
                        $columnEditor->setCharset('utf8mb4')->setCollation($change['collation']);
                    }
                    if (isset($change['definition'])) {
                        $columnEditor->setColumnDefinition('DATETIME(3)'.($notNull ? ' NOT NULL' : ' DEFAULT NULL'));
                    }
                });
            }
            $args->setClassTable($editor->create());

            return;
        }
        foreach ($changes as $column => $change) {
            if (!isset($existing[$column])) {
                continue;
            }
            $definition = $existing[$column];
            if (isset($change['collation'])) {
                $definition->setPlatformOption('charset', 'utf8mb4')->setPlatformOption('collation', $change['collation']);
            }
            if (isset($change['definition'])) {
                $definition->setColumnDefinition('DATETIME(3)'.($definition->getNotnull() ? ' NOT NULL' : ' DEFAULT NULL'));
            }
        }
    }

    private function isMySqlFamily(): bool
    {
        try {
            $manager = $this->registry->getManager($this->entityManager);

            return $manager instanceof EntityManagerInterface && $manager->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function tableName(Table $table): string
    {
        return strtolower((new \ReflectionClass($table))->hasMethod('getObjectName') ? $table->getObjectName()->getUnqualifiedName()->getValue() : $table->getName());
    }

    private static function columnName(\Doctrine\DBAL\Schema\Column $column): string
    {
        return (new \ReflectionClass($column))->hasMethod('getObjectName') ? $column->getObjectName()->getIdentifier()->getValue() : $column->getName();
    }
}
