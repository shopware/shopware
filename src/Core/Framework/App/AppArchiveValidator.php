<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App;

use Shopware\Core\Framework\App\Exception\AppArchiveValidationFailure;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class AppArchiveValidator
{
    public function validate(\ZipArchive $archive, ?string $expectedAppName = null): void
    {
        $archiveAppName = $this->guessAppName($archive);

        if ($expectedAppName !== null && $expectedAppName !== $archiveAppName) {
            throw AppArchiveValidationFailure::appNameMismatch($expectedAppName, $archiveAppName);
        }

        $manifest = $archiveAppName . '/manifest.xml';
        $statManifest = $archive->statName($manifest);

        if ($statManifest === false) {
            throw AppArchiveValidationFailure::missingManifest();
        }

        $this->validateAppZip($archiveAppName, $archive);
    }

    private function guessAppName(\ZipArchive $archive): string
    {
        for ($i = 0; $i < $archive->numFiles; ++$i) {
            $entry = $archive->statIndex($i);

            if ($entry === false) {
                throw AppArchiveValidationFailure::appEmpty();
            }

            if (str_contains($entry['name'], '/')) {
                $appName = explode('/', $entry['name'])[0];
                if ($appName === '' || $appName === '.' || $appName === '..' || str_contains($appName, '\\')) {
                    throw AppArchiveValidationFailure::noTopLevelFolder();
                }

                return $appName;
            }
        }

        throw AppArchiveValidationFailure::noTopLevelFolder();
    }

    private function validateAppZip(string $prefix, \ZipArchive $archive): void
    {
        for ($i = 0; $i < $archive->numFiles; ++$i) {
            $stat = $archive->statIndex($i);

            \assert($stat !== false);

            $this->assertNoDirectoryTraversal($stat['name']);
            $this->assertPrefix($stat['name'], $prefix);
        }
    }

    private function assertPrefix(string $filename, string $prefix): void
    {
        if (str_contains($filename, '\\') || ($filename !== $prefix && !str_starts_with($filename, $prefix . '/'))) {
            throw AppArchiveValidationFailure::invalidPrefix($filename, $prefix);
        }
    }

    private function assertNoDirectoryTraversal(string $filename): void
    {
        if (str_contains($filename, '../') || str_ends_with($filename, '/..') || $filename === '..') {
            throw AppArchiveValidationFailure::directoryTraversal();
        }
    }
}
