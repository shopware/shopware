<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Database\MySQLFactory;
use Shopware\Core\Framework\Adapter\Twig\EntityTemplateLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Twig\Error\LoaderError;

/**
 * @internal
 *
 * @phpstan-type TemplateRow array{path: string, template: string, hash: string, updatedAt: string|null, namespace: string}
 */
#[Package('framework')]
#[CoversClass(EntityTemplateLoader::class)]
class EntityTemplateLoaderTest extends TestCase
{
    use EnvTestBehaviour;

    public function testTemplatesAreOnlyLoadedOnce(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => null,
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertTrue($loader->exists('@TestApp/storefront/page/index.html.twig'));
        static::assertTrue($loader->exists('@TestApp/storefront/page/index.html.twig'));
    }

    public function testResetClearsCache(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => null,
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertTrue($loader->exists('@TestApp/storefront/page/index.html.twig'));

        $loader->reset();

        static::assertTrue($loader->exists('@TestApp/storefront/page/index.html.twig'));
    }

    public function testDevEnvironmentAlwaysReturnsNull(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())
            ->method('fetchAllAssociative');

        $loader = new EntityTemplateLoader($connection, 'dev');

        static::assertFalse($loader->exists('@TestApp/storefront/page/index.html.twig'));
    }

    public function testGetSourceContext(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => null,
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        $source = $loader->getSourceContext('@TestApp/storefront/page/index.html.twig');
        static::assertSame('<div>Hello</div>', $source->getCode());
        static::assertSame('@TestApp/storefront/page/index.html.twig', $source->getName());
    }

    public function testGetSourceContextThrowsForMissingTemplate(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        $this->expectExceptionObject(new LoaderError('Template "@TestApp/storefront/page/missing.html.twig" is not defined.'));
        $loader->getSourceContext('@TestApp/storefront/page/missing.html.twig');
    }

    public function testGetCacheKey(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => null,
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        $cacheKey = $loader->getCacheKey('@TestApp/storefront/page/index.html.twig');
        static::assertSame('@TestApp/storefront/page/index.html.twig_abc123', $cacheKey);
    }

    public function testIsFreshWithNoUpdatedAt(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => null,
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertTrue($loader->isFresh('@TestApp/storefront/page/index.html.twig', time()));
    }

    public function testIsFreshWithOldUpdatedAt(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => '2020-01-01 00:00:00',
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertTrue($loader->isFresh('@TestApp/storefront/page/index.html.twig', time()));
    }

    public function testIsFreshWithFutureUpdatedAt(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => '2099-01-01 00:00:00',
                    'namespace' => 'TestApp',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertFalse($loader->isFresh('@TestApp/storefront/page/index.html.twig', time()));
    }

    public function testGetSubscribedEvents(): void
    {
        static::assertSame(
            ['app_template.written' => 'reset'],
            EntityTemplateLoader::getSubscribedEvents()
        );
    }

    public function testTemplateWithoutNamespace(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([
                [
                    'path' => 'storefront/page/index.html.twig',
                    'template' => '<div>Hello</div>',
                    'hash' => 'abc123',
                    'updatedAt' => null,
                    'namespace' => '',
                ],
            ]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertTrue($loader->exists('storefront/page/index.html.twig'));
    }

    public function testNonExistentTemplateReturnsFalse(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')
            ->willReturn([]);

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertFalse($loader->exists('@TestApp/storefront/page/missing.html.twig'));
    }

    public function testDatabaselessModeReturnsFalse(): void
    {
        $this->setEnvVars(['DATABASE_URL' => MySQLFactory::PLACEHOLDER_DATABASE_URL]);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllAssociative');

        $loader = new EntityTemplateLoader($connection, 'prod');

        static::assertFalse($loader->exists('@TestApp/storefront/page/index.html.twig'));
    }

    /**
     * @param list<TemplateRow> $templateRowsBeforeChange
     * @param list<TemplateRow> $templateRowsAfterChange
     */
    #[DataProvider('templateNamesHashProvider')]
    public function testTemplateNamesHashOnlyDependsOnWhichTemplatesExist(array $templateRowsBeforeChange, array $templateRowsAfterChange, bool $expectSameHash): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls($templateRowsBeforeChange, $templateRowsAfterChange);
        $loader = new EntityTemplateLoader($connection, 'prod');

        $hashBeforeChange = $loader->getTemplateNamesHash();
        $loader->reset();

        static::assertSame($expectSameHash, $hashBeforeChange === $loader->getTemplateNamesHash());
    }

    public function testTemplateNamesHashIgnoresLookupsOfMissingTemplates(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([self::createTemplateRow('AppA', 'storefront/base.html.twig')]);
        $untouchedLoader = new EntityTemplateLoader($connection, 'prod');
        $loaderAfterMiss = new EntityTemplateLoader($connection, 'prod');

        static::assertFalse($loaderAfterMiss->exists('@AppB/storefront/base.html.twig'));
        static::assertSame($untouchedLoader->getTemplateNamesHash(), $loaderAfterMiss->getTemplateNamesHash());
    }

    public function testDevEnvironmentYieldsTheTemplateNamesHashOfNoTemplates(): void
    {
        $connectionWithoutTemplates = static::createStub(Connection::class);
        $connectionWithoutTemplates->method('fetchAllAssociative')->willReturn([]);
        $connectionWithTemplate = static::createStub(Connection::class);
        $connectionWithTemplate->method('fetchAllAssociative')->willReturn([self::createTemplateRow('AppA', 'storefront/base.html.twig')]);

        static::assertSame(
            (new EntityTemplateLoader($connectionWithoutTemplates, 'prod'))->getTemplateNamesHash(),
            (new EntityTemplateLoader($connectionWithTemplate, 'dev'))->getTemplateNamesHash(),
        );
    }

    /**
     * @return iterable<string, array{list<TemplateRow>, list<TemplateRow>, bool}>
     */
    public static function templateNamesHashProvider(): iterable
    {
        $appABase = self::createTemplateRow('AppA', 'storefront/base.html.twig');
        $appBBase = self::createTemplateRow('AppB', 'storefront/base.html.twig');

        yield 'the row order does not change the hash' => [[$appABase, $appBBase], [$appBBase, $appABase], true];

        yield 'an added template changes the hash' => [[$appABase], [$appABase, $appBBase], false];

        yield 'a removed template changes the hash' => [[$appABase, $appBBase], [$appABase], false];

        yield 'a template moved to another app changes the hash' => [[$appABase], [$appBBase], false];

        yield 'a content change does not change the hash' => [
            [$appABase],
            [[...$appABase, 'template' => '<div>Updated</div>', 'hash' => 'def456', 'updatedAt' => '2026-12-16 00:00:00']],
            true,
        ];
    }

    /**
     * @return TemplateRow
     */
    private static function createTemplateRow(string $appName, string $path): array
    {
        return [
            'path' => $path,
            'template' => '<div>Hello</div>',
            'hash' => 'abc123',
            'updatedAt' => null,
            'namespace' => $appName,
        ];
    }
}
