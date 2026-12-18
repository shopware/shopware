<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\AttachElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\BindElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\DuplicateElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\InsertElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\InsertPresetRequest;
use Shopware\Core\Framework\ContentSystem\Api\MapPropertyRequest;
use Shopware\Core\Framework\ContentSystem\Api\MoveElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\RemoveElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\ReplaceElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\TranslateElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\UnmapPropertyRequest;
use Shopware\Core\Framework\ContentSystem\Api\UnwrapElementRequest;
use Shopware\Core\Framework\ContentSystem\Api\UpdateElementPropertiesRequest;
use Shopware\Core\Framework\ContentSystem\Api\UpdateRootAssociationsRequest;
use Shopware\Core\Framework\ContentSystem\Api\WrapElementsRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The request payload mapper denormalizes a body through the serializer and answers a missing constructor argument
 * with a 400, so every draft envelope refuses a body without `rootAssociations`.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(AttachElementRequest::class)]
#[CoversClass(BindElementRequest::class)]
#[CoversClass(DuplicateElementRequest::class)]
#[CoversClass(InsertElementRequest::class)]
#[CoversClass(InsertPresetRequest::class)]
#[CoversClass(MapPropertyRequest::class)]
#[CoversClass(MoveElementRequest::class)]
#[CoversClass(RemoveElementRequest::class)]
#[CoversClass(ReplaceElementRequest::class)]
#[CoversClass(TranslateElementRequest::class)]
#[CoversClass(UnmapPropertyRequest::class)]
#[CoversClass(UnwrapElementRequest::class)]
#[CoversClass(UpdateElementPropertiesRequest::class)]
#[CoversClass(UpdateRootAssociationsRequest::class)]
#[CoversClass(WrapElementsRequest::class)]
class DraftEnvelopeRootAssociationsTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function draftRequests(): iterable
    {
        foreach ([
            AttachElementRequest::class,
            BindElementRequest::class,
            DuplicateElementRequest::class,
            InsertElementRequest::class,
            InsertPresetRequest::class,
            MapPropertyRequest::class,
            MoveElementRequest::class,
            RemoveElementRequest::class,
            ReplaceElementRequest::class,
            TranslateElementRequest::class,
            UnmapPropertyRequest::class,
            UnwrapElementRequest::class,
            UpdateElementPropertiesRequest::class,
            UpdateRootAssociationsRequest::class,
            WrapElementsRequest::class,
        ] as $class) {
            yield $class => [$class];
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('draftRequests')]
    public function testRequiresTheRootAssociationList(string $class): void
    {
        try {
            (new Serializer([new ObjectNormalizer()]))->denormalize([], $class);
            static::fail($class . ' was built without a rootAssociations list');
        } catch (MissingConstructorArgumentsException $exception) {
            static::assertContains('rootAssociations', $exception->getMissingConstructorArguments());
        }
    }
}
