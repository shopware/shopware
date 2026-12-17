<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Binding\AttributionReconciler;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\Violation;
use Shopware\Core\Framework\ContentSystem\Diagnostics\ViolationCode;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeConstraints;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\BoxSpacingNormalizer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\ElementStyleNormalizer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Registry\AbstractContentSystemStyleOptionRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Validation\StyleOptionConstraintDeriver;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutAdmission;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutDefaultSeeder;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutWriteBoundary;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTreeStyleNormalizer;
use Shopware\Core\Framework\ContentSystem\Validation\LayoutGate;
use Shopware\Core\Framework\ContentSystem\Validation\ViolationConstraintMapper;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutAdmission::class)]
class LayoutAdmissionTest extends TestCase
{
    #[TestDox('admits a well-formed tree as the write boundary rebuilt it')]
    public function testAdmitsAWellFormedTree(): void
    {
        $tree = new StoredTree([StoredElementBuilder::create('Sw:Block', 'a')->build()], null, []);

        static::assertEquals($tree->roots, $this->admission($this->passingValidator(), $this->passingGate(), $this->passingReconciler())->admit($tree, 'layout', true));
    }

    #[TestDox('rejects a repeated element id with the field-level violation a layout write gives it')]
    public function testRejectsARepeatedElementIdAtTheField(): void
    {
        $tree = new StoredTree([
            StoredElementBuilder::create('Sw:Block', 'twin')->build(),
            StoredElementBuilder::create('Sw:Block', 'twin')->build(),
        ], null, []);

        $rejection = $this->rejection(fn (): array => $this->admission($this->passingValidator(), $this->passingGate(), $this->passingReconciler())->admit($tree, 'layout', true));
        $violation = $rejection->getViolations()->get(0);

        static::assertSame(ContentSystemException::INVALID_LAYOUT_STRUCTURE, $violation->getCode());
        static::assertSame('/0', $rejection->getPath());
        static::assertSame('/layout', $violation->getPropertyPath());
    }

    #[TestDox('points a constraint violation into the field as the DAL field validation points it')]
    public function testPointsAConstraintViolationIntoTheField(): void
    {
        $validator = static::createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList([
            new ConstraintViolation('bad option', null, [], null, '[0][style][gap]', 'x', null, 'STYLE_CODE'),
        ]));

        $rejection = $this->rejection(fn (): array => $this->admission($validator, $this->passingGate(), $this->passingReconciler())->admit($this->singleElement(), 'layout', false));
        $violation = $rejection->getViolations()->get(0);

        static::assertSame('/0', $rejection->getPath());
        static::assertSame('/layout/0/style/gap', $violation->getPropertyPath());
        static::assertSame('STYLE_CODE', $violation->getCode());
    }

    #[TestDox('skips the gate on a tree that already violates a constraint, as a layout write does')]
    public function testTheGateDoesNotRunPastAConstraintViolation(): void
    {
        $constraintCount = \count($this->admission($this->passingValidator(), $this->passingGate(), $this->passingReconciler())->constraints(false));
        $validator = static::createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturnOnConsecutiveCalls(
            new ConstraintViolationList([new ConstraintViolation('bad', null, [], null, '', null, null, 'CONSTRAINT_CODE')]),
            ...array_fill(0, $constraintCount - 1, new ConstraintViolationList()),
        );
        $gate = $this->createMock(LayoutGate::class);
        $gate->expects($this->never())->method('wellFormedness');

        $violations = $this->rejection(fn (): array => $this->admission($validator, $gate, $this->passingReconciler())->admit($this->singleElement(), 'layout', false))->getViolations();

        static::assertCount(1, $violations);
        static::assertSame('/layout', $violations->get(0)->getPropertyPath());
    }

    #[TestDox('rejects a tree that passes the constraint descriptor on an intrinsic gate error')]
    public function testRejectsAnIntrinsicGateError(): void
    {
        $gate = static::createStub(LayoutGate::class);
        $gate->method('wellFormedness')->willReturn(new DiagnosticsReport([
            new Violation(ViolationCode::UnregisteredComponent, 'a', null, 'unregistered'),
        ]));

        $violations = $this->rejection(fn (): array => $this->admission($this->passingValidator(), $gate, $this->passingReconciler())->admit($this->singleElement(), 'layout', false))->getViolations();

        static::assertSame(ViolationCode::UnregisteredComponent->value, $violations->get(0)->getCode());
    }

    #[TestDox('propagates an internal fault of the write boundary unchanged')]
    public function testPropagatesAnInternalBoundaryFault(): void
    {
        $fault = ContentSystemException::bindingSpecificationCanonicalizationFailed('Sw:Block', 'unexpanded sugar');
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willThrowException($fault);

        $this->expectExceptionObject($fault);

        $this->admission($this->passingValidator(), $this->passingGate(), $reconciler)->admit($this->singleElement(), 'layout', false);
    }

    #[TestDox('adds NotBlank to the constraint descriptor of a required layout field')]
    public function testARequiredFieldAddsNotBlank(): void
    {
        $admission = $this->admission($this->passingValidator(), $this->passingGate(), $this->passingReconciler());
        $optional = $admission->constraints(false);

        $required = $admission->constraints(true);

        static::assertSame(array_map(get_class(...), $optional), array_map(get_class(...), \array_slice($required, 0, -1)));
        static::assertInstanceOf(NotBlank::class, end($required));
        static::assertSame([], array_filter($optional, static fn (object $constraint): bool => $constraint instanceof NotBlank));
    }

    private function singleElement(): StoredTree
    {
        return new StoredTree([StoredElementBuilder::create('Sw:Block', 'a')->build()], null, []);
    }

    /**
     * @param \Closure(): mixed $admit
     */
    private function rejection(\Closure $admit): WriteConstraintViolationException
    {
        try {
            $admit();
        } catch (WriteConstraintViolationException $exception) {
            return $exception;
        }

        static::fail('Expected the tree to be rejected.');
    }

    private function passingValidator(): ValidatorInterface
    {
        $validator = static::createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());

        return $validator;
    }

    private function passingGate(): LayoutGate
    {
        $gate = static::createStub(LayoutGate::class);
        $gate->method('wellFormedness')->willReturn(new DiagnosticsReport([]));

        return $gate;
    }

    private function passingReconciler(): AttributionReconciler
    {
        $reconciler = static::createStub(AttributionReconciler::class);
        $reconciler->method('reconcile')->willReturnArgument(0);

        return $reconciler;
    }

    private function admission(ValidatorInterface $validator, LayoutGate $gate, AttributionReconciler $reconciler): LayoutAdmission
    {
        $styleOptions = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $styleOptions->method('all')->willReturn([]);

        $seeder = static::createStub(LayoutDefaultSeeder::class);
        $seeder->method('seed')->willReturnArgument(0);

        return new LayoutAdmission(
            new StoredTreeCodec(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class)), new RootAssociationPathRule()),
            new LayoutWriteBoundary(
                $seeder,
                new StoredTreeStyleNormalizer(new ElementStyleNormalizer($styleOptions, new BoxSpacingNormalizer())),
                $reconciler,
                new ViolationConstraintMapper(),
            ),
            new StoredTreeConstraints($styleOptions, new StyleOptionConstraintDeriver()),
            $validator,
            $gate,
            new ViolationConstraintMapper(),
        );
    }
}
