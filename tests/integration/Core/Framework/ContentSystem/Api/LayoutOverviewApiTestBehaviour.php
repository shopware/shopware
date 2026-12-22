<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use Shopware\Core\Framework\Log\Package;

/**
 * Sends the requests of the integration tests of the Admin API routes of the Layout overview as a user with exactly the
 * privileges a test names, and checks the answers against the Admin API schema.
 *
 * The using class must use `AdminFunctionalTestBehaviour`.
 *
 * @internal
 */
#[Package('framework')]
trait LayoutOverviewApiTestBehaviour
{
    /**
     * Replaces the default admin browser with one authenticated as a non-admin user holding exactly $privileges, so
     * every later request in the test runs through the route ACL.
     *
     * @param list<string> $privileges
     */
    private function actAs(array $privileges): void
    {
        $this->resetBrowser();
        $this->getBrowser(true, [], $privileges);
    }

    /**
     * @return array<string, mixed> the first error of the response
     */
    private function getError(int $status): array
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0];
    }

    /**
     * Validates the body of the last response against the schema of the `200` response of the route in `$schemaFile`,
     * a file of the paths of the Admin API schema.
     */
    private function assertResponseMatchesSchema(string $schemaFile, string $path, string $method): void
    {
        $content = file_get_contents(__DIR__ . '/../../../../../../src/Core/Framework/Api/ApiDefinition/Generator/Schema/AdminApi/paths/' . $schemaFile);
        static::assertNotFalse($content);
        $document = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        // The schema of a response can refer to the schemas of the document, so they are next to it.
        $schema = Helper::toJSON([
            ...$document['paths'][$path][$method]['responses']['200']['content']['application/json']['schema'],
            ...(isset($document['components']) ? ['components' => $document['components']] : []),
        ]);
        static::assertIsObject($schema);
        $body = json_decode((string) $this->getBrowser()->getResponse()->getContent(), false, flags: \JSON_THROW_ON_ERROR);

        static::assertNull((new Validator())->validate($body, $schema)->error(), $method . ' ' . $path);
    }
}
