<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Plugin\Composer;

use Composer\IO\IOInterface;
use Composer\Package\CompletePackageInterface;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Loader\ValidatingArrayLoader;
use Composer\Util\ConfigValidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\PluginComposerJsonInvalidException;
use Shopware\Core\Framework\Plugin\PluginException;

#[Package('framework')]
class PackageProvider
{
    /**
     * @throws PluginComposerJsonInvalidException
     */
    public function getPluginComposerPackage(string $pluginPath, IOInterface $composerIO): CompletePackageInterface
    {
        $composerJsonPath = $pluginPath . '/composer.json';
        $validator = new ConfigValidator($composerIO);

        [$errors, $publishErrors, $warnings] = $validator->validate($composerJsonPath, ValidatingArrayLoader::CHECK_ALL, 0);
        $errors = [...$errors, ...$publishErrors];
        if ($errors !== []) {
            throw PluginException::composerJsonInvalid($composerJsonPath, $errors);
        }

        if ($warnings !== []) {
            $warningsString = implode("\n", $warnings);
            $composerIO->write(\sprintf("Attention!\nThe '%s' has some warnings:\n%s", $composerJsonPath, $warningsString));
        }

        try {
            $json = json_decode((string) file_get_contents($composerJsonPath), true, flags: \JSON_THROW_ON_ERROR);
            if (\is_array($json) && isset($json['name'], $json['version']) && !isset($json['repositories']) && \is_string($json['name']) && \is_string($json['version'])) {
                $package = (new ArrayLoader())->load($json);
                if ($package instanceof CompletePackageInterface) {
                    return $package;
                }
            }

            return Factory::createComposer($pluginPath, $composerIO)->getPackage();
        } catch (\InvalidArgumentException|\UnexpectedValueException $e) {
            throw PluginException::composerJsonInvalid($composerJsonPath, [$e->getMessage()]);
        }
    }
}
