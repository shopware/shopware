<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\DependencyInjection;

use Shopware\Core\DevOps\Tax\BaseDatasetReader;
use Shopware\Core\DevOps\Tax\Command\MakeTaxMigrationCommand;
use Shopware\Core\DevOps\Tax\Command\SyncTaxDefaultRatesCommand;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesDatasetFile;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesRewriter;
use Shopware\Core\DevOps\Tax\GeneratedMigrationFiles;
use Shopware\Core\DevOps\Tax\MonorepoCheck;
use Shopware\Core\DevOps\Tax\Source\GovUkClient;
use Shopware\Core\DevOps\Tax\Source\GovUkResponseParser;
use Shopware\Core\DevOps\Tax\Source\TedbClient;
use Shopware\Core\DevOps\Tax\Source\TedbResponseParser;
use Shopware\Core\DevOps\Test\Command\MakeCoverageTestCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\HttpClientInterface;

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

    $services->set(MonorepoCheck::class)
        ->args([
            param('kernel.project_dir'),
            service(Filesystem::class),
        ]);

    $services->set(DefaultTaxRatesDatasetFile::class)
        ->args([
            param('kernel.project_dir'),
            service(Filesystem::class),
        ]);

    $services->set(MakeTaxMigrationCommand::class)
        ->args([
            param('kernel.project_dir'),
            service(BaseDatasetReader::class),
            service(GeneratedMigrationFiles::class),
            service(DefaultTaxRatesMigrationGenerator::class),
            service(Filesystem::class),
            service(MonorepoCheck::class),
            service(DefaultTaxRatesDatasetFile::class),
        ])
        ->tag('console.command');

    $services->set(TedbResponseParser::class);

    $services->set(TedbClient::class)
        ->args([
            service(HttpClientInterface::class),
            service(TedbResponseParser::class),
        ]);

    $services->set(GovUkResponseParser::class);

    $services->set(GovUkClient::class)
        ->args([
            service(HttpClientInterface::class),
            service(GovUkResponseParser::class),
        ]);

    $services->set(DefaultTaxRatesRewriter::class);

    $services->set(SyncTaxDefaultRatesCommand::class)
        ->args([
            service(MonorepoCheck::class),
            service(DefaultTaxRatesDatasetFile::class),
            service(TedbClient::class),
            service(GovUkClient::class),
            service(DefaultTaxRatesRewriter::class),
        ])
        ->tag('console.command');
};
