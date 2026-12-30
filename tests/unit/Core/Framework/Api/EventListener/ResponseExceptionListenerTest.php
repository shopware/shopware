<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\EventListener;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\EventListener\ResponseExceptionListener;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ResponseExceptionListener::class)]
class ResponseExceptionListenerTest extends TestCase
{
    #[DataProvider('sensitiveRequests')]
    public function testInputValueAndTraceAreRedactedOnlyForSensitiveRequests(bool $sensitive): void
    {
        $violation = new ConstraintViolation('Too short.', null, ['{{ limit }}' => 8, '{{ value }}' => 'input'], null, 'field', 'input');
        $event = $this->createEvent(new WriteConstraintViolationException(new ConstraintViolationList([$violation])), 'application/json');
        $event->getRequest()->attributes->set(PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST, $sensitive);

        (new ResponseExceptionListener(debug: true))->onKernelException($event);

        $response = $event->getResponse();
        static::assertNotNull($response);

        $error = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['errors'][0];

        static::assertSame(8, $error['meta']['parameters']['{{ limit }}']);
        static::assertSame(!$sensitive, \array_key_exists('{{ value }}', $error['meta']['parameters']));
        static::assertSame(!$sensitive, \array_key_exists('trace', $error));
        static::assertSame($sensitive, $response->headers->hasCacheControlDirective('no-store'));
    }

    public static function sensitiveRequests(): \Generator
    {
        yield 'ordinary request retains diagnostics' => [false];
        yield 'credential-bearing request redacts diagnostics' => [true];
    }

    public function testOtherExceptionsKeepTheirMessage(): void
    {
        $event = $this->createEvent(new \RuntimeException('Something went wrong'));

        (new ResponseExceptionListener(false))->onKernelException($event);

        $response = $event->getResponse();
        static::assertNotNull($response);
        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        static::assertFalse($response->headers->hasCacheControlDirective('no-store'));
        static::assertSame([
            'errors' => [
                [
                    'code' => '0',
                    'status' => '500',
                    'title' => 'Internal Server Error',
                    'detail' => 'Something went wrong',
                ],
            ],
        ], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testSalesChannelRequestsAreLeftToTheStorefront(): void
    {
        $request = new Request();
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST, true);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST, true);

        $event = new ExceptionEvent(static::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('failed'));

        (new ResponseExceptionListener(false))->onKernelException($event);

        static::assertNull($event->getResponse());
    }

    private function createEvent(\Throwable $exception, ?string $accept = null): ExceptionEvent
    {
        $request = new Request();

        if ($accept !== null) {
            $request->headers->set('Accept', $accept);
        }

        return new ExceptionEvent(static::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
