<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Demodata\Faker;

use Faker\Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Demodata\Faker\Commerce;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Commerce::class)]
class CommerceTest extends TestCase
{
    #[TestDox('customFieldSet() returns a valid custom field name')]
    public function testCustomFieldSetIsAValidCustomFieldName(): void
    {
        $setName = (new Commerce(Factory::create()))->customFieldSet();

        // the demo data generator prefixes its custom field names with the set name
        static::assertMatchesRegularExpression(CustomFieldService::CUSTOM_FIELD_NAME_PATTERN, $setName);
    }
}
