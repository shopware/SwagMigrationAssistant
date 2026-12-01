<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SwagMigrationAssistant\Test\integration\Migration\History;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use SwagMigrationAssistant\Migration\History\HistoryService;
use SwagMigrationAssistant\Migration\Logging\Log\Builder\AbstractMigrationLogEntry;
use SwagMigrationAssistant\Migration\MigrationConfiguration;
use SwagMigrationAssistant\Migration\Run\MigrationStep;
use SwagMigrationAssistant\Profile\Shopware\Gateway\Local\ShopwareLocalGateway;
use SwagMigrationAssistant\Profile\Shopware55\Shopware55Profile;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
class HistoryServiceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    public function testOnlyPrintsNonFixableLogsOfTheRun(): void
    {
        $runId = $this->createRun();
        $otherRunId = $this->createRun();

        $this->createLogs([
            [
                'runId' => $runId,
                'code' => 'SHOWN_CODE',
                'userFixable' => false,
            ],
            [
                'runId' => $runId,
                'code' => 'HIDDEN_FIXABLE_CODE',
                'userFixable' => true,
            ],
            [
                'runId' => $otherRunId,
                'code' => 'HIDDEN_OTHER_RUN_CODE',
                'userFixable' => false,
            ],
        ]);

        $historyService = static::getContainer()->get(HistoryService::class);
        $output = $this->download($historyService, $runId);

        static::assertSame(1, \substr_count($output, '----- Log Entry #'));
        static::assertStringContainsString('Code: SHOWN_CODE', $output);
        static::assertStringNotContainsString('HIDDEN_FIXABLE_CODE', $output);
        static::assertStringNotContainsString('HIDDEN_OTHER_RUN_CODE', $output);
    }

    public function testReadsAllLogsAcrossChunksInOrder(): void
    {
        $runId = $this->createRun();
        $logCount = 5;
        $logs = [];

        for ($index = 0; $index < $logCount; ++$index) {
            $logs[] = [
                'runId' => $runId,
                'code' => 'CODE_' . $index,
                'userFixable' => false,
            ];
        }

        $this->createLogs($logs);

        $historyService = new HistoryService(
            static::getContainer()->get('swag_migration_logging.repository'),
            static::getContainer()->get('swag_migration_run.repository'),
            new MigrationConfiguration(migrationLogDownloadChunkSize: 2),
            static::getContainer()->get(Connection::class),
        );
        $output = $this->download($historyService, $runId);

        static::assertSame($logCount, \substr_count($output, '----- Log Entry #'));

        $positions = [];

        for ($index = 0; $index < $logCount; ++$index) {
            $position = \strpos($output, 'Code: CODE_' . $index . \PHP_EOL);
            static::assertNotFalse($position);
            $positions[] = $position;
        }

        $sortedPositions = $positions;
        \sort($sortedPositions);

        static::assertSame($sortedPositions, $positions);
    }

    private function createRun(): string
    {
        $runId = Uuid::randomHex();

        static::getContainer()->get('swag_migration_run.repository')->create(
            [
                [
                    'id' => $runId,
                    'step' => MigrationStep::FINISHED->value,
                ],
            ],
            $this->context
        );

        return $runId;
    }

    /**
     * @param list<array<string, mixed>> $logs
     */
    private function createLogs(array $logs): void
    {
        $defaults = [
            'profileName' => Shopware55Profile::PROFILE_NAME,
            'gatewayName' => ShopwareLocalGateway::GATEWAY_NAME,
            'level' => AbstractMigrationLogEntry::LOG_LEVEL_ERROR,
        ];

        $payload = \array_map(
            static fn (array $log): array => [...$defaults, ...$log],
            $logs,
        );

        static::getContainer()->get('swag_migration_logging.repository')->create($payload, $this->context);
    }

    private function download(HistoryService $historyService, string $runId): string
    {
        $callback = $historyService->downloadLogsOfRun($runId, $this->context);

        \ob_start();
        $callback();
        $output = \ob_get_clean();

        static::assertIsString($output);

        return $output;
    }
}
