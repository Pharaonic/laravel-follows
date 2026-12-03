<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Follows\Events\FollowCreated;
use Pharaonic\Laravel\Follows\Events\FollowRemoved;
use Pharaonic\Laravel\Follows\Models\Follow;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;
use Pharaonic\Laravel\Follows\Tests\TestCase;
use RuntimeException;

class EventsTest extends TestCase
{
    public function test_follow_created_is_dispatched_once_per_inserted_follow(): void
    {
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
    }

    public function test_follow_removed_is_dispatched_once_per_deleted_follow(): void
    {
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
    }

    public function test_toggle_follow_dispatches_the_event_of_the_change_it_made(): void
    {
        Event::fake([FollowCreated::class, FollowRemoved::class]);

        $user = User::create();
        $post = Post::create();

        $user->toggleFollow($post);
        Event::assertDispatchedTimes(FollowCreated::class, 1);
        Event::assertNotDispatched(FollowRemoved::class);

        $user->toggleFollow($post);
        Event::assertDispatchedTimes(FollowCreated::class, 1);
        Event::assertDispatchedTimes(FollowRemoved::class, 1);
    }

    public function test_listeners_run_after_the_write(): void
    {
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
    }

    public function test_cleanup_on_delete_dispatches_no_follow_removed(): void
    {
        $post = Post::create();
        User::create()->follow($post);

        Event::fake([FollowRemoved::class]);
        $post->delete();

        Event::assertNotDispatched(FollowRemoved::class);
        $this->assertSame(0, Follow::query()->count());
    }

    public function test_events_wait_for_the_outermost_commit(): void
    {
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
    }

    public function test_a_rolled_back_transaction_dispatches_nothing(): void
    {
        Event::fake([FollowCreated::class, FollowRemoved::class]);
        $user = User::create();
        $post = Post::create();

        try {
            DB::transaction(function () use ($user, $post) {
                $user->follow($post);

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $exception) {
        }

        $this->assertSame(0, Follow::query()->count());
        Event::assertNotDispatched(FollowCreated::class);

        // Nothing is left behind for a later, unrelated commit.
        DB::transaction(function () {
        });
        Event::assertNotDispatched(FollowCreated::class);
    }

    public function test_an_inner_commit_followed_by_an_outer_rollback_dispatches_nothing(): void
    {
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
    }

    public function test_a_rolled_back_savepoint_drops_only_its_own_events(): void
    {
        Event::fake([FollowCreated::class, FollowRemoved::class]);
        $user = User::create();
        $first = Post::create();
        $second = Post::create();

        DB::transaction(function () use ($user, $first, $second) {
            $user->follow($first);

            try {
                DB::transaction(function () use ($user, $second) {
                    $user->follow($second);

                    throw new RuntimeException('rollback');
                });
            } catch (RuntimeException $exception) {
            }
        });

        Event::assertDispatchedTimes(FollowCreated::class, 1);
        Event::assertDispatched(FollowCreated::class, function (FollowCreated $event) use ($first) {
            return $event->followable->is($first);
        });
    }

    public function test_events_can_be_turned_off(): void
    {
        Event::fake([FollowCreated::class, FollowRemoved::class]);
        $this->app['config']->set('pharaonic.follows.events', false);

        $user = User::create();
        $post = Post::create();
        $this->assertTrue($user->follow($post));
        $this->assertTrue($user->unfollow($post));

        Event::assertNotDispatched(FollowCreated::class);
        Event::assertNotDispatched(FollowRemoved::class);
    }

    public function test_without_follow_events_suppresses_only_the_package_events(): void
    {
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
    }

    public function test_without_follow_events_nests_and_restores_after_an_exception(): void
    {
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

                throw new RuntimeException('callback failed');
            });
        } catch (RuntimeException $exception) {
        }

        Event::assertNotDispatched(FollowCreated::class);
        Event::assertNotDispatched(FollowRemoved::class);

        $user->follow($second);
        Event::assertDispatchedTimes(FollowCreated::class, 1);
    }

    public function test_a_change_made_inside_the_scope_stays_silent_when_its_transaction_commits_later(): void
    {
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
    }

    public function test_consecutive_operations_do_not_share_state(): void
    {
        Event::fake([FollowCreated::class, FollowRemoved::class]);
        $user = User::create();
        $post = Post::create();

        // A first "job" fails inside a transaction and inside a scope.
        try {
            DB::transaction(function () use ($user, $post) {
                Follow::withoutFollowEvents(function () use ($user, $post) {
                    $user->follow($post);

                    throw new RuntimeException('job failed');
                });
            });
        } catch (RuntimeException $exception) {
        }

        // The next one in the same process dispatches normally, once.
        $user->follow($post);
        Event::assertDispatchedTimes(FollowCreated::class, 1);
    }
}
