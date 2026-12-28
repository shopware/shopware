<?php declare(strict_types=1);

namespace Shopware\Core\Framework;

use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesFinal;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Feature\Triggerer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Script\Debugging\ScriptTraces;

/**
 * @phpstan-type FeatureFlagConfig array{name?: string, default?: boolean, major?: string, description?: string, active?: bool, static?: bool, toggleable?: bool, type?: string}
 */
#[Package('framework')]
#[BecomesFinal(version: 'v6.8.0')]
class Feature
{
    final public const ALL_MAJOR = 'major';

    /**
     * @internal
     */
    public static bool $emitDeprecations = true;

    /**
     * @internal
     */
    public static ?Triggerer $triggerer = null;

    /**
     * @var array<string, true>
     */
    private static array $silent = [];

    /**
     * @var array<string, FeatureFlagConfig>
     */
    private static array $registeredFeatures = [];

    /**
     * Memoization of normalizeName(). The transform is pure and deterministic, and the method is
     * called on every Feature::isActive()/setActive()/... invocation (hundreds of times per request).
     *
     * @var array<string, string>
     */
    private static array $normalizedNames = [];

    /**
     * @var array<string, string>
     */
    private static array $lowercaseNames = [];

    /**
     * @var array<string, bool>
     */
    private static array $majorVersionFlags = [];

    public static function normalizeName(string $name): string
    {
        /*
         * Examples:
         * - NEXT-1234
         * - FEATURE_NEXT_1234
         * - SAAS_321
         * - v6.5.0.0 => v6_5_0_0
         */
        return self::$normalizedNames[$name] ??= \strtoupper(\str_replace(['.', ':', '-'], '_', $name));
    }

    /**
     * @internal
     */
    public static function isMajorVersionFlag(string $name): bool
    {
        $normalized = self::$normalizedNames[$name] ?? self::normalizeName($name);

        return self::$majorVersionFlags[$normalized] ??= (bool) \preg_match('/^V\d+_\d+_0_0$/D', $normalized);
    }

    /**
     * @template TReturn of mixed
     *
     * @param array<string> $features
     * @param \Closure(): TReturn $closure
     *
     * @return TReturn
     */
    public static function fake(array $features, \Closure $closure)
    {
        $before = self::$registeredFeatures;
        $serverVarsBackup = $_SERVER;

        try {
            self::$registeredFeatures = [];
            foreach ($_SERVER as $key => $value) {
                if (str_starts_with($key, 'v6.') || str_starts_with($key, 'FEATURE_') || str_starts_with($key, 'V6_')) {
                    // set to false so that $_ENV is not checked
                    $_SERVER[$key] = false;
                }
            }

            if ($features) {
                foreach ($features as $feature) {
                    $_SERVER[Feature::normalizeName($feature)] = true;
                }
            }

            $result = $closure();
        } finally {
            self::$registeredFeatures = $before;
            $_SERVER = $serverVarsBackup;
        }

        return $result;
    }

    /**
     * Temporarily enables a single feature while preserving the rest of the environment.
     * Prefer this over {@see fake} when a test wants to flip one flag without replicating
     * the full production baseline.
     *
     * @template TReturn of mixed
     *
     * @param \Closure(): TReturn $closure
     *
     * @return TReturn
     */
    public static function withFeatureEnabled(string $feature, \Closure $closure)
    {
        return self::withFeatureValue($feature, true, $closure);
    }

    /**
     * Mirror of {@see withFeatureEnabled} — disables a single feature while preserving
     * the rest of the environment.
     *
     * @template TReturn of mixed
     *
     * @param \Closure(): TReturn $closure
     *
     * @return TReturn
     */
    public static function withFeatureDisabled(string $feature, \Closure $closure)
    {
        return self::withFeatureValue($feature, false, $closure);
    }

    /**
     * Determines weather a feature is active or not.
     *
     * An explicit environment or runtime value wins over FEATURE_ALL and an active parent major.
     * Any truthy FEATURE_ALL value enables every registered feature. A feature whose `major`
     * configuration names a version flag also becomes active when that version flag is active.
     */
    public static function isActive(string $feature): bool
    {
        $feature = self::$normalizedNames[$feature] ?? self::normalizeName($feature);
        $config = self::$registeredFeatures[$feature] ?? null;

        if ($config === null
            && self::$registeredFeatures !== []
            && EnvironmentHelper::getVariable('APP_ENV', 'prod') !== 'prod'
        ) {
            (self::$triggerer ??= new Triggerer())->error('Unknown feature "' . $feature . '"', \E_USER_WARNING);
        }

        if (EnvironmentHelper::hasTransformers()) {
            return self::resolveActiveWithTransformers($feature, $config);
        }

        // Specific configurations have higher priority than FEATURE_ALL
        if (\array_key_exists($feature, $_SERVER) || \array_key_exists($feature, $_ENV)) {
            $value = (string) ($_SERVER[$feature] ?? $_ENV[$feature] ?? '');

            return $value && $value !== 'false';
        }

        $lowerFeature = self::$lowercaseNames[$feature] ??= \strtolower($feature);
        if (\array_key_exists($lowerFeature, $_SERVER) || \array_key_exists($lowerFeature, $_ENV)) {
            $value = (string) ($_SERVER[$lowerFeature] ?? $_ENV[$lowerFeature] ?? '');

            return $value && $value !== 'false';
        }

        if ($config !== null && \array_key_exists('active', $config)) {
            return (bool) $config['active'];
        }

        $featureAll = (string) ($_SERVER['FEATURE_ALL'] ?? $_ENV['FEATURE_ALL'] ?? '');
        if ($featureAll && $featureAll !== 'false' && ($config !== null || self::$registeredFeatures === [])) {
            return true;
        }

        if ($config === null) {
            return false;
        }

        if ((bool) ($config['default'] ?? false)) {
            return true;
        }

        $major = $config['major'] ?? null;
        $hops = 0;
        while (\is_string($major) && $hops < 10) {
            ++$hops;
            $normalizedMajor = self::$normalizedNames[$major] ?? self::normalizeName($major);
            if (!(self::$majorVersionFlags[$normalizedMajor] ?? self::isMajorVersionFlag($normalizedMajor))) {
                return false;
            }

            $majorConfig = self::$registeredFeatures[$normalizedMajor] ?? null;
            if ($majorConfig === null) {
                return false;
            }

            if (\array_key_exists($normalizedMajor, $_SERVER) || \array_key_exists($normalizedMajor, $_ENV)) {
                $value = (string) ($_SERVER[$normalizedMajor] ?? $_ENV[$normalizedMajor] ?? '');

                return $value && $value !== 'false';
            }

            $lowerMajor = self::$lowercaseNames[$normalizedMajor] ??= \strtolower($normalizedMajor);
            if (\array_key_exists($lowerMajor, $_SERVER) || \array_key_exists($lowerMajor, $_ENV)) {
                $value = (string) ($_SERVER[$lowerMajor] ?? $_ENV[$lowerMajor] ?? '');

                return $value && $value !== 'false';
            }

            if (\array_key_exists('active', $majorConfig)) {
                return (bool) $majorConfig['active'];
            }

            if ((bool) ($majorConfig['default'] ?? false)) {
                return true;
            }

            $major = $majorConfig['major'] ?? null;
        }

        return false;
    }

    public static function ifActive(string $flagName, \Closure $closure): void
    {
        self::isActive($flagName) && $closure();
    }

    public static function setActive(string $feature, bool $active): void
    {
        $feature = self::normalizeName($feature);

        if (!isset(self::$registeredFeatures[$feature])) {
            throw FeatureException::featureNotRegistered($feature);
        }

        self::$registeredFeatures[$feature]['active'] = $active;
    }

    public static function ifNotActive(string $flagName, \Closure $closure): void
    {
        !self::isActive($flagName) && $closure();
    }

    public static function callSilentIfInactive(string $flagName, \Closure $closure): void
    {
        $before = isset(self::$silent[$flagName]);
        self::$silent[$flagName] = true;

        try {
            if (!self::isActive($flagName)) {
                $closure();
            }
        } finally {
            if (!$before) {
                unset(self::$silent[$flagName]);
            }
        }
    }

    /**
     * @template TReturn of mixed
     *
     * @param \Closure(): TReturn $closure
     *
     * @return TReturn
     */
    public static function silent(string $flagName, \Closure $closure): mixed
    {
        $before = isset(self::$silent[$flagName]);
        self::$silent[$flagName] = true;

        try {
            $result = $closure();
        } finally {
            if (!$before) {
                unset(self::$silent[$flagName]);
            }
        }

        return $result;
    }

    public static function skipTestIfInActive(string $flagName, TestCase $test): void
    {
        if (self::isActive($flagName)) {
            return;
        }

        $test->markTestSkipped('Skipping feature test due to inactive flag "' . $flagName . '"');
    }

    public static function skipTestIfActive(string $flagName, TestCase $test): void
    {
        if (!self::isActive($flagName)) {
            return;
        }

        $test->markTestSkipped('Skipping feature test due to active flag "' . $flagName . '"');
    }

    public static function throwException(string $flag, string $message, bool $state = true): void
    {
        if (self::isActive($flag) === $state || (self::$registeredFeatures !== [] && !self::has($flag))) {
            throw FeatureException::error($message);
        }

        if (\PHP_SAPI !== 'cli') {
            ScriptTraces::addDeprecationNotice($message);
        }
    }

    public static function throwIfActive(string $majorFlag, string $message): void
    {
        if ((self::$registeredFeatures === [] || self::has($majorFlag)) && self::isActive($majorFlag)) {
            throw FeatureException::error('Tried to access deprecated functionality: ' . $message);
        }
    }

    public static function triggerDeprecationOrThrow(string $majorFlag, string $message, ?string $introducedIn = null, ?string $silentUntil = null): void
    {
        if ($silentUntil !== null && !self::isActive($silentUntil)) {
            return;
        }

        if (isset(self::$silent[$majorFlag])) {
            return;
        }

        // A silenced deprecation may name a major flag that is not registered yet, so a removal can be announced
        // before the major that carries it exists. Enforcing the flag here would reject that pending major.
        $majorFlagPending = $silentUntil !== null && self::$registeredFeatures !== [] && !self::has($majorFlag);

        if (!$majorFlagPending) {
            if (self::isActive($majorFlag)) {
                throw FeatureException::error('Tried to access deprecated functionality: ' . $message);
            }

            if (self::$registeredFeatures !== [] && !self::has($majorFlag)) {
                throw FeatureException::error('Tried to access deprecated functionality: ' . $message);
            }
        }

        // Suppress notices in production, but still enforce removal in major mode.
        if (!self::$emitDeprecations) {
            return;
        }

        if (\PHP_SAPI !== 'cli') {
            ScriptTraces::addDeprecationNotice($message);
        }

        if (EnvironmentHelper::getVariable('TESTS_RUNNING')) {
            // no need to trigger deprecation in tests as we cover all cases of the feature flag behaviour
            return;
        }

        if ($introducedIn === null) {
            (self::$triggerer ??= new Triggerer())->deprecation('', '', $message);

            return;
        }

        (self::$triggerer ??= new Triggerer())->deprecation('shopware/core', $introducedIn, $message);
    }

    public static function deprecatedMethodMessage(string $class, string $method, string $majorVersion, ?string $replacement = null): string
    {
        $fullQualifiedMethodName = \sprintf('%s::%s', $class, $method);
        if (str_contains($method, '::')) {
            $fullQualifiedMethodName = $method;
        }

        $message = \sprintf(
            'Method "%s()" is deprecated and will be removed in %s.',
            $fullQualifiedMethodName,
            $majorVersion
        );

        if ($replacement) {
            $message = \sprintf('%s Use "%s" instead.', $message, $replacement);
        }

        return $message;
    }

    public static function deprecatedClassMessage(string $class, string $majorVersion, ?string $replacement = null): string
    {
        $message = \sprintf(
            'Class "%s" is deprecated and will be removed in %s.',
            $class,
            $majorVersion
        );

        if ($replacement) {
            $message = \sprintf('%s Use "%s" instead.', $message, $replacement);
        }

        return $message;
    }

    public static function has(string $flag): bool
    {
        $flag = self::$normalizedNames[$flag] ?? self::normalizeName($flag);

        return isset(self::$registeredFeatures[$flag]);
    }

    /**
     * @return array<string, bool>
     */
    public static function getAll(bool $denormalized = true): array
    {
        $resolvedFlags = [];

        foreach (self::$registeredFeatures as $name => $_) {
            $active = self::isActive($name);
            $resolvedFlags[$name] = $active;

            if (!$denormalized) {
                continue;
            }
            $resolvedFlags[self::denormalize($name)] = $active;
        }

        return $resolvedFlags;
    }

    /**
     * @param FeatureFlagConfig $metaData
     *
     * @internal
     */
    public static function registerFeature(string $name, array $metaData = []): void
    {
        $name = self::normalizeName($name);

        // merge with existing data

        /** @var FeatureFlagConfig $metaData */
        $metaData = array_merge(
            self::$registeredFeatures[$name] ?? [],
            $metaData
        );

        // set defaults
        $metaData['default'] = (bool) ($metaData['default'] ?? false);
        $metaData['description'] = (string) ($metaData['description'] ?? '');

        self::$registeredFeatures[$name] = $metaData;
    }

    /**
     * @param array<string, FeatureFlagConfig>|list<string> $registeredFeatures
     *
     * @internal
     */
    public static function registerFeatures(iterable $registeredFeatures): void
    {
        foreach ($registeredFeatures as $flag => $data) {
            // old format
            if (\is_string($data)) {
                $flag = $data;
                $data = [];
            }

            self::registerFeature((string) $flag, $data);
        }
    }

    /**
     * @internal
     */
    public static function resetRegisteredFeatures(): void
    {
        self::$registeredFeatures = [];
    }

    /**
     * @internal
     *
     * @return array<string, FeatureFlagConfig>
     */
    public static function getRegisteredFeatures(): array
    {
        return self::$registeredFeatures;
    }

    /**
     * @template TReturn of mixed
     *
     * @param \Closure(): TReturn $closure
     *
     * @return TReturn
     */
    private static function withFeatureValue(string $feature, bool $enabled, \Closure $closure)
    {
        $serverVarsBackup = $_SERVER;

        try {
            $_SERVER[self::normalizeName($feature)] = $enabled;

            return $closure();
        } finally {
            $_SERVER = $serverVarsBackup;
        }
    }

    private static function isTrue(string $value): bool
    {
        return $value && $value !== 'false';
    }

    private static function denormalize(string $name): string
    {
        return \strtolower(\str_replace(['_'], '.', $name));
    }

    /**
     * @param FeatureFlagConfig|null $config
     */
    private static function resolveActiveWithTransformers(string $feature, ?array $config, int $depth = 0): bool
    {
        if (EnvironmentHelper::hasVariable($feature)) {
            return self::isTrue((string) EnvironmentHelper::getVariable($feature));
        }

        $lowerFeature = self::$lowercaseNames[$feature] ??= \strtolower($feature);
        if (EnvironmentHelper::hasVariable($lowerFeature)) {
            return self::isTrue((string) EnvironmentHelper::getVariable($lowerFeature));
        }

        if ($config !== null && \array_key_exists('active', $config)) {
            return (bool) $config['active'];
        }

        if (self::isTrue((string) EnvironmentHelper::getVariable('FEATURE_ALL', ''))
            && ($config !== null || self::$registeredFeatures === [])
        ) {
            return true;
        }

        if ($config === null) {
            return false;
        }

        if ((bool) ($config['default'] ?? false)) {
            return true;
        }

        $major = $config['major'] ?? null;
        if ($depth < 10 && \is_string($major)) {
            $normalizedMajor = self::$normalizedNames[$major] ?? self::normalizeName($major);
            $majorConfig = self::$registeredFeatures[$normalizedMajor] ?? null;
            if ($majorConfig !== null
                && (self::$majorVersionFlags[$normalizedMajor] ?? self::isMajorVersionFlag($normalizedMajor))
                && self::resolveActiveWithTransformers($normalizedMajor, $majorConfig, $depth + 1)
            ) {
                return true;
            }
        }

        return false;
    }
}
