<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Newsletter\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Content\Newsletter\Aggregate\NewsletterRecipient\NewsletterRecipientCollection;
use Shopware\Core\Content\Newsletter\Aggregate\NewsletterRecipient\NewsletterRecipientEntity;
use Shopware\Core\Content\Newsletter\Event\NewsletterConfirmEvent;
use Shopware\Core\Content\Newsletter\Extension\NewsletterConfirmRouteExtension;
use Shopware\Core\Content\Newsletter\SalesChannel\NewsletterConfirmRoute;
use Shopware\Core\Content\Newsletter\SalesChannel\NewsletterSubscribeRoute;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SalesChannel\SuccessResponse;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(NewsletterConfirmRoute::class)]
class NewsletterConfirmRouteTest extends TestCase
{
    private const EMAIL = 'subscriber@example.com';

    /**
     * @var StaticEntityRepository<NewsletterRecipientCollection>
     */
    private StaticEntityRepository $repository;

    private CollectingEventDispatcher $events;

    private EventDispatcher $extensions;

    private NewsletterConfirmRoute $route;

    protected function setUp(): void
    {
        $this->repository = StaticEntityRepository::of(NewsletterRecipientCollection::class);
        $this->events = new CollectingEventDispatcher();
        $this->extensions = new EventDispatcher();
        $this->route = new NewsletterConfirmRoute(
            $this->repository,
            new DataValidator(Validation::createValidator()),
            $this->events,
            static::createStub(ClockInterface::class),
            new ExtensionDispatcher($this->extensions),
        );
    }

    public function testPublishesExtension(): void
    {
        $dataBag = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $response = new SuccessResponse();

        $this->extensions->addListener('newsletter-confirm-route.confirm.pre', static function (NewsletterConfirmRouteExtension $extension) use ($dataBag, $context, $response): void {
            static::assertSame(['dataBag' => $dataBag, 'context' => $context], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        static::assertSame($response, $this->route->confirmWithResponse($dataBag, $context));
    }

    public function testRepeatedConfirmationIsIdempotent(): void
    {
        $recipient = $this->createRecipient(NewsletterSubscribeRoute::STATUS_OPT_IN, new \DateTimeImmutable('2026-01-01'));
        $this->repository->searches[] = new NewsletterRecipientCollection([$recipient]);
        $data = new RequestDataBag([
            'hash' => $recipient->getHash(),
            'em' => Hasher::hash($recipient->getEmail(), 'sha1'),
        ]);

        $response = $this->route->confirmWithResponse($data, Generator::generateSalesChannelContext());

        static::assertTrue($response->getObject()->get('success'));
        static::assertSame([], $this->repository->updates);
        static::assertSame([], $this->events->getEventsOfClass(NewsletterConfirmEvent::class));
    }

    #[DataProvider('invalidConfirmationProvider')]
    public function testRejectsInvalidConfirmation(string $status, ?string $emailHash, ?\DateTimeImmutable $confirmedAt): void
    {
        $recipient = $this->createRecipient($status, $confirmedAt);
        $this->repository->searches[] = new NewsletterRecipientCollection([$recipient]);
        $data = new RequestDataBag(['hash' => $recipient->getHash(), 'em' => $emailHash]);

        $this->expectException(ConstraintViolationException::class);
        $this->route->confirmWithResponse($data, Generator::generateSalesChannelContext());
    }

    public static function invalidConfirmationProvider(): \Generator
    {
        $emailHash = Hasher::hash(self::EMAIL, 'sha1');
        $confirmedAt = new \DateTimeImmutable('2026-01-01');

        yield 'wrong email hash' => [NewsletterSubscribeRoute::STATUS_OPT_IN, 'invalid', $confirmedAt];
        yield 'missing email hash' => [NewsletterSubscribeRoute::STATUS_OPT_IN, null, $confirmedAt];
        yield 'unsubscribed recipient' => [NewsletterSubscribeRoute::STATUS_OPT_OUT, $emailHash, $confirmedAt];
        yield 'direct subscription' => [NewsletterSubscribeRoute::STATUS_DIRECT, $emailHash, null];
    }

    private function createRecipient(string $status, ?\DateTimeImmutable $confirmedAt): NewsletterRecipientEntity
    {
        $recipient = new NewsletterRecipientEntity();
        $recipient->setId(Uuid::randomHex());
        $recipient->setHash(Uuid::randomHex());
        $recipient->setEmail(self::EMAIL);
        $recipient->setStatus($status);
        if ($confirmedAt !== null) {
            $recipient->setConfirmedAt($confirmedAt);
        }

        return $recipient;
    }
}
