<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\ConfigJsonFieldAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ConfigJsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ConfigJsonFieldAccessorBuilder::class)]
class ConfigJsonFieldAccessorBuilderTest extends TestCase
{
    public function testAccessorIdentifiesDateTimeBelowTheStorageKey(): void
    {
        $builder = new ConfigJsonFieldAccessorBuilder(static::createStub(Connection::class));

        $field = new ConfigJsonField('config', 'config', [new DateTimeField('date', 'date')]);

        static::assertTrue($builder->isDateTimeAccessor($field, 'config.date'));
    }

    public function testDoesNotIdentifyOtherJsonFields(): void
    {
        $builder = new ConfigJsonFieldAccessorBuilder(static::createStub(Connection::class));

        $field = new JsonField('config', 'config', [new DateTimeField('date', 'date')]);

        static::assertFalse($builder->isDateTimeAccessor($field, 'config.date'));
    }
}
