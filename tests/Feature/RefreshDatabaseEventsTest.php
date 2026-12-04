<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Follows\Events\FollowCreated;
use Pharaonic\Laravel\Follows\Events\FollowRemoved;
use Pharaonic\Laravel\Follows\Models\Follow;
use Pharaonic\Laravel\Follows\Support\Transactions;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;
use Pharaonic\Laravel\Follows\Tests\TestCase;
use RuntimeException;

/**
 * An application's tests that use RefreshDatabase run inside a transaction
 * that never commits; the events still dispatch as if it were not there.
 */
class RefreshDatabaseEventsTest extends TestCase
{
    use RefreshDatabase {
        beginDatabaseTransaction as openTestTransaction;
    }

    private const EVENTS = [FollowCreated::class, FollowRemoved::class];

    /**
     * The fixture tables are created before RefreshDatabase opens its
     * transaction, as an application's migrations are.
     */
    public function beginDatabaseTransaction(): void
    {
        parent::freshDatabase();

        $this->openTestTransaction();
    }

    protected function freshDatabase(): void
    {
        // Done before the test transaction began.
    }

    /**
     * Laravel 6 opens no transaction around a test on an in-memory database,
     * so the tests take the path of a conventional one, which it opens.
     */
    protected function usingInMemoryDatabase(): bool
    {
        return false;
    }

    public function test_the_test_runs_inside_the_refresh_database_transaction(): void
    {
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_events_dispatch_without_a_transaction_of_the_test(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();
        $other = Post::create();

        $this->assertTrue($user->follow($post));
        $this->assertFalse($user->toggleFollow($post));
        $this->assertTrue($user->toggleFollow($other));
        $this->assertTrue($user->unfollow($other));

        Event::assertDispatchedTimes(FollowCreated::class, 2);
        Event::assertDispatchedTimes(FollowRemoved::class, 2);
    }

    public function test_an_unfollow_before_any_transaction_event_dispatches(): void
    {
        $user = User::create();
        $post = Post::create();
        Follow::withoutFollowEvents(function () use ($user, $post) {
            $user->follow($post);
        });

        // A fresh tracker has seen no transaction event yet: the unfollow's
        // delete opens none, so the test's level must be recognized by itself.
        $this->app->forgetInstance(Transactions::class);
        Event::fake(self::EVENTS);

        $this->assertTrue($user->unfollow($post));

        Event::assertDispatchedTimes(FollowRemoved::class, 1);
    }

    public function test_events_wait_for_the_outermost_commit_of_the_test(): void
    {
        $user = User::create();
        $post = Post::create();
        $levels = [];
        Event::listen(FollowCreated::class, function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        });

        DB::transaction(function () use ($user, $post, &$levels) {
            DB::transaction(function () use ($user, $post) {
                $user->follow($post);
            });

            $this->assertSame([], $levels, 'An inner commit must not dispatch.');
        });

        $this->assertSame([1], $levels);
    }

    public function test_a_rolled_back_transaction_of_the_test_dispatches_nothing(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        try {
            DB::transaction(function () use ($user, $post) {
                $user->follow($post);

                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('roll back', $exception->getMessage());
        }

        DB::beginTransaction();
        DB::transaction(function () use ($user, $post) {
            $user->follow($post);
        });
        DB::rollBack();

        $this->assertSame(0, Follow::query()->count());
        Event::assertNotDispatched(FollowCreated::class);
    }
}
