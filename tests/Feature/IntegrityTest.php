<?php

declare(strict_types=1);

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

test('a follow written by another connection is reported as already followed', function () {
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
});

test('a follow committed during the callers transaction is found, not thrown', function () {
    followsSkipOnSqlite();

    $user = User::create();
    $post = Post::create();

    DB::transaction(function () use ($user, $post) {
        // MySQL and MariaDB (REPEATABLE READ) take the transaction's snapshot at its first read.
        $this->assertFalse($user->isFollowing($post));
        followsCommitElsewhere($user, $post);

        // No locking read: MariaDB 11.6.2+ would roll the whole transaction back (error 1020).
        $this->assertFalse($user->follow($post));
        $this->assertFalse($post->followBy($user));

        // The transaction is still usable.
        $this->assertTrue(User::create()->follow($post));
    });
    DB::disconnect('other');

    $this->assertSame(2, Follow::query()->count());
});

test('a toggle of a follow committed during the callers transaction', function () {
    followsSkipOnSqlite();

    $user = User::create();
    $post = Post::create();
    $mariaDb = followsIsMariaDb();

    try {
        DB::transaction(function () use ($user, $post) {
            $this->assertFalse($user->isFollowing($post));
            followsCommitElsewhere($user, $post);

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
});

test('a violation of another unique index is not swallowed', function () {
    Schema::table('follows', function (Blueprint $table) {
        $table->unique(['follower_type', 'follower_id'], 'follows_one_per_follower');
    });

    $user = User::create();
    $this->assertTrue($user->follow(Post::create()));

    $this->expectException(QueryException::class);

    $user->follow(Post::create());
});

test('a value naming the pair index does not disguise another violation', function () {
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
});

test('other database errors are not swallowed', function () {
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
});

test('an already followed pair leaves the callers transaction usable', function () {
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
});

test('a rolled back transaction rolls the follow back', function () {
    $user = User::create();
    $post = Post::create();

    DB::beginTransaction();
    $this->assertTrue($user->follow($post));
    DB::rollBack();

    $this->assertFalse($user->isFollowing($post));
});

test('a model event can cancel the insert', function () {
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
});

/**
 * Make the first $times inserts of a follow fail as MySQL's deadlock victim,
 * or with the driver error given.
 *
 * @param  array{0: string, 1: int, 2: string}  $errorInfo
 */
function deadlockOnCreating(int $times, array $errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction']): stdClass
{
    $attempts = new stdClass;
    $attempts->count = 0;

    Follow::creating(function () use ($attempts, $times, $errorInfo) {
        if (++$attempts->count > $times) {
            return;
        }

        $pdo = new PDOException('SQLSTATE['.$errorInfo[0].']: General error: '.$errorInfo[1].' '.$errorInfo[2]);
        $pdo->errorInfo = $errorInfo;

        throw new QueryException('testing', 'insert into `follows` ...', [], $pdo);
    });

    return $attempts;
}

test('a deadlock outside a transaction is retried', function () {
    $attempts = deadlockOnCreating(1);

    Event::fake([FollowCreated::class]);
    $user = User::create();
    $post = Post::create();

    expect($user->follow($post))->toBeTrue()
        ->and($attempts->count)->toBe(2)
        ->and(Follow::query()->count())->toBe(1);
    Event::assertDispatchedTimes(FollowCreated::class, 1);
});

test('a deadlock that keeps happening is thrown', function () {
    $attempts = deadlockOnCreating(PHP_INT_MAX);
    $user = User::create();
    $post = Post::create();

    expect(fn () => $user->follow($post))->toThrow(QueryException::class, 'Deadlock found')
        ->and($attempts->count)->toBe(5)
        ->and(Follow::query()->count())->toBe(0);
});

test('a snapshot conflict outside a transaction is retried', function () {
    $attempts = deadlockOnCreating(2, ['HY000', 1020, "Record has changed since last read in table 'follows'"]);

    Event::fake([FollowCreated::class]);
    $user = User::create();
    $post = Post::create();

    expect($user->follow($post))->toBeTrue()
        ->and($attempts->count)->toBe(3)
        ->and(Follow::query()->count())->toBe(1);
    Event::assertDispatchedTimes(FollowCreated::class, 1);
});

test('a snapshot conflict inside a transaction is left to the caller', function () {
    $attempts = deadlockOnCreating(1, ['HY000', 1020, "Record has changed since last read in table 'follows'"]);
    $user = User::create();
    $post = Post::create();

    DB::beginTransaction();

    try {
        expect(fn () => $user->follow($post))->toThrow(PDOException::class, 'Record has changed since last read');
    } finally {
        DB::rollBack();
    }

    expect($attempts->count)->toBe(1);
});

test('a deadlock inside a transaction is left to the caller', function () {
    $attempts = deadlockOnCreating(1);
    $user = User::create();
    $post = Post::create();

    DB::beginTransaction();

    try {
        // Laravel 11+ rethrows it as DeadlockException, so the caller's DB::transaction() retries.
        expect(fn () => $user->follow($post))->toThrow(PDOException::class, 'Deadlock found');
    } finally {
        DB::rollBack();
    }

    expect($attempts->count)->toBe(1);
});

function followsSkipOnSqlite(): void
{
    if (DB::connection()->getDriverName() === 'sqlite') {
        test()->markTestSkipped('SQLite lets one connection write at a time.');
    }
}

function followsIsMariaDb(): bool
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
function followsCommitElsewhere(User $user, Post $post): void
{
    config()->set('database.connections.other', config()->get('database.connections.testing'));

    DB::connection('other')->table('follows')->insert([
        'follower_type' => User::class,
        'follower_id' => (string) $user->getKey(),
        'followable_type' => Post::class,
        'followable_id' => (string) $post->getKey(),
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);
}
