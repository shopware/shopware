<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Rules;

use Danger\Context;
use Danger\Struct\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\StaticAnalyze\Danger\Rules\RectorUsesProjectPhpStan;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Stub\StubFile;
use Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Stub\StubPlatform;
use Shopware\Tests\Unit\Core\DevOps\StaticAnalyze\Danger\Stub\StubPullRequest;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RectorUsesProjectPhpStan::class)]
class RectorUsesProjectPhpStanTest extends TestCase
{
    /**
     * @param array<string, mixed> $composer
     */
    #[DataProvider('composerFileProvider')]
    public function testRectorHasToReplacePhpStan(string $fileName, string $status, array $composer, bool $fails): void
    {
        $context = new Context(new StubPlatform(new StubPullRequest([
            new StubFile($fileName, $status, (string) json_encode($composer)),
        ])));

        (new RectorUsesProjectPhpStan())($context);

        static::assertCount($fails ? 1 : 0, $context->getFailures());
        static::assertSame($fails, $context->hasReports());
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, bool}>
     */
    public static function composerFileProvider(): iterable
    {
        yield 'rector replacing phpstan passes' => ['vendor-bin/rector/composer.json', File::STATUS_MODIFIED, ['replace' => ['phpstan/phpstan' => '*']], false];
        yield 'rector with a phpstan of its own fails' => ['vendor-bin/rector/composer.json', File::STATUS_MODIFIED, ['require-dev' => ['phpstan/phpstan' => '2.3.7']], true];
        yield 'rector without any phpstan entry fails' => ['vendor-bin/rector/composer.json', File::STATUS_MODIFIED, ['require-dev' => ['rector/rector' => '2.9.2']], true];
        yield 'other composer files are not checked' => ['composer.json', File::STATUS_MODIFIED, ['require-dev' => ['phpstan/phpstan' => '2.3.7']], false];
        yield 'a removed rector composer file is not checked' => ['vendor-bin/rector/composer.json', File::STATUS_REMOVED, [], false];
    }
}
