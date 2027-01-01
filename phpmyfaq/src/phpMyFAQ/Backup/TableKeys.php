<?php

/**
 * The primary key and auto-increment columns of the installation tables.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Setup\Installation\DatabaseSchema;
use phpMyFAQ\Setup\Migration\QueryBuilder\DialectFactory;

final readonly class TableKeys
{
    /**
     * @param array<string, list<string>> $primaryKeys table name without prefix => key columns
     * @param array<string, string> $autoIncrementColumns table name without prefix => column
     */
    public function __construct(
        private array $primaryKeys,
        private array $autoIncrementColumns,
    ) {
    }

    public static function fromInstallationSchema(): self
    {
        return self::fromSchema(new DatabaseSchema(DialectFactory::create()));
    }

    public static function fromSchema(DatabaseSchema $schema): self
    {
        $primaryKeys = [];
        $autoIncrementColumns = [];
        foreach ($schema->getAllTables() as $table => $builder) {
            $primaryKeys[$table] = $builder->getPrimaryKey();
            $column = $builder->getAutoIncrementColumn();
            if ($column !== null) {
                $autoIncrementColumns[$table] = $column;
            }
        }

        return new self($primaryKeys, $autoIncrementColumns);
    }

    /**
     * @return list<string> empty for a table without a declared key, or one that is not in the schema
     */
    public function primaryKey(string $tableWithoutPrefix): array
    {
        return $this->primaryKeys[$tableWithoutPrefix] ?? [];
    }

    public function autoIncrementColumn(string $tableWithoutPrefix): ?string
    {
        return $this->autoIncrementColumns[$tableWithoutPrefix] ?? null;
    }
}
