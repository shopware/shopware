<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Shopware\Tests\Integration\Core\Framework\TestCaseBase\_fixtures\BootstrapperIndexerPlugin\OwnTableIndexer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->services()
        ->set(OwnTableIndexer::class)
        ->args([service(Connection::class)])
        ->tag('shopware.entity_indexer');
};
