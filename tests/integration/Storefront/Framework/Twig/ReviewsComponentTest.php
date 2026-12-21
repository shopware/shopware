<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewCollection;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewEntity;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewResult;
use Shopware\Core\Content\Product\SalesChannel\Review\RatingMatrix;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * @internal
 */
#[Package('discovery')]
class ReviewsComponentTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * The single load is the whole point: the product page declares one reviews requirement as root-scoped
     * context, so every review element reads that one result instead of resolving the loader itself.
     */
    public function testProductPageLoadsReviewsOnceAsRootContext(): void
    {
        $definition = static::getContainer()->get(ProductContentLayoutDefinition::class);
        static::assertInstanceOf(ProductContentLayoutDefinition::class, $definition);

        $reviewRequirements = array_values(array_filter(
            $definition->getPageDataRequirements(),
            static fn (DataRequirement $requirement): bool => $requirement->source === 'product_review',
        ));

        static::assertCount(1, $reviewRequirements);
        static::assertSame('reviews', $reviewRequirements[0]->key);
    }

    /**
     * If any element grew its own resolvedBy binding it would load the reviews a second time, defeating the
     * shared root-scoped load. None of them may.
     */
    public function testNoReviewElementResolvesReviewsOnItsOwn(): void
    {
        foreach (['Sw:Product:Reviews', 'Sw:Product:ReviewSummary', 'Sw:Product:ReviewFilters', 'Sw:Product:ReviewIndicator'] as $type) {
            static::assertArrayNotHasKey('core:' . $type, $this->bindings()->all(), $type);
        }
    }

    public function testAllReviewElementsConsumeTheRootReviews(): void
    {
        $types = static::getContainer()->get(ContentSystemElementTypeRegistry::class);
        static::assertInstanceOf(AbstractContentSystemElementTypeRegistry::class, $types);

        foreach (['Sw:Product:Reviews', 'Sw:Product:ReviewSummary', 'Sw:Product:ReviewFilters', 'Sw:Product:ReviewIndicator'] as $type) {
            $reviews = $types->get($type)->properties()['reviews'] ?? null;
            static::assertNotNull($reviews, $type);

            $schemaType = $reviews->toSchema()['type'];
            static::assertIsString($schemaType, $type);
            static::assertStringContainsString('ProductReviewResult', $schemaType, $type);
        }
    }

    public function testReviewsElementRendersTheListAndLeavesSummaryAndFiltersToTheirSlots(): void
    {
        $entities = new ProductReviewCollection([
            $this->review(5.0, 'Great product', 'Really loved it'),
            $this->review(4.0, 'Pretty good', 'Works as described', 'Thanks for your feedback'),
        ]);

        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(five: 3, four: 1), $entities, total: 4, totalInCurrentLanguage: 4));

        static::assertStringContainsString('data-component="Sw:Product:Reviews"', $html);
        static::assertSame(2, substr_count($html, 'class="sw-product-reviews__item"'));
        static::assertStringContainsString('Great product', $html);
        static::assertStringContainsString('Works as described', $html);

        // Summary and filters are their own elements now, not part of this one.
        static::assertStringNotContainsString('sw-product-reviews__summary', $html);
        static::assertStringNotContainsString('js-reviews-sort', $html);
    }

    public function testReviewFormAsksGuestsToLogIn(): void
    {
        // Generator defaults to a logged-in customer, so a guest state has to be requested explicitly.
        $guest = new CustomerEntity();
        $guest->setId(Uuid::randomHex());
        $guest->setGuest(true);

        $result = $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0);
        $html = $this->render('Sw:Product:ReviewForm', $result, $guest);

        // The button opens a notice instead of jumping to the login page right away.
        static::assertStringContainsString('sw-product-review-form__trigger', $html);
        static::assertStringContainsString('data-bs-toggle="modal"', $html);
        static::assertStringContainsString('sw-product-review-form__modal--login', $html);
        static::assertStringContainsString('sw-product-review-form__login-text', $html);

        // From there a link leads to the login page, which returns guests to the product.
        static::assertStringContainsString('sw-product-review-form__login-link', $html);
        static::assertStringContainsString('redirectTo=frontend.detail.page', $html);
        static::assertStringContainsString(urlencode('redirectParameters[productId]') . '=' . $result->getProductId(), $html);

        // The form itself is only for logged-in customers.
        static::assertStringNotContainsString('sw-product-review-form__form', $html);
    }

    public function testReviewFormRendersTheFormForLoggedInCustomers(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setGuest(false);

        $html = $this->render('Sw:Product:ReviewForm', $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0), $customer);

        // The button opens the modal instead of linking to the login.
        static::assertStringNotContainsString('redirectTo=frontend.detail.page', $html);
        static::assertStringContainsString('data-bs-toggle="modal"', $html);
        static::assertStringContainsString('sw-product-review-form__modal', $html);

        // The AJAX form and its fields render for a logged-in customer.
        static::assertStringContainsString('sw-product-review-form__form', $html);
        static::assertStringContainsString('name="points"', $html);
        static::assertStringContainsString('name="title"', $html);
        static::assertStringContainsString('name="content"', $html);

        // The rating renders as the interactive star widget.
        static::assertStringContainsString('sw-form-star-rating', $html);
        static::assertStringContainsString('sw-form-star-rating__star', $html);
        static::assertStringContainsString('data-star-point="5"', $html);
    }

    public function testReviewFormInvitesToWriteTheFirstReview(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setGuest(false);

        $guest = new CustomerEntity();
        $guest->setId(Uuid::randomHex());
        $guest->setGuest(true);

        $withoutReviews = $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0);

        static::assertStringContainsString('sw-product-review-form__empty', $this->render('Sw:Product:ReviewForm', $withoutReviews, $customer));
        static::assertStringContainsString('sw-product-review-form__empty', $this->render('Sw:Product:ReviewForm', $withoutReviews, $guest));

        // A filter that leaves no reviews does not make the product one without reviews.
        $withReviews = $this->reviewResult($this->matrix(five: 2), new ProductReviewCollection(), 0, 0);

        static::assertStringNotContainsString('sw-product-review-form__empty', $this->render('Sw:Product:ReviewForm', $withReviews, $customer));
    }

    public function testReviewFormPrefillsTheExistingReview(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setGuest(false);

        $result = $this->reviewResult(
            $this->matrix(five: 1),
            new ProductReviewCollection(),
            total: 1,
            totalInCurrentLanguage: 1,
            customerReview: $this->review(5.0, 'My review title', 'My existing review content that is long enough.'),
        );

        $html = $this->render('Sw:Product:ReviewForm', $result, $customer);

        static::assertStringContainsString('My review title', $html);
        static::assertStringContainsString('name="id"', $html);
        static::assertStringNotContainsString('sw-product-review-form__empty', $html);
    }

    /**
     * The review form is a standalone element placed on its own in the layout, so the Product Reviews element
     * renders the list only and never the form.
     */
    public function testReviewsElementDoesNotRenderTheReviewForm(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setGuest(false);

        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0), $customer);

        static::assertStringNotContainsString('data-component="Sw:Product:ReviewForm"', $html);
        static::assertStringNotContainsString('sw-product-review-form__form', $html);
    }

    public function testReviewsElementPinsTheOwnReviewAboveAPageThatDoesNotContainIt(): void
    {
        $own = $this->review(5.0, 'My own review', 'I wrote this one myself a while ago.');
        $entities = new ProductReviewCollection([
            $this->review(4.0, 'First of the page', 'Somebody else wrote this one.'),
            $this->review(3.0, 'Second of the page', 'And somebody else wrote this one.'),
        ]);

        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(five: 1, four: 1, three: 1), $entities, total: 30, totalInCurrentLanguage: 30, customerReview: $own));

        // The own review comes on top of the two reviews of the page.
        static::assertSame(1, substr_count($html, 'sw-product-reviews__item is--own'));
        static::assertSame(2, substr_count($html, 'class="sw-product-reviews__item"'));
        static::assertLessThan(strpos($html, 'First of the page'), strpos($html, 'My own review'));
    }

    public function testReviewsElementShowsTheOwnReviewOnlyOnceOnThePageThatContainsIt(): void
    {
        $own = $this->review(5.0, 'My own review', 'I wrote this one myself a while ago.');
        $entities = new ProductReviewCollection([
            $this->review(4.0, 'First of the page', 'Somebody else wrote this one.'),
            $own,
            $this->review(3.0, 'Last of the page', 'And somebody else wrote this one.'),
        ]);

        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(five: 1, four: 1, three: 1), $entities, total: 3, totalInCurrentLanguage: 3, customerReview: $own));

        // Pinned to the top and left out of its natural place in the list.
        static::assertSame(1, substr_count($html, 'My own review'));
        static::assertSame(1, substr_count($html, 'sw-product-reviews__item is--own'));
        static::assertSame(2, substr_count($html, 'class="sw-product-reviews__item"'));
        static::assertLessThan(strpos($html, 'First of the page'), strpos($html, 'My own review'));
    }

    public function testReviewsElementShowsTheOwnReviewWhenAFilterLeavesNoOtherReviews(): void
    {
        $own = $this->review(5.0, 'My own review', 'I wrote this one myself a while ago.');

        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0, customerReview: $own));

        static::assertSame(1, substr_count($html, 'sw-product-reviews__item is--own'));
        static::assertStringNotContainsString('sw-product-reviews__empty', $html);
    }

    /**
     * A product without reviews shows no notice here, the review form invites to write the first one.
     * The element itself stays, because a first review loads into it.
     */
    public function testReviewsElementStaysEmptyForAProductWithoutReviews(): void
    {
        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0));

        static::assertStringContainsString('data-component="Sw:Product:Reviews"', $html);
        static::assertStringNotContainsString('sw-product-reviews__empty', $html);
        static::assertStringNotContainsString('sw-product-reviews__list', $html);
    }

    public function testReviewsElementRendersANoticeWhenAFilterLeavesNoReviews(): void
    {
        $html = $this->render('Sw:Product:Reviews', $this->reviewResult($this->matrix(five: 2), new ProductReviewCollection(), 0, 0));

        static::assertStringContainsString('sw-product-reviews__empty', $html);
        static::assertStringNotContainsString('sw-product-reviews__list', $html);
    }

    /**
     * Pagination is driven by the total, not the loaded page, so a page beyond the first stays reachable.
     */
    public function testReviewsElementRendersPaginationWhenTheTotalExceedsOnePage(): void
    {
        $html = $this->render('Sw:Product:Reviews', $this->reviewResult(
            $this->matrix(five: 100),
            new ProductReviewCollection([$this->review(5.0, 'Title', 'Content')]),
            total: 100,
            totalInCurrentLanguage: 100,
        ));

        static::assertStringContainsString('sw-product-reviews__pagination', $html);

        // JS-driven page links (data-page); Reviews.js reloads the review fragment from the content route.
        static::assertStringContainsString('data-page="2"', $html);
    }

    /**
     * The data loader degrades an unresolvable product to no result, so the element has to render without a
     * result at all — matching Sw:Media:Image and Sw:Product:Listing.
     */
    public function testReviewsElementRendersWithoutAResultInsteadOfFailing(): void
    {
        $html = $this->render('Sw:Product:Reviews', null);

        static::assertStringContainsString('data-component="Sw:Product:Reviews"', $html);
        static::assertStringNotContainsString('sw-product-reviews__list', $html);
    }

    /**
     * The reload URL is generated by Twig path() so it carries the shop base path and sales-channel prefix,
     * rather than being rebuilt from window.location. The content-route path keeps its slash intact.
     */
    public function testReviewsElementEmitsBasePathSafeContentUrl(): void
    {
        $productId = Uuid::randomHex();

        $html = $this->render('Sw:Product:Reviews', $this->reviewResult(
            $this->matrix(five: 1),
            new ProductReviewCollection([$this->review(5.0, 'Title', 'Content')]),
            total: 1,
            totalInCurrentLanguage: 1,
            productId: $productId,
        ));

        static::assertStringContainsString('data-component-options', $html);
        static::assertStringContainsString($productId, $html);
        static::assertStringNotContainsString('%2F', $html);
    }

    public function testSummaryElementRendersRatingAndBreakdown(): void
    {
        $html = $this->render('Sw:Product:ReviewSummary', $this->reviewResult($this->matrix(five: 3, four: 1), new ProductReviewCollection(), total: 4, totalInCurrentLanguage: 4));

        static::assertStringContainsString('sw-product-reviews__summary', $html);
        static::assertStringContainsString('sw-rating-stars', $html);

        // One breakdown row per rating point, always five, driven by the matrix.
        static::assertSame(5, substr_count($html, 'class="sw-product-reviews__breakdown-row"'));
    }

    /**
     * Without output the element takes no cell in a grid, so no empty stars and no "0 reviews" remain.
     */
    public function testSummaryElementRendersNothingWithoutReviews(): void
    {
        $html = $this->render('Sw:Product:ReviewSummary', $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0));

        static::assertSame('', trim($html));
    }

    /**
     * The summary shows the aggregate rating only; the login notice belongs to the Product Reviews element.
     */
    public function testSummaryElementDoesNotRenderTheLoginNotice(): void
    {
        $guest = new CustomerEntity();
        $guest->setId(Uuid::randomHex());
        $guest->setGuest(true);

        $html = $this->render('Sw:Product:ReviewSummary', $this->reviewResult($this->matrix(five: 1), new ProductReviewCollection(), total: 1, totalInCurrentLanguage: 1), $guest);

        static::assertStringContainsString('sw-product-reviews__summary', $html);
        static::assertStringNotContainsString('sw-product-reviews__login', $html);
    }

    /**
     * The filters element controls the list over the event bus, so it must carry the JS hook and reflect the
     * result's current sorting in its select.
     */
    public function testFiltersElementRendersControlsAndReflectsTheSorting(): void
    {
        $html = $this->render('Sw:Product:ReviewFilters', $this->reviewResult(
            $this->matrix(five: 1),
            new ProductReviewCollection([$this->review(5.0, 'Title', 'Content')]),
            total: 1,
            totalInCurrentLanguage: 1,
            sorting: new FieldSorting('points'),
        ));

        static::assertStringContainsString('data-component="Sw:Product:ReviewFilters"', $html);
        static::assertStringContainsString('js-reviews-sort', $html);
        static::assertStringContainsString('js-reviews-language-toggle', $html);
        static::assertMatchesRegularExpression('/<option\s+value="points"[^>]*selected/', $html);

        // The star ratings and the language toggle are in the dropdown of a filter item, as in the product listing.
        static::assertStringContainsString('data-component="Sw:Filter:Item"', $html);
        static::assertSame(5, substr_count($html, 'js-reviews-points'));
        // Only a rating somebody gave can be chosen.
        static::assertMatchesRegularExpression('/<input[^>]*name="points"\s+value="5"\s*>/', $html);
        static::assertMatchesRegularExpression('/<input[^>]*name="points"\s+value="4"\s+disabled="disabled"\s*>/', $html);
    }

    public function testFiltersElementRendersNothingWithoutReviews(): void
    {
        $html = $this->render('Sw:Product:ReviewFilters', $this->reviewResult($this->matrix(), new ProductReviewCollection(), 0, 0));

        static::assertSame('', trim($html));
    }

    /**
     * The language filter can leave the list empty. The toggle has to stay then, to switch the filter off again.
     */
    public function testFiltersElementKeepsTheLanguageToggleWhenTheFilterLeavesNoReviews(): void
    {
        $html = $this->render('Sw:Product:ReviewFilters', $this->reviewResult($this->matrix(five: 2), new ProductReviewCollection(), 0, 0));

        static::assertStringContainsString('js-reviews-language-toggle', $html);
        static::assertStringNotContainsString('js-reviews-sort', $html);
    }

    public function testIndicatorRendersAverageRatingAndReviewCountLink(): void
    {
        $html = $this->render('Sw:Product:ReviewIndicator', $this->reviewResult($this->matrix(five: 3, four: 2), new ProductReviewCollection(), total: 5, totalInCurrentLanguage: 5));

        static::assertStringContainsString('data-component="Sw:Product:ReviewIndicator"', $html);
        static::assertStringContainsString('sw-rating-stars', $html);
        static::assertMatchesRegularExpression('/<button[^>]*sw-product-review-indicator__link[^>]*>\s*5 Reviews\s*<\/button>/', $html);
    }

    public function testIndicatorRendersNothingWithoutReviews(): void
    {
        static::assertSame('', trim($this->render('Sw:Product:ReviewIndicator', $this->reviewResult($this->matrix(), new ProductReviewCollection(), total: 0, totalInCurrentLanguage: 0))));
        static::assertSame('', trim($this->render('Sw:Product:ReviewIndicator', null)));
    }

    public function testIndicatorRendersNothingWhenReviewsAreHiddenInTheStorefront(): void
    {
        $html = $this->render(
            'Sw:Product:ReviewIndicator',
            $this->reviewResult($this->matrix(five: 1), new ProductReviewCollection(), total: 1, totalInCurrentLanguage: 1),
            props: ['showReview' => false],
        );

        static::assertSame('', trim($html));
    }

    private function bindings(): AbstractContentSystemBindingSpecificationRegistry
    {
        $registry = static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class);
        static::assertInstanceOf(AbstractContentSystemBindingSpecificationRegistry::class, $registry);

        return $registry;
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $component, ?ProductReviewResult $reviews, ?CustomerEntity $customer = null, array $props = []): string
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $requestStack = static::getContainer()->get('request_stack');
        static::assertInstanceOf(RequestStack::class, $requestStack);

        // The components read the `context` global (login state, config scope), which the storefront Twig
        // extension only exposes for an active request carrying a sales-channel context.
        $request = new Request();
        $request->attributes->set(
            PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT,
            Generator::generateSalesChannelContext(customer: $customer),
        );
        $requestStack->push($request);

        try {
            return $twig
                ->createTemplate('{{ component(name, { reviews: reviews }|merge(props)) }}')
                ->render(['name' => $component, 'reviews' => $reviews, 'props' => $props]);
        } finally {
            $requestStack->pop();
        }
    }

    private function matrix(int $five = 0, int $four = 0, int $three = 0, int $two = 0, int $one = 0): RatingMatrix
    {
        return new RatingMatrix([
            new Bucket('5', $five, null),
            new Bucket('4', $four, null),
            new Bucket('3', $three, null),
            new Bucket('2', $two, null),
            new Bucket('1', $one, null),
        ]);
    }

    private function review(float $points, string $title, string $content, ?string $comment = null): ProductReviewEntity
    {
        $review = new ProductReviewEntity();
        $review->setId(Uuid::randomHex());
        $review->setPoints($points);
        $review->setTitle($title);
        $review->setContent($content);
        $review->setComment($comment);
        $review->setCreatedAt(new \DateTimeImmutable('2023-01-15 10:00:00'));

        return $review;
    }

    private function reviewResult(
        RatingMatrix $matrix,
        ProductReviewCollection $entities,
        int $total,
        int $totalInCurrentLanguage,
        ?FieldSorting $sorting = null,
        ?string $productId = null,
        ?ProductReviewEntity $customerReview = null,
    ): ProductReviewResult {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->setOffset(0);

        if ($sorting !== null) {
            $criteria->addSorting($sorting);
        }

        $source = new EntitySearchResult(
            ProductReviewDefinition::ENTITY_NAME,
            $total,
            $entities,
            new AggregationResultCollection(),
            $criteria,
            Context::createDefaultContext(),
        );

        return ProductReviewResult::fromSearchResult(
            $source,
            matrix: $matrix,
            productId: $productId ?? Uuid::randomHex(),
            totalReviewsInCurrentLanguage: $totalInCurrentLanguage,
            customerReview: $customerReview,
        );
    }
}
