<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\CookieException;
use Shopware\Core\Content\Cookie\Extension\CookieRouteExtension;
use Shopware\Core\Content\Cookie\SalesChannel\CookieRoute;
use Shopware\Core\Content\Cookie\SalesChannel\CookieRouteResponse;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CookieRoute::class)]
class CookieRouteTest extends TestCase
{
    public function testItThrowsDecorationPatternException(): void
    {
        $this->expectExceptionObject(new DecorationPatternException(CookieRoute::class));

        $cookieProvider = static::createStub(CookieProvider::class);
        (new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher())))->getDecorated();
    }

    public function testGetCookieGroups(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $cookieGroup = new CookieGroup('test.group');
        $cookieGroup->setEntries(new CookieEntryCollection([new CookieEntry('test-cookie')]));
        $expectedCookieGroups = new CookieGroupCollection([$cookieGroup]);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')
            ->willReturn($expectedCookieGroups);

        $cookieRoute = new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher()));

        $response1 = $cookieRoute->getCookieGroups(new Request(), $salesChannelContext);
        $response2 = $cookieRoute->getCookieGroups(new Request(), $salesChannelContext);

        // Verify basic functionality
        static::assertSame($expectedCookieGroups, $response1->getCookieGroups());
        static::assertIsString($response1->getHash());
        static::assertNotSame('', $response1->getHash());

        // Verify hash consistency for same configuration
        static::assertSame($response1->getHash(), $response2->getHash());

        // Verify languageId is included and matches the sales channel context
        static::assertSame($salesChannelContext->getLanguageId(), $response1->getLanguageId());
        static::assertSame($salesChannelContext->getLanguageId(), $response2->getLanguageId());
    }

    public function testGetCookieGroupsWithoutALegacyProvider(): void
    {
        // Without a legacy Storefront provider the route must still build the core groups from the provider.
        $translator = static::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $provider = new CookieProvider(
            new EventDispatcher(),
            $translator,
            static::createStub(ScriptExecutor::class),
            ['name' => 'core-only-session'],
            legacyCookieProvider: null,
        );
        $route = new CookieRoute($provider, new ExtensionDispatcher(new EventDispatcher()));

        $groups = $route->getCookieGroups(new Request(), Generator::generateSalesChannelContext())->getCookieGroups();

        $required = $groups->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        static::assertNotNull($required);
        static::assertNotNull($required->getEntries()?->get('core-only-session'));
    }

    public function testHashChangesWithDifferentCookieConfiguration(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // First configuration
        $cookieGroup1 = new CookieGroup('test.group.1');
        $cookieGroup1->setEntries(new CookieEntryCollection([new CookieEntry('test-cookie-1')]));
        $cookieGroups1 = new CookieGroupCollection([$cookieGroup1]);

        // Second configuration with different cookie
        $cookieGroup2 = new CookieGroup('test.group.2');
        $cookieGroup2->setEntries(new CookieEntryCollection([new CookieEntry('test-cookie-2')]));
        $cookieGroups2 = new CookieGroupCollection([$cookieGroup2]);

        $cookieProvider1 = static::createStub(CookieProvider::class);
        $cookieProvider1->method('getCookieGroups')->willReturn($cookieGroups1);

        $cookieProvider2 = static::createStub(CookieProvider::class);
        $cookieProvider2->method('getCookieGroups')->willReturn($cookieGroups2);

        $response1 = (new CookieRoute($cookieProvider1, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);
        $response2 = (new CookieRoute($cookieProvider2, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);

        static::assertNotSame($response1->getHash(), $response2->getHash());
    }

    public function testHashChangesWhenConsentIdEntryIsAdded(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $consentId = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONSENT_ID_COOKIE);
        $consentId->expiration = 120;

        $withoutConsentId = $this->getHash(new CookieEntryCollection([new CookieEntry('test-cookie')]), $salesChannelContext);
        $withConsentId = $this->getHash(new CookieEntryCollection([new CookieEntry('test-cookie'), $consentId]), $salesChannelContext);

        static::assertNotSame($withoutConsentId, $withConsentId, 'Switching consent logging on must ask visitors again, so their decision is logged');
    }

    public function testHashIgnoresConsentIdLifetime(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $consentId = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONSENT_ID_COOKIE);
        $consentId->expiration = 120;
        $otherRetention = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONSENT_ID_COOKIE);
        $otherRetention->expiration = 365;

        $hash = $this->getHash(new CookieEntryCollection([$consentId]), $salesChannelContext);
        $otherRetentionHash = $this->getHash(new CookieEntryCollection([$otherRetention]), $salesChannelContext);

        static::assertSame($hash, $otherRetentionHash, 'Changing the consent log retention must not ask visitors again');
        static::assertSame(365, $otherRetention->expiration, 'The cookie lifetime sent to the client must stay unchanged');
    }

    public function testHashIsConsistentRegardlessOfOrder(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create two groups that will be added in different orders
        $group1 = new CookieGroup('test.group.a');
        $group1->setEntries(new CookieEntryCollection([
            new CookieEntry('cookie-z'),
            new CookieEntry('cookie-a'),
        ]));

        $group2 = new CookieGroup('test.group.b');
        $group2->setEntries(new CookieEntryCollection([
            new CookieEntry('cookie-y'),
            new CookieEntry('cookie-b'),
        ]));

        // Collection 1: A, B order
        $collection1 = new CookieGroupCollection([$group1, $group2]);

        // Collection 2: B, A order (different insertion order)
        $collection2 = new CookieGroupCollection([$group2, $group1]);

        $cookieProvider1 = static::createStub(CookieProvider::class);
        $cookieProvider1->method('getCookieGroups')->willReturn($collection1);

        $cookieProvider2 = static::createStub(CookieProvider::class);
        $cookieProvider2->method('getCookieGroups')->willReturn($collection2);

        $response1 = (new CookieRoute($cookieProvider1, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);
        $response2 = (new CookieRoute($cookieProvider2, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);

        // Hash should be the same regardless of collection order thanks to internal sorting
        static::assertSame($response1->getHash(), $response2->getHash(), 'Hash should be the same regardless of collection order');
    }

    public function testOriginalCookieGroupOrderIsPreserved(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create groups in a specific order: required, then others
        $requiredGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        $requiredGroup->setEntries(new CookieEntryCollection([new CookieEntry('session')]));

        $marketingGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_MARKETING);
        $marketingGroup->setEntries(new CookieEntryCollection([new CookieEntry('marketing')]));

        $statisticalGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);
        $statisticalGroup->setEntries(new CookieEntryCollection([new CookieEntry('analytics')]));

        // Add in specific order: required first, then others
        $originalGroups = new CookieGroupCollection([
            $requiredGroup,
            $marketingGroup,
            $statisticalGroup,
        ]);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')->willReturn($originalGroups);

        $response = (new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);
        $returnedGroups = $response->getCookieGroups();

        // Verify that the original order is preserved
        $groupsArray = array_values($returnedGroups->getElements());
        static::assertSame($requiredGroup, $groupsArray[0], 'Required group should be first');
        static::assertSame($marketingGroup, $groupsArray[1], 'Marketing group should be second');
        static::assertSame($statisticalGroup, $groupsArray[2], 'Statistical group should be third');
    }

    public function testHashIgnoresExtendedProperties(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create standard configuration
        $standardEntry = new CookieEntry('test-cookie');
        $standardGroup = new CookieGroup('test.group');
        $standardGroup->setEntries(new CookieEntryCollection([$standardEntry]));
        $standardGroups = new CookieGroupCollection([$standardGroup]);

        // Create configuration with extended CookieGroup and CookieEntry objects
        $extendedGroup = new class('test.group') extends CookieGroup {
            public string $dynamicProperty = 'this-should-not-affect-hash';

            public int $timestamp;

            /**
             * @var array<string, array<string, array<int, string>>>
             */
            public array $complexData = ['nested' => ['array' => ['structure']]];

            public object $objectProperty;

            public ?\Closure $callableProperty;

            public function __construct(string $technicalName)
            {
                parent::__construct($technicalName);
                $this->timestamp = time();
                $this->objectProperty = new \stdClass();
                $this->objectProperty->dynamic = random_int(1, 1000);
                $this->callableProperty = static fn () => 'dynamic';
            }
        };

        $extendedEntry = new class('test-cookie') extends CookieEntry {
            public string $extraData = 'this-should-not-affect-hash';

            /**
             * @var array<string, string>
             */
            public array $metadata = ['key' => 'value'];

            public \DateTimeInterface $createdAt;

            /**
             * @var array<int, int>
             */
            public array $largeArray;

            public function __construct(string $cookie)
            {
                parent::__construct($cookie);
                $this->createdAt = new \DateTime();
                $this->largeArray = range(1, 100);
            }
        };

        $extendedGroup->setEntries(new CookieEntryCollection([$extendedEntry]));
        $extendedGroups = new CookieGroupCollection([$extendedGroup]);

        $standardProvider = static::createStub(CookieProvider::class);
        $standardProvider->method('getCookieGroups')->willReturn($standardGroups);

        $extendedProvider = static::createStub(CookieProvider::class);
        $extendedProvider->method('getCookieGroups')->willReturn($extendedGroups);

        $standardResponse = (new CookieRoute($standardProvider, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);
        $extendedResponse = (new CookieRoute($extendedProvider, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);

        // Hash should be the same despite extended properties
        static::assertSame(
            $standardResponse->getHash(),
            $extendedResponse->getHash(),
            'Hash should be robust against extended object properties'
        );
    }

    public function testHashChangesWhenDefinedPropertiesChange(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create base cookie group
        $baseGroup = new CookieGroup('test.group');
        $baseGroup->description = 'Original description';
        $baseEntry = new CookieEntry('test-cookie');
        $baseEntry->name = 'Original name';
        $baseGroup->setEntries(new CookieEntryCollection([$baseEntry]));
        $groups1 = new CookieGroupCollection([$baseGroup]);

        // Clone the group and change only one defined property
        $modifiedGroup = clone $baseGroup;
        $modifiedGroup->description = 'Modified description'; // Only change this property
        $groups2 = new CookieGroupCollection([$modifiedGroup]);

        $provider1 = static::createStub(CookieProvider::class);
        $provider1->method('getCookieGroups')->willReturn($groups1);

        $provider2 = static::createStub(CookieProvider::class);
        $provider2->method('getCookieGroups')->willReturn($groups2);

        $response1 = (new CookieRoute($provider1, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);
        $response2 = (new CookieRoute($provider2, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext);

        // Hash should be different when defined properties change
        static::assertNotSame(
            $response1->getHash(),
            $response2->getHash(),
            'Hash should change when defined properties are modified'
        );
    }

    public function testThrowsCookieExceptionWhenHashGenerationFails(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create a cookie entry with malformed UTF-8 data that will cause json_encode to fail
        $malformedEntry = new CookieEntry("test-cookie\xB1\x31"); // Invalid UTF-8 sequence
        $cookieGroup = new CookieGroup('test.group');
        $cookieGroup->setEntries(new CookieEntryCollection([$malformedEntry]));
        $cookieGroups = new CookieGroupCollection([$cookieGroup]);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')
            ->willReturn($cookieGroups);

        $cookieRoute = new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher()));

        $this->expectExceptionObject(
            CookieException::hashGenerationFailed('Cookie configuration processing failed: JSON is invalid')
        );

        $cookieRoute->getCookieGroups(new Request(), $salesChannelContext);
    }

    public function testSetsCookieConfigHashValueWhenEntryExists(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create a cookie group with cookie-config-hash entry
        $hashEntry = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE);
        $hashEntry->value = 'old-hash';
        $otherEntry = new CookieEntry('other-cookie');

        $cookieGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        $cookieGroup->setEntries(new CookieEntryCollection([$hashEntry, $otherEntry]));
        $cookieGroups = new CookieGroupCollection([$cookieGroup]);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')->willReturn($cookieGroups);

        $cookieRoute = new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher()));
        $response = $cookieRoute->getCookieGroups(new Request(), $salesChannelContext);

        // Verify that the hash entry value was updated to the generated hash
        static::assertSame($response->getHash(), $hashEntry->value);
        static::assertNotSame('old-hash', $hashEntry->value);
    }

    public function testSetsCookieConfigHashValueHandlesGroupsWithoutEntries(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create groups: one without entries, one with hash entry
        $groupWithoutEntries = new CookieGroup('group.without.entries');
        // Don't set entries, so it remains null

        $hashEntry = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE);
        $hashEntry->value = 'old-hash';
        $groupWithHashEntry = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        $groupWithHashEntry->setEntries(new CookieEntryCollection([$hashEntry]));

        $cookieGroups = new CookieGroupCollection([$groupWithoutEntries, $groupWithHashEntry]);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')->willReturn($cookieGroups);

        $cookieRoute = new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher()));
        $response = $cookieRoute->getCookieGroups(new Request(), $salesChannelContext);

        // Verify that processing continues and hash is still set correctly
        static::assertSame($response->getHash(), $hashEntry->value);
    }

    public function testSetsCookieConfigHashValueStopsAfterFirstMatch(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        // Create two groups each with hash entries - required group should be first to test early return
        $requiredHashEntry = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE);
        $requiredHashEntry->value = 'old-hash-required';
        $requiredGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        $requiredGroup->setEntries(new CookieEntryCollection([$requiredHashEntry]));

        $secondHashEntry = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE);
        $secondHashEntry->value = 'old-hash-2';
        $secondGroup = new CookieGroup('second.group');
        $secondGroup->setEntries(new CookieEntryCollection([$secondHashEntry]));

        // Place required group first in collection to match early return behavior
        $cookieGroups = new CookieGroupCollection([$requiredGroup, $secondGroup]);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')->willReturn($cookieGroups);

        $cookieRoute = new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher()));
        $response = $cookieRoute->getCookieGroups(new Request(), $salesChannelContext);

        // Verify only the required group's hash entry was updated (method returns early on required group)
        static::assertSame($response->getHash(), $requiredHashEntry->value);
        static::assertSame('old-hash-2', $secondHashEntry->value); // Should remain unchanged
    }

    public function testCookieHashesCoverEveryEntryAndDirectGroupCookie(): void
    {
        $response = $this->getCookieGroups($this->createCookieGroups());

        static::assertSame(
            ['analytics', 'cookie-config-hash', 'cookie-preference', 'youtube-video'],
            array_keys($response->getCookieHashes())
        );
    }

    public function testCookieHashesAreIndependentOfTheOrder(): void
    {
        $cookieGroups = $this->createCookieGroups();
        $reversedGroups = [];
        foreach (array_reverse($cookieGroups->getElements()) as $cookieGroup) {
            $entries = $cookieGroup->getEntries();
            if ($entries !== null) {
                $cookieGroup->setEntries(new CookieEntryCollection(array_reverse($entries->getElements())));
            }
            $reversedGroups[] = $cookieGroup;
        }

        static::assertSame(
            $this->getCookieGroups($this->createCookieGroups())->getCookieHashes(),
            $this->getCookieGroups(new CookieGroupCollection($reversedGroups))->getCookieHashes()
        );
    }

    public function testCookieHashOfTheConfigurationHashCookieIgnoresTheGeneratedHash(): void
    {
        $original = $this->getCookieGroups($this->createCookieGroups());

        $changedGroups = $this->createCookieGroups();
        self::getAnalyticsEntry($changedGroups)->name = 'Tracking';
        $changed = $this->getCookieGroups($changedGroups);

        static::assertNotSame($original->getHash(), $changed->getHash());
        static::assertSame(
            $original->getCookieHashes()[CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE],
            $changed->getCookieHashes()[CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE]
        );
    }

    /**
     * @param \Closure(CookieGroupCollection): void $change
     */
    #[DataProvider('consentRelevantChangeProvider')]
    public function testCookieHashChangesOnlyForTheAffectedCookie(string $cookie, \Closure $change): void
    {
        $original = $this->getCookieGroups($this->createCookieGroups())->getCookieHashes();

        $changedGroups = $this->createCookieGroups();
        $change($changedGroups);
        $changed = $this->getCookieGroups($changedGroups)->getCookieHashes();

        static::assertNotSame($original[$cookie], $changed[$cookie]);
        unset($original[$cookie], $changed[$cookie]);
        static::assertSame($original, $changed, 'Cookies not affected by the change must keep their hash');
    }

    public static function consentRelevantChangeProvider(): \Generator
    {
        yield 'moving an entry to another group' => ['analytics', static function (CookieGroupCollection $groups): void {
            $groups->remove('statistics');
            $marketing = new CookieGroup('marketing');
            $marketing->name = 'Statistics';
            $marketing->setEntries(new CookieEntryCollection([self::createAnalyticsEntry()]));
            $groups->add($marketing);
        }];
        yield 'making the group of an entry required' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'statistics')->isRequired = true;
        }];
        yield 'renaming the group of an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'statistics')->name = 'Tracking';
        }];
        yield 'describing the group of an entry differently' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'statistics')->description = 'Used for advertising';
        }];
        yield 'changing the value of the group of an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'statistics')->value = '2';
        }];
        yield 'changing the expiration of the group of an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'statistics')->expiration = 365;
        }];
        yield 'renaming an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getAnalyticsEntry($groups)->name = 'Tracking';
        }];
        yield 'describing an entry differently' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getAnalyticsEntry($groups)->description = 'Used for advertising';
        }];
        yield 'changing the value of an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getAnalyticsEntry($groups)->value = '2';
        }];
        yield 'changing the expiration of an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getAnalyticsEntry($groups)->expiration = 365;
        }];
        yield 'hiding an entry' => ['analytics', static function (CookieGroupCollection $groups): void {
            self::getAnalyticsEntry($groups)->hidden = true;
        }];
        yield 'describing a direct group cookie differently' => ['youtube-video', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'comfort')->description = 'Plays videos';
        }];
        yield 'changing the expiration of a direct group cookie' => ['youtube-video', static function (CookieGroupCollection $groups): void {
            self::getGroup($groups, 'comfort')->expiration = 365;
        }];
        yield 'listing an entry in a second group' => ['analytics', static function (CookieGroupCollection $groups): void {
            $marketing = new CookieGroup('marketing');
            $marketing->name = 'Marketing';
            $marketing->setEntries(new CookieEntryCollection([self::createAnalyticsEntry()]));
            $groups->add($marketing);
        }];
    }

    public function testCookieHashOfACookieInSeveralGroupsCoversEveryGroup(): void
    {
        $cookieGroups = $this->createCookieGroups();
        $marketing = new CookieGroup('marketing');
        $marketing->name = 'Marketing';
        $marketing->setEntries(new CookieEntryCollection([self::createAnalyticsEntry()]));
        $cookieGroups->add($marketing);
        $original = $this->getCookieGroups($cookieGroups)->getCookieHashes();

        $marketing->description = 'Used for advertising';
        $changed = $this->getCookieGroups($cookieGroups)->getCookieHashes();

        static::assertNotSame($original['analytics'], $changed['analytics']);
    }

    public function testRemovingACookieKeepsTheHashesOfTheRemainingCookies(): void
    {
        $original = $this->getCookieGroups($this->createCookieGroups())->getCookieHashes();

        $changedGroups = $this->createCookieGroups();
        $changedGroups->remove('comfort');
        $changed = $this->getCookieGroups($changedGroups)->getCookieHashes();

        unset($original['youtube-video']);
        static::assertSame($original, $changed);
    }

    public function testPublishesExtension(): void
    {
        $request = new Request();
        $salesChannelContext = Generator::generateSalesChannelContext();
        $response = static::createStub(CookieRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('cookie-route.get-cookie-groups.pre', static function (CookieRouteExtension $extension) use ($request, $salesChannelContext, $response): void {
            static::assertSame(['request' => $request, 'salesChannelContext' => $salesChannelContext], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new CookieRoute(
            static::createStub(CookieProvider::class),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->getCookieGroups($request, $salesChannelContext));
    }

    private function getHash(CookieEntryCollection $requiredEntries, SalesChannelContext $salesChannelContext): string
    {
        $requiredGroup = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        $requiredGroup->setEntries($requiredEntries);

        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')->willReturn(new CookieGroupCollection([$requiredGroup]));

        return (new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher())))->getCookieGroups(new Request(), $salesChannelContext)->getHash();
    }

    private function getCookieGroups(CookieGroupCollection $cookieGroups): CookieRouteResponse
    {
        $cookieProvider = static::createStub(CookieProvider::class);
        $cookieProvider->method('getCookieGroups')->willReturn($cookieGroups);

        return (new CookieRoute($cookieProvider, new ExtensionDispatcher(new EventDispatcher())))
            ->getCookieGroups(new Request(), Generator::generateSalesChannelContext());
    }

    private function createCookieGroups(): CookieGroupCollection
    {
        $preference = new CookieEntry('cookie-preference');
        $preference->value = '1';
        $configHash = new CookieEntry(CookieProvider::COOKIE_ENTRY_CONFIG_HASH_COOKIE);
        $required = new CookieGroup(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED);
        $required->isRequired = true;
        $required->name = 'Technically required';
        $required->setEntries(new CookieEntryCollection([$preference, $configHash]));

        $statistics = new CookieGroup('statistics');
        $statistics->name = 'Statistics';
        $statistics->setEntries(new CookieEntryCollection([self::createAnalyticsEntry()]));

        $comfort = new CookieGroup('comfort');
        $comfort->name = 'YouTube video';
        $comfort->value = '1';
        $comfort->setCookie('youtube-video');

        return new CookieGroupCollection([$required, $statistics, $comfort]);
    }

    private static function createAnalyticsEntry(): CookieEntry
    {
        $entry = new CookieEntry('analytics');
        $entry->name = 'Google Analytics';
        $entry->value = '1';
        $entry->expiration = 30;

        return $entry;
    }

    private static function getGroup(CookieGroupCollection $groups, string $technicalName): CookieGroup
    {
        $group = $groups->get($technicalName);
        static::assertNotNull($group);

        return $group;
    }

    private static function getAnalyticsEntry(CookieGroupCollection $groups): CookieEntry
    {
        $entry = self::getGroup($groups, 'statistics')->getEntries()?->get('analytics');
        static::assertNotNull($entry);

        return $entry;
    }
}
