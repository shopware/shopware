<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Label;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

/**
 * The race of two requests cannot be set up in one database transaction, so the connection stands in for the
 * database here. Every other behaviour is covered by
 * {@see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManagerTest}.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutLabelManager::class)]
class LayoutLabelManagerTest extends TestCase
{
    #[TestDox('adds the label that a different request creates between the check and the insert, instead of rejecting the name')]
    public function testCreateWhileAddingUsesTheLabelThatADifferentRequestCreatedMeanwhile(): void
    {
        $layoutId = Uuid::randomHex();
        $sale = ['id' => Uuid::randomHex(), 'name' => 'Sale', 'color' => 'orange'];

        $connection = static::createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        // The check finds no label "Sale". The other request commits its label before the insert of this one, which
        // violates the unique name, and the read after the insert finds the label of the other request.
        $connection->method('fetchAssociative')->willReturn(false, $sale);
        $connection->method('insert')->willThrowException(new UniqueConstraintViolationException(new PdoException('Duplicate entry'), null));
        $connection->method('fetchFirstColumn')->willReturn([$layoutId]);

        $result = (new LayoutLabelManager($connection, new MockClock()))->createAndAssignLabel('Sale', 'red', [$layoutId]);

        static::assertSame(['label' => $sale, 'created' => false, 'assigned' => 1, 'notAssigned' => 0, 'notAssignedLayoutIds' => []], $result);
    }
}
