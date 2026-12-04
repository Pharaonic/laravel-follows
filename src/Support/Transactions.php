<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * Callbacks that run once the outermost transaction commits, and are dropped
 * when the level they were registered at rolls back. Laravel's own
 * after-commit support starts at 8.19, so this works from Laravel 6.
 *
 * Laravel lowers the transaction level without an event when a commit fails, so
 * an entry above the level a transaction ends at is dropped before anything
 * else runs: it never reaches a later, unrelated commit.
 *
 * A transaction opened without an event, as the one RefreshDatabase opens
 * around a test and never commits, does not count: the outermost transaction
 * is the first one opened above it, as with Laravel's own after-commit handling.
 *
 * @internal
 */
final class Transactions
{
    /**
     * @var array<string, array<int, array{level: int, callback: Closure}>>
     */
    private array $pending = [];

    /**
     * The levels opened without an event, per connection.
     *
     * @var array<string, int>
     */
    private array $base = [];

    /**
     * The level each connection was at when the package last saw it.
     *
     * @var array<string, int>
     */
    private array $seen = [];

    /**
     * The application's instance, bound as a singleton by the service provider.
     */
    public static function instance(): self
    {
        $instance = Container::getInstance()->make(self::class);

        return $instance instanceof self ? $instance : new self;
    }

    /**
     * Run the callback after the outermost transaction commits, or now when none is open.
     */
    public function afterCommit(ConnectionInterface $connection, Closure $callback): void
    {
        $name = self::name($connection);
        $level = $connection->transactionLevel();
        $base = $this->observe($name, $level);

        $this->discardAbove($name, $level);

        if ($level <= $base) {
            $callback();

            return;
        }

        $this->pending[$name][] = ['level' => $level, 'callback' => $callback];
    }

    /**
     * A transaction beginning at a level means the earlier ones at that level or above have ended.
     */
    public function began(TransactionBeginning $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        $this->observe($name, $level - 1);
        $this->seen[$name] = $level;
        $this->discardAbove($name, $level - 1);
    }

    public function committed(TransactionCommitted $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();
        $base = $this->observe($name, $level);

        // The transaction that committed was at $level + 1; anything above it ended unnoticed.
        $this->discardAbove($name, $level + 1);

        if (! isset($this->pending[$name])) {
            return;
        }

        if ($level > $base) {
            foreach ($this->pending[$name] as $index => $entry) {
                $this->pending[$name][$index]['level'] = min($entry['level'], $level);
            }

            return;
        }

        $entries = $this->pending[$name];
        unset($this->pending[$name]);

        foreach ($entries as $entry) {
            ($entry['callback'])();
        }
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        $this->observe($name, $level);
        $this->discardAbove($name, $level);
    }

    /**
     * Drop the callbacks registered above a level.
     */
    private function discardAbove(string $name, int $level): void
    {
        if (! isset($this->pending[$name])) {
            return;
        }

        $kept = array_values(array_filter($this->pending[$name], static function (array $entry) use ($level): bool {
            return $entry['level'] <= $level;
        }));

        if ($kept === []) {
            unset($this->pending[$name]);
        } else {
            $this->pending[$name] = $kept;
        }
    }

    /**
     * Record the level the connection is at, and return how many of its
     * levels were opened without an event. Levels above the last one seen were
     * opened without one; a level below it means the ones above it ended.
     */
    private function observe(string $name, int $level): int
    {
        if ($level > ($this->seen[$name] ?? 0)) {
            $this->base[$name] = $level;
        } elseif (isset($this->base[$name]) && $this->base[$name] > $level) {
            $this->base[$name] = $level;
        }

        $this->seen[$name] = $level;

        return $this->base[$name] ?? 0;
    }

    private static function name(ConnectionInterface $connection): string
    {
        return $connection instanceof Connection ? (string) $connection->getName() : '';
    }
}
