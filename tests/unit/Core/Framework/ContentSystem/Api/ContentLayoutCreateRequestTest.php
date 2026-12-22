<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutCreateRequest;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutCreateRequest::class)]
class ContentLayoutCreateRequestTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c';

    #[DataProvider('validRequestProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAValidRequest(ContentLayoutCreateRequest $request): void
    {
        static::assertSame([], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutCreateRequest}>
     */
    public static function validRequestProvider(): iterable
    {
        yield 'a product template with a name' => [new ContentLayoutCreateRequest('Product Detail', 'product')];
        yield 'a category template with a name' => [new ContentLayoutCreateRequest('Sale category', 'category')];
        yield 'a page with a name, a URL and a sales channel' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale', [self::SALES_CHANNEL_ID])];
        yield 'a name of 255 characters between spaces' => [new ContentLayoutCreateRequest(' ' . str_repeat('a', 255) . ' ', 'product')];
        yield 'a page whose URL has 255 characters between spaces' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', ' ' . str_repeat('a', 255) . ' ', [self::SALES_CHANNEL_ID])];
        yield 'a page with the most sales channels a list has' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale', self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST))];
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutCreateRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutCreateRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'an empty name' => [new ContentLayoutCreateRequest('', 'product'), 'name'];
        yield 'a name of only spaces' => [new ContentLayoutCreateRequest('   ', 'category'), 'name'];
        yield 'a name longer than 255 characters' => [new ContentLayoutCreateRequest(str_repeat('a', 256), 'product'), 'name'];
        yield 'a kind that is neither a template nor a page' => [new ContentLayoutCreateRequest('Blog post', 'none'), 'kind'];
        yield 'a page without a URL' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', null, [self::SALES_CHANNEL_ID]), 'url'];
        yield 'a page whose URL is only spaces' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', ' ', [self::SALES_CHANNEL_ID]), 'url'];
        yield 'a page whose URL is longer than 255 characters' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', str_repeat('a', 256), [self::SALES_CHANNEL_ID]), 'url'];
        yield 'a page without sales channels' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale'), 'salesChannelIds'];
        yield 'a page with an empty list of sales channels' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale', []), 'salesChannelIds'];
        yield 'a page with a sales channel id that is no id' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale', ['madame-pinsel']), 'salesChannelIds[0]'];
        yield 'a page that names a sales channel twice' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale', [self::SALES_CHANNEL_ID, self::SALES_CHANNEL_ID]), 'salesChannelIds'];
        yield 'a page with more sales channels than a list has' => [new ContentLayoutCreateRequest('Winter sale', 'landing_page', 'winter-sale', self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST + 1)), 'salesChannelIds'];
        yield 'a template with a URL' => [new ContentLayoutCreateRequest('Product Detail', 'product', 'winter-sale'), 'url'];
        yield 'a template with sales channels' => [new ContentLayoutCreateRequest('Product Detail', 'category', null, [self::SALES_CHANNEL_ID]), 'salesChannelIds'];
    }

    /**
     * @return list<string> as many different ids
     */
    private static function createIds(int $count): array
    {
        return array_map(static fn (int $number): string => str_pad(dechex($number), 32, '0', \STR_PAD_LEFT), range(1, $count));
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutCreateRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)));
    }
}
