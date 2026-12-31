<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Validation;

use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\WriteFieldException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @phpstan-type WriteConstraintErrorData array{
 *     code: string,
 *     status: string,
 *     detail: string|\Stringable,
 *     template: string,
 *     meta: array{parameters: array<string, mixed>},
 *     source: array{pointer: string},
 *     trace?: array<int, mixed>
 * }
 */
#[Package('framework')]
class WriteConstraintViolationException extends DataAbstractionLayerException implements WriteFieldException, ConstraintViolationExceptionInterface
{
    private const MESSAGE = 'Caught {{ count }} constraint violation errors.';

    public function __construct(
        private readonly ConstraintViolationList $constraintViolationList,
        private string $path = '',
        int $statusCode = Response::HTTP_BAD_REQUEST
    ) {
        parent::__construct(
            $statusCode,
            'FRAMEWORK__WRITE_CONSTRAINT_VIOLATION',
            self::MESSAGE,
            ['count' => $constraintViolationList->count()]
        );

        $this->updateMessage();
    }

    public function getViolations(): ConstraintViolationList
    {
        return $this->constraintViolationList;
    }

    public function setPath(string $path): void
    {
        $this->path = $path;
        $this->updateMessage();
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return list<array{
     *     message: string|\Stringable,
     *     messageTemplate: string,
     *     parameters: array<string, string>,
     *     propertyPath: string
     * }>
     */
    public function toArray(): array
    {
        $result = [];

        foreach ($this->constraintViolationList as $violation) {
            $result[] = [
                'message' => $violation->getMessage(),
                'messageTemplate' => $violation->getMessageTemplate(),
                'parameters' => $violation->getParameters(),
                'propertyPath' => $violation->getPropertyPath(),
            ];
        }

        return $result;
    }

    /**
     * @return \Generator<WriteConstraintErrorData>
     */
    public function getErrors(bool $withTrace = false): \Generator
    {
        foreach ($this->getViolations() as $violation) {
            $path = $this->getPath() . $violation->getPropertyPath();
            $error = [
                'code' => $violation->getCode() ?? $this->getErrorCode(),
                'status' => (string) $this->getStatusCode(),
                'detail' => $violation->getMessage(),
                'template' => $violation->getMessageTemplate(),
                'meta' => [
                    'parameters' => $violation->getParameters(),
                ],
                'source' => [
                    'pointer' => $path,
                ],
            ];

            if ($withTrace) {
                $error['trace'] = $this->getTrace();
            }

            yield $error;
        }
    }

    private function updateMessage(): void
    {
        $this->message = $this->parse(self::MESSAGE, $this->parameters);

        $messages = [];
        foreach ($this->constraintViolationList as $index => $violation) {
            $messages[] = \sprintf('%d. [%s] %s', $index + 1, $this->path . $violation->getPropertyPath(), $violation->getMessage());
        }

        if ($messages === []) {
            return;
        }

        // appended instead of parsed, as violation messages may contain user input with `$` or `\` characters
        $this->message .= \PHP_EOL . \PHP_EOL . implode(\PHP_EOL, $messages);
    }
}
