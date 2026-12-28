<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\DevOps\Environment\EnvironmentHelperTransformerData;
use Shopware\Core\DevOps\Environment\EnvironmentHelperTransformerInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Feature\Triggerer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 *
 * @phpstan-import-type FeatureFlagConfig from Feature
 */
#[Package('framework')]
#[CoversClass(Feature::class)]
class FeatureTest extends TestCase
{
    use EnvTestBehaviour;

    /**
     * @var array<string, mixed>
     */
    private array $serverVarsBackup;

    /**
     * @var array<string, mixed>
     */
    private array $envVarsBackup;

    /**
     * @var array<string, FeatureFlagConfig>
     */
    private array $featureConfigBackup;

    private ?Triggerer $deprecationTriggerBackup;

    private bool $emitDeprecationsBackup;

    protected function setUp(): void
    {
        $this->serverVarsBackup = $_SERVER;
        $this->envVarsBackup = $_ENV;
        $this->featureConfigBackup = Feature::getRegisteredFeatures();
        $this->deprecationTriggerBackup = Feature::$triggerer;
        $this->emitDeprecationsBackup = Feature::$emitDeprecations;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverVarsBackup;
        $_ENV = $this->envVarsBackup;
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures($this->featureConfigBackup);
        Feature::$triggerer = $this->deprecationTriggerBackup;
        Feature::$emitDeprecations = $this->emitDeprecationsBackup;
    }

    #[DisabledFeatures(['v6.8.0.0', 'v6.9.0.0'])]
    public function testThrowIfActiveIsSilentWhileInactive(): void
    {
        $triggerer = $this->createMock(Triggerer::class);
        $triggerer->expects($this->never())->method('deprecation');
        Feature::$triggerer = $triggerer;
        $this->setEnvVars(['TESTS_RUNNING' => false]);

        Feature::throwIfActive('v6.8.0.0', 'test');
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the major feature flag.
     */
    public function testThrowIfActiveCannotBeSilenced(): void
    {
        Feature::$emitDeprecations = false;
        $this->expectExceptionObject(FeatureException::error('Tried to access deprecated functionality: test'));

        Feature::silent('v6.8.0.0', static fn () => Feature::throwIfActive('v6.8.0.0', 'test'));
    }

    public function testThrowIfActiveIsSilentForPendingMajor(): void
    {
        $triggerer = $this->createMock(Triggerer::class);
        $triggerer->expects($this->never())->method('error');
        $triggerer->expects($this->never())->method('deprecation');
        Feature::$triggerer = $triggerer;
        Feature::resetRegisteredFeatures();
        Feature::registerFeature('FEATURE_ONE');

        Feature::throwIfActive('v6.9.0.0', 'test');
    }

    public function testFakeFeatureFlagsAreClean(): void
    {
        $this->setEnvVars([
            'FEATURE_ALL' => true,
            'FEATURE_NEXT_0000' => true,
            'V6_4_5_0' => true,
        ]);

        Feature::fake([], static function (): void {
            static::assertFalse(Feature::isActive('FEATURE_ALL'));
            static::assertFalse(Feature::isActive('FEATURE_NEXT_0000'));
            static::assertFalse(Feature::isActive('v6.4.5.0'));
        });

        Feature::fake([], static function (): void {
            $_SERVER['FEATURE_ALL'] = true;
            Feature::registerFeature('FEATURE_ONE', [
                'name' => 'Feature 1',
                'default' => true,
                'active' => true,
                'description' => 'This is a test feature',
            ]);
            Feature::registerFeature('FEATURE_TWO', [
                'name' => 'Feature 1',
                'default' => true,
                'active' => false,
                'description' => 'This is a test feature',
            ]);

            static::assertFalse(Feature::isActive('FEATURE_TWO'));
            static::assertTrue(Feature::isActive('FEATURE_ONE'));
        });

        static::assertArrayHasKey('FEATURE_ALL', $_SERVER);
        static::assertTrue($_SERVER['FEATURE_ALL']);

        static::assertArrayHasKey('FEATURE_NEXT_0000', $_SERVER);
        static::assertTrue($_SERVER['FEATURE_NEXT_0000']);

        static::assertArrayHasKey('FEATURE_NEXT_0000', $_ENV);
        static::assertTrue($_ENV['FEATURE_NEXT_0000']);

        static::assertArrayHasKey('V6_4_5_0', $_SERVER);
        static::assertTrue($_SERVER['V6_4_5_0']);
    }

    public function testNonMajorIsNotActiveIfSet(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'FEATURE_ONE' => [
                'name' => 'Feature 1',
                'default' => true,
                'active' => false,
                'description' => 'This is a test feature',
            ],
        ]);

        $_ENV['FEATURE_ONE'] = true;

        static::assertTrue(Feature::isActive('FEATURE_ONE'));
    }

    public function testFakeRestoresFeatureConfigAndEnv(): void
    {
        $beforeFeatureFlagConfig = Feature::getRegisteredFeatures();
        $beforeServerEnv = $_SERVER;

        Feature::fake([], static function (): void {
            $_SERVER = ['asdf' => 'foo'];
            Feature::resetRegisteredFeatures();
            Feature::registerFeature('foobar');
        });

        static::assertSame($beforeFeatureFlagConfig, Feature::getRegisteredFeatures());
        static::assertSame($beforeServerEnv, $_SERVER);
    }

    public function testFakeSetsFeatures(): void
    {
        static::assertArrayNotHasKey('FEATURE_NEXT_0000', $_SERVER);
        static::assertArrayNotHasKey('V6_4_5_0', $_SERVER);

        Feature::fake(['FEATURE_NEXT_0000', 'v6.4.5.0'], static function (): void {
            static::assertArrayHasKey('FEATURE_NEXT_0000', $_SERVER);
            static::assertTrue($_SERVER['FEATURE_NEXT_0000']);
            static::assertTrue(Feature::isActive('FEATURE_NEXT_0000'));

            static::assertArrayHasKey('V6_4_5_0', $_SERVER);
            static::assertTrue($_SERVER['V6_4_5_0']);
            static::assertTrue(Feature::isActive('v6.4.5.0'));
        });

        static::assertArrayNotHasKey('FEATURE_NEXT_0000', $_SERVER);
        static::assertArrayNotHasKey('v6.4.5.0', $_SERVER);
    }

    public function testWithFeatureEnabledPreservesOtherEnvFlags(): void
    {
        $this->setEnvVars([
            'V6_7_0_0' => true,
            'FEATURE_NEXT_0000' => true,
        ]);

        Feature::withFeatureEnabled('v6.4.5.0', static function (): void {
            static::assertTrue(Feature::isActive('v6.4.5.0'));
            static::assertTrue(Feature::isActive('v6.7.0.0'));
            static::assertTrue(Feature::isActive('FEATURE_NEXT_0000'));
        });

        static::assertArrayNotHasKey('V6_4_5_0', $_SERVER);
        static::assertTrue(Feature::isActive('v6.7.0.0'));
    }

    public function testWithFeatureDisabledPreservesOtherEnvFlags(): void
    {
        $this->setEnvVars([
            'V6_7_0_0' => true,
            'V6_8_0_0' => true,
        ]);

        Feature::withFeatureDisabled('v6.8.0.0', static function (): void {
            static::assertFalse(Feature::isActive('v6.8.0.0'));
            static::assertTrue(Feature::isActive('v6.7.0.0'));
        });

        static::assertTrue(Feature::isActive('v6.8.0.0'));
        static::assertTrue(Feature::isActive('v6.7.0.0'));
    }

    public function testWithFeatureHelpersReturnClosureResult(): void
    {
        $result = Feature::withFeatureEnabled('v6.4.5.0', static fn (): string => 'enabled');
        static::assertSame('enabled', $result);

        $result = Feature::withFeatureDisabled('v6.4.5.0', static fn (): string => 'disabled');
        static::assertSame('disabled', $result);
    }

    #[DisabledFeatures(['v6.5.0.0'])]
    public function testTriggerDeprecationOrThrowDoesNotThrowIfUninitialized(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->once())
            ->method('deprecation')
            ->with('', '', 'test');
        Feature::$triggerer = $deprecationTrigger;
        $this->setEnvVars(['TESTS_RUNNING' => false]);

        Feature::resetRegisteredFeatures();

        Feature::triggerDeprecationOrThrow('v6.5.0.0', 'test');
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testTriggerDeprecationOrThrowDoesNotEmitWhenMajorFlagIsInactive(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->never())->method('deprecation');
        Feature::$triggerer = $deprecationTrigger;
        Feature::$emitDeprecations = false;

        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'test');
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the major feature flag.
     */
    public function testTriggerDeprecationOrThrowStillThrowsWhenMajorFlagIsActiveAndDeprecationsAreDisabled(): void
    {
        Feature::$emitDeprecations = false;

        $this->expectExceptionObject(FeatureException::error('Tried to access deprecated functionality: test'));
        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'test');
    }

    #[DisabledFeatures(['v6.5.0.0'])]
    public function testTriggerDeprecationOrThrowThrowsForUnregisteredFeature(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->never())->method('deprecation');
        Feature::$triggerer = $deprecationTrigger;

        Feature::resetRegisteredFeatures();
        Feature::registerFeature('FEATURE_ONE');

        $this->expectExceptionObject(FeatureException::error('Tried to access deprecated functionality: test'));
        Feature::triggerDeprecationOrThrow('v6.5.0.0', 'test');
    }

    #[DisabledFeatures(['v6.5.0.0'])]
    public function testTriggerDeprecationOrThrowStaysSilentWhileSilentUntilFlagIsInactive(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->never())->method('deprecation');
        Feature::$triggerer = $deprecationTrigger;
        $this->setEnvVars(['TESTS_RUNNING' => false]);

        Feature::resetRegisteredFeatures();
        Feature::registerFeature('v6.5.0.0');

        Feature::triggerDeprecationOrThrow('v6.6.0.0', 'test', silentUntil: 'v6.5.0.0');
    }

    public function testTriggerDeprecationOrThrowDeprecatesOnceSilentUntilFlagIsActive(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->once())
            ->method('deprecation')
            ->with('', '', 'test');
        Feature::$triggerer = $deprecationTrigger;
        $this->setEnvVars(['TESTS_RUNNING' => false, 'V6_5_0_0' => true, 'V6_6_0_0' => false]);

        Feature::resetRegisteredFeatures();
        Feature::registerFeature('v6.5.0.0');
        Feature::registerFeature('v6.6.0.0');

        Feature::triggerDeprecationOrThrow('v6.6.0.0', 'test', silentUntil: 'v6.5.0.0');
    }

    public function testTriggerDeprecationOrThrowOnlyWarnsWhileTheMajorFlagIsNotRegisteredYet(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->once())
            ->method('deprecation')
            ->with('', '', 'test');
        Feature::$triggerer = $deprecationTrigger;
        $this->setEnvVars(['TESTS_RUNNING' => false, 'V6_5_0_0' => true]);

        Feature::resetRegisteredFeatures();
        Feature::registerFeature('v6.5.0.0');

        Feature::triggerDeprecationOrThrow('v6.6.0.0', 'test', silentUntil: 'v6.5.0.0');
    }

    public function testTriggerDeprecationOrThrowThrowsOnceMajorFlagIsActiveDespiteSilentUntil(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->never())->method('deprecation');
        Feature::$triggerer = $deprecationTrigger;
        $this->setEnvVars(['TESTS_RUNNING' => false, 'V6_5_0_0' => true, 'V6_6_0_0' => true]);

        Feature::resetRegisteredFeatures();
        Feature::registerFeature('v6.5.0.0');
        Feature::registerFeature('v6.6.0.0');

        $this->expectExceptionObject(FeatureException::error('Tried to access deprecated functionality: test'));
        Feature::triggerDeprecationOrThrow('v6.6.0.0', 'test', silentUntil: 'v6.5.0.0');
    }

    public function testSetActive(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'FEATURE_ONE' => [
                'name' => 'Feature 1',
                'default' => true,
                'active' => true,
                'description' => 'This is a test feature',
            ],
        ]);

        static::assertTrue(Feature::isActive('FEATURE_ONE'));

        Feature::setActive('FEATURE_ONE', false);

        static::assertFalse(Feature::isActive('FEATURE_ONE'));

        Feature::setActive('FEATURE_ONE', true);

        static::assertTrue(Feature::isActive('FEATURE_ONE'));
    }

    public function testSetActiveOnUnregisteredFeature(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'FEATURE_ONE' => [
                'name' => 'Feature 1',
                'default' => true,
                'active' => true,
                'description' => 'This is a test feature',
            ],
        ]);

        static::assertFalse(Feature::has('FEATURE_TWO'));

        $this->expectExceptionObject(FeatureException::featureNotRegistered('FEATURE_TWO'));

        Feature::setActive('FEATURE_TWO', false);
    }

    public function testTriggerDeprecationOrThrowThrows(): void
    {
        $this->expectExceptionObject(FeatureException::error('Tried to access deprecated functionality: test'));

        Feature::triggerDeprecationOrThrow('v6.5.0.0', 'test');
    }

    #[TestDox('Feature::callSilentIfInactive suppresses Feature::triggerDeprecationOrThrow for the same inactive flag, so no E_USER_DEPRECATED is emitted')]
    #[DisabledFeatures(['v6.5.0.0'])]
    public function testCallSilentIfInactiveSuppressesDeprecationForInactiveFeature(): void
    {
        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->never())->method('deprecation');
        Feature::$triggerer = $deprecationTrigger;

        Feature::callSilentIfInactive('v6.5.0.0', static function (): void {
            Feature::triggerDeprecationOrThrow('v6.5.0.0', 'deprecated message');
        });
    }

    #[DisabledFeatures(['v6.5.0.0'])]
    #[DataProvider('callSilentIfInactiveProvider')]
    public function testCallSilentIfInactive(string $majorVersion, string $deprecatedMessage, ?string $introducedIn): void
    {
        $this->setEnvVars(['TESTS_RUNNING' => false]);

        $deprecationTrigger = $this->createMock(Triggerer::class);
        $deprecationTrigger->expects($this->once())
            ->method('deprecation')
            ->with($introducedIn === null ? '' : 'shopware/core', $introducedIn ?? '', $deprecatedMessage);
        Feature::$triggerer = $deprecationTrigger;

        Feature::callSilentIfInactive('v6.5.0.0', static function () use ($deprecatedMessage, $majorVersion, $introducedIn): void {
            Feature::triggerDeprecationOrThrow($majorVersion, $deprecatedMessage, $introducedIn);
        });
    }

    #[DataProvider('deprecatedMethodMessageProvider')]
    public function testDeprecatedMethodMessage(string $expectedMessage, string $className, string $methodName): void
    {
        $message = Feature::deprecatedMethodMessage($className, $methodName, 'v6.7.0.0');
        static::assertSame($expectedMessage, $message);
    }

    public function testFeatureAllMajorActivatesEveryRegisteredFlag(): void
    {
        // Fake FEATURE_ALL so Core/DevOps/Environment/EnvironmentHelper::getVariable returns "major"
        $orgFeatureAll = $_SERVER['FEATURE_ALL'] ?? '';
        $_SERVER['FEATURE_ALL'] = 'major';

        static::assertSame('major', EnvironmentHelper::getVariable('FEATURE_ALL'));

        // Register a version flag and an unrelated feature.
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'v6.8.0.0' => [
                'name' => 'Major',
                'default' => false,
                'description' => 'This is a major feature',
            ],
            'UNRELATED' => [
                'name' => 'None Major',
                'default' => false,
                'description' => 'This isn\'t a major feature',
            ],
        ]);

        static::assertTrue(Feature::isActive('v6.8.0.0'));
        static::assertTrue(Feature::isActive('UNRELATED'));

        // Restore $_SERVER state
        $_SERVER['FEATURE_ALL'] = $orgFeatureAll;
    }

    public function testIsActiveHandlesNullAndLowercaseEnvOverrides(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'FEATURE_ONE' => ['default' => true],
            'FEATURE_TWO' => ['default' => false],
        ]);

        // Null in $_SERVER with no $_ENV still counts as explicit env override (false)
        $_SERVER['FEATURE_ONE'] = null;
        unset($_ENV['FEATURE_ONE']);
        static::assertFalse(Feature::isActive('FEATURE_ONE'));

        // Null in $_SERVER falls back to $_ENV value
        $_ENV['FEATURE_ONE'] = '1';
        static::assertTrue(Feature::isActive('FEATURE_ONE'));

        // False in $_SERVER overrides truthy $_ENV
        $_SERVER['FEATURE_ONE'] = false;
        $_ENV['FEATURE_ONE'] = '1';
        static::assertFalse(Feature::isActive('FEATURE_ONE'));

        // Lowercase env var activates feature
        unset($_SERVER['FEATURE_TWO'], $_ENV['FEATURE_TWO']);
        $_SERVER['feature_two'] = '1';
        static::assertTrue(Feature::isActive('FEATURE_TWO'));

        // Uppercase false wins over lowercase true
        $_SERVER['FEATURE_TWO'] = 'false';
        static::assertFalse(Feature::isActive('FEATURE_TWO'));
    }

    public function testIsActiveHandlesMajorChainsAndCycles(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'v9.1.0.0' => ['default' => false, 'major' => 'v9.2.0.0'],
            'v9.2.0.0' => ['default' => true],
            'FEATURE_CHAIN' => ['default' => false, 'major' => 'v9.1.0.0'],
            'FEATURE_DEFAULT_TRUE' => ['default' => true, 'major' => 'v9.3.0.0'],
            'v9.3.0.0' => ['default' => false, 'active' => false],
            'v9.4.0.0' => ['default' => false, 'major' => 'v9.4.0.0'],
            'FEATURE_CYCLIC' => ['default' => false, 'major' => 'v9.4.0.0'],
            'FEATURE_UNREGISTERED_MAJOR' => ['default' => false, 'major' => 'v9.9.0.0'],
        ]);

        // Grandparent major active enables leaf feature
        static::assertTrue(Feature::isActive('FEATURE_CHAIN'));

        // Inactive parent major does not override child default => true
        static::assertTrue(Feature::isActive('FEATURE_DEFAULT_TRUE'));

        // Cyclic major terminates safely and evaluates to false
        static::assertFalse(Feature::isActive('FEATURE_CYCLIC'));

        // Unregistered major does not activate or trigger an unknown-feature warning
        $triggerer = $this->createMock(Triggerer::class);
        $triggerer->expects($this->never())->method('error');
        Feature::$triggerer = $triggerer;
        $_SERVER['APP_ENV'] = 'dev';
        static::assertFalse(Feature::isActive('FEATURE_UNREGISTERED_MAJOR'));
    }

    public function testIsActiveRespectsEnvironmentHelperTransformers(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            'v9.1.0.0' => ['default' => false],
            'FEATURE_DIRECT' => ['default' => false],
            'FEATURE_LOWER' => ['default' => false],
            'FEATURE_VIA_MAJOR' => ['default' => false, 'major' => 'v9.1.0.0'],
            'FEATURE_ALL_TARGET' => ['default' => false],
        ]);

        $_SERVER['FEATURE_DIRECT'] = 'false';
        $_SERVER['feature_lower'] = 'false';
        $_SERVER['V9_1_0_0'] = 'false';
        unset($_SERVER['FEATURE_ALL'], $_ENV['FEATURE_ALL']);

        EnvironmentHelper::addTransformer(ForceFeatureValuesTransformer::class);

        try {
            static::assertTrue(Feature::isActive('FEATURE_DIRECT'));
            static::assertTrue(Feature::isActive('FEATURE_LOWER'));
            static::assertTrue(Feature::isActive('FEATURE_VIA_MAJOR'));
            static::assertFalse(Feature::isActive('FEATURE_ALL_TARGET'));

            $_SERVER['FEATURE_ALL'] = 'enable_all';
            static::assertTrue(Feature::isActive('FEATURE_ALL_TARGET'));
        } finally {
            EnvironmentHelper::removeAllTransformers();
        }
    }

    public function testIsActiveWarnsOnUnknownFeatureOnlyOutsideProd(): void
    {
        Feature::resetRegisteredFeatures();
        Feature::registerFeature('KNOWN_FEATURE');

        $devTriggerer = $this->createMock(Triggerer::class);
        $devTriggerer->expects($this->once())
            ->method('error')
            ->with('Unknown feature "UNKNOWN_FEATURE"', \E_USER_WARNING);
        Feature::$triggerer = $devTriggerer;
        $_SERVER['APP_ENV'] = 'dev';

        static::assertFalse(Feature::isActive('UNKNOWN_FEATURE'));

        $prodTriggerer = $this->createMock(Triggerer::class);
        $prodTriggerer->expects($this->never())->method('error');
        Feature::$triggerer = $prodTriggerer;
        $_SERVER['APP_ENV'] = 'prod';

        static::assertFalse(Feature::isActive('UNKNOWN_FEATURE'));
    }

    public static function deprecatedMethodMessageProvider(): \Generator
    {
        yield 'message with class and method string' => [
            'Method "Shopware\Tests\Unit\Core\Framework\FeatureTest::deprecatedMethodMessageProvider()" is deprecated and will be removed in v6.7.0.0.',
            self::class,
            'deprecatedMethodMessageProvider',
        ];

        yield 'message with class and method magic constant' => [
            'Method "Shopware\Tests\Unit\Core\Framework\FeatureTest::deprecatedMethodMessageProvider()" is deprecated and will be removed in v6.7.0.0.',
            self::class,
            __METHOD__,
        ];
    }

    public static function callSilentIfInactiveProvider(): \Generator
    {
        yield 'Execute a callable with inactivated feature flag and throw a bare deprecation when introducedIn is omitted' => [
            // `v6.4.0.0` is not registered as feature flag, therefore it will always throw the deprecation
            'v6.4.0.0', 'deprecated message', null,
        ];

        yield 'Execute a callable with inactivated feature flag and throw a deprecation prefixed with the introduction version' => [
            'v6.4.0.0', 'deprecated message', 'v6.3.0.0',
        ];
    }
}

/**
 * @internal
 */
class ForceFeatureValuesTransformer implements EnvironmentHelperTransformerInterface
{
    public static function transform(EnvironmentHelperTransformerData $data): void
    {
        if (\in_array($data->getKey(), ['FEATURE_DIRECT', 'feature_lower', 'V9_1_0_0'], true)) {
            $data->setValue('1');
        }

        if ($data->getKey() === 'FEATURE_ALL' && $data->getValue() === 'enable_all') {
            $data->setValue('1');
        }
    }
}
