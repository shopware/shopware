<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\EventListener;

use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPUnit\Metadata\Api\DataProvider as DataProviderObject;
use Shopware\Core\Framework\Api\EventListener\ErrorResponseFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\System\NumberRange\NumberRangeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ErrorResponseFactory::class)]
class ErrorResponseFactoryTest extends TestCase
{
    #[DataProvider('getResponseFromExceptionProvider')]
    public function testStackTraceForExceptionInDebugMode(\Exception $exception): void
    {
        $factory = new ErrorResponseFactory();
        $response = $factory->getResponseFromException($exception, true);

        $data = null;
        if ($response->getContent()) {
            $data = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        }

        $errors = $data['errors'];
        static::assertCount(1, $errors);
        static::assertSame($exception->getMessage(), $errors[0]['detail']);

        $stack = $exception instanceof ShopwareHttpException
            ? $data['errors'][0]['trace']
            : $data['errors'][0]['meta']['trace'];

        $expectedStackTrace = [
            [
                'class' => self::class,
                'function' => 'getResponseFromExceptionProvider',
            ],
            [
                'class' => DataProviderObject::class,
                'function' => 'dataProvidedByMethods',
            ],
            [
                'class' => DataProviderObject::class,
                'function' => 'providedData',
            ],
        ];

        if ($exception instanceof ShopwareHttpException) {
            array_unshift($expectedStackTrace, [
                'class' => NumberRangeException::class,
                'function' => 'noConfigurationForEntity',
            ]);
        }

        foreach ($expectedStackTrace as $index => $trace) {
            static::assertSame($trace['class'], $stack[$index]['class']);
            static::assertSame($trace['function'], $stack[$index]['function']);
        }
    }

    #[DataProvider('getResponseFromExceptionProvider')]
    public function testNoStackTraceForExceptionNotInDebugMode(\Exception $exception): void
    {
        $factory = new ErrorResponseFactory();

        $response = $factory->getResponseFromException(new \Exception('test'));
        $data = null;
        if ($response->getContent()) {
            $data = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        }

        if ($exception instanceof ShopwareHttpException) {
            static::assertArrayNotHasKey('trace', $data['errors'][0]);

            return;
        }

        static::assertArrayNotHasKey('meta', $data['errors'][0]);
        if (isset($data['errors'][0]['meta']['trace'])) {
            static::assertArrayNotHasKey('trace', $data['errors'][0]['meta']);
        }
    }

    public static function getResponseFromExceptionProvider(): \Generator
    {
        $message = 'this is an error';

        yield 'exception' => [new \Exception($message)];
        yield 'http exception' => [new HttpException(500)];
        yield 'domain exception' => [NumberRangeException::noConfigurationForEntity($message)];
    }

    public function testItTransformsRegularExceptionsToJson(): void
    {
        $exceptionDetail = 'this is a regular exception';

        $errorResponseFactory = new ErrorResponseFactory();
        $response = $errorResponseFactory->getResponseFromException(new \Exception($exceptionDetail, 5));
        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(500, $response->getStatusCode());
        static::assertSame([
            'errors' => [
                [
                    'code' => '5',
                    'status' => '500',
                    'title' => 'Internal Server Error',
                    'detail' => $exceptionDetail,
                ],
            ],
        ], $responseBody);
    }

    public function testOAuthExceptionCarriesTheOAuthErrorMembers(): void
    {
        $response = (new ErrorResponseFactory())->getResponseFromException(OAuthServerException::invalidGrant('The code was redeemed.'));
        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(400, $response->getStatusCode());
        static::assertSame([
            'errors' => [
                [
                    'code' => '10',
                    'status' => '400',
                    'title' => 'The provided authorization grant (e.g., authorization code, resource owner credentials) or refresh token is invalid, expired, revoked, does not match the redirection URI used in the authorization request, or was issued to another client.',
                    'detail' => 'The code was redeemed.',
                ],
            ],
            'error' => 'invalid_grant',
            'error_description' => 'The provided authorization grant (e.g., authorization code, resource owner credentials) or refresh token is invalid, expired, revoked, does not match the redirection URI used in the authorization request, or was issued to another client.',
            'hint' => 'The code was redeemed.',
        ], $responseBody);
    }

    public function testConvertExceptionToErrorCoversUnitEnum(): void
    {
        $exception = new EnumMetaShopwareHttpException(['paramOne' => 1, 'paramTwo' => 2]);

        $errorResponseFactory = new ErrorResponseFactory();
        // A non-backed enum has no JSON representation, so serializing the response only works
        // because the factory converted the enum to its class name beforehand.
        $response = $errorResponseFactory->getResponseFromException($exception, true);
        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(TestEnum::class, $responseBody['errors'][0]['meta']['enumValue']);
    }

    public function testItOverridesWithStatusCodeFromHttpException(): void
    {
        $exceptionDetail = 'this is a regular exception';

        $errorResponseFactory = new ErrorResponseFactory();
        $response = $errorResponseFactory->getResponseFromException(new HttpException(418, $exceptionDetail));

        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(418, $response->getStatusCode());
        static::assertSame([
            'errors' => [
                [
                    'code' => '0',
                    'status' => '418',
                    'title' => Response::$statusTexts[418],
                    'detail' => $exceptionDetail,
                ],
            ],
        ], $responseBody);
    }

    public function testItResolvesExceptionsRecursive(): void
    {
        $exceptionDetail = 'this is a regular exception';

        $errorResponseFactory = new ErrorResponseFactory();
        $response = $errorResponseFactory->getResponseFromException(new HttpException(418, $exceptionDetail, new HttpException(500, 'im nested')), true);

        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $meta = $responseBody['errors'][0]['meta'];
        unset($meta['previous'][0]['meta']);

        static::assertNotNull($meta);
        static::assertSame([
            [
                'code' => '0',
                'status' => '500',
                'title' => Response::$statusTexts[500],
                'detail' => 'im nested',
            ],
        ], $meta['previous']);

        unset($responseBody['errors'][0]['meta']);
        static::assertSame(418, $response->getStatusCode());
        static::assertSame([
            [
                'code' => '0',
                'status' => '418',
                'title' => Response::$statusTexts[418],
                'detail' => $exceptionDetail,
            ],
        ], $responseBody['errors']);
    }

    public function testItUnwindsShopwareHttpException(): void
    {
        $params = [
            'paramOne' => '1',
            'paramTwo' => '2',
        ];

        $simpleHttpException = new SimpleShopwareHttpException($params);
        $errorResponseFactory = new ErrorResponseFactory();
        $response = $errorResponseFactory->getResponseFromException($simpleHttpException);
        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(418, $response->getStatusCode());
        static::assertEquals([
            'errors' => [
                [
                    'code' => SimpleShopwareHttpException::EXCEPTION_CODE,
                    'status' => '418',
                    'title' => Response::$statusTexts[Response::HTTP_I_AM_A_TEAPOT],
                    'detail' => 'this is param 1: 1 and this is param 2: 2',
                    'meta' => [
                        'parameters' => $params,
                    ],
                ],
            ],
        ], $responseBody);
    }

    public function testWriteExceptionConvertsNormalExceptionCorrectly(): void
    {
        $errorResponseFactory = new ErrorResponseFactory();
        $normalException = new \Exception('this is regular exception');

        $errorFromWrite = $errorResponseFactory->getResponseFromException((new WriteException())->add($normalException));
        $errorRaw = $errorResponseFactory->getResponseFromException($normalException);

        static::assertSame($errorFromWrite->getContent(), $errorRaw->getContent());
    }

    public function testWriteExceptionConvertsHttpExceptionCorrectly(): void
    {
        $errorResponseFactory = new ErrorResponseFactory();
        $httpException = new HttpException(418, 'with other message');

        $errorFromWrite = $errorResponseFactory->getResponseFromException((new WriteException())->add($httpException));
        $errorRaw = $errorResponseFactory->getResponseFromException($httpException);

        static::assertSame($errorFromWrite->getContent(), $errorRaw->getContent());
    }

    public function testWriteExceptionConvertsShopwareHttpExceptionCorrectly(): void
    {
        $errorResponseFactory = new ErrorResponseFactory();

        $shopwareHttpException = new SimpleShopwareHttpException(['paramOne' => 1, 'paramTwo' => 2]);
        $errorFromWrite = $errorResponseFactory->getResponseFromException((new WriteException())->add($shopwareHttpException));
        $errorRaw = $errorResponseFactory->getResponseFromException($shopwareHttpException);

        static::assertSame($errorFromWrite->getContent(), $errorRaw->getContent());
    }

    public function testYieldDoesNotOverrideErrors(): void
    {
        $simpleShopwareHttpException = new SimpleShopwareHttpException(['paramOne' => 1, 'paramTwo' => 2]);
        $writeException = (new WriteException())
            ->add(
                (new WriteException())
                    ->add($simpleShopwareHttpException)
                    ->add($simpleShopwareHttpException)
            )->add(
                (new WriteException())
                    ->add($simpleShopwareHttpException)
                    ->add($simpleShopwareHttpException)
            );

        $errorResponseFactory = new ErrorResponseFactory();
        $response = $errorResponseFactory->getResponseFromException($writeException);
        $convertedShopwareHttpException = $errorResponseFactory->getErrorsFromException($simpleShopwareHttpException)[0];

        $responseBody = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertCount(4, $responseBody['errors']);
        static::assertSame([
            $convertedShopwareHttpException,
            $convertedShopwareHttpException,
            $convertedShopwareHttpException,
            $convertedShopwareHttpException,
        ], $responseBody['errors']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUtf8SequencesProvider(): iterable
    {
        yield 'Invalid 2 Octet Sequence' => ["\xc3\x28"];
        yield 'Invalid Sequence Identifier' => ["\xa0\xa1"];
        yield 'Invalid 3 Octet Sequence (in 2nd Octet)' => ["\xe2\x28\xa1"];
        yield 'Invalid 3 Octet Sequence (in 3rd Octet)' => ["\xe2\x82\x28"];
        yield 'Invalid 4 Octet Sequence (in 2nd Octet)' => ["\xf0\x28\x8c\xbc"];
        yield 'Invalid 4 Octet Sequence (in 3rd Octet)' => ["\xf0\x90\x28\xbc"];
        yield 'Invalid 4 Octet Sequence (in 4th Octet)' => ["\xf0\x28\x8c\x28"];
    }

    #[DataProvider('invalidUtf8SequencesProvider')]
    public function testInvalidUtf8CharactersShouldNotThrow(string $invalid): void
    {
        $prefix = 'valid prefix';
        $suffix = 'valid suffix';
        $exception = new \RuntimeException($prefix . $invalid . $suffix);

        $factory = new ErrorResponseFactory();
        $response = $factory->getResponseFromException($exception);
        $json = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('errors', $json);
        static::assertArrayHasKey(0, $json['errors']);
        static::assertArrayHasKey('detail', $json['errors'][0]);

        static::assertStringStartsWith($prefix, $json['errors'][0]['detail']);
        static::assertStringEndsWith($suffix, $json['errors'][0]['detail']);
    }

    #[DataProvider('traceArgumentProvider')]
    public function testTraceArgumentsAreConvertedToValidJsonStrings(string $argument, string $expected): void
    {
        // The trace only carries arguments when PHP is told to record them.
        $ignoreArgs = \ini_set('zend.exception_ignore_args', '0');

        try {
            $exception = self::createExceptionWith($argument);
        } finally {
            \ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $response = (new ErrorResponseFactory())->getResponseFromException($exception, true);
        $json = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame([$expected], $json['errors'][0]['meta']['trace'][0]['args']);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function traceArgumentProvider(): \Generator
    {
        yield 'a binary id is replaced by its hex form' => [
            "\x01\x9a\x4e\x2b\x1c\x97\x13\x88\x66\xa4\x42\xb0\x59\x87\x65\x10",
            'ATTENTION: Converted binary string by the "' . ErrorResponseFactory::class . '": 019a4e2b1c97138866a442b059876510',
        ];

        yield 'an ISO-8859-1 string is converted to UTF-8' => ["caf\xe9", 'café'];

        yield 'a printable string with 16 characters is kept' => ['0123456789abcdef', '0123456789abcdef'];

        yield 'a UTF-8 string is kept' => ['café', 'café'];
    }

    public function testResourceValueShouldNotThrow(): void
    {
        $fileResource = false;
        try {
            $closedFileResource = \tmpfile();
            static::assertTrue(\is_resource($closedFileResource));
            fclose($closedFileResource);

            $fileResource = \tmpfile();
            static::assertTrue(\is_resource($fileResource));

            $exception = new SimpleShopwareHttpException([
                'normal' => 'value',
                'resource' => $fileResource,
                'closed_resource' => $closedFileResource,
            ]);

            $factory = new ErrorResponseFactory();
            // might throw a InvalidArgumentException: Type is not supported
            // because a resource was passed to json_encode
            $response = $factory->getResponseFromException($exception);
            static::assertSame(Response::HTTP_I_AM_A_TEAPOT, $response->getStatusCode());
        } finally {
            if ($fileResource) {
                fclose($fileResource);
            }
        }
    }

    private static function createExceptionWith(string $argument): \RuntimeException
    {
        return new \RuntimeException(\sprintf('Failed with an argument of %d bytes.', \strlen($argument)));
    }
}

/**
 * @internal
 */
class SimpleShopwareHttpException extends ShopwareHttpException
{
    final public const EXCEPTION_CODE = 'FRAMEWORK__TEST_EXCEPTION';
    final public const EXCEPTION_MESSAGE = 'this is param 1: {{ paramOne }} and this is param 2: {{ paramTwo }}';

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(array $params)
    {
        parent::__construct(self::EXCEPTION_MESSAGE, $params);
    }

    public function getErrorCode(): string
    {
        return self::EXCEPTION_CODE;
    }

    public function getStatusCode(): int
    {
        return Response::HTTP_I_AM_A_TEAPOT;
    }
}

/**
 * Exposes a \UnitEnum in the error meta data, so that the enum conversion of the
 * ErrorResponseFactory can be observed through the public error API.
 *
 * @internal
 */
class EnumMetaShopwareHttpException extends SimpleShopwareHttpException
{
    public function getErrors(bool $withTrace = false): \Generator
    {
        foreach (parent::getErrors($withTrace) as $error) {
            $error['meta']['enumValue'] = TestEnum::FOO;

            /** @phpstan-ignore generator.valueType (Adding the undocumented meta value for testing purpose) */
            yield $error;
        }
    }
}

/**
 * @internal
 */
enum TestEnum
{
    case FOO;
}
