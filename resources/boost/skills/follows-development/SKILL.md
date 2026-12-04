---
name: follows-development
description: Add follows between Eloquent models with pharaonic/laravel-follows, covering the CanFollow and HasFollowers traits, follow, unfollow and toggle results, relations, counts and filters in SQL, morph maps and key types, events, deletes, concurrency and testing. Use when letting users follow posts, users or other models, showing follower counts or whether the viewer follows something, or testing code that follows.
---

# Laravel Follows Development

## When to use this skill

Use this skill when a model follows another (a user following a post or another user, a team following a product), when showing follower counts or whether the viewer follows something, when listing what a model follows, or when testing code that follows.

## Setup

- `composer require pharaonic/laravel-follows`, then `php artisan migrate`: the provider is auto-discovered and the package migration creates the `follows` table.
- `php artisan vendor:publish --tag=follows-config` creates `config/pharaonic/follows.php`. Set `table` before migrating: changing it later does not rename the table. The migration stops when the table already exists (for example the `follows` table of `pharaonic/laravel-users`).
- `--tag=follows-migrations` copies the migration under the same file name; `--tag=follows-translations` the English and Arabic messages (namespace `follows`).

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Pharaonic\Laravel\Follows\Concerns\CanFollow;
use Pharaonic\Laravel\Follows\Concerns\HasFollowers;

class User extends Authenticatable
{
    use CanFollow;      // the model that follows
}

class Post extends Model
{
    use HasFollowers;   // the model that is followed
}
```

## Configuration

| Key | Default | Meaning |
| --- | --- | --- |
| `pharaonic.follows.table` | `follows` | The table the migration creates and the `Follow` model uses. |
| `pharaonic.follows.events` | `true` | Dispatch `FollowCreated` and `FollowRemoved`. |
| `pharaonic.follows.cleanup_on_delete` | `true` | Delete a model's given and received follows when it is deleted; a soft delete always keeps them. |

## Writing

`CanFollow` methods (the follower calls them):

```php
$user->follow($post);        // bool: true when this call created the follow, false when it existed
$user->unfollow($post);      // bool: true when this call removed it, false when there was none
$user->toggleFollow($post);  // bool: the new state, true when followed after the call
```

`HasFollowers` has the same writes from the other side: `$post->followBy($user)`, `$post->unfollowBy($user)`.

- `follow()` and `unfollow()` are idempotent and report whether the table changed, not the state; use `isFollowing()` for the state.
- `toggleFollow()` is not idempotent, and two toggles of the same pair at the same moment are not serialized. For a follow button, send the state the user wants and call `follow()` or `unfollow()`.
- An unsaved model, a key longer than 64 characters or a morph type longer than 191 throws `InvalidArgumentException` before anything is written. With `Relation::enforceMorphMap()`, an unmapped model throws `ClassMorphViolationException`.
- Every other database error is thrown as `QueryException`; a duplicate of the pair is never an error.

## Reading

```php
$user->isFollowing($post);                  // false for unsaved models
$post->followedBy($user);                   // the same check from the followed model
$post->followers();                         // MorphMany of Follow received
$user->followings();                        // MorphMany of Follow given
Post::whereFollowedBy($user)->paginate();   // the posts the user follows
```

`Pharaonic\Laravel\Follows\Models\Follow` has `follower()` and `followable()` (`MorphTo`), the scopes `whereFollower($model)` and `whereFollowable($model)`, and the columns `follower_type`, `follower_id`, `followable_type`, `followable_id` and timestamps.

## Counts and lists without N+1

```php
$posts = Post::withCount([
    'followers',
    'followers as followed_by_me' => fn ($query) => $query->whereFollower($request->user()),
])->latest()->paginate();

$post->followers_count;        // 12
(bool) $post->followed_by_me;  // whether the viewer follows it

Post::with('followers.follower')->get();
$user->followings()->with('followable')->latest()->get();
```

Use `followers()->count()` or `withCount('followers')`; `$post->followers->count()` loads every follow. There is no `followers_count` accessor. Calling `isFollowing()` per row of a page runs one query per row.

## Morph maps and keys

- `follower_type` and `followable_type` store `getMorphClass()`: register a morph map before storing follows, since stored class names are not rewritten.
- `follower_id` and `followable_id` are strings (`varchar(64)`), so integer, UUID and ULID models share the table.
- The table has no foreign keys and lives on the default connection, in the same database as your models.

## Events

| Event | When | Properties |
| --- | --- | --- |
| `Pharaonic\Laravel\Follows\Events\FollowCreated` | `follow()`, `followBy()` or `toggleFollow()` inserted the follow | `follow`, `follower`, `followable` |
| `Pharaonic\Laravel\Follows\Events\FollowRemoved` | `unfollow()`, `unfollowBy()` or `toggleFollow()` deleted the follow | `follow` (`exists` false), `follower`, `followable` |

They are dispatched once the outermost transaction on the follows connection commits, dropped when it rolls back, and never for no-ops or the cleanup on delete. `Follow::withoutFollowEvents(callable)` silences the changes made in the callback and returns its result; `events => false` turns them all off. The removal deletes with a query, so the `Follow` model's `deleting` and `deleted` events do not fire.

## Deletes

- Deleting a model with `CanFollow` or `HasFollowers` deletes its follows (`cleanup_on_delete`); a soft delete keeps them and `forceDelete()` removes them.
- Query deletes (`Post::where(...)->delete()`), `DB::table()` and `truncate()` skip the cleanup: delete the follows with `Follow::where('followable_type', (new Post)->getMorphClass())->whereIn('followable_id', $ids->map(fn ($id) => (string) $id))->delete()`.

## Concurrency

- The `{table}_unique_pair` index keeps one row per pair; two simultaneous `follow()` calls return `true` and `false`.
- Outside a transaction, a deadlock or MariaDB's error 1020 is retried, up to five runs with a short random pause. Inside your own `DB::transaction()` it reaches you: pass attempts to `DB::transaction()` to retry.

## Testing

- Use your normal database tests with `RefreshDatabase`: the transaction it opens around a test does not hold the events back.
- Fake only the follow events, `Event::fake([FollowCreated::class])`, then `Event::assertDispatched(FollowCreated::class)`.
- Assert on exception classes, not messages: they are translated (`follows::messages.*`).
- Create saved models first; the writes throw for unsaved ones.
