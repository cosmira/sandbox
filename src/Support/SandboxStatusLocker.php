<?php

declare(strict_types=1);

namespace Cosmira\Sandbox\Support;

use Cosmira\Sandbox\Enums\SandboxStatus as State;
use Cosmira\Sandbox\Exceptions\SandboxException;
use Cosmira\Sandbox\Models\SandboxStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

final class SandboxStatusLocker
{
    /**
     * Serialize the first open even when there is no row to lock yet.
     *
     * @param callable(SandboxStatus): void $open
     */
    public function forOpening(SandboxStatus $model, callable $open): void
    {
        $query = $this->query($model);
        if ($model->getKeyName() !== null) {
            $open($query->firstOrFail());

            return;
        }

        $connection = $model->getConnection();
        $lock = null;
        if ($connection->getDriverName() !== 'sqlite' && $model->newQuery()->doesntExist()) {
            $lock = $this->lockEmptyTable($model);
        }

        try {
            // Another opener may have committed while we waited.
            $status = $model->singletonOrNull($query);
            $open($status ?? $model->newInstance(['status' => State::Free]));
        } finally {
            if ($lock !== null) {
                $connection->scalar('select release_lock(?)', [$lock]);
            }
        }
    }

    /**
     * Return the session lock name only when the database cannot lock the table in a transaction.
     */
    private function lockEmptyTable(SandboxStatus $model): ?string
    {
        $connection = $model->getConnection();
        $driver = $connection->getDriverName();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // LOCK TABLES implicitly commits on MySQL.
            $name = sha1($connection->getDatabaseName().'.'.$table);
            $held = $connection->scalar('select get_lock(?, @@innodb_lock_wait_timeout)', [$name]);
            if ((int) $held !== 1) {
                throw new SandboxException(
                    'Sandbox initialization is busy.',
                    SandboxException::CODE_SANDBOX_LOCKED,
                );
            }

            return $name;
        }

        if ($driver === 'pgsql'
            && $connection->scalar('show transaction_isolation') !== 'read committed') {
            throw new SandboxException('First sandbox open requires READ COMMITTED isolation.');
        }

        $connection->statement("lock table $table in share row exclusive mode");

        return null;
    }

    /**
     * The caller must already own the enclosing transaction.
     *
     * @template TStatus of SandboxStatus
     *
     * @param TStatus $model
     *
     * @return Builder<TStatus>
     */
    public function query(SandboxStatus $model): Builder
    {
        $connection = $model->getConnection();
        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('Sandbox status locking requires a transaction.');
        }

        if ($connection->getDriverName() === 'sqlite') {
            // SQLite has no FOR UPDATE; reserve the write lock before reading a snapshot.
            $model->newQuery()->toBase()->update(['status' => new Expression('status')]);
        }

        $query = $model->newQuery();
        $query->lockForUpdate();

        return $query;
    }
}
