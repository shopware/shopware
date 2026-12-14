<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Util\Base64;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class CompressedCriteriaRequestListenerTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    #[DataProvider('apiProvider')]
    public function testCompressedGetCriteriaKeepsItsPrecedenceBeforeNextMajor(bool $storeApi): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $browser = $storeApi ? $this->getSalesChannelBrowser() : $this->getBrowser();
        $path = $storeApi ? '/store-api/currency' : '/api/language';
        $parameters = ['ids' => [$storeApi ? Defaults::CURRENCY : Defaults::LANGUAGE_SYSTEM], 'limit' => 1];
        $browser->request('GET', $path, $parameters);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $expected = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $compressed = gzencode(json_encode($parameters, \JSON_THROW_ON_ERROR));
        static::assertNotFalse($compressed);

        $browser->request('GET', $path, ['limit' => 10, '_criteria' => Base64::urlEncode($compressed)]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $actual = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame($storeApi ? $expected : $expected['data'], $storeApi ? $actual : $actual['data']);
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the compressed GET criteria support.
     */
    #[DataProvider('apiProvider')]
    public function testCompressedGetCriteriaIsRejectedInNextMajor(bool $storeApi): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        $browser = $storeApi ? $this->getSalesChannelBrowser() : $this->getBrowser();
        $compressed = gzencode('{"limit":1}');
        static::assertNotFalse($compressed);

        $browser->request('GET', $storeApi ? '/store-api/currency' : '/api/language', ['_criteria' => Base64::urlEncode($compressed)]);

        static::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(DataAbstractionLayerException::INVALID_COMPRESSED_CRITERIA_PARAMETER, $data['errors'][0]['code']);
    }

    #[DataProvider('replacementProvider')]
    public function testPlainGetAndJsonBodiesRemainSupported(bool $storeApi, string $method): void
    {
        $browser = $storeApi ? $this->getSalesChannelBrowser() : $this->getBrowser();
        $path = $storeApi ? '/store-api/currency' : ($method === 'GET' ? '/api/language' : '/api/search/language');
        $id = $storeApi ? Defaults::CURRENCY : Defaults::LANGUAGE_SYSTEM;
        $parameters = ['ids' => [$id], 'limit' => 1];
        if ($method === 'GET') {
            $browser->request($method, $path, $parameters);
        } else {
            $browser->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($parameters, \JSON_THROW_ON_ERROR));
        }

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $entities = $storeApi ? $data : $data['data'];
        static::assertCount(1, $entities);
        static::assertSame($id, $entities[0]['id']);
    }

    public static function apiProvider(): \Generator
    {
        yield 'Admin API entity criteria' => [false];
        yield 'Store API compressed query expansion' => [true];
    }

    public static function replacementProvider(): \Generator
    {
        yield 'Admin API plain GET' => [false, 'GET'];
        yield 'Admin API POST JSON body' => [false, 'POST'];
        yield 'Admin API QUERY JSON body' => [false, 'QUERY'];
        yield 'Store API plain GET' => [true, 'GET'];
        yield 'Store API POST JSON body' => [true, 'POST'];
        yield 'Store API QUERY JSON body' => [true, 'QUERY'];
    }
}
