<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SwagMigrationAssistant\Core\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
class Migration1796020980AddRunIdUserFixableIndexToLogging extends MigrationStep
{
    public const TABLE = 'swag_migration_logging';

    public const INDEX = 'idx.run_id_user_fixable_auto_increment';

    public const OBSOLETE_INDEX = 'idx.run_id';

    public function getCreationTimestamp(): int
    {
        return 1796020980;
    }

    public function update(Connection $connection): void
    {
        if (!$this->indexExists($connection, self::TABLE, self::INDEX)) {
            $connection->executeStatement(\sprintf(
                'ALTER TABLE `%s` ADD INDEX `%s` (`run_id`, `user_fixable`, `auto_increment`)',
                self::TABLE,
                self::INDEX,
            ));
        }

        // the run_id foreign key can only lose this index once the new one, which starts with run_id, exists
        $this->dropIndexIfExists($connection, self::TABLE, self::OBSOLETE_INDEX);
    }
}
