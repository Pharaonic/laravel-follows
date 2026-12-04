## Laravel Follows (pharaonic/laravel-follows)

Polymorphic follows between any two Eloquent models, one row per follower and followable pair, kept unique by a database index. The `follows-development` skill holds the full API, events and testing; it is a Boost 2 addition, and Boost 1, the release for Laravel 10, installs this guideline only.

### Conventions

- `Pharaonic\Laravel\Follows\Concerns\CanFollow` goes on the model that follows (a user, a team, a bot); `HasFollowers` on the model that is followed. A model may use both: `followings()` holds the follows it gave, `followers()` the follows it received.
- `follow()` and `unfollow()` return whether this call changed the table, not the current state; `toggleFollow()` returns the new state. Use `isFollowing()` for the current state. For a follow button, send the state the user wants and call `follow()` or `unfollow()`, not `toggleFollow()`.
- The writes need saved models and throw `InvalidArgumentException` for an unsaved one; `isFollowing()` and `followedBy()` return false.
- Count and filter in SQL: `withCount('followers')`, `whereFollowedBy($user)`, `followers()->count()`. Never `$post->followers->count()`, which loads every follow.
- `FollowCreated` and `FollowRemoved` are dispatched after the outermost transaction commits and dropped on rollback. Turn them off with `pharaonic.follows.events` or `Follow::withoutFollowEvents(fn () => ...)`.
- The package has no routes, controllers or views and never reads the authenticated user: authorize the request first, then call the trait methods.

### Main features

@verbatim
<code-snippet name="Add the traits and follow" lang="php">
use Pharaonic\Laravel\Follows\Concerns\CanFollow;
use Pharaonic\Laravel\Follows\Concerns\HasFollowers;

class User extends Authenticatable { use CanFollow; }
class Post extends Model { use HasFollowers; }

$user->follow($post);        // true: created; false: it already existed
$user->unfollow($post);      // true: removed; false: there was none
$user->toggleFollow($post);  // the new state
$user->isFollowing($post);   // bool
$post->followedBy($user);    // the same check from the followed model
</code-snippet>
@endverbatim

@verbatim
<code-snippet name="Count and filter in SQL" lang="php">
use Pharaonic\Laravel\Follows\Models\Follow;

$posts = Post::withCount([
    'followers',
    'followers as followed_by_me' => fn ($query) => $query->whereFollower($request->user()),
])->latest()->paginate();

Post::whereFollowedBy($user)->get();
Follow::whereFollowable($post)->count();
</code-snippet>
@endverbatim
