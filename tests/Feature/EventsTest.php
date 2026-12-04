<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Follows\Events\FollowCreated;
use Pharaonic\Laravel\Follows\Events\FollowRemoved;
use Pharaonic\Laravel\Follows\Models\Follow;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;

test('follow created is dispatched once per inserted follow', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);

    $user = User::create();
    $post = Post::create();
    $user->follow($post);
    $user->follow($post);
    $post->followBy($user);

    Event::assertDispatchedTimes(FollowCreated::class, 1);
    Event::assertDispatched(FollowCreated::class, function (FollowCreated $event) use ($user, $post) {
        return $event->follower->is($user)
            && $event->followable->is($post)
            && $event->follow->exists
            && $event->follow->is(Follow::query()->firstOrFail());
    });
    Event::assertNotDispatched(FollowRemoved::class);
});

test('follow removed is dispatched once per deleted follow', function () {
    $user = User::create();
    $post = Post::create();
    $user->follow($post);
    $id = Follow::query()->firstOrFail()->getKey();

    Event::fake([FollowCreated::class, FollowRemoved::class]);

    $user->unfollow($post);
    $user->unfollow($post);
    $post->unfollowBy($user);

    Event::assertDispatchedTimes(FollowRemoved::class, 1);
    Event::assertDispatched(FollowRemoved::class, function (FollowRemoved $event) use ($user, $post, $id) {
        return $event->follower->is($user)
            && $event->followable->is($post)
            && $event->follow->getKey() === $id
            && ! $event->follow->exists;
    });
    Event::assertNotDispatched(FollowCreated::class);
});

test('toggle follow dispatches the event of the change it made', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);

    $user = User::create();
    $post = Post::create();

    $user->toggleFollow($post);
    Event::assertDispatchedTimes(FollowCreated::class, 1);
    Event::assertNotDispatched(FollowRemoved::class);

    $user->toggleFollow($post);
    Event::assertDispatchedTimes(FollowCreated::class, 1);
    Event::assertDispatchedTimes(FollowRemoved::class, 1);
});

test('listeners run after the write', function () {
    $counts = [];

    Event::listen(FollowCreated::class, function () use (&$counts) {
        $counts[] = Follow::query()->count();
    });
    Event::listen(FollowRemoved::class, function () use (&$counts) {
        $counts[] = Follow::query()->count();
    });

    $user = User::create();
    $post = Post::create();
    $user->follow($post);
    $user->unfollow($post);

    $this->assertSame([1, 0], $counts);
});

test('cleanup on delete dispatches no follow removed', function () {
    $post = Post::create();
    User::create()->follow($post);

    Event::fake([FollowRemoved::class]);
    $post->delete();

    Event::assertNotDispatched(FollowRemoved::class);
    $this->assertSame(0, Follow::query()->count());
});

test('events wait for the outermost commit', function () {
    $user = User::create();
    $post = Post::create();
    $dispatched = [];

    Event::listen(FollowCreated::class, function () use (&$dispatched) {
        $dispatched[] = ['created', DB::transactionLevel()];
    });
    Event::listen(FollowRemoved::class, function () use (&$dispatched) {
        $dispatched[] = ['removed', DB::transactionLevel()];
    });

    DB::transaction(function () use ($user, $post, &$dispatched) {
        DB::transaction(function () use ($user, $post) {
            $user->follow($post);
        });

        $this->assertSame([], $dispatched, 'An inner commit is not enough.');

        $user->unfollow($post);
        $this->assertSame([], $dispatched);
    });

    $this->assertSame([['created', 0], ['removed', 0]], $dispatched);
});

test('a rolled back transaction dispatches nothing', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $post = Post::create();

    try {
        DB::transaction(function () use ($user, $post) {
            $user->follow($post);

            throw new \RuntimeException('rollback');
        });
    } catch (\RuntimeException $exception) {
    }

    $this->assertSame(0, Follow::query()->count());
    Event::assertNotDispatched(FollowCreated::class);

    // Nothing is left behind for a later, unrelated commit.
    DB::transaction(function () {
    });
    Event::assertNotDispatched(FollowCreated::class);
});

test('an inner commit followed by an outer rollback dispatches nothing', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $post = Post::create();

    DB::beginTransaction();
    DB::transaction(function () use ($user, $post) {
        $user->follow($post);
    });
    DB::rollBack();

    Event::assertNotDispatched(FollowCreated::class);
    $this->assertSame(0, Follow::query()->count());
});

test('a rolled back savepoint drops only its own events', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $first = Post::create();
    $second = Post::create();

    DB::transaction(function () use ($user, $first, $second) {
        $user->follow($first);

        try {
            DB::transaction(function () use ($user, $second) {
                $user->follow($second);

                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $exception) {
        }
    });

    Event::assertDispatchedTimes(FollowCreated::class, 1);
    Event::assertDispatched(FollowCreated::class, function (FollowCreated $event) use ($first) {
        return $event->followable->is($first);
    });
});

test('events can be turned off', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $this->app['config']->set('pharaonic.follows.events', false);

    $user = User::create();
    $post = Post::create();
    $this->assertTrue($user->follow($post));
    $this->assertTrue($user->unfollow($post));

    Event::assertNotDispatched(FollowCreated::class);
    Event::assertNotDispatched(FollowRemoved::class);
});

test('without follow events suppresses only the package events', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $post = Post::create();
    $modelEvents = 0;
    Follow::created(function () use (&$modelEvents) {
        $modelEvents++;
    });

    $result = Follow::withoutFollowEvents(function () use ($user, $post) {
        return $user->follow($post);
    });

    $this->assertTrue($result);
    $this->assertSame(1, $modelEvents);
    Event::assertNotDispatched(FollowCreated::class);

    $user->unfollow($post);
    Event::assertDispatchedTimes(FollowRemoved::class, 1);
});

test('without follow events nests and restores after an exception', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $first = Post::create();
    $second = Post::create();

    try {
        Follow::withoutFollowEvents(function () use ($user, $first) {
            Follow::withoutFollowEvents(function () use ($user, $first) {
                $user->follow($first);
            });

            $user->unfollow($first);

            throw new \RuntimeException('callback failed');
        });
    } catch (\RuntimeException $exception) {
    }

    Event::assertNotDispatched(FollowCreated::class);
    Event::assertNotDispatched(FollowRemoved::class);

    $user->follow($second);
    Event::assertDispatchedTimes(FollowCreated::class, 1);
});

test('a change made inside the scope stays silent when its transaction commits later', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $first = Post::create();
    $second = Post::create();

    DB::transaction(function () use ($user, $first, $second) {
        Follow::withoutFollowEvents(function () use ($user, $first) {
            $user->follow($first);
        });

        $user->follow($second);
    });

    Event::assertDispatchedTimes(FollowCreated::class, 1);
    Event::assertDispatched(FollowCreated::class, function (FollowCreated $event) use ($second) {
        return $event->followable->is($second);
    });
});

test('consecutive operations do not share state', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $post = Post::create();

    // A first "job" fails inside a transaction and inside a scope.
    try {
        DB::transaction(function () use ($user, $post) {
            Follow::withoutFollowEvents(function () use ($user, $post) {
                $user->follow($post);

                throw new \RuntimeException('job failed');
            });
        });
    } catch (\RuntimeException $exception) {
    }

    // The next one in the same process dispatches normally, once.
    $user->follow($post);
    Event::assertDispatchedTimes(FollowCreated::class, 1);
});
