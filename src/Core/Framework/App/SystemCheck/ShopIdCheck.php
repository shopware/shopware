<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\SystemCheck;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\BaseCheck;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\Util\TimeUnit;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Whether the stored shop ID still matches this shop. When its fingerprints (APP_URL, installation path,
 * sales channel domains) changed, the shop stops talking to every app registered at an app server until the
 * change is resolved.
 *
 * @internal
 */
#[Package('framework')]
class ShopIdCheck extends BaseCheck
{
    public function __construct(
        private readonly ShopIdProvider $shopIdProvider,
        private readonly Connection $connection,
    ) {
    }

    public function run(): Result
    {
        $comparison = $this->shopIdProvider->compareFingerprints();
        if ($comparison === null || $comparison->isMatching()) {
            return new Result($this->name(), Status::OK, 'The shop ID is valid', true);
        }

        // no app knows the shop ID, so it takes the new fingerprints on its next use
        $appsOnHold = $this->appsRegisteredAtAppServers();
        if ($appsOnHold === []) {
            return new Result($this->name(), Status::OK, 'The shop ID is valid', true);
        }

        return new Result($this->name(), Status::ERROR, 'The shop ID no longer matches this shop', false, ['fingerprints' => $comparison, 'appsOnHold' => $appsOnHold]);
    }

    public function category(): Category
    {
        return Category::EXTERNAL;
    }

    public function name(): string
    {
        return 'ShopId';
    }

    public function ttl(): int
    {
        return 15 * TimeUnit::MINUTE_IN_SECONDS;
    }

    public function tags(): array
    {
        return ['apps'];
    }

    protected function allowedSystemCheckExecutionContexts(): array
    {
        return [
            SystemCheckExecutionContext::WEB,
            SystemCheckExecutionContext::CLI,
            SystemCheckExecutionContext::RECURRENT,
        ];
    }

    /**
     * @return list<string> labels of the apps registered at their app server
     */
    private function appsRegisteredAtAppServers(): array
    {
        /** @var list<string> $labels */
        $labels = $this->connection->fetchFirstColumn(
            'SELECT COALESCE(app_translation.label, app.name)
             FROM app
             LEFT JOIN app_translation ON app_translation.app_id = app.id AND app_translation.language_id = :languageId
             WHERE app.app_secret IS NOT NULL
             ORDER BY 1',
            ['languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
        );

        return $labels;
    }
}
