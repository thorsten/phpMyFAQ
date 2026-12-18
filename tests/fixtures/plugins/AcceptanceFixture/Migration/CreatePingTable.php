<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\AcceptanceFixture\Migration;

use phpMyFAQ\Setup\Migration\AbstractMigration;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use Throwable;

final readonly class CreatePingTable extends AbstractMigration
{
    public const string TABLE = 'faqplugin_acceptance_fixture_pings';

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getDescription(): string
    {
        return 'Ping table of the acceptance fixture';
    }

    public function up(OperationRecorder $recorder): void
    {
        if ($this->pingTableExists()) {
            return;
        }

        $recorder->addSql(
            sprintf(
                'CREATE TABLE %s (id %s NOT NULL, PRIMARY KEY (id))',
                $this->table(self::TABLE),
                $this->integerType(),
            ),
            'Create ' . self::TABLE,
        );
    }

    public function isReversible(): bool
    {
        return true;
    }

    public function down(OperationRecorder $recorder): void
    {
        $recorder->addSql($this->dropTableIfExists(self::TABLE), 'Drop ' . self::TABLE);
    }

    private function pingTableExists(): bool
    {
        try {
            return $this->columnExists(self::TABLE, 'id');
        } catch (Throwable) {
            return false;
        }
    }
}
