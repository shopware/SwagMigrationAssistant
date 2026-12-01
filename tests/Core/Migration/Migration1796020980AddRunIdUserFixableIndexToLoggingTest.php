<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SwagMigrationAssistant\Test\Core\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use SwagMigrationAssistant\Core\Migration\Migration1796020980AddRunIdUserFixableIndexToLogging;
use SwagMigrationAssistant\Test\TableHelperTrait;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(Migration1796020980AddRunIdUserFixableIndexToLogging::class)]
class Migration1796020980AddRunIdUserFixableIndexToLoggingTest extends TestCase
{
    use TableHelperTrait;

    public function testShouldReplaceRunIdIndexOfLoggingTable(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        $table = Migration1796020980AddRunIdUserFixableIndexToLogging::TABLE;
        $index = Migration1796020980AddRunIdUserFixableIndexToLogging::INDEX;
        $obsoleteIndex = Migration1796020980AddRunIdUserFixableIndexToLogging::OBSOLETE_INDEX;

        if (!$this->indexExists($connection, $table, $obsoleteIndex)) {
            $connection->executeStatement(\sprintf('ALTER TABLE `%s` ADD INDEX `%s` (`run_id`)', $table, $obsoleteIndex));
        }

        $this->dropIndexIfExists($connection, $table, $index);

        $migration = new Migration1796020980AddRunIdUserFixableIndexToLogging();
        $migration->update($connection);
        $migration->update($connection);

        $indexRows = $connection->fetchAllAssociative(
            'SHOW INDEX FROM `' . $table . '` WHERE Key_name = :indexName',
            ['indexName' => $index],
        );

        static::assertSame(
            [
                'run_id',
                'user_fixable',
                'auto_increment',
            ],
            \array_column($indexRows, 'Column_name'),
        );

        static::assertFalse($this->indexExists($connection, $table, $obsoleteIndex));
    }
}
