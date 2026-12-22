<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\DependencyInjection;

use Shopware\Core\DevOps\Tax\BaseDatasetReader;
use Shopware\Core\DevOps\Tax\Command\MakeTaxMigrationCommand;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\GeneratedMigrationFiles;
use Shopware\Core\DevOps\Test\Command\MakeCoverageTestCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(MakeCoverageTestCommand::class)
        ->args([
            param('kernel.project_dir'),
            service(Filesystem::class),
            service('kernel'),
        ])
        ->tag('console.command');

    $services->set(BaseDatasetReader::class);

    $services->set(GeneratedMigrationFiles::class);

    $services->set(DefaultTaxRatesMigrationGenerator::class);

    $services->set(MakeTaxMigrationCommand::class)
        ->args([
            param('kernel.project_dir'),
            service(BaseDatasetReader::class),
            service(GeneratedMigrationFiles::class),
            service(DefaultTaxRatesMigrationGenerator::class),
            service(Filesystem::class),
        ])
        ->tag('console.command');
};
