<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use InvalidArgumentException;
use PDOException;
use Pharaonic\Laravel\Follows\Events\FollowCreated;
use Pharaonic\Laravel\Follows\Events\FollowRemoved;
use Pharaonic\Laravel\Follows\Models\Follow;
use Pharaonic\Laravel\Follows\Relations\FollowsMorphMany;
use Stringable;

/**
 * The one place that reads and writes follows, shared by CanFollow and HasFollowers.
 *
 * @internal
 */
final class FollowManager
{
    /**
     * The longest morph type the follows table stores.
     */
    public const TYPE_LENGTH = 191;

    /**
     * The longest key the follows table stores.
     */
    public const KEY_LENGTH = 64;

    /**
     * How many times a write runs, in all, when concurrent requests keep
     * getting in its way: one budget shared by every reason to run it again.
     */
    private const ATTEMPTS = 5;

    /**
     * Follow the followable. True when this call created the follow.
     */
    public static function follow(Model $follower, Model $followable): bool
    {
        return self::insert($follower, $followable, false)[1];
    }

    /**
     * Remove the follow. True when this call deleted it.
     */
    public static function unfollow(Model $follower, Model $followable): bool
    {
        $follow = Follow::query()->useWritePdo()->where(self::pair($follower, $followable))->first();

        return $follow instanceof Follow && self::remove($follow, $follower, $followable);
    }

    /**
     * Follow the followable, or remove the follow when it exists. Returns the new state.
     *
     * The insert comes first, so the unique index rather than a read decides
     * which branch runs; no lock is held between the two steps.
     */
    public static function toggle(Model $follower, Model $followable): bool
    {
        [$follow, $created] = self::insert($follower, $followable, true);

        if ($created) {
            return true;
        }

        if ($follow === null) {
            return self::has($follower, $followable);
        }

        self::remove($follow, $follower, $followable);

        return false;
    }

    /**
     * Whether the follower follows the followable. False when either one is unsaved.
     */
    public static function has(Model $follower, Model $followable): bool
    {
        if (! self::isPersisted($follower) || ! self::isPersisted($followable)) {
            return false;
        }

        return Follow::query()->where(self::pair($follower, $followable))->exists();
    }

    /**
     * The follows given (follower) or received (followable) by the model.
     *
     * @template TDeclaringModel of Model
     *
     * @param  TDeclaringModel  $parent
     * @return MorphMany<Follow, TDeclaringModel>
     */
    public static function relation(Model $parent, string $side): MorphMany
    {
        $follow = new Follow;
        $table = $follow->getTable();

        return new FollowsMorphMany(
            $follow->newQuery(),
            $parent,
            $table.'.'.$side.'_type',
            $table.'.'.$side.'_id',
            $parent->getKeyName()
        );
    }

    /**
     * Limit a follows query to one follower or followable. An unsaved model matches nothing.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function constrain(Builder $query, string $side, Model $model): void
    {
        if (! self::isPersisted($model)) {
            $query->whereRaw('0 = 1');

            return;
        }

        [$type, $key] = self::endpoint($model, $side);

        $query->where($query->qualifyColumn($side.'_type'), $type);
        $query->where($query->qualifyColumn($side.'_id'), $key);
    }

    /**
     * Delete the follows of a model that is being deleted, unless it is only soft deleted.
     */
    public static function cleanUp(Model $model, string $side): void
    {
        if (! (bool) Config::get('pharaonic.follows.cleanup_on_delete', true)) {
            return;
        }

        if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
            return;
        }

        $key = self::key($model);

        if ($key === null) {
            return;
        }

        Follow::query()->toBase()
            ->where($side.'_type', $model->getMorphClass())
            ->where($side.'_id', $key)
            ->delete();
    }

    /**
     * Whether the database refused a row because of a unique index.
     */
    public static function isUniqueViolation(QueryException $exception): bool
    {
        // Only the driver's error decides: the exception message also holds the
        // statement's bindings, which a user-supplied value could fill with any text.
        [$sqlState, $driverCode, $driverMessage] = self::driverError($exception);

        return match ($sqlState) {
            // PostgreSQL: unique_violation.
            '23505' => true,
            // MySQL and MariaDB: ER_DUP_ENTRY, ER_DUP_ENTRY_WITH_KEY_NAME.
            // SQL Server: duplicate key in a unique index or constraint.
            // SQLite: SQLITE_CONSTRAINT (19, or SQLITE_CONSTRAINT_UNIQUE 2067 with
            // extended codes), which covers every constraint, so its own text decides.
            '23000' => in_array($driverCode, [1062, 1586, 2601, 2627], true)
                || (in_array($driverCode, [19, 2067], true) && str_starts_with($driverMessage, 'UNIQUE constraint failed: ')),
            default => false,
        };
    }

    /**
     * Whether the database rolled the statement back to break a deadlock.
     */
    public static function isDeadlock(QueryException $exception): bool
    {
        [$sqlState, $driverCode] = self::driverError($exception);

        // MySQL and MariaDB report ER_LOCK_DEADLOCK (1213) as 40001, like SQL
        // Server's deadlock victim; PostgreSQL uses 40P01 for deadlock_detected.
        return in_array($sqlState, ['40001', '40P01'], true) || $driverCode === 1213;
    }

    /**
     * Whether MariaDB refused a statement because a row changed after the
     * transaction's snapshot (ER_CHECKREAD, error 1020, innodb_snapshot_isolation,
     * on by default from MariaDB 11.6.2) and rolled the transaction back.
     * Only the driver's error code is read: the exception message carries the
     * bindings, so a value a user sent could otherwise make another error look
     * like this one.
     */
    public static function isSnapshotConflict(QueryException $exception): bool
    {
        [, $driverCode] = self::driverError($exception);

        return $driverCode === 1020 || $driverCode === '1020';
    }

    /**
     * Whether the unique index that refused the insert is the pair's own one.
     * MySQL, MariaDB, PostgreSQL and SQL Server name it in the driver's error,
     * matched at the position the driver puts it, never in the bindings or in
     * the duplicate value the driver quotes. SQLite lists columns, not indexes.
     */
    public static function isPairViolation(QueryException $exception, string $table): bool
    {
        if (! self::isUniqueViolation($exception)) {
            return false;
        }

        [$sqlState, $driverCode, $driverMessage] = self::driverError($exception);
        $index = preg_quote($table.'_unique_pair', '/');

        if (in_array($driverCode, [1062, 1586], true)) {
            return preg_match("/ for key '(?:[^'.]+\\.)?".$index."'\\z/", $driverMessage) === 1;
        }

        if ($sqlState === '23505') {
            return preg_match('/\\AERROR:\\s+duplicate key value violates unique constraint "'.$index.'"(?:\\R|\\z)/', $driverMessage) === 1;
        }

        if (in_array($driverCode, [2601, 2627], true)) {
            return preg_match("/\\A(?:\\[[^\\]]*\\])*(?:Violation of UNIQUE KEY constraint '".$index."'\\.|Cannot insert duplicate key row in object '[^']*' with unique index '".$index."'\\.)/", $driverMessage) === 1;
        }

        return false;
    }

    /**
     * The SQLSTATE, driver code and driver text of a failed statement, from
     * PDO's errorInfo (or the PDO message without its prefix), never from the
     * exception message that carries the bindings.
     *
     * @return array{0: string, 1: int|string|null, 2: string}
     */
    private static function driverError(QueryException $exception): array
    {
        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : [];
        $sqlState = isset($errorInfo[0]) && is_string($errorInfo[0]) ? $errorInfo[0] : (string) $exception->getCode();
        $driverCode = isset($errorInfo[1]) && (is_int($errorInfo[1]) || is_string($errorInfo[1])) ? $errorInfo[1] : null;

        if (isset($errorInfo[2]) && is_string($errorInfo[2])) {
            return [$sqlState, $driverCode, $errorInfo[2]];
        }

        // No driver text in errorInfo: the PDO message, without its "SQLSTATE[...]: ...: code " prefix.
        $previous = $exception->getPrevious();
        $message = $previous instanceof PDOException ? $previous->getMessage() : '';

        return [$sqlState, $driverCode, (string) preg_replace('/\\ASQLSTATE\\[\\w+\\]: [^:]*: (?:\\d+ )?/', '', $message)];
    }

    /**
     * Insert the follow, unless the pair already has one.
     *
     * Without $needsRow, a pair the unique index refuses inside a transaction is
     * reported as followed without the locking read that would fetch its row:
     * MariaDB 11.6.2+ (innodb_snapshot_isolation) answers that read with error
     * 1020 and rolls the caller's whole transaction back when another request
     * committed the row after the transaction's snapshot.
     *
     * @return array{0: Follow|null, 1: bool} the follow (null when a model event
     *                                        cancelled the insert), and whether this call created it
     */
    private static function insert(Model $follower, Model $followable, bool $needsRow): array
    {
        $pair = self::pair($follower, $followable);

        for ($attempt = 1; ; $attempt++) {
            $follow = new Follow($pair);
            $connection = $follow->getConnection();
            $inTransaction = $connection->transactionLevel() > 0;

            try {
                $saved = self::save($follow, $connection);
            } catch (QueryException $exception) {
                if (self::isUniqueViolation($exception)) {
                    $existing = self::findPair($pair);

                    if ($existing instanceof Follow) {
                        return [$existing, false];
                    }

                    // Refused by the pair's own index while the snapshot can't
                    // see the row: another request committed it since.
                    if (! $needsRow && $inTransaction && self::isPairViolation($exception, $follow->getTable())) {
                        return [null, false];
                    }

                    $existing = self::findPair($pair, true);

                    if ($existing instanceof Follow) {
                        return [$existing, false];
                    }

                    // The follow was deleted between the insert and the read: insert
                    // again. When it keeps missing, another unique index refused the
                    // row, which is not ours to swallow.
                } elseif (! self::canRetry($exception, $connection)) {
                    throw $exception;
                }

                if ($attempt >= self::ATTEMPTS) {
                    throw $exception;
                }

                self::pause($attempt);

                continue;
            }

            if (! $saved) {
                return [null, false];
            }

            self::dispatch($follow, new FollowCreated($follow, $follower, $followable));

            return [$follow, true];
        }
    }

    /**
     * Delete the follow. True when this call deleted the row.
     */
    private static function remove(Follow $follow, Model $follower, Model $followable): bool
    {
        $deleted = false;

        for ($attempt = 1; ; $attempt++) {
            try {
                $deleted = Follow::query()->toBase()->where($follow->getKeyName(), $follow->getKey())->delete() > 0;

                break;
            } catch (QueryException $exception) {
                if ($attempt >= self::ATTEMPTS || ! self::canRetry($exception, $follow->getConnection())) {
                    throw $exception;
                }

                self::pause($attempt);
            }
        }

        if ($deleted) {
            $follow->exists = false;

            self::dispatch($follow, new FollowRemoved($follow, $follower, $followable));
        }

        return $deleted;
    }

    /**
     * Save the new follow. Inside a transaction, a savepoint keeps a refused
     * insert from aborting the caller's transaction (PostgreSQL aborts it otherwise).
     *
     * @throws QueryException
     */
    private static function save(Follow $follow, ConnectionInterface $connection): bool
    {
        if ($connection->transactionLevel() === 0) {
            return $follow->save();
        }

        $saved = $connection->transaction(function () use ($follow): bool {
            return $follow->save();
        });

        return $saved === true;
    }

    /**
     * Dispatch the event once the outermost transaction of the follow's
     * connection commits (now, without one), unless events are off or
     * suppressed when the change is made. A rollback drops it.
     */
    private static function dispatch(Follow $follow, FollowCreated|FollowRemoved $event): void
    {
        if (! EventSwitch::enabled()) {
            return;
        }

        Transactions::instance()->afterCommit(
            $follow->getConnection(),
            static function () use ($event): void {
                Event::dispatch($event);
            }
        );
    }

    /**
     * A package message in the application's locale.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function message(string $key, array $replace = []): string
    {
        $message = Lang::get('follows::messages.'.$key, $replace);

        return is_string($message) ? $message : $key;
    }

    /**
     * The pair's follow, read from the write connection so a lagging replica
     * can't hide a row the statement before just wrote or kept.
     *
     * With $refused, the unique index just refused the pair's insert. Inside a
     * transaction, a plain read on MySQL (REPEATABLE READ) returns the snapshot
     * the transaction started from, which misses a row another request committed
     * since; a locking read returns it. The refused insert already holds that lock.
     * Outside a transaction the plain read already sees it, and a locking read
     * could deadlock with concurrent writes of the pair.
     *
     * @param  array{follower_type: string, follower_id: string, followable_type: string, followable_id: string}  $pair
     */
    private static function findPair(array $pair, bool $refused = false): ?Follow
    {
        $query = Follow::query()->where($pair);
        $query->getQuery()->useWritePdo();

        if ($refused && $query->getQuery()->getConnection()->transactionLevel() > 0) {
            $query->sharedLock();
        }

        return $query->first();
    }

    /**
     * Whether a failed statement can simply run again: a deadlock, or
     * MariaDB's snapshot conflict (error 1020), outside a transaction. Inside
     * one, the database rolled the whole transaction back, so only the caller
     * can retry it.
     */
    private static function canRetry(QueryException $exception, ConnectionInterface $connection): bool
    {
        return (self::isDeadlock($exception) || self::isSnapshotConflict($exception))
            && $connection->transactionLevel() === 0;
    }

    /**
     * Wait a short, growing, jittered pause before a write runs again, so
     * racing writers stop colliding.
     */
    private static function pause(int $attempt): void
    {
        usleep(random_int(5000, 20000) * $attempt);
    }

    /**
     * The four columns that identify the follow of a pair.
     *
     * @return array{follower_type: string, follower_id: string, followable_type: string, followable_id: string}
     */
    private static function pair(Model $follower, Model $followable): array
    {
        [$followerType, $followerId] = self::endpoint($follower, 'follower');
        [$followableType, $followableId] = self::endpoint($followable, 'followable');

        return [
            'follower_type' => $followerType,
            'follower_id' => $followerId,
            'followable_type' => $followableType,
            'followable_id' => $followableId,
        ];
    }

    /**
     * The morph type and key the follows table stores for the model.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException when the model is unsaved, or its type or key does not fit
     */
    private static function endpoint(Model $model, string $side): array
    {
        if (! $model->exists) {
            throw new InvalidArgumentException(self::message('unsaved', [
                'side' => self::message('sides.'.$side), 'class' => get_class($model),
            ]));
        }

        $key = self::key($model);

        if ($key === null) {
            throw new InvalidArgumentException(self::message('no_key', [
                'side' => self::message('sides.'.$side), 'class' => get_class($model),
            ]));
        }

        if (mb_strlen($key) > self::KEY_LENGTH) {
            throw new InvalidArgumentException(self::message('key_too_long', [
                'side' => self::message('sides.'.$side), 'class' => get_class($model),
                'length' => mb_strlen($key), 'max' => self::KEY_LENGTH,
            ]));
        }

        $type = $model->getMorphClass();

        if (mb_strlen($type) > self::TYPE_LENGTH) {
            throw new InvalidArgumentException(self::message('type_too_long', [
                'side' => self::message('sides.'.$side), 'class' => get_class($model),
                'length' => mb_strlen($type), 'max' => self::TYPE_LENGTH,
            ]));
        }

        return [$type, $key];
    }

    /**
     * Whether the model is saved and has a usable key.
     */
    private static function isPersisted(Model $model): bool
    {
        return $model->exists && self::key($model) !== null;
    }

    /**
     * The model key as the string the follows table stores, or null when it has none.
     */
    private static function key(Model $model): ?string
    {
        return self::keyToString($model->getKey());
    }

    /**
     * A key as the string the follows table stores, or null when it is not a usable key.
     */
    public static function keyToString(mixed $key): ?string
    {
        if (! is_int($key) && ! is_string($key) && ! $key instanceof Stringable) {
            return null;
        }

        $key = (string) $key;

        return $key === '' ? null : $key;
    }
}
