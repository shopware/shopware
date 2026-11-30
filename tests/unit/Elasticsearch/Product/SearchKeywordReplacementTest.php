<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Product;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\SearchKeywordUpdater;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Elasticsearch\Product\SearchKeywordReplacement;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SearchKeywordReplacement::class)]
#[DisabledFeatures(['v6.8.0.0'])]
class SearchKeywordReplacementTest extends TestCase
{
    public function testForwardsTheBatchToTheConfiguredUpdater(): void
    {
        $ids = ['0199aabbccdd70008000000000000001'];
        $context = Context::createDefaultContext();
        $decorated = $this->createMock(SearchKeywordUpdater::class);
        $decorated->expects($this->once())->method('update')->with($ids, $context);

        (new SearchKeywordReplacement($decorated))->update($ids, $context);
    }

    public function testReset(): void
    {
        $decorated = $this->createMock(SearchKeywordUpdater::class);
        $decorated->expects($this->once())->method('reset');
        $replacement = new SearchKeywordReplacement($decorated);
        $replacement->reset();
    }
}
