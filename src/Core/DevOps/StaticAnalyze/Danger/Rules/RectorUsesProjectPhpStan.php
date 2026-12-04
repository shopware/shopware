<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\StaticAnalyze\Danger\Rules;

use Danger\Context;
use Danger\Struct\File;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class RectorUsesProjectPhpStan
{
    private const RECTOR_COMPOSER_FILE = 'vendor-bin/rector/composer.json';

    public function __invoke(Context $context): void
    {
        $composerFile = $context->platform->pullRequest->getFiles()->matches(self::RECTOR_COMPOSER_FILE)->first();
        if (!$composerFile instanceof File || $composerFile->status === File::STATUS_REMOVED) {
            return;
        }

        $composer = json_decode($composerFile->getContent(), true);
        if (\is_array($composer) && isset($composer['replace']['phpstan/phpstan'])) {
            return;
        }

        $context->failure(
            '`' . self::RECTOR_COMPOSER_FILE . '` has to replace `phpstan/phpstan`, so Rector runs with the PHPStan version of the project.'
            . ' A PHPStan of its own follows the newest release, which can break Rector on the phpdoc-parser of the project.'
        );
    }
}
