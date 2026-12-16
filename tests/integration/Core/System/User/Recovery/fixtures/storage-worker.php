<?php declare(strict_types=1);

use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

/**
 * Drives UserRecoveryStorage on a second connection so the test can observe real lock contention.
 *
 * The token is passed in rather than read back: storage holds only its verifier.
 *
 * Usage: storage-worker.php <issue|claim> <userId> <token>
 */
$loader = require 'vendor/autoload.php';
KernelLifecycleManager::prepare($loader);
$container = KernelLifecycleManager::getKernel()->getContainer()->get('test.service_container');
if (!$container instanceof TestContainer) {
    throw new RuntimeException('The recovery worker requires the test container.');
}
$storage = $container->get(UserRecoveryStorage::class);
\assert($storage instanceof UserRecoveryStorage);

/** @var non-empty-list<string> $argv */
[, $operation, $userId, $token] = $argv;

if ($operation === 'issue') {
    echo "ready\n";
    $recovery = $storage->issueToken($userId, $token);
    echo $recovery === null ? "not issued\n" : $recovery->getRecoveryId() . "\n";

    return;
}

echo "ready\n";
echo $storage->claim($token, static function (): void {}) ? "claimed\n" : "already claimed\n";
