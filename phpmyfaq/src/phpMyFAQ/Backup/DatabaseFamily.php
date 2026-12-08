<?php

/**
 * Database families a backup can be created from and restored into.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Database;

enum DatabaseFamily: string
{
    case Mysql = 'mysql';
    case Pgsql = 'pgsql';
    case Sqlite = 'sqlite';
    case Sqlsrv = 'sqlsrv';

    public static function fromDriverType(string $driverType): self
    {
        return match (strtolower($driverType)) {
            'mysqli', 'pdo_mysql' => self::Mysql,
            'pgsql', 'pdo_pgsql' => self::Pgsql,
            'sqlite3', 'pdo_sqlite' => self::Sqlite,
            'sqlsrv', 'pdo_sqlsrv' => self::Sqlsrv,
            default => throw BackupException::unsupportedDatabase($driverType),
        };
    }

    public static function current(): self
    {
        return self::fromDriverType(Database::getType());
    }

    public function beginTransaction(): string
    {
        return match ($this) {
            self::Mysql => 'START TRANSACTION',
            self::Sqlsrv => 'BEGIN TRANSACTION',
            self::Pgsql, self::Sqlite => 'BEGIN',
        };
    }

    /**
     * Only MySQL and MariaDB escape with backslashes; everywhere else a backslash is plain data.
     */
    public function usesBackslashEscapes(): bool
    {
        return $this === self::Mysql;
    }
}
