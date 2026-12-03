<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\MutationTarget;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MutationTarget::class)]
class MutationTargetTest extends TestCase
{
    private const DRAFT = '0123456789abcdef0123456789abcdef';

    private const HEAD = 'fedcba9876543210fedcba9876543210';

    #[TestDox('without a draft the live layout is the target, guarded by the live revision it names')]
    public function testWithoutDraftTargetsTheLiveLayout(): void
    {
        $target = MutationTarget::fromRequest(null, self::HEAD);

        static::assertFalse($target->isDraft());
        static::assertSame(self::HEAD, $target->expectedHeadRevisionId);
    }

    #[TestDox('a draft id makes the draft the target, guarded by its head')]
    public function testDraftIdTargetsTheDraft(): void
    {
        $target = MutationTarget::fromRequest(self::DRAFT, self::HEAD);

        static::assertTrue($target->isDraft());
        static::assertSame(self::DRAFT, $target->draftId);
        static::assertSame(self::HEAD, $target->expectedHeadRevisionId);
    }

    #[TestDox('every target requires the head token')]
    public function testEveryTargetRequiresTheHeadToken(): void
    {
        $this->expectExceptionObject(RoutingException::missingRequestParameter('expectedHeadRevisionId'));

        MutationTarget::fromRequest(null, null);
    }

    #[TestDox('a draft-only target requires the draft id')]
    public function testADraftOnlyTargetRequiresTheDraftId(): void
    {
        $this->expectExceptionObject(RoutingException::missingRequestParameter('draftId'));

        MutationTarget::draftFromRequest(null, self::HEAD);
    }

    #[DataProvider('malformedIds')]
    #[TestDox('$_dataName is a bad request, not a conflict')]
    public function testAMalformedIdIsABadRequest(?string $draftId, string $expectedHeadRevisionId, string $field, string $value): void
    {
        $this->expectExceptionObject(ContentSystemException::invalidRevisionId($field, $value));

        MutationTarget::fromRequest($draftId, $expectedHeadRevisionId);
    }

    /**
     * @return iterable<string, array{?string, string, string, string}>
     */
    public static function malformedIds(): iterable
    {
        yield 'an upper-case head token' => [null, strtoupper(self::HEAD), 'expectedHeadRevisionId', strtoupper(self::HEAD)];
        yield 'a head token with a trailing newline' => [null, self::HEAD . "\n", 'expectedHeadRevisionId', self::HEAD . "\n"];
        yield 'an upper-case draft id' => [strtoupper(self::DRAFT), self::HEAD, 'draftId', strtoupper(self::DRAFT)];
    }
}
