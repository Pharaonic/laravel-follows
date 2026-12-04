# Changelog

All notable changes to this project are documented here.

## 13.2.0 - Unreleased

### Added

- Supports PHP 8.6.
- Laravel Boost resources: a `resources/boost/guidelines/core.blade.php` guideline and a `follows-development` skill, installed into your coding agent by `php artisan boost:install`. The docs have an AI Ready section.

### Changed

- A deadlock or MariaDB's error 1020 outside a transaction now runs the insert or delete again up to five runs in all, one budget shared by every reason to run again, after a short jittered pause that grows with each run. It was three runs without a pause, and error 1020 was not retried. Errors are recognized from `errorInfo` only. Inside a transaction these errors still reach the caller.

### Fixed

- In an application's tests that use `RefreshDatabase`, `FollowCreated` and `FollowRemoved` waited for the transaction it opens around each test, which never commits, so `Event::fake()` never saw them. That transaction no longer counts: the events are dispatched as if it were not there.
- The publish-tag tests compare paths with forward slashes, so they pass on Windows.

## 13.1.0 - 2026-12-04

### Behavior Changes from 13.0.x

- Inside a database transaction, `FollowCreated` and `FollowRemoved` are now dispatched once the outermost transaction commits, and dropped when the change is rolled back. They used to be dispatched right after the write, so listeners could act on follows that were then rolled back.

### Added

- The `pharaonic.follows.events` setting (default `true`) and `Follow::withoutFollowEvents()`, which suppresses the package events for one callback; scopes nest and restore even when the callback throws.
- English and Arabic translations of the exception messages (`follows::messages`), published with the `follows-translations` and `pharaonic-translations` tags.
- An upgrade guide, including the move from the follows of `pharaonic/laravel-users`.

### Fixed

- On MariaDB 11.6.2 and later (`innodb_snapshot_isolation`), `follow()` and `followBy()` inside a transaction threw error 1020 and rolled the caller's transaction back when another request had committed the same follow after the transaction's first read. They now return false without the locking read. `toggleFollow()` still needs that read; the error reaches the caller to retry the transaction, as a deadlock does, and the documentation says so.
- Unique violations are recognized from the driver's error code and text only. The SQLite check used to search the whole exception message, which also holds the statement's bindings, so a stored value containing `UNIQUE constraint failed` could make another error pass for "already followed".

### Changed

- Every PHP file declares `strict_types`.
- `illuminate/config`, `illuminate/container`, `illuminate/events` and `illuminate/translation` are required explicitly, as the package uses them.
- CI runs staged validate, style, analysis, test, database (MySQL 8.4, MariaDB 11, PostgreSQL 16), security and archive jobs behind one required quality gate, with pinned third-party actions.

## 13.0.1 - 2026-11-13

### Fixed

- Inside a database transaction, `follow()`, `followBy()` and `toggleFollow()` threw the unique index violation when another request had committed the same follow after the transaction's first read (MySQL's REPEATABLE READ). They now find that follow with a locking read and return false, as they do outside a transaction.

## 13.0.0 - 2026-11-05

First release of the Laravel 13 line, built from 12.0.0.

### Compatibility

- Laravel 13 on PHP 8.3, 8.4 or 8.5. PHP 8.2 is no longer supported on this line.
- The same API and behavior as 12.0.0.

## 12.0.0 - 2026-11-05

First release of the Laravel 12 line, built from 11.0.0.

### Compatibility

- Laravel 12 on PHP 8.2, 8.3, 8.4 or 8.5.
- The same API and behavior as 11.0.0.

## 11.0.0 - 2026-11-05

First release of the Laravel 11 line, built from 10.0.0.

### Compatibility

- Laravel 11 on PHP 8.2, 8.3 or 8.4. PHP 8.1 is no longer supported on this line.
- The same API and behavior as 10.0.0. The relations and scopes declare their generic types (`MorphMany<Follow, $this>`, `MorphTo<Model, $this>`) for static analysis.

## 10.0.0 - 2026-11-05

First release of the Laravel 10 line, built from 9.0.0.

### Compatibility

- Laravel 10 on PHP 8.1, 8.2 or 8.3. PHP 8.0 is no longer supported on this line.
- The same API and behavior as 9.0.0.

## 9.0.0 - 2026-11-05

First release of the Laravel 9 line, built from 8.0.0.

### Compatibility

- Laravel 9.33+ on PHP 8.0, 8.1 or 8.2. Laravel 9.33 is the first 9.x release that requires a Carbon release (2.62.1+) working on PHP 8.2; with older ones, every date method throws a `TypeError` on PHP 8.2.
- The same API and behavior as 8.0.0.

## 8.0.0 - 2026-11-05

First release of the Laravel 8 line, built from 7.0.0.

### Compatibility

- Laravel 8.75+ on PHP 8.0 or 8.1.
- The same API and behavior as 7.0.0. With `Relation::enforceMorphMap()`, following with an unmapped model throws Laravel's `ClassMorphViolationException` before anything is written.

## 7.0.0 - 2026-11-05

First release of the Laravel 7 line, built from 6.0.0.

### Compatibility

- Laravel 7.30+ on PHP 8.0.
- The same API and behavior as 6.0.0.

## 6.0.0 - 2026-11-05

### Added

- `CanFollow` for the model that follows: `follow()`, `unfollow()`, `isFollowing()`, `toggleFollow()`, and the `followings()` relation.
- `HasFollowers` for the model that is followed: `followBy()`, `unfollowBy()`, `followedBy()`, the `followers()` relation, and the `whereFollowedBy()` scope. A model can use both traits.
- The `Follow` model with `follower()` and `followable()` relations and `whereFollower()` and `whereFollowable()` scopes.
- A `follows` table whose unique index keeps each follower and followable pair to one row, with string ids so integer, UUID, and ULID keys share it.
- `FollowCreated` and `FollowRemoved` events, dispatched only when a call inserts or deletes a follow.
- Follows are deleted with the model that gave or received them, and kept when it is only soft deleted.
- `pharaonic.follows.table` and `pharaonic.follows.cleanup_on_delete` settings.

### Compatibility

- Laravel 6 on PHP 8.0.
- Replaces the follows of `pharaonic/laravel-users`, whose methods return different values and whose table needs converting first.
