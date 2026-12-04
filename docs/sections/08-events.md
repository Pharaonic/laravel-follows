## Events

The package dispatches two events, only when a call actually changed the table:

| Event | Dispatched by | Not dispatched |
| --- | --- | --- |
| `Pharaonic\Laravel\Follows\Events\FollowCreated` | `follow()`, `followBy()`, `toggleFollow()` when they insert the follow | When the follow already existed |
| `Pharaonic\Laravel\Follows\Events\FollowRemoved` | `unfollow()`, `unfollowBy()`, `toggleFollow()` when they delete the follow | When there was no follow, and for the cleanup on delete |

Both have three public properties: `$follow` (the `Follow` row), `$follower`, and `$followable`. In `FollowRemoved`, `$follow` is the deleted row, with `exists` false.

```php title="app/Listeners/NotifyAuthor.php"
namespace App\Listeners;

use App\Notifications\PostFollowed;
use Pharaonic\Laravel\Follows\Events\FollowCreated;

class NotifyAuthor
{
    public function handle(FollowCreated $event)
    {
        if ($event->followable instanceof \App\Models\Post) {
            $event->followable->author->notify(new PostFollowed($event->follower));
        }
    }
}
```

Laravel discovers the listener in `app/Listeners` from the `FollowCreated` type of its `handle()` method. To register it yourself, add it in a service provider:

```php title="app/Providers/AppServiceProvider.php"
use App\Listeners\NotifyAuthor;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Follows\Events\FollowCreated;

public function boot(): void
{
    Event::listen(FollowCreated::class, NotifyAuthor::class);
}
```

### When listeners run

Outside a transaction, the events are dispatched right after the insert or delete. Inside one, they wait until the outermost transaction on the `Follow` model's connection commits, so a listener only ever sees committed follows:

```php
DB::transaction(function () use ($user, $post) {
    $user->follow($post);   // no event yet
    // ...
});                          // committed: FollowCreated is dispatched now
```

When the transaction, or the savepoint the change was made in, rolls back, its events are dropped: a listener never hears about a follow that was rolled back. A nested `DB::transaction()` committing is not enough; the events wait for the outermost one.

### Tests with RefreshDatabase

`RefreshDatabase` runs each test inside a transaction that it opens without Laravel's transaction events and never commits. The package does not count it: the events of a test are dispatched as if it were not there, right after a change made outside the test's own transactions, and when the test's outermost `DB::transaction()` commits otherwise. So `Event::assertDispatched()` sees them.

```php
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Follows\Events\FollowCreated;

class FollowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_follow_dispatches_its_event(): void
    {
        Event::fake([FollowCreated::class]);
        $user = User::factory()->create();
        $post = Post::factory()->create();

        $user->follow($post);

        Event::assertDispatched(FollowCreated::class);
    }
}
```

Fake only the follow events, as above: `Event::fake()` without a list also takes Laravel's transaction events from a connection opened after it, so the package cannot tell its transactions apart and dispatches the follow events right away, even inside a transaction that later rolls back.

### Turning events off

Set `events` to false to dispatch neither event:

```php title="config/pharaonic/follows.php"
'events' => false,
```

To silence them for one piece of work, such as an import, wrap it in `Follow::withoutFollowEvents()`. It returns the callback's result, scopes nest, and events come back when the callback ends, even when it throws:

```php
use Pharaonic\Laravel\Follows\Models\Follow;

Follow::withoutFollowEvents(function () use ($user, $posts) {
    foreach ($posts as $post) {
        $user->follow($post);
    }
});
```

The decision is taken when the follow changes: a change made inside the scope stays silent even when its transaction commits after the scope ended. Laravel's own events, such as the `Follow` model's `created`, and other packages' events are not affected.

### Model events

`FollowCreated` comes with the `Follow` model's own `creating` and `created` events, because the follow is saved through Eloquent; a `creating` listener that returns false cancels the follow, and `follow()` then returns false. The removal deletes the row with a query, so the `Follow` model's `deleting` and `deleted` events do not fire. Listen to `FollowRemoved` instead.
