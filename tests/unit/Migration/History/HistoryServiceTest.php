<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace unit\Migration\History;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use SwagMigrationAssistant\Exception\MigrationException;
use SwagMigrationAssistant\Migration\Connection\SwagMigrationConnectionEntity;
use SwagMigrationAssistant\Migration\History\HistoryService;
use SwagMigrationAssistant\Migration\Logging\SwagMigrationLoggingCollection;
use SwagMigrationAssistant\Migration\Logging\SwagMigrationLoggingDefinition;
use SwagMigrationAssistant\Migration\MigrationConfiguration;
use SwagMigrationAssistant\Migration\Premapping\PremappingChoiceStruct;
use SwagMigrationAssistant\Migration\Premapping\PremappingEntityStruct;
use SwagMigrationAssistant\Migration\Premapping\PremappingStruct;
use SwagMigrationAssistant\Migration\Run\MigrationStep;
use SwagMigrationAssistant\Migration\Run\SwagMigrationRunCollection;
use SwagMigrationAssistant\Migration\Run\SwagMigrationRunDefinition;
use SwagMigrationAssistant\Migration\Run\SwagMigrationRunEntity;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(HistoryService::class)]
class HistoryServiceTest extends TestCase
{
    private const NOTE = 'Note: Errors you can fix in the error resolution are not included in this file.';

    private const EMPTY_MESSAGE = 'No log entries found for this migration run.';

    private const MINIMAL_LOG_ROW = [
        'id' => 'log-id',
        'auto_increment' => '42',
        'level' => 'error',
        'code' => 'TEST_CODE',
        'profile_name' => 'profile name',
        'gateway_name' => 'gateway name',
        'created_at' => '2024-01-01 11:00:00.000',
        'entity_name' => null,
        'field_name' => null,
        'field_source_path' => null,
        'exception_message' => null,
        'source_data' => null,
        'converted_data' => null,
        'exception_trace' => null,
    ];

    public function testShouldThrowIfRunCantBeFound(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllAssociative');

        static::expectExceptionObject(MigrationException::entityNotExists(
            SwagMigrationRunEntity::class,
            'run-id'
        ));

        $this->createHistoryService(null, $connection)->downloadLogsOfRun(
            'run-id',
            Context::createDefaultContext()
        );
    }

    public function testPrintsRunInformationAndAllFieldsOfALogEntry(): void
    {
        $run = $this->createRun(withConnection: true);
        $logRow = [
            ...self::MINIMAL_LOG_ROW,
            'entity_name' => 'product',
            'field_name' => 'name',
            'field_source_path' => 'name.path',
            'exception_message' => 'exception message',
            'source_data' => '{"source": "data"}',
            'converted_data' => '{"converted": "data"}',
            'exception_trace' => '[{"exception": "trace"}]',
        ];

        $output = $this->download($run, [[$logRow]]);

        static::assertStringContainsString('Run ID: ' . $run->getId(), $output);
        static::assertStringContainsString('Status: ' . MigrationStep::FINISHED->value, $output);
        static::assertStringContainsString('Created at: 2024-01-01 12:00:00.000', $output);
        static::assertStringContainsString('Updated at: 2024-01-01 13:00:00.000', $output);
        static::assertStringContainsString('Connection ID: ' . $run->getConnectionId(), $output);
        static::assertStringContainsString('Connection name: connection name', $output);
        static::assertStringContainsString('Environment information (JSON):' . \PHP_EOL . \json_encode(['php' => '8.2'], \JSON_PRETTY_PRINT), $output);
        static::assertStringContainsString('Pre-mapping (JSON):' . \PHP_EOL . \json_encode($run->getConnection()?->getPremapping(), \JSON_PRETTY_PRINT), $output);
        static::assertStringContainsString('########## LOG ENTRIES ##########' . \PHP_EOL . self::NOTE . \PHP_EOL . \PHP_EOL, $output);

        static::assertStringContainsString('----- Log Entry #42 -----', $output);
        static::assertStringContainsString('ID: log-id', $output);
        static::assertStringContainsString('Level: error', $output);
        static::assertStringContainsString('Code: TEST_CODE', $output);
        static::assertStringContainsString('Profile name: profile name', $output);
        static::assertStringContainsString('Gateway name: gateway name', $output);
        static::assertStringContainsString('Created at: 2024-01-01 11:00:00.000', $output);
        static::assertStringContainsString('Entity: product', $output);
        static::assertStringContainsString('Field: name', $output);
        static::assertStringContainsString('Source path: name.path', $output);
        static::assertStringContainsString('Exception message: exception message', $output);
        static::assertStringContainsString('Source data (JSON):' . \PHP_EOL . \json_encode(['source' => 'data'], \JSON_PRETTY_PRINT), $output);
        static::assertStringContainsString('Converted data (JSON):' . \PHP_EOL . \json_encode(['converted' => 'data'], \JSON_PRETTY_PRINT), $output);
        static::assertStringContainsString('Exception trace (JSON):' . \PHP_EOL . \json_encode([['exception' => 'trace']], \JSON_PRETTY_PRINT), $output);
        static::assertStringNotContainsString(self::EMPTY_MESSAGE, $output);
    }

    public function testSkipsOptionalFieldsThatAreNotSet(): void
    {
        $output = $this->download(
            $this->createRun(withConnection: true),
            [[self::MINIMAL_LOG_ROW]],
        );

        static::assertStringContainsString('Code: TEST_CODE', $output);
        static::assertStringNotContainsString('Entity: ', $output);
        static::assertStringNotContainsString('Field: ', $output);
        static::assertStringNotContainsString('Source path: ', $output);
        static::assertStringNotContainsString('Exception message: ', $output);
        static::assertStringNotContainsString('Source data (JSON):', $output);
        static::assertStringNotContainsString('Converted data (JSON):', $output);
        static::assertStringNotContainsString('Exception trace (JSON):', $output);
    }

    public function testPrintsEmptyMessageWhenNoLogsAreFound(): void
    {
        $output = $this->download(
            $this->createRun(withConnection: true),
            [[]],
        );

        static::assertStringContainsString(self::NOTE . \PHP_EOL . \PHP_EOL . self::EMPTY_MESSAGE, $output);
        static::assertStringNotContainsString('----- Log Entry', $output);
    }

    public function testPrintsRunInformationWithoutConnection(): void
    {
        $output = $this->download(
            $this->createRun(withConnection: false),
            [[]],
        );

        static::assertStringContainsString('Status: ' . MigrationStep::ABORTED->value, $output);
        static::assertStringContainsString('Created at: -', $output);
        static::assertStringContainsString('Connection ID: -', $output);
        static::assertStringContainsString('Connection name: -', $output);
        static::assertStringContainsString('No datasets selected.', $output);
        static::assertStringContainsString('Associated connection not found', $output);
    }

    public function testFetchesTheNextChunkOnlyAfterAFullChunk(): void
    {
        $output = $this->download(
            $this->createRun(withConnection: true),
            [
                [
                    [...self::MINIMAL_LOG_ROW, 'auto_increment' => '1'],
                    [...self::MINIMAL_LOG_ROW, 'auto_increment' => '2'],
                ],
                [
                    [...self::MINIMAL_LOG_ROW, 'auto_increment' => '3'],
                ],
            ],
            chunkSize: 2,
        );

        static::assertSame(3, \substr_count($output, '----- Log Entry #'));
        static::assertStringContainsString('----- Log Entry #3 -----', $output);
    }

    /**
     * @param list<list<array<string, string|null>>> $logChunks
     */
    private function download(SwagMigrationRunEntity $run, array $logChunks, int $chunkSize = 500): string
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(\count($logChunks)))
            ->method('fetchAllAssociative')
            ->willReturnOnConsecutiveCalls(...$logChunks);

        $callback = $this->createHistoryService($run, $connection, $chunkSize)->downloadLogsOfRun(
            $run->getId(),
            Context::createDefaultContext()
        );

        \ob_start();
        $callback();
        $output = \ob_get_clean();

        static::assertIsString($output);

        return $output;
    }

    private function createHistoryService(?SwagMigrationRunEntity $run, Connection&MockObject $connection, int $chunkSize = 500): HistoryService
    {
        $runs = $run === null ? [] : [$run];

        return new HistoryService(
            StaticEntityRepository::of(
                SwagMigrationLoggingCollection::class,
                definition: new SwagMigrationLoggingDefinition(),
            ),
            StaticEntityRepository::of(
                SwagMigrationRunCollection::class,
                [new SwagMigrationRunCollection($runs)],
                new SwagMigrationRunDefinition(),
            ),
            new MigrationConfiguration(migrationLogDownloadChunkSize: $chunkSize),
            $connection,
        );
    }

    private function createRun(bool $withConnection): SwagMigrationRunEntity
    {
        $ids = new IdsCollection();

        $run = new SwagMigrationRunEntity();
        $run->setId($ids->get('run'));

        if (!$withConnection) {
            $run->setStep(MigrationStep::ABORTED);

            return $run;
        }

        $premapping = new PremappingStruct(
            'entity',
            [new PremappingEntityStruct('test', 'test', 'test')],
            [new PremappingChoiceStruct('test', 'test')]
        );

        $connection = new SwagMigrationConnectionEntity();
        $connection->setId($ids->get('connection'));
        $connection->setName('connection name');
        $connection->setProfileName('profile name');
        $connection->setGatewayName('gateway name');
        $connection->setPremapping([$premapping]);

        $run->setStep(MigrationStep::FINISHED);
        $run->setCreatedAt(new \DateTimeImmutable('2024-01-01 12:00:00'));
        $run->setUpdatedAt(new \DateTimeImmutable('2024-01-01 13:00:00'));
        $run->setEnvironmentInformation(['php' => '8.2']);
        $run->setConnection($connection);
        $run->setConnectionId($connection->getId());

        return $run;
    }
}
