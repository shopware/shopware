<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
class ElasticsearchOutdatedIndexDetector
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Client $client,
        private readonly ElasticsearchRegistry $registry,
        private readonly ElasticsearchHelper $helper,
        private readonly Connection $connection
    ) {
    }

    /**
     * @return array<string>
     */
    public function get(): ?array
    {
        $buildingIndices = $this->connection->fetchFirstColumn('SELECT `index` FROM elasticsearch_index_task');

        $allIndices = $this->getAllIndices();

        if ($allIndices === []) {
            return [];
        }

        $indicesToBeDeleted = [];
        foreach ($allIndices as $index) {
            $name = $index['settings']['index']['provided_name'];

            if (\count($index['aliases']) > 0 || \in_array($name, $buildingIndices, true)) {
                continue;
            }

            $indicesToBeDeleted[] = $name;
        }

        return $indicesToBeDeleted;
    }

    /**
     * @return array<string>
     */
    public function getAllUsedIndices(): array
    {
        $allIndices = $this->getAllIndices();

        return array_map(static fn (array $index) => $index['settings']['index']['provided_name'], $allIndices);
    }

    /**
     * @return array<string>
     */
    private function getPrefixes(): array
    {
        $definitions = $this->registry->getDefinitions();

        $prefixes = [];

        foreach ($definitions as $definition) {
            $prefixes[] = \sprintf('%s_*', $this->helper->getIndexName($definition->getEntityDefinition()));
        }

        return $prefixes;
    }

    /**
     * @return array{aliases: array<string>, settings: array<mixed>}[]
     */
    private function getAllIndices(): array
    {
        $prefixes = array_chunk($this->getPrefixes(), 5);

        $allIndices = [];

        foreach ($prefixes as $prefix) {
            $indices = $this->client->indices()->get(
                ['index' => implode(',', $prefix)]
            );

            $allIndices = array_merge($allIndices, $indices);
        }

        return $allIndices;
    }
}
