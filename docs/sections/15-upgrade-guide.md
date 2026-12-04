## Upgrade Guide

### From 13.0 to 13.1

No code changes are needed. Two behaviors changed:

- Inside a database transaction, `FollowCreated` and `FollowRemoved` are now dispatched once the outermost transaction commits, and not at all when it rolls back. Before, they were dispatched right after the write, before the commit. A listener that relied on running inside your transaction now runs after it. See [Events](#events).
- Exception messages are now translated (English and Arabic, `follows::messages`). The English text is unchanged, so code matching it keeps working in the `en` locale.

New, optional: the `events` setting and `Follow::withoutFollowEvents()`. A published `config/pharaonic/follows.php` without `events` keeps the default, `true`.

### From the follows of `pharaonic/laravel-users`

`pharaonic/laravel-users` ships its own `follows` table and the `isFollower` and `isFollowable` traits. This package replaces them, but its table and its return values differ, so the move takes three steps.

#### 1. Move the old table out of the way

The package migration refuses to run over an existing `follows` table, because the old one has no unique index. Either rename the old table, or keep it and give this package another name with `pharaonic.follows.table` before migrating:

```php title="database/migrations/2026_12_01_000000_rename_legacy_follows_table.php"
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

class RenameLegacyFollowsTable extends Migration
{
    public function up()
    {
        Schema::rename('follows', 'legacy_follows');
    }

    public function down()
    {
        Schema::rename('legacy_follows', 'follows');
    }
}
```

The package migration is dated `2026_11_04_000001`, earlier than a migration you add now, so run the rename on its own first, then the rest:

```bash
php artisan migrate --path=database/migrations/2026_12_01_000000_rename_legacy_follows_table.php
php artisan migrate
```

#### 2. Copy the follows

The old table can hold the same pair more than once and stores whatever `getMorphClass()` returned when the follow was made. Copy one row per pair, keeping the oldest:

```php
use Illuminate\Support\Facades\DB;

DB::table('legacy_follows')
    ->select('follower_type', 'follower_id', 'followable_type', 'followable_id', DB::raw('min(created_at) as created_at'))
    ->groupBy('follower_type', 'follower_id', 'followable_type', 'followable_id')
    ->orderBy('follower_type')->orderBy('follower_id')->orderBy('followable_type')->orderBy('followable_id')
    ->chunk(1000, function ($rows) {
        DB::table('follows')->insertOrIgnore($rows->map(function ($row) {
            return [
                'follower_type' => $row->follower_type,
                'follower_id' => (string) $row->follower_id,
                'followable_type' => $row->followable_type,
                'followable_id' => (string) $row->followable_id,
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ];
        })->all());
    });
```

Types longer than 191 characters or ids longer than 64 do not fit the new table: register a shorter `Relation::morphMap()` alias first and rewrite those types in `legacy_follows`. Drop `legacy_follows` once you have checked the counts.

#### 3. Switch the traits and calls

| `laravel-users` | `laravel-follows` |
| --- | --- |
| `use isFollower;` | `use CanFollow;` |
| `use isFollowable;` | `use HasFollowers;` |
| `$user->follow($post)`: true also when already followed | `$user->follow($post)`: true only when this call created the follow, false when it existed |
| `$user->unfollow($post)`: `$follow->delete()` result | `$user->unfollow($post)`: true only when this call removed the follow |
| `$user->followed($post)` | `$user->isFollowing($post)` |
| `$user->follows()` (given) | `$user->followings()` |
| `$post->followBy($user)` (`Authenticatable` only) | `$post->followBy($user)`: any saved model |
| `$post->unFollowBy($user)` | `$post->unfollowBy($user)` (the old spelling still resolves) |
| `$post->followedBy($user)` | `$post->followedBy($user)` |
| `$post->follows()` (received) | `$post->followers()` |
| `Pharaonic\Laravel\Users\Models\Actions\Follow` | `Pharaonic\Laravel\Follows\Models\Follow` |

Code that treated `follow()` returning true as "the user now follows" should check `isFollowing()` instead, or ignore the result. The old traits deleted follows on `deleting`, also on a soft delete; this package keeps them on a soft delete and deletes them on a permanent delete (see [Deletes and Soft Deletes](#deletion-and-soft-deletes)).
