<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Write\Command;

use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class WriteTypeIntendException extends DataAbstractionLayerException
{
    public const WRITE_TYPE_INTEND_ERROR = 'FRAMEWORK__WRITE_TYPE_INTEND_ERROR';

    private readonly string $entityName;

    /**
     * @param string|null $path the path of the record in the written payload, e.g. "/0/children/1"
     * @param array<string, string> $primaryKey the primary key of the record by property name, ids as hex, versions excluded
     */
    public function __construct(
        EntityDefinition $definition,
        private readonly string $expectedClass,
        private readonly string $actualClass,
        private readonly ?string $path = null,
        private readonly array $primaryKey = [],
    ) {
        $this->entityName = $definition->getEntityName();

        $hint = match ([$expectedClass, $actualClass]) {
            [UpdateCommand::class, InsertCommand::class] => ' Hint: Use POST method to create new entities.',
            default => '',
        };

        parent::__construct(
            Response::HTTP_BAD_REQUEST,
            self::WRITE_TYPE_INTEND_ERROR,
            'Expected command for "{{ definition }}" to be "{{ expectedClass }}". (Got: {{ actualClass }})' . $hint,
            [
                'definition' => $this->entityName,
                'expectedClass' => $expectedClass,
                'actualClass' => $actualClass,
                'path' => $path,
                'primaryKey' => $primaryKey,
            ]
        );
    }

    public function getEntityName(): string
    {
        return $this->entityName;
    }

    public function getExpectedClass(): string
    {
        return $this->expectedClass;
    }

    public function getActualClass(): string
    {
        return $this->actualClass;
    }

    /**
     * The path of the record in the written payload, e.g. "/0" for the first record or "/0/children/1" for a nested
     * one. Null if the exception was created without it.
     */
    public function getPath(): ?string
    {
        return $this->path;
    }

    /**
     * @return array<string, string> the primary key of the record by property name, ids as hex, versions excluded
     */
    public function getPrimaryKey(): array
    {
        return $this->primaryKey;
    }
}
