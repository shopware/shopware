<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\TestCaseBase;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * @internal
 */
#[Package('framework')]
class DatabaseTransactionBehaviourTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    // two fixtures of an app with the same name and version
    private const APP_FIXTURE = __DIR__ . '/../App/Manifest/_fixtures/test';
    private const OTHER_APP_FIXTURE = __DIR__ . '/../App/Lifecycle/_fixtures/paymentMethodWithIcon/test';

    private bool $setUpIsInTransaction = false;

    protected function setUp(): void
    {
        $this->setUpIsInTransaction = KernelLifecycleManager::getKernel()
            ->getContainer()
            ->get(Connection::class)
            ->isTransactionActive();
    }

    protected function tearDown(): void
    {
        $tearDownIsInTransaction = KernelLifecycleManager::getKernel()
            ->getContainer()
            ->get(Connection::class)
            ->isTransactionActive();

        if (!$tearDownIsInTransaction) {
            throw new \RuntimeException('TearDown does not work correctly');
        }
    }

    #[DoesNotPerformAssertions]
    public function testNoAssertionIsPerformedInTheTrait(): void
    {
        // This test is to ensure that the DatabaseTransactionBehaviour trait does not perform any assertions
        // during its execution, which could interfere with testing behaviour, as test suites consuming this trait
        // may hide risky tests.
    }

    public function testInTransaction(): void
    {
        $connection = KernelLifecycleManager::getKernel()
            ->getContainer()
            ->get(Connection::class);

        static::assertTrue($connection->isTransactionActive());
    }

    public function testSetUpIsAlsoInTransaction(): void
    {
        static::assertTrue($this->setUpIsInTransaction);
    }

    public function testLastTestCaseIsSet(): void
    {
        static::assertSame($this->nameWithDataSet(), static::$lastTestCase);
    }

    public function testAppDirectoryIsResolved(): void
    {
        $manifest = Manifest::createFromXmlFile(self::APP_FIXTURE . '/manifest.xml');

        $filesystem = static::getContainer()->get(SourceResolver::class)->filesystemForManifest($manifest);

        static::assertSame(self::APP_FIXTURE, $filesystem->location);
    }

    #[Depends('testAppDirectoryIsResolved')]
    public function testAppDirectoryOfThePreviousTestIsNotKept(): void
    {
        $manifest = Manifest::createFromXmlFile(self::OTHER_APP_FIXTURE . '/manifest.xml');

        $filesystem = static::getContainer()->get(SourceResolver::class)->filesystemForManifest($manifest);

        static::assertSame(self::OTHER_APP_FIXTURE, $filesystem->location);
    }

    public function testTransactionOpenWithoutClose(): void
    {
        $this->expectExceptionObject(new ExpectationFailedException(
            'The previous test case\'s transaction was not closed properly.
            This may affect following Tests in an unpredictable manner!
            Previous Test case: ' . (new \ReflectionClass($this))->getName() . '::' . static::$lastTestCase
        ));
        static::startTransactionBefore();
    }
}
