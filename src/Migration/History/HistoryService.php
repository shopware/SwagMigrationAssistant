<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SwagMigrationAssistant\Migration\History;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use SwagMigrationAssistant\Exception\MigrationException;
use SwagMigrationAssistant\Migration\Logging\SwagMigrationLoggingCollection;
use SwagMigrationAssistant\Migration\MigrationConfiguration;
use SwagMigrationAssistant\Migration\Run\MigrationProgress;
use SwagMigrationAssistant\Migration\Run\SwagMigrationRunCollection;
use SwagMigrationAssistant\Migration\Run\SwagMigrationRunEntity;

#[Package('fundamentals@after-sales')]
class HistoryService implements HistoryServiceInterface
{
    /**
     * @internal
     *
     * @param EntityRepository<SwagMigrationRunCollection> $runRepo
     * @param EntityRepository<SwagMigrationLoggingCollection> $loggingRepo
     */
    public function __construct(
        private readonly EntityRepository $loggingRepo,
        private readonly EntityRepository $runRepo,
        private readonly MigrationConfiguration $migrationConfig,
        private readonly Connection $connection,
    ) {
    }

    public function getGroupedLogsOfRun(
        string $runUuid,
        Context $context,
    ): array {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('runId', $runUuid));

        $criteria->addAggregation(
            new TermsAggregation(
                'count',
                'code',
                null,
                null,
                new TermsAggregation(
                    'level',
                    'level'
                )
            )
        );

        $result = $this->loggingRepo->aggregate($criteria, $context);

        /** @var TermsResult $termsResult */
        $termsResult = $result->get('count');
        $aggregateResult = $termsResult->getBuckets();

        if (\count($aggregateResult) < 1) {
            return [];
        }

        $cleanResult = [];

        foreach ($aggregateResult as $bucket) {
            $detailInformation = $this->extractBucketInformation($bucket);
            $cleanResult[] = $detailInformation;
        }

        return $cleanResult;
    }

    /**
     * {@inheritdoc}
     */
    public function downloadLogsOfRun(string $runUuid, Context $context): \Closure
    {
        $run = $this->getMigrationRun($runUuid, $context);

        if ($run === null) {
            throw MigrationException::entityNotExists(
                SwagMigrationRunEntity::class,
                $runUuid
            );
        }

        return function () use ($run): void {
            \printf('%s', $this->getPrefixLogInformation($run));

            $logRows = $this->fetchLogChunk($run->getId(), lastAutoIncrement: 0);

            if ($logRows === []) {
                \printf('No log entries found for this migration run.%s', \PHP_EOL);

                return;
            }

            while ($logRows !== []) {
                foreach ($logRows as $logRow) {
                    $this->printLogEntry($logRow);
                }

                if (\count($logRows) < $this->migrationConfig->migrationLogDownloadChunkSize) {
                    return;
                }

                $lastLogRow = $logRows[\array_key_last($logRows)];
                $logRows = $this->fetchLogChunk($run->getId(), (int) $lastLogRow['auto_increment']);
            }
        };
    }

    /**
     * @param array<string, string|null> $logRow
     */
    private function printLogEntry(array $logRow): void
    {
        \printf('----- Log Entry #%s -----%s', $logRow['auto_increment'], \PHP_EOL);
        \printf('ID: %s%s', $logRow['id'], \PHP_EOL);
        \printf('Level: %s%s', $logRow['level'], \PHP_EOL);
        \printf('Code: %s%s', $logRow['code'], \PHP_EOL);
        \printf('Profile name: %s%s', $logRow['profile_name'], \PHP_EOL);
        \printf('Gateway name: %s%s', $logRow['gateway_name'], \PHP_EOL);
        \printf('Created at: %s%s', $logRow['created_at'], \PHP_EOL);

        if ($logRow['entity_name']) {
            \printf('Entity: %s%s', $logRow['entity_name'], \PHP_EOL);
        }

        if ($logRow['field_name']) {
            \printf('Field: %s%s', $logRow['field_name'], \PHP_EOL);
        }

        if ($logRow['field_source_path']) {
            \printf('Source path: %s%s', $logRow['field_source_path'], \PHP_EOL);
        }

        if ($logRow['exception_message']) {
            \printf('Exception message: %s%s', $logRow['exception_message'], \PHP_EOL);
        }

        $this->printJsonBlock('Source data (JSON):', $logRow['source_data']);
        $this->printJsonBlock('Converted data (JSON):', $logRow['converted_data']);
        $this->printJsonBlock('Exception trace (JSON):', $logRow['exception_trace']);

        \printf(\PHP_EOL);
    }

    private function printJsonBlock(string $label, ?string $json): void
    {
        if ($json === null) {
            return;
        }

        $decoded = \json_decode($json, true);

        if (!$decoded) {
            return;
        }

        \printf('%s%s%s%s', $label, \PHP_EOL, \json_encode($decoded, \JSON_PRETTY_PRINT) ?: '{}', \PHP_EOL);
    }

    private function extractBucketInformation(Bucket $bucket): array
    {
        /** @var TermsResult|null $levelResult */
        $levelResult = $bucket->getResult();
        $levelString = '';

        if ($levelResult !== null) {
            $levelBuckets = $levelResult->getBuckets();

            if ($levelBuckets !== []) {
                $levelString = $levelBuckets[0]->getKey();
            }
        }

        return [
            'code' => $bucket->getKey(),
            'count' => $bucket->getCount(),
            'level' => $levelString,
        ];
    }

    private function getMigrationRun(string $runUuid, Context $context): ?SwagMigrationRunEntity
    {
        $criteria = new Criteria([$runUuid]);
        $criteria->addAssociation('connection');

        return $this->runRepo->search($criteria, $context)->getEntities()->get($runUuid);
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function fetchLogChunk(string $runId, int $lastAutoIncrement): array
    {
        /** @var list<array<string, string|null>> $logRows */
        $logRows = $this->connection->fetchAllAssociative(
            'SELECT
                LOWER(HEX(id)) AS id,
                auto_increment,
                level,
                code,
                profile_name,
                gateway_name,
                created_at,
                entity_name,
                field_name,
                field_source_path,
                exception_message,
                source_data,
                converted_data,
                exception_trace
            FROM swag_migration_logging
            WHERE run_id = :runId
                AND user_fixable = 0
                AND auto_increment > :lastAutoIncrement
            ORDER BY auto_increment ASC
            LIMIT :limit',
            [
                'runId' => Uuid::fromHexToBytes($runId),
                'lastAutoIncrement' => $lastAutoIncrement,
                'limit' => $this->migrationConfig->migrationLogDownloadChunkSize,
            ],
            [
                'runId' => ParameterType::BINARY,
                'lastAutoIncrement' => ParameterType::INTEGER,
                'limit' => ParameterType::INTEGER,
            ],
        );

        return $logRows;
    }

    private function getPrefixLogInformation(SwagMigrationRunEntity $run): string
    {
        $connection = $run->getConnection();
        $profileName = '-';
        $gatewayName = '-';
        $connectionName = '-';

        $premapping = 'Associated connection not found';

        if ($connection !== null) {
            $connectionName = $connection->getName();
            $profileName = $connection->getProfileName();
            $gatewayName = $connection->getGatewayName();
            $premapping = $connection->getPremapping();
        }

        $updatedAt = $run->getUpdatedAt()?->format(Defaults::STORAGE_DATE_TIME_FORMAT) ?? '-';
        $createdAt = $run->getCreatedAt()?->format(Defaults::STORAGE_DATE_TIME_FORMAT) ?? '-';

        return \sprintf(
            '########## MIGRATION LOG ##########' . \PHP_EOL . \PHP_EOL
            . '########## RUN INFORMATION ##########' . \PHP_EOL
            . 'Generated at: %s' . \PHP_EOL
            . 'Run ID: %s' . \PHP_EOL
            . 'Status: %s' . \PHP_EOL
            . 'Created at: %s' . \PHP_EOL
            . 'Updated at: %s' . \PHP_EOL . \PHP_EOL
            . '########## CONNECTION INFORMATION ##########' . \PHP_EOL
            . 'Connection ID: %s' . \PHP_EOL
            . 'Connection name: %s' . \PHP_EOL
            . 'Profile name: %s' . \PHP_EOL
            . 'Gateway name: %s' . \PHP_EOL . \PHP_EOL
            . '########## SELECTED DATASETS ##########' . \PHP_EOL
            . '%s' . \PHP_EOL
            . '########## ADDITIONAL METADATA ##########' . \PHP_EOL
            . 'Environment information (JSON):' . \PHP_EOL . '%s' . \PHP_EOL . \PHP_EOL
            . 'Pre-mapping (JSON):' . \PHP_EOL . '%s' . \PHP_EOL . \PHP_EOL
            . '########## LOG ENTRIES ##########' . \PHP_EOL
            . 'Note: Errors you can fix in the error resolution are not included in this file.' . \PHP_EOL . \PHP_EOL,
            \date(Defaults::STORAGE_DATE_TIME_FORMAT),
            $run->getId(),
            $run->getStepValue(),
            $createdAt,
            $updatedAt,
            $run->getConnectionId() ?? '-',
            $connectionName,
            $profileName,
            $gatewayName,
            $this->getFormattedSelectedDataSets($run->getProgress()),
            \json_encode($run->getEnvironmentInformation(), \JSON_PRETTY_PRINT),
            \json_encode($premapping, \JSON_PRETTY_PRINT)
        );
    }

    private function getFormattedSelectedDataSets(?MigrationProgress $progress): string
    {
        if ($progress === null || $progress->getDataSets()->count() < 1) {
            return 'No datasets selected.' . \PHP_EOL;
        }

        $output = '';

        foreach ($progress->getDataSets() as $dataSet) {
            $output .= \sprintf('- %s (Total: %d)' . \PHP_EOL, $dataSet->getEntityName(), $dataSet->getTotal());
        }

        return $output;
    }
}
