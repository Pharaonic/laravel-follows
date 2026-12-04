# Maintaining This Package

This file records package-specific maintainer facts that are safe to keep in the public repository.

## Purpose

Polymorphic follows between any two Eloquent models: `CanFollow` for the model that follows, `HasFollowers` for the model that is followed, one `follows` table whose unique index keeps each pair to one row.

## Supported Laravel lines

One branch per Laravel major, from `6.x` to the newest major. Each line's PHP range, `illuminate/*` constraint, and tools follow the Pharaonic Laravel line table. `6.x` runs PHPUnit; later lines run Pest.

## Core library

None. Everything the package does is Eloquent glue.

## Public API invariants

Configuration keys (`pharaonic.follows.*`), publish tags, and registered Blade, Artisan, macro, and validation names are public API.

- Configuration: `pharaonic.follows.table` (default `follows`), `pharaonic.follows.cleanup_on_delete` (default `true`), and `pharaonic.follows.events` (default `true`).
- Translations: namespace `follows`, keys under `follows::messages`, English and Arabic in `resources/lang`.
- Publish tags: `pharaonic`, `laravel-follows`, `pharaonic-config`, `follows-config`, `pharaonic-migrations`, `follows-migrations`, `pharaonic-translations`, and `follows-translations`.
- `CanFollow`: `follow()`, `unfollow()`, `isFollowing()`, `toggleFollow()`, `followings()`. `HasFollowers`: `followers()`, `followBy()`, `unfollowBy()`, `followedBy()`, `scopeWhereFollowedBy()`. Neither trait defines a method of the other, so a model can use both.
- `follow()`, `followBy()`, `unfollow()`, and `unfollowBy()` return whether the call changed the table; `toggleFollow()` returns the state it left. `isFollowing()` and `followedBy()` return false for an unsaved model; the writes throw `InvalidArgumentException` for one.
- `Models\Follow` with `follower()`, `followable()`, `scopeWhereFollower()`, `scopeWhereFollowable()`, and the columns `follower_type`, `follower_id`, `followable_type`, `followable_id`.
- `Events\FollowCreated` and `Events\FollowRemoved`, each with public `$follow`, `$follower`, and `$followable`, dispatched only when the call inserted or deleted the row, after the outermost transaction commits. `Follow::withoutFollowEvents()` suppresses them.
- `Support\FollowManager`, `Support\Transactions`, `Support\EventSwitch` and `Relations\FollowsMorphMany` are internal.

## Package-specific constraints

- The migration file name `2026_11_04_000001_create_pharaonic_follows_table.php` and its class `CreatePharaonicFollowsTable` never change. The class is named because `6.x` supports Laravel below 8.37, and it is not `CreateFollowsTable` so it never collides with the class `pharaonic/laravel-users` ships.
- Later schema changes go in new migrations, never in the released one.
- The migration refuses to run over an existing table (it may be the `laravel-users` table without the unique index).
- Uniqueness comes from the `{table}_unique_pair` index, never from a read before the write. A unique violation counts as "already followed" only when the pair's row can be read afterwards; otherwise the insert is retried, then the exception is rethrown. Inside a transaction that read is a locking read (`sharedLock()`): a plain read under MySQL's REPEATABLE READ returns the transaction's snapshot and misses a row another request committed since, so the duplicate would be thrown instead of reported.
- Database errors are classified only from the driver's error (`errorInfo`: SQLSTATE, driver code and driver text), never from the exception message, which also carries the statement's bindings; index names are matched only where each driver puts them.
- A deadlock (SQLSTATE `40001` or `40P01`, MySQL error 1213) or MariaDB's snapshot conflict (driver code 1020, read from `errorInfo` only) on the insert or delete runs the statement again, but only outside a transaction: inside one, the database already rolled the caller's transaction back. Every run after the first waits a jittered pause (5 to 20 ms times the run number), and every reason to run the insert again shares one budget of 5 runs (`FollowManager::ATTEMPTS`), as in `laravel-reacts`. The package never passes `attempts` to `transaction()`: its savepoint runs once, and inside a caller's transaction a concurrency error reaches the caller (as `DeadlockException` from Laravel 12.29 on).
- Ids are stored as strings (`varchar(64)`), so the follows relations compare the parent key as a string in `has()`, `whereHas()`, and `withCount()` (`FollowsMorphMany`): PostgreSQL refuses `bigint = varchar` and `uuid = varchar`. MySQL uses `CONCAT()` rather than `CAST()`, which fails when the connection collation differs from the table's.
- Events wait for the outermost commit of the `Follow` connection through `Support\Transactions`, which listens to `TransactionBeginning`, `TransactionCommitted` and `TransactionRolledBack` (Laravel's own after-commit support starts at 8.19 and `ShouldDispatchAfterCommit` at 10.30). A rolled-back level drops its events. Levels opened without a transaction event, such as the transaction `RefreshDatabase` opens around a test, do not count: the outermost transaction is the first one opened above them (`tests/RefreshDatabase/EventsTest.php`). Whether an event is suppressed is decided when the change is made.
- Inside a transaction, `follow()` and `followBy()` answer a refusal by the pair's own index (`{table}_unique_pair`, named in the MySQL, MariaDB and PostgreSQL error) as "already followed" without a locking read: MariaDB 11.6.2+ (`innodb_snapshot_isolation`) answers a locking read of a row committed after the snapshot with error 1020 and rolls the caller's whole transaction back, so no savepoint can contain it. `toggleFollow()` needs the row and keeps the locking read; on MariaDB that error reaches the caller, who retries the transaction as after a deadlock.
- `phpstan.neon.dist` also analyses `tests/Fixtures`: PHPStan analyses a trait only through a class that uses it.
- `ConcurrencyTest` runs separate PHP processes (`tests/Processes/worker.php`) against a shared database: a SQLite file by default, MySQL, MariaDB (`FOLLOWS_DB=mysql`) or PostgreSQL through the `FOLLOWS_DB*` environment variables (the `databases` job of `.github/workflows/build.yml`).
- The published-migration test needs a process where the migration class was never declared. `6.x` runs it as a PHPUnit class in separate processes; Pest cannot, so later lines run `tests/Processes/published-migration.php` as a subprocess.
- From `10.x` on, the package ships Laravel Boost resources: `resources/boost/guidelines/core.blade.php` and `resources/boost/skills/follows-development/SKILL.md`, checked by `tests/Unit/BoostResourcesTest.php`, which also renders the guideline through Blade. Boost compiles the guideline with Blade, so every code snippet sits inside `@verbatim`. They describe only public API, stay the same on every line from `10.x` except the guideline's note on which Boost installs the skill, and change with the API. The lines below `10.x` have none, because Boost needs Laravel 10.

## Branch notes

Fixes land on the oldest affected line and are ported to every later line and `develop`.

`13.x` supports PHP 8.3 to 8.6. Pest 4 cannot install on PHP 8.6, so `composer.json` also allows Pest 5 (from 5.3.4) with PHPUnit 13 (from 13.4.5); PHP 8.3 keeps Pest 4. Pint starts at 1.30.6, the first release without PHP 8.6 deprecations. CI reads the PHP minors from `require.php`.

## Documentation

https://pharaonic.dev/packages/laravel/follows

Keep this file factual and package-specific. General Pharaonic engineering policy belongs in the private engineering repository, not here.
