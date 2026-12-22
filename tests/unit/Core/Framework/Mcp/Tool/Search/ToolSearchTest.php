<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool\Search;

use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearch;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearchEntities;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearchResult;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ToolSearch::class)]
class ToolSearchTest extends TestCase
{
    public function testEmptyQueryReturnsNoResults(): void
    {
        $search = new ToolSearch();

        static::assertSame([], $search->search([self::tool('issue-list', 'List issues')], '   '));
    }

    public function testFindsByName(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            self::tool('issue-list', 'List issues'),
            self::tool('repo-get', 'Get repository'),
        ], 'issue', 10);

        static::assertNotCount(0, $results);
        static::assertSame('issue-list', $results[0]->tool->name);
        static::assertContains('name:substring', $results[0]->matchedIn);
    }

    public function testFindsByParameterName(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            self::tool('unrelated-tool', 'does something else', ['owner' => ['type' => 'string']]),
        ], 'owner', 10);

        static::assertNotCount(0, $results);
        static::assertSame('unrelated-tool', $results[0]->tool->name);
        static::assertContains('parameter', $results[0]->matchedIn);
    }

    public function testSearchHandlesToolWithoutDescriptionOrInputProperties(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            new Tool(
                name: 'entity-read',
                title: null,
                inputSchema: ['type' => 'object'],
                description: null,
                annotations: null,
            ),
        ], 'entity', 10);

        static::assertNotCount(0, $results);
        static::assertSame('entity-read', $results[0]->tool->name);
    }

    public function testFindsExactMultiTokenName(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            self::tool('order_state', 'Change order state'),
        ], 'order state', 10);

        static::assertNotCount(0, $results);
        static::assertSame('order_state', $results[0]->tool->name);
        static::assertContains('name:exact-tokens', $results[0]->matchedIn);
        static::assertContains('name:token', $results[0]->matchedIn);
    }

    public function testFindsByDescriptionToken(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            self::tool('state-transition', 'Cancel a customer order'),
        ], 'customer', 10);

        static::assertNotCount(0, $results);
        static::assertSame('state-transition', $results[0]->tool->name);
        static::assertContains('description:token', $results[0]->matchedIn);
    }

    public function testIgnoresToolsBelowMinimumScore(): void
    {
        $search = new ToolSearch();

        static::assertSame([], $search->search([
            self::tool('product-read', 'Read products'),
        ], 'shipping method', 10));
    }

    public function testMaxResultsLowerThanOneStillReturnsOneResult(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            self::tool('entity-search', 'Search entities'),
            self::tool('entity-read', 'Read entities'),
        ], 'entity', 0);

        static::assertCount(1, $results);
    }

    public function testLimitsResultCount(): void
    {
        $search = new ToolSearch();

        $results = $search->search([
            self::tool('entity-search', 'Search entities'),
            self::tool('entity-read', 'Read entities'),
            self::tool('entity-delete', 'Delete entities'),
        ], 'entity', 2);

        static::assertCount(2, $results);
    }

    public function testMatchesWholeWordsOnly(): void
    {
        $search = new ToolSearch();

        static::assertSame([], $search->search([
            self::tool('customer-lookup', 'Look up a customer account with its discount and orderCount.'),
        ], 'count', 10));
    }

    public function testMatchesTheSingularOfAPluralWord(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('order-list', 'Lists every order of the shop.'),
        ], 'orders', 10);

        static::assertCount(1, $results);
        static::assertContains('name:token', $results[0]->matchedIn);
    }

    public function testMatchesThePastAndProgressiveFormOfADescriptionWord(): void
    {
        $tools = [
            self::tool('acme-transition', 'Set an order to paid, cancelled or shipped.'),
            self::tool('acme-report', 'Creating reports.'),
            self::tool('acme-other', 'Lists the canals.'),
        ];
        $search = new ToolSearch();

        static::assertSame(['acme-transition'], self::names($search->search($tools, 'cancel', 10)));
        static::assertSame(['acme-transition'], self::names($search->search($tools, 'ship', 10)));
        static::assertSame(['acme-report'], self::names($search->search($tools, 'created', 10)));
    }

    public function testMatchesAnEverydayVerbAsTheVerbTheToolsUse(): void
    {
        $tools = [
            self::tool('acme-delete', 'Deletes records.'),
            self::tool('acme-upsert', 'Creates or updates records.'),
            self::tool('acme-read', 'Reads one record.'),
        ];
        $search = new ToolSearch();

        static::assertSame(['acme-delete'], self::names($search->search($tools, 'remove', 10)));
        static::assertSame(['acme-upsert'], self::names($search->search($tools, 'add', 10)));
        static::assertSame(['acme-upsert'], self::names($search->search($tools, 'rename', 10)));
        foreach (['activate', 'disable', 'enable', 'switch'] as $verb) {
            static::assertSame(['acme-upsert'], self::names($search->search($tools, $verb, 10)), $verb);
        }
        static::assertSame(['acme-read'], self::names($search->search($tools, 'get', 10)));
        static::assertSame(['acme-read'], self::names($search->search($tools, 'fetch', 10)));
    }

    public function testMatchesAnEverydayVerbAsItselfAsWell(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('acme-lookup', 'Find a customer by email.'),
            self::tool('acme-list', 'Search records.'),
        ], 'find', 10);

        static::assertEqualsCanonicalizing(['acme-lookup', 'acme-list'], self::names($results));
    }

    public function testMatchesAPartialNameWord(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('system-config-read', 'Reads settings.'),
            self::tool('product-read', 'Reads a product.'),
        ], 'configuration', 10);

        static::assertCount(1, $results);
        static::assertSame('system-config-read', $results[0]->tool->name);
    }

    public function testMatchesANameWordWithATypo(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('acme-product-create', 'Creates one item.'),
        ], 'prodcut', 10);

        static::assertCount(1, $results);
    }

    public function testFirstSentenceOfTheDescriptionOutweighsTheRest(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('acme-list', 'Lists records. For a count of the records, use acme-report instead.'),
            self::tool('acme-report', 'Counts the records.'),
        ], 'count', 10);

        static::assertSame('acme-report', $results[0]->tool->name);
    }

    public function testIgnoresFillerWords(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('order-list', 'Lists orders.'),
            self::tool('filler', 'What is the best way to do it for me?'),
        ], 'list me the orders', 10);

        static::assertSame(['order-list'], self::names($results));
    }

    public function testIgnoresAFillerWordWhoseSingularIsNoFillerWord(): void
    {
        // The singular of "does" is "doe"; a word that matches nothing would leave "import" half of the query.
        $results = (new ToolSearch())->search([self::tool('acme-import', 'Imports records.')], 'what does import do', 10);

        static::assertSame(['acme-import'], self::names($results));
    }

    public function testAQueryOfFillerWordsOnlyMatchesNothing(): void
    {
        $tools = [
            self::tool('shopware-theme-config', 'Reads the configuration of a theme.', ['theme' => ['type' => 'string']]),
            self::tool('acme-this-or-that', 'Picks one of two options.'),
        ];
        $search = new ToolSearch();

        static::assertSame([], $search->search($tools, 'the', 10));
        static::assertSame([], $search->search($tools, 'is the', 10));
        static::assertSame([], $search->search($tools, 'last month', 10));
    }

    public function testAOneWordQueryDoesNotMatchInsideAWordOfAToolOrParameterName(): void
    {
        $tools = [
            self::tool('acme-account-read', 'Reads an account.'),
            self::tool('acme-discount-list', 'Lists discounts.', ['discountCode' => ['type' => 'string']]),
            self::tool('shopware-entity-aggregate', 'Counts records, or sums and averages a field.'),
        ];

        $results = (new ToolSearch())->search($tools, 'count', 10);

        static::assertSame(['shopware-entity-aggregate'], self::names($results));
    }

    public function testAOneWordQueryStillMatchesAWholeWordOfAToolAndParameterName(): void
    {
        $tools = [
            self::tool('acme-discount-list', 'Lists vouchers.'),
            self::tool('acme-voucher-find', 'Finds vouchers.', ['discount_code' => ['type' => 'string']]),
        ];

        $results = (new ToolSearch())->search($tools, 'discount', 10);

        static::assertSame(['acme-discount-list', 'acme-voucher-find'], self::names($results));
        static::assertContains('name:substring', $results[0]->matchedIn);
        static::assertContains('parameter', $results[1]->matchedIn);
    }

    public function testIgnoresTheWordsOfADateRange(): void
    {
        $results = (new ToolSearch())->search([
            self::tool('acme-revenue-report', 'Revenue per period.'),
        ], 'revenue of the last month', 10);

        static::assertSame(['acme-revenue-report'], self::names($results));
    }

    public function testKeepsLastOutsideOfADateRange(): void
    {
        $tools = [self::tool('acme-last', 'Lists recent orders.')];
        $search = new ToolSearch();

        static::assertContains('name:token', $search->search($tools, 'last orders', 10)[0]->matchedIn);
        static::assertNotContains('name:token', $search->search($tools, 'orders of last month', 10)[0]->matchedIn);
    }

    public function testDropsAToolThatMatchesOnlyHalfOfTheWordsOfAShortQuery(): void
    {
        $tools = [
            self::tool('acme-order-summary', 'Everything about one order: its payment status and delivery status.'),
        ];
        $search = new ToolSearch();

        static::assertSame([], $search->search($tools, 'payment order maintenance window', 10));
        static::assertSame(['acme-order-summary'], self::names($search->search($tools, 'payment status of an order', 10)));
    }

    public function testDropsAToolThatMatchesTwoWordsOfAQueryOfFiveWords(): void
    {
        $tools = [
            self::tool('acme-order-summary', 'Everything about one order: its payment status and delivery status.'),
        ];

        static::assertSame([], (new ToolSearch())->search($tools, 'order status of the shop maintenance mode', 10));
    }

    public function testFindsAToolThatMatchesTwoWordsOfAQueryOfSixWords(): void
    {
        $tools = [
            self::tool('acme-order-summary', 'Everything about one order: its payment status and delivery status.'),
        ];
        $search = new ToolSearch();

        static::assertSame(['acme-order-summary'], self::names($search->search($tools, 'order status for our customer service team lead', 10)));
        static::assertSame([], $search->search($tools, 'order details for our customer service team lead', 10));
    }

    public function testDropsAToolThatMatchesOnlyOneWordOfTheQuery(): void
    {
        $tools = [
            self::tool('acme-order-summary', 'Everything about one order: its payment status and delivery status.'),
            self::tool('acme-checkout-methods', 'Which payment methods a sales channel offers at checkout.'),
            self::tool('acme-display-mode', 'Switches the storefront between light and dark display.'),
        ];
        $search = new ToolSearch();

        static::assertSame([], $search->search($tools, 'maintenance mode status', 10));
        static::assertSame([], $search->search($tools, 'check maintenance', 10));
        static::assertSame(['acme-order-summary'], self::names($search->search($tools, 'order status', 10)));
    }

    public function testFindsTheToolOfALongQueryThatMatchesOnlySomeOfItsWords(): void
    {
        $tools = [
            self::tool('get_cart', 'Load a cart by id through the shared UCP cart capability.', ['id' => ['type' => 'string'], 'meta' => ['type' => 'object']]),
            self::tool('get_order', 'Load an order by id through the shared UCP order capability.', ['id' => ['type' => 'string'], 'meta' => ['type' => 'object']]),
            self::tool('acme-store-api-context', 'Read the current Store API sales-channel context for this MCP session.'),
        ];
        $search = new ToolSearch();

        // Agents write long, keyword-heavy queries. The right tool matches several words of them, but not more than
        // half: get_order does not match "retrieve", "details", "store" or "api".
        $results = $search->search($tools, 'retrieve get order details by order id Store API order detail', 10);

        static::assertSame('get_order', $results[0]->tool->name ?? null);
    }

    public function testShowFindsAGetToolAsWellAsASearchTool(): void
    {
        $tools = [
            self::tool('get_cart', 'Load a cart by id through the shared UCP cart capability.', ['id' => ['type' => 'string'], 'meta' => ['type' => 'object']]),
            self::tool('create_cart', 'Create a cart through the shared UCP cart capability.', ['meta' => ['type' => 'object']]),
            self::tool('acme-product-search', 'Search products by term.', ['term' => ['type' => 'string']]),
        ];
        $search = new ToolSearch();

        static::assertSame('get_cart', $search->search($tools, 'show cart', 10)[0]->tool->name ?? null);
        static::assertSame('acme-product-search', $search->search($tools, 'show products', 10)[0]->tool->name ?? null);
    }

    public function testIgnoresNumbers(): void
    {
        $tools = [
            self::tool('acme-import', 'Imports records.'),
            self::tool('acme-list', 'Lists up to 100 records.'),
        ];
        $search = new ToolSearch();

        static::assertSame([], $search->search($tools, '100', 10));
        static::assertSame('acme-import', $search->search($tools, 'import 100 records', 10)[0]->tool->name);
    }

    public function testRecognisesTheEntityOfAQueryForATool(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'count products', 10, self::entities());

        static::assertSame('shopware-entity-aggregate', $results[0]->tool->name);
        static::assertSame('product', $results[0]->entity);
        static::assertContains('entity', $results[0]->matchedIn);
    }

    public function testDoesNotNameTheEntityForAToolWithoutEntityParameter(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'products sold', 10, self::entities());

        $bestseller = array_values(array_filter($results, static fn (ToolSearchResult $result): bool => $result->tool->name === 'acme-bestseller-report'));
        static::assertCount(1, $bestseller);
        static::assertNull($bestseller[0]->entity);
    }

    public function testRecognisesAnEntityOfSeveralWords(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'delete shipping methods', 10, self::entities());

        $delete = array_values(array_filter($results, static fn (ToolSearchResult $result): bool => $result->tool->name === 'shopware-entity-delete'));
        static::assertCount(1, $delete);
        static::assertSame('shipping_method', $delete[0]->entity);
    }

    public function testRecognisesAnEntityWhoseFirstWordIsPlural(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'delete sales channels', 10, self::entities());

        $delete = array_values(array_filter($results, static fn (ToolSearchResult $result): bool => $result->tool->name === 'shopware-entity-delete'));
        static::assertCount(1, $delete);
        static::assertSame('sales_channel', $delete[0]->entity);
    }

    public function testRecognisesTheLongestEntityOfMoreThanThreeWords(): void
    {
        $search = new ToolSearch();

        $delete = $search->search(self::catalogue(), 'delete order line item downloads', 10, self::entities());
        $count = $search->search(self::catalogue(), 'count order line item downloads', 10, self::entities());

        static::assertSame('shopware-entity-delete', $delete[0]->tool->name);
        static::assertSame('order_line_item_download', $delete[0]->entity);
        static::assertSame('shopware-entity-aggregate', $count[0]->tool->name);
        static::assertSame('order_line_item_download', $count[0]->entity);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function entityAcrossAFillerWordProvider(): \Generator
    {
        yield 'orders of a customer' => ['find orders of a customer', 'order'];
        yield 'products in a category' => ['find products in a category', 'product'];
        yield 'orders with tags' => ['find orders with tags', 'order'];
        yield 'adjacent words still name the entity' => ['find order customers', 'order_customer'];
    }

    #[DataProvider('entityAcrossAFillerWordProvider')]
    public function testAnEntityNameDoesNotSpanAFillerWord(string $query, string $expected): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), $query, 10, self::entities());

        $search = array_values(array_filter($results, static fn (ToolSearchResult $result): bool => $result->tool->name === 'shopware-entity-search'));
        static::assertCount(1, $search);
        static::assertSame($expected, $search[0]->entity);
    }

    public function testRecognisesTheEntitiesOfALongQueryInLinearTime(): void
    {
        $lookups = 0;
        $entities = new ToolSearchEntities(
            static function (string $entity) use (&$lookups): bool {
                ++$lookups;

                return false;
            },
            [],
            static fn (string $privilege): bool => true,
            static fn (string $entity): array => [],
        );
        $query = implode(' ', array_map(static fn (int $i): string => 'word' . str_repeat('x', $i % 7) . 'z' . $i, range(1, 1000)));

        static::assertSame([], (new ToolSearch())->search(self::catalogue(), $query, 10, $entities));
        // Two spellings for each run of up to eight words from each of the 1000 words
        static::assertLessThanOrEqual(1000 * 8 * 2, $lookups);
    }

    public function testEntityAloneDoesNotRankTheEntityTools(): void
    {
        $search = new ToolSearch();

        static::assertSame([], $search->search(self::catalogue(), 'taxes', 10, self::entities()));
        static::assertSame(['acme-checkout-methods'], self::names($search->search(self::catalogue(), 'shipping methods', 10, self::entities())));
    }

    public function testEntityDoesNotAddToTheScore(): void
    {
        $search = new ToolSearch();

        $withEntity = $search->search(self::catalogue(), 'delete customer', 10, self::entities());
        $withLongerEntity = $search->search(self::catalogue(), 'delete shipping methods', 10, self::entities());

        static::assertSame('shopware-entity-delete', $withEntity[0]->tool->name);
        static::assertSame($withEntity[0]->score, $withLongerEntity[0]->score);
    }

    public function testMatchesAFieldOfTheEntityWithoutScore(): void
    {
        $search = new ToolSearch();

        $withField = $search->search(self::catalogue(), 'average price of a product', 10, self::entities());
        $withoutField = $search->search(self::catalogue(), 'average weight of a product', 10, self::entities());

        static::assertSame('shopware-entity-aggregate', $withField[0]->tool->name);
        static::assertContains('field', $withField[0]->matchedIn);
        // Only the all-words bonus differs: "weight" is no field of the catalogue's product.
        static::assertSame('shopware-entity-aggregate', $withoutField[0]->tool->name);
        static::assertNotContains('field', $withoutField[0]->matchedIn);
        static::assertGreaterThan($withoutField[0]->score, $withField[0]->score);
    }

    public function testReadsAQueryOfAnEntityAndItsFieldAsSearch(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'product stock', 10, self::entities());

        static::assertSame('shopware-entity-search', $results[0]->tool->name);
        static::assertSame('product', $results[0]->entity);
        static::assertContains('field', $results[0]->matchedIn);
    }

    public function testAQueryOfAnEntityAndItsFieldFindsTheEntityBeforeAToolThatOnlyNamesTheField(): void
    {
        // A tool whose description names the field, as the system config tools name maintenance mode to send the
        // caller to the sales channel, must not win over the entity search that reads the field.
        $catalogue = [
            ...self::catalogue(),
            self::tool('acme-config-read', 'Read configuration values. Maintenance mode is a field of the sales channel.', ['salesChannelId' => ['type' => 'string']], new ToolAnnotations(readOnlyHint: true)),
        ];

        foreach (['sales channel maintenance', 'sales_channel maintenance'] as $query) {
            $results = (new ToolSearch())->search($catalogue, $query, 10, self::entities());

            static::assertSame('shopware-entity-search', $results[0]->tool->name, $query);
            static::assertSame('sales_channel', $results[0]->entity, $query);
        }
    }

    public function testMatchesAFieldOfSeveralWords(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'average purchase unit of products', 10, self::entities());

        static::assertSame('shopware-entity-aggregate', $results[0]->tool->name);
        static::assertContains('field', $results[0]->matchedIn);
    }

    public function testMatchesNoFieldWithoutTheEntityInTheQuery(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'average and sum of the price', 10, self::entities());

        static::assertSame('shopware-entity-aggregate', $results[0]->tool->name);
        foreach ($results as $result) {
            static::assertNotContains('field', $result->matchedIn);
        }
    }

    public function testIgnoresTheEntityWhenTheCallerMayNotUseTheTool(): void
    {
        $entities = self::entities(static fn (string $privilege): bool => !str_starts_with($privilege, 'product:'));

        $allowed = (new ToolSearch())->search(self::catalogue(), 'count and sum products', 10, self::entities());
        $denied = (new ToolSearch())->search(self::catalogue(), 'count and sum products', 10, $entities);

        static::assertSame('shopware-entity-aggregate', $denied[0]->tool->name);
        static::assertLessThan($allowed[0]->score, $denied[0]->score);
        foreach ($denied as $result) {
            static::assertNull($result->entity);
            static::assertNotContains('entity', $result->matchedIn);
        }
    }

    public function testMatchesTheEntityForAToolThatNeedsNoPrivilege(): void
    {
        $search = new ToolSearch();

        foreach (['tax schema' => 'tax', 'shipping method schema' => 'shipping_method'] as $query => $entity) {
            $allowed = $search->search(self::catalogue(), $query, 10, self::entities());
            $denied = $search->search(self::catalogue(), $query, 10, self::entities(static fn (): bool => false));

            static::assertSame('shopware-entity-schema', $allowed[0]->tool->name, $query);
            static::assertSame($entity, $allowed[0]->entity);
            // The caller holds no privilege, so of the entity tools only the one that needs none matches the entity.
            static::assertSame('shopware-entity-schema', $denied[0]->tool->name, $query);
            static::assertSame($entity, $denied[0]->entity);
            static::assertSame([], array_intersect(['shopware-entity-search', 'shopware-entity-upsert'], self::names($denied)), $query);
        }
    }

    public function testListsReadOnlyToolsFirstOnAnEqualScore(): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), 'entity', 3);

        static::assertSame(['shopware-entity-aggregate', 'shopware-entity-schema', 'shopware-entity-search'], self::names($results));
    }

    public function testListsTheToolThatMatchesMoreWordsFirstOnAnEqualScore(): void
    {
        // "find" and "customer" match the storefront search, all three words the entity search: both score 4.7.
        $storefront = self::tool('acme-storefront-search', 'Customer-facing product discovery.', [], new ToolAnnotations(readOnlyHint: true));
        $catalogue = [...self::catalogue(), $storefront];

        foreach ([$catalogue, array_reverse($catalogue)] as $tools) {
            $scores = [];
            foreach ((new ToolSearch())->search($tools, 'find orders of a customer', 10, self::entities()) as $result) {
                $scores[$result->tool->name] = $result->score;
            }

            static::assertSame($scores['shopware-entity-search'] ?? null, $scores['acme-storefront-search'] ?? null);
            $ranked = array_keys($scores);
            static::assertLessThan(array_search('acme-storefront-search', $ranked, true), array_search('shopware-entity-search', $ranked, true));
        }
    }

    public function testRanksToolsOfAnEqualScoreByNameWhateverOrderTheyAreRegisteredIn(): void
    {
        $tools = [
            self::tool('acme-beta-report', 'A report.'),
            self::tool('acme-alpha-report', 'A report.'),
        ];

        static::assertSame(['acme-alpha-report', 'acme-beta-report'], self::names((new ToolSearch())->search($tools, 'report')));
        static::assertSame(['acme-alpha-report', 'acme-beta-report'], self::names((new ToolSearch())->search(array_reverse($tools), 'report')));
    }

    #[DataProvider('catalogueQueryProvider')]
    public function testRanksTheCatalogue(string $query, string $expected): void
    {
        $results = (new ToolSearch())->search(self::catalogue(), $query, 10, self::entities());

        static::assertSame($expected, $results[0]->tool->name ?? null);
    }

    public static function catalogueQueryProvider(): \Generator
    {
        yield 'count of an entity' => ['count products', 'shopware-entity-aggregate'];
        yield 'count alone' => ['count', 'shopware-entity-aggregate'];
        yield '"how many" reads as count' => ['how many orders', 'shopware-entity-aggregate'];
        yield '"number of" reads as count' => ['number of customers', 'shopware-entity-aggregate'];
        yield 'average of an entity field' => ['average price of a product', 'shopware-entity-aggregate'];
        yield 'total of an entity field' => ['total stock of all products', 'shopware-entity-aggregate'];
        yield 'listing an entity' => ['list orders', 'shopware-entity-search'];
        yield 'an entity and its field' => ['stock of the products', 'shopware-entity-search'];
        yield 'deleting an entity' => ['delete customer', 'shopware-entity-delete'];
        yield 'a tool named after the entity' => ['best selling products', 'acme-bestseller-report'];
        yield 'a date range does not count against the tool' => ['best selling products last month', 'acme-bestseller-report'];
        yield '"how many" with a verb and a date range' => ['how many orders were placed today', 'shopware-entity-aggregate'];
    }

    /**
     * @param list<ToolSearchResult> $results
     *
     * @return list<string>
     */
    private static function names(array $results): array
    {
        return array_map(static fn (ToolSearchResult $result): string => $result->tool->name, $results);
    }

    /**
     * @return list<Tool>
     */
    private static function catalogue(): array
    {
        $readOnly = new ToolAnnotations(readOnlyHint: true);
        $entity = ['entity' => ['type' => 'string']];

        return [
            self::tool('shopware-entity-aggregate', 'The correct tool for count, sum, total, average, and other aggregate questions. Use this for any \'how many\' query.', $entity + ['aggregations' => ['type' => 'string']], $readOnly),
            self::tool('shopware-entity-delete', 'Delete one entity by ID.', $entity),
            self::tool('shopware-entity-schema', 'Get the field and association schema of a Shopware entity definition: field names, types, and associations for building shopware-entity-search criteria.', $entity, $readOnly),
            self::tool('shopware-entity-search', 'Search, list and filter entities of any type, such as orders and customers. For count/sum/average reporting, use shopware-entity-aggregate instead.', $entity + ['criteria' => ['type' => 'string']], $readOnly),
            self::tool('shopware-entity-upsert', 'Create or update Shopware entity data. If you don\'t already know the required fields, shopware-entity-schema will tell you.', $entity + ['payload' => ['type' => 'string']]),
            self::tool('acme-bestseller-report', 'Ranks individual products by units sold, the best sellers. Returns {productNumber, orderCount}.', ['from' => ['type' => 'string']], $readOnly),
            self::tool('acme-checkout-methods', 'Which payment methods and shipping methods a sales channel offers at checkout.', ['type' => ['type' => 'string']], $readOnly),
            self::tool('acme-customer-lookup', 'Pull up one customer account by email or customer number.', ['email' => ['type' => 'string']], $readOnly),
        ];
    }

    /**
     * @param (\Closure(string): bool)|null $isAllowed
     */
    private static function entities(?\Closure $isAllowed = null): ToolSearchEntities
    {
        return new ToolSearchEntities(
            static fn (string $entity): bool => \in_array($entity, ['category', 'customer', 'order', 'order_customer', 'order_line_item', 'order_line_item_download', 'order_tag', 'product', 'product_category', 'sales_channel', 'shipping_method', 'tag', 'tax'], true),
            [
                'shopware-entity-aggregate' => ['read'],
                'shopware-entity-delete' => ['delete'],
                'shopware-entity-search' => ['read'],
                'shopware-entity-upsert' => ['create', 'update'],
            ],
            $isAllowed ?? static fn (string $privilege): bool => true,
            static fn (string $entity): array => match ($entity) {
                'product' => ['price', 'purchaseUnit', 'stock'],
                'sales_channel' => ['maintenance'],
                default => [],
            },
            ['shopware-entity-schema'],
        );
    }

    /**
     * @param array<string, mixed> $properties
     */
    private static function tool(string $name, string $description, array $properties = [], ?ToolAnnotations $annotations = null): Tool
    {
        return new Tool(
            name: $name,
            title: null,
            inputSchema: ['type' => 'object', 'properties' => $properties, 'required' => []],
            description: $description,
            annotations: $annotations,
        );
    }
}
