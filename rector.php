<?php declare(strict_types=1);

use Frosh\Rector\Rule\v68\EntitySearchResultGetEntitiesRector;
use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\BooleanAnd\SimplifyEmptyArrayCheckRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodeQuality\Rector\Identical\StrlenZeroToIdenticalEmptyStringRector;
use Rector\CodeQuality\Rector\Ternary\TernaryEmptyArrayArrayDimFetchToCoalesceRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\Php55\Rector\Class_\ClassConstantToSelfClassRector;
use Rector\Php74\Rector\If_\IfToNullCoalescingAssignRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\FlipAssertRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamTypeBasedOnPHPUnitDataProviderRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrowFunctionParamArrayWhereDimFetchRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\AddParamArrayDocblockFromDimFetchAccessRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\AddReturnDocblockForJsonArrayRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\DocblockGetterReturnArrayFromPropertyDocblockVarRector;

return RectorConfig::configure()
    ->withSymfonyContainerXml(__DIR__ . '/var/cache/static_phpstan_dev/Shopware_Core_DevOps_StaticAnalyze_StaticAnalyzeKernelPhpstan_devDebugContainer.xml')
    // resolves container->get('<service id>') to the service class during rule analysis, the same
    // way phpstan-symfony does for the phpstan runs; type-based rules cannot see through the
    // container lookup without it
    ->withPHPStanConfigs([__DIR__ . '/rector-phpstan.neon'])
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withFileExtensions(['php'])
    // bigger chunks keep the workers busy with actual analysis instead of per-chunk overhead
    ->withParallel(jobSize: 128)
    ->withSkip([
        __DIR__ . '/src/Core/Framework/Script/ServiceStubs.php',

        '**/vendor/*',
        '**/node_modules/*',
        '**/Resources/*',

        // string callables accept the object|string parts of array callables, strval(...) does not
        FunctionFirstClassCallableRector::class => [
            __DIR__ . '/src/Core/Framework/Adapter/Twig/SecurityExtension.php',
        ],

        // BC test deliberately covering the deprecated delegations until their removal
        EntitySearchResultGetEntitiesRector::class => [
            __DIR__ . '/tests/unit/Core/Framework/DataAbstractionLayer/Search/EntitySearchResultTest.php',
        ],

        // PHPStan rule fixtures where the local variable is part of the case under test
        SimplifyUselessVariableRector::class => [
            __DIR__ . '/tests/devops/Core/DevOps/StaticAnalyse/PHPStan/Rules/data/CodeCoverageIgnoreEvaluation/SingleLocalWriteClass.php',
            __DIR__ . '/tests/devops/Core/DevOps/StaticAnalyse/PHPStan/Rules/data/NoCreateMockWithoutExpectationsRule/AbstractBaseCases.php',
        ],

        FlipAssertRector::class => [
            // PHPStan rule fixture where the argument order is part of the case under test
            __DIR__ . '/tests/devops/Core/DevOps/StaticAnalyse/PHPStan/Rules/data/AssertEqualsCanonicalizingListArgumentRule/Cases.php',
            // the expected class comes from the data provider, $exception::class is the actual value
            __DIR__ . '/tests/integration/Core/Content/ImportExport/Service/MappingServiceTest.php',
        ],
    ])
    ->withCache(
        cacheDirectory: __DIR__ . '/var/cache/rector',
        cacheClass: FileCacheStorage::class,
    )
    ->withRules([
        // Guards against the deprecated collection surface of EntitySearchResult (see #18655)
        EntitySearchResultGetEntitiesRector::class,

        ClassConstantToSelfClassRector::class,
        IfToNullCoalescingAssignRector::class,
        SimplifyEmptyArrayCheckRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        FunctionFirstClassCallableRector::class,
        StrlenZeroToIdenticalEmptyStringRector::class,
        TernaryEmptyArrayArrayDimFetchToCoalesceRector::class,
        SimplifyUselessVariableRector::class,

        // tests
        FlipAssertRector::class,

        // return types
        AddArrowFunctionReturnTypeRector::class,
        ReturnTypeFromReturnDirectArrayRector::class,
        ReturnNeverTypeRector::class,
        ClosureReturnTypeRector::class,

        // parameter types
        AddArrayFunctionClosureParamTypeRector::class,
        AddArrowFunctionParamArrayWhereDimFetchRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddClosureParamTypeForArrayReduceRector::class,
        AddParamTypeBasedOnPHPUnitDataProviderRector::class,

        // array docblocks
        AddReturnDocblockForJsonArrayRector::class,
        DocblockGetterReturnArrayFromPropertyDocblockVarRector::class,
        AddParamArrayDocblockFromDimFetchAccessRector::class,
    ])
;
