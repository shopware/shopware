<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class SecretStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SecretCipher $cipher,
    ) {
    }

    public function put(string $purpose, string $owner, #[\SensitiveParameter] string $value): void
    {
        $this->validate($purpose, $owner);
        $this->connection->executeStatement(
            'INSERT INTO secret_store (purpose, owner_id, key_id, ciphertext) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE key_id = VALUES(key_id), ciphertext = VALUES(ciphertext)',
            [$purpose, $owner, $this->cipher->currentId, $this->cipher->encrypt($purpose, $owner, $value)]
        );
    }

    public function get(string $purpose, string $owner): ?string
    {
        $this->validate($purpose, $owner);
        // A transaction may already have read an older snapshot before locking the owner.
        $sql = 'SELECT key_id, ciphertext FROM secret_store WHERE purpose = ? AND owner_id = ?';
        $row = $this->connection->fetchAssociative($this->connection->isTransactionActive() ? $sql . ' FOR UPDATE' : $sql, [$purpose, $owner]);
        if ($row === false) {
            return null;
        }

        return $this->cipher->decrypt($purpose, $owner, $row['key_id'], $row['ciphertext']);
    }

    public function delete(string $purpose, string $owner): void
    {
        $this->validate($purpose, $owner);
        $this->connection->delete('secret_store', ['purpose' => $purpose, 'owner_id' => $owner]);
    }

    public function rotate(): int
    {
        $total = 0;
        do {
            // Lock each batch while re-encrypting so a concurrent write or deletion cannot be undone.
            $count = $this->connection->transactional(function (): int {
                $rows = $this->connection->fetchAllAssociative(
                    'SELECT * FROM secret_store WHERE key_id <> ? LIMIT 100 FOR UPDATE',
                    [$this->cipher->currentId]
                );
                foreach ($rows as $row) {
                    $value = $this->cipher->decrypt($row['purpose'], $row['owner_id'], $row['key_id'], $row['ciphertext']);
                    $this->put($row['purpose'], $row['owner_id'], $value);
                }

                return \count($rows);
            });
            $total += $count;
        } while ($count > 0);

        return $total;
    }

    private function validate(string $purpose, string $owner): void
    {
        foreach ([$purpose, $owner] as $part) {
            if (preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $part) !== 1) {
                throw AdapterException::invalidSecretIdentifier();
            }
        }
    }
}
