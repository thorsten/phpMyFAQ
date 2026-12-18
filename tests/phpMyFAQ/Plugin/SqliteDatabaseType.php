<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Database;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use ReflectionProperty;

/**
 * Sets the process-wide database type to SQLite for one test and restores it afterwards.
 */
trait SqliteDatabaseType
{
    private ?string $previousDatabaseType = null;

    #[Before]
    protected function useSqliteDatabaseType(): void
    {
        $property = new ReflectionProperty(Database::class, 'dbType');
        /** @var string|null $previous */
        $previous = $property->isInitialized() ? $property->getValue() : null;
        $this->previousDatabaseType = $previous;
        $property->setValue(null, 'sqlite3');
    }

    #[After]
    protected function restoreDatabaseType(): void
    {
        if ($this->previousDatabaseType !== null) {
            new ReflectionProperty(Database::class, 'dbType')->setValue(null, $this->previousDatabaseType);
        }
    }
}
