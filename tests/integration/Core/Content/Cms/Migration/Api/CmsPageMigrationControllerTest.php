<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\Migration\Api;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
class CmsPageMigrationControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    public function testAnswersTheMigratedLayoutWithoutSavingIt(): void
    {
        $pageId = $this->createPage();

        $this->getBrowser()->request('GET', $this->url($pageId));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(['name', 'rootSource', 'layout'], array_keys($body));
        static::assertSame('category', $body['rootSource']);
        static::assertSame('Sw:Grid:Container', $body['layout'][0]['component']);
    }

    public function testAnswers404ForAnUnknownPage(): void
    {
        $this->getBrowser()->request('GET', $this->url(Uuid::randomHex()));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        static::assertStringContainsString(CmsException::CMS_PAGE_NOT_FOUND, (string) $response->getContent());
    }

    public function testRequiresTheCmsPageReadPrivilege(): void
    {
        $pageId = $this->createPage();
        $this->resetBrowser();
        $this->getBrowser(true, [], []);

        $this->getBrowser()->request('GET', $this->url($pageId));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        static::assertStringContainsString(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, (string) $response->getContent());
        static::assertStringContainsString('cms_page:read', (string) $response->getContent());
    }

    private function url(string $pageId): string
    {
        return '/api/_action/cms/page/' . $pageId . '/content-layout';
    }

    private function createPage(): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('cms_page.repository')->create([[
            'id' => $id,
            'type' => 'product_list',
            'name' => 'Listing',
            'sections' => [[
                'type' => 'default',
                'position' => 0,
                'blocks' => [[
                    'type' => 'text',
                    'position' => 0,
                    'sectionPosition' => 'main',
                    'slots' => [['slot' => 'content', 'type' => 'text', 'config' => ['content' => ['source' => 'static', 'value' => '<p>Hello</p>']]]],
                ]],
            ]],
        ]], Context::createDefaultContext());

        return $id;
    }
}
