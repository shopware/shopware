<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Preset\Loader;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Aggregate\AppContentSystemLayoutPreset\AppContentSystemLayoutPresetCollection;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\DatabaseLayoutPresetLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\ContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Serialization\LayoutPresetSpecificationSerializer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
class DatabaseLayoutPresetLoaderTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    #[TestDox('serves the presets of active apps and leaves out the presets of inactive apps')]
    #[Group('spec:ES-PRESETS-009')]
    public function testLoadServesPresetsOfActiveAppsOnly(): void
    {
        $ids = new IdsCollection();
        $this->createApp($ids->get('active-app'), 'AcmeActivePresets', true);
        $this->createApp($ids->get('inactive-app'), 'AcmeInactivePresets', false);
        $this->createPreset($ids->get('active-preset'), $ids->get('active-app'), 'AcmeActivePresets:Hero');
        $this->createPreset($ids->get('inactive-preset'), $ids->get('inactive-app'), 'AcmeInactivePresets:Hero');

        $presets = $this->createLoader()->load();
        static::assertSame(['AcmeActivePresets:Hero'], array_keys($presets));
        static::assertSame('Hero', $presets['AcmeActivePresets:Hero']->name);
        static::assertSame('acme.preset.hero.name', $presets['AcmeActivePresets:Hero']->nameSnippet);
    }

    public function testInsertPresetReturnsServerErrorForAnInvalidActiveAppRow(): void
    {
        $ids = new IdsCollection();
        $this->createApp($ids->get('app'), 'AcmeInvalidPresets', true);
        $this->getPresetRepository()->create([[
            'id' => $ids->get('preset'),
            'appId' => $ids->get('app'),
            'name' => 'AcmeInvalidPresets:Broken',
            'schema' => ['layout' => []],
            'hash' => 'invalid-preset',
        ]], Context::createDefaultContext());
        $registry = static::getContainer()->get(ContentSystemLayoutPresetRegistry::class);
        $registry->invalidate();

        try {
            $this->getBrowser()->jsonRequest('POST', '/api/_action/content-system/layout/insert-preset', [
                'presetId' => 'AcmeInvalidPresets:Broken',
                'rootAssociations' => [],
                'layout' => [],
            ]);

            $response = $this->getBrowser()->getResponse();
            static::assertSame(500, $response->getStatusCode());
            $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            static::assertSame(ContentSystemException::LAYOUT_PRESETS_INVALID, $body['errors'][0]['code']);
        } finally {
            $registry->invalidate();
        }
    }

    private function createApp(string $appId, string $appName, bool $active): void
    {
        $this->getAppRepository()->create([[
            'id' => $appId,
            'name' => $appName,
            'path' => $appName,
            'version' => '1.0.0',
            'label' => $appName,
            'active' => $active,
            'integration' => ['label' => $appName, 'accessKey' => 'layout-preset-' . $appId, 'secretAccessKey' => 'layout-preset-' . $appId],
            'aclRole' => ['name' => $appName],
        ]], Context::createDefaultContext());
    }

    private function createPreset(string $presetId, string $appId, string $presetName): void
    {
        $this->getPresetRepository()->create([[
            'id' => $presetId,
            'appId' => $appId,
            'name' => $presetName,
            'schema' => ['name' => 'Hero', 'nameSnippet' => 'acme.preset.hero.name', 'description' => 'A hero.', 'icon' => 'regular-star', 'layout' => [], 'rootAssociations' => []],
            'hash' => 'hero-hash',
        ]], Context::createDefaultContext());
    }

    private function createLoader(): DatabaseLayoutPresetLoader
    {
        $validator = static::getContainer()->get('validator');
        static::assertInstanceOf(ValidatorInterface::class, $validator);

        $connection = static::getContainer()->get(Connection::class);
        static::assertInstanceOf(Connection::class, $connection);

        return new DatabaseLayoutPresetLoader(
            new LayoutPresetSpecificationSerializer(),
            $validator,
            $connection,
            'prod',
        );
    }

    /**
     * @return EntityRepository<AppCollection>
     */
    private function getAppRepository(): EntityRepository
    {
        $repository = static::getContainer()->get('app.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }

    /**
     * @return EntityRepository<AppContentSystemLayoutPresetCollection>
     */
    private function getPresetRepository(): EntityRepository
    {
        $repository = static::getContainer()->get('app_content_system_layout_preset.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
