<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of the create action of a saved view of the Layout overview. `state` is what the view restores: the view it
 * starts from, the filters, the sort order and the columns. `filter` may carry more filters than the four the server
 * knows, so a new filter of the Overview needs no change here; the server stores them as sent.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutOverviewViewRequest
{
    /**
     * The size of `state` as JSON that the server stores at most. A view of the Overview stays far below it; the limit
     * keeps a client from storing data of any size in a view that all users load.
     */
    public const MAX_STATE_BYTES = 16384;

    /**
     * The levels of `state` as JSON that the server stores at most. A view of the Overview has three; the database
     * rejects a JSON value with too many levels, which would fail the request with a server error.
     */
    public const MAX_STATE_DEPTH = 10;

    private const MAX_KEY_LENGTH = 64;

    private const MAX_LIST_LENGTH = 50;

    /**
     * @param array<string, mixed> $state
     */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
        public array $state,
        public bool $shared = false,
    ) {
    }

    #[Assert\Callback]
    public function validateState(ExecutionContextInterface $context): void
    {
        self::validateStateValue($this->state, $context);
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function validateStateValue(array $state, ExecutionContextInterface $context): void
    {
        $context->getValidator()->inContext($context)->atPath('state')->validate($state, self::createStateConstraint());

        try {
            $json = json_encode($state, \JSON_THROW_ON_ERROR, self::MAX_STATE_DEPTH);
        } catch (\JsonException) {
            // A number too large for JSON, such as `1e999`, which PHP reads as infinite, or too many levels.
            $context->buildViolation('The state of a saved view is JSON of at most {{ limit }} levels with finite numbers.')
                ->setParameter('{{ limit }}', (string) self::MAX_STATE_DEPTH)
                ->atPath('state')
                ->addViolation();

            return;
        }

        if (\strlen($json) > self::MAX_STATE_BYTES) {
            $context->buildViolation('The state of a saved view is at most {{ limit }} bytes of JSON.')
                ->setParameter('{{ limit }}', (string) self::MAX_STATE_BYTES)
                ->atPath('state')
                ->addViolation();
        }
    }

    /**
     * The shape of `state`. `sort` and `columns` are `null` while the view keeps the sort order and the columns the
     * Overview starts with.
     */
    public static function createStateConstraint(): Constraint
    {
        $name = [new Assert\NotNull(), new Assert\Type('string'), new Assert\NotBlank(), new Assert\Length(max: self::MAX_KEY_LENGTH)];
        $names = [new Assert\Type('list'), new Assert\Count(max: self::MAX_LIST_LENGTH), new Assert\All($name)];
        $flag = [new Assert\NotNull(), new Assert\Type('bool')];

        return new Assert\Collection(fields: [
            'baseView' => $name,
            'filter' => [
                new Assert\NotNull(),
                new Assert\Type('array'),
                new Assert\Collection(
                    fields: ['kinds' => [new Assert\NotNull(), ...$names], 'statuses' => [new Assert\NotNull(), ...$names], 'recent' => $flag, 'unused' => $flag],
                    allowExtraFields: true,
                ),
            ],
            'sort' => [
                new Assert\Type('array'),
                new Assert\Collection(fields: [
                    'field' => $name,
                    'direction' => [new Assert\NotNull(), new Assert\Choice(choices: LayoutOverviewQuery::DIRECTIONS)],
                ]),
            ],
            'columns' => $names,
        ]);
    }
}
