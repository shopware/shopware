<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\UpdateElementPropertiesRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The request payload mapper denormalizes a body through the serializer and answers a missing constructor argument
 * with a 400, so the envelope refuses a body without `rootAssociations`.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(UpdateElementPropertiesRequest::class)]
class UpdateElementPropertiesRequestRootAssociationsTest extends TestCase
{
    public function testRequiresTheRootAssociationList(): void
    {
        try {
            (new Serializer([new ObjectNormalizer()]))->denormalize([], UpdateElementPropertiesRequest::class);
            static::fail(UpdateElementPropertiesRequest::class . ' was built without a rootAssociations list');
        } catch (MissingConstructorArgumentsException $exception) {
            static::assertContains('rootAssociations', $exception->getMissingConstructorArguments());
        }
    }
}
