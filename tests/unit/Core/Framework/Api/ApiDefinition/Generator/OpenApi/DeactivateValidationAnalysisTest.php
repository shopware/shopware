<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use OpenApi\Context;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\DeactivateValidationAnalysis;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DeactivateValidationAnalysis::class)]
class DeactivateValidationAnalysisTest extends TestCase
{
    public function testValidateThrowsWhenV68IsActive(): void
    {
        $analysis = new DeactivateValidationAnalysis([], new Context());

        $this->expectExceptionObject(FeatureException::error(
            'Tried to access deprecated functionality: ' . Feature::deprecatedClassMessage(DeactivateValidationAnalysis::class, 'v6.8.0.0')
        ));

        $analysis->validate();
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testValidateIsDeactivated(): void
    {
        static::assertFalse((new DeactivateValidationAnalysis([], new Context()))->validate());
    }
}
