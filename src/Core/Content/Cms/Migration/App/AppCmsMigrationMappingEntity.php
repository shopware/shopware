<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\App;

use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
class AppCmsMigrationMappingEntity extends Entity
{
    use EntityIdTrait;

    protected string $appId;

    protected string $kind;

    protected string $type;

    /**
     * @var array<string, mixed>
     */
    protected array $mapping;

    protected ?AppEntity $app = null;

    public function getAppId(): string
    {
        return $this->appId;
    }

    public function setAppId(string $appId): void
    {
        $this->appId = $appId;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): void
    {
        $this->kind = $kind;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMapping(): array
    {
        return $this->mapping;
    }

    /**
     * @param array<string, mixed> $mapping
     */
    public function setMapping(array $mapping): void
    {
        $this->mapping = $mapping;
    }

    public function getApp(): ?AppEntity
    {
        return $this->app;
    }
}
