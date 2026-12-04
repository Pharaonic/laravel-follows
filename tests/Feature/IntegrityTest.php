<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Pharaonic\Laravel\Follows\Events\FollowCreated;
use Pharaonic\Laravel\Follows\Models\Follow;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;
use Pharaonic\Laravel\Follows\Tests\TestCase;

class IntegrityTest extends TestCase
{
    private function skipOnSqlite(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite lets one connection write at a time.');
        }
    }

    private function isMariaDb(): bool
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return false;
        }

        $version = DB::selectOne('select version() as version');

        return is_object($version) && str_contains((string) $version->version, 'MariaDB');
    }

    /**
     * Commit the pair's follow through a second connection, as another request would.
     */
    private function commitFollowElsewhere(User $user, Post $post): void
    {
        $this->app['config']->set('database.connections.other', $this->app['config']->get('database.connections.testing'));

        DB::connection('other')->table('follows')->insert([
            'follower_type' => User::class,
            'follower_id' => (string) $user->getKey(),
            'followable_type' => Post::class,
            'followable_id' => (string) $post->getKey(),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    public function test_a_follow_written_by_another_connection_is_reported_as_already_followed(): void
    {
        $this->useSharedDatabase();
        $user = User::create();
        $post = Post::create();

        // A second, independent connection to the same database, as another request would have.
        $this->app['config']->set('database.connections.other', $this->app['config']->get('database.connections.testing'));
        DB::connection('other')->table('follows')->insert([
            'follower_type' => User::class,
            'follower_id' => (string) $user->getKey(),
            'followable_type' => Post::class,
            'followable_id' => (string) $post->getKey(),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        DB::disconnect('other');

        Event::fake([FollowCreated::class]);

        // follow() does not read first: the insert hits the unique index.
        $this->assertFalse($user->follow($post));
        $this->assertSame(1, Follow::query()->count());
        Event::assertNotDispatched(FollowCreated::class);
    }

    public function test_a_follow_committed_during_the_callers_transaction_is_found_not_thrown(): void
    {
        $this->skipOnSqlite();

        $user = User::create();
        $post = Post::create();

        DB::transaction(function () use ($user, $post) {
            // MySQL and MariaDB (REPEATABLE READ) take the transaction's snapshot at its first read.
            $this->assertFalse($user->isFollowing($post));
            $this->commitFollowElsewhere($user, $post);

            // No locking read: MariaDB 11.6.2+ would roll the whole transaction back (error 1020).
            $this->assertFalse($user->follow($post));
            $this->assertFalse($post->followBy($user));

            // The transaction is still usable.
            $this->assertTrue(User::create()->follow($post));
        });
        DB::disconnect('other');

        $this->assertSame(2, Follow::query()->count());
    }

    public function test_a_toggle_of_a_follow_committed_during_the_callers_transaction(): void
    {
        $this->skipOnSqlite();

        $user = User::create();
        $post = Post::create();
        $mariaDb = $this->isMariaDb();

        try {
            DB::transaction(function () use ($user, $post) {
                $this->assertFalse($user->isFollowing($post));
                $this->commitFollowElsewhere($user, $post);

                // The toggle needs the row to delete it: a locking read on MySQL and PostgreSQL.
                $this->assertFalse($user->toggleFollow($post));
            });

            $this->assertFalse($mariaDb, 'MariaDB with snapshot isolation refuses the locking read.');
            $this->assertSame(0, Follow::query()->count());
        } catch (QueryException $exception) {
            // MariaDB 11.6.2+ rolled the caller's transaction back (error 1020): only the caller can retry it.
            $this->assertTrue($mariaDb, $exception->getMessage());
            $this->assertSame(1020, $exception->errorInfo[1] ?? null);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(1, Follow::query()->count());
        } finally {
            DB::disconnect('other');
        }
    }

    public function test_a_violation_of_another_unique_index_is_not_swallowed(): void
    {
        Schema::table('follows', function (Blueprint $table) {
            $table->unique(['follower_type', 'follower_id'], 'follows_one_per_follower');
        });

        $user = User::create();
        $this->assertTrue($user->follow(Post::create()));

        $this->expectException(QueryException::class);

        $user->follow(Post::create());
    }

    public function test_a_value_naming_the_pair_index_does_not_disguise_another_violation(): void
    {
        // The exception message also holds the statement's bindings: a morph type
        // (or key) quoting the pair index must not pass for the pair's own refusal.
        Relation::morphMap(["x' for key 'follows_unique_pair'" => User::class, 'post' => Post::class]);

        Schema::table('follows', function (Blueprint $table) {
            $table->unique(['follower_type', 'follower_id'], 'follows_one_per_follower');
        });

        $user = User::create();
        $this->assertTrue($user->follow(Post::create()));

        DB::beginTransaction();

        try {
            $user->follow(Post::create());
            $this->fail('Another unique index was reported as "already followed".');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('follows_unique_pair', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(1, Follow::query()->count());
    }

    public function test_other_database_errors_are_not_swallowed(): void
    {
        $user = User::create();
        $post = Post::create();
        Schema::drop('follows');

        foreach (['follow', 'unfollow', 'isFollowing', 'toggleFollow'] as $method) {
            try {
                $user->{$method}($post);
                $this->fail("{$method}() hid a missing table.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('follows', $exception->getMessage());
            }
        }
    }

    public function test_an_already_followed_pair_leaves_the_callers_transaction_usable(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->follow($post);

        DB::transaction(function () use ($user, $post) {
            $this->assertFalse($user->follow($post));
            $this->assertFalse($user->toggleFollow($post));
            $this->assertTrue($user->follow($post));
            $this->assertSame(1, Post::query()->count());
        });

        $this->assertTrue($user->isFollowing($post));
    }

    public function test_a_rolled_back_transaction_rolls_the_follow_back(): void
    {
        $user = User::create();
        $post = Post::create();

        DB::beginTransaction();
        $this->assertTrue($user->follow($post));
        DB::rollBack();

        $this->assertFalse($user->isFollowing($post));
    }

    public function test_a_model_event_can_cancel_the_insert(): void
    {
        Follow::creating(function (Model $follow) {
            return false;
        });

        Event::fake([FollowCreated::class]);
        $user = User::create();
        $post = Post::create();

        $this->assertFalse($user->follow($post));
        $this->assertFalse($user->toggleFollow($post));
        $this->assertSame(0, Follow::query()->count());
        Event::assertNotDispatched(FollowCreated::class);
    }

    public function test_a_deadlock_outside_a_transaction_is_retried(): void
    {
        $attempts = $this->deadlockOnCreating(1);

        Event::fake([FollowCreated::class]);
        $user = User::create();
        $post = Post::create();

        $this->assertTrue($user->follow($post));
        $this->assertSame(2, $attempts->count);
        $this->assertSame(1, Follow::query()->count());
        Event::assertDispatchedTimes(FollowCreated::class, 1);
    }

    public function test_a_deadlock_that_keeps_happening_is_thrown(): void
    {
        $attempts = $this->deadlockOnCreating(PHP_INT_MAX);
        $user = User::create();
        $post = Post::create();

        try {
            $user->follow($post);
            $this->fail('The deadlock was swallowed.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Deadlock found', $exception->getMessage());
        }

        $this->assertSame(5, $attempts->count);
        $this->assertSame(0, Follow::query()->count());
    }

    public function test_a_snapshot_conflict_outside_a_transaction_is_retried(): void
    {
        $attempts = $this->deadlockOnCreating(2, ['HY000', 1020, "Record has changed since last read in table 'follows'"]);

        Event::fake([FollowCreated::class]);
        $user = User::create();
        $post = Post::create();

        $this->assertTrue($user->follow($post));
        $this->assertSame(3, $attempts->count);
        $this->assertSame(1, Follow::query()->count());
        Event::assertDispatchedTimes(FollowCreated::class, 1);
    }

    public function test_a_snapshot_conflict_inside_a_transaction_is_left_to_the_caller(): void
    {
        $attempts = $this->deadlockOnCreating(1, ['HY000', 1020, "Record has changed since last read in table 'follows'"]);
        $user = User::create();
        $post = Post::create();

        DB::beginTransaction();

        try {
            $user->follow($post);
            $this->fail('The snapshot conflict was retried inside the caller\'s transaction.');
        } catch (\PDOException $exception) {
            $this->assertStringContainsString('Record has changed since last read', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(1, $attempts->count);
    }

    public function test_a_deadlock_inside_a_transaction_is_left_to_the_caller(): void
    {
        $attempts = $this->deadlockOnCreating(1);
        $user = User::create();
        $post = Post::create();

        DB::beginTransaction();

        try {
            $user->follow($post);
            $this->fail('The deadlock was retried inside the caller\'s transaction.');
        } catch (\PDOException $exception) {
            // Laravel 11+ rethrows it as DeadlockException, so the caller's DB::transaction() retries.
            $this->assertStringContainsString('Deadlock found', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(1, $attempts->count);
    }

    /**
     * Make the first $times inserts of a follow fail as MySQL's deadlock
     * victim, or with the driver error given.
     *
     * @param  array{0: string, 1: int, 2: string}  $errorInfo
     */
    private function deadlockOnCreating(int $times, array $errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction']): \stdClass
    {
        $attempts = new \stdClass;
        $attempts->count = 0;

        Follow::creating(function () use ($attempts, $times, $errorInfo) {
            if (++$attempts->count > $times) {
                return;
            }

            $pdo = new \PDOException('SQLSTATE['.$errorInfo[0].']: General error: '.$errorInfo[1].' '.$errorInfo[2]);
            $pdo->errorInfo = $errorInfo;

            throw new QueryException('insert into `follows` ...', [], $pdo);
        });

        return $attempts;
    }
}
