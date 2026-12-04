<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Follows\Events\FollowCreated;
use Pharaonic\Laravel\Follows\Events\FollowRemoved;
use Pharaonic\Laravel\Follows\Models\Follow;
use Pharaonic\Laravel\Follows\Support\Transactions;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;

// An application's tests that use RefreshDatabase run inside a transaction
// that never commits; the events still dispatch as if it were not there.

test('the test runs inside the refresh database transaction', function () {
    expect(DB::transactionLevel())->toBe(1);
});

test('events dispatch without a transaction of the test', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $post = Post::create();
    $other = Post::create();

    expect($user->follow($post))->toBeTrue()
        ->and($user->toggleFollow($post))->toBeFalse()
        ->and($user->toggleFollow($other))->toBeTrue()
        ->and($user->unfollow($other))->toBeTrue();

    Event::assertDispatchedTimes(FollowCreated::class, 2);
    Event::assertDispatchedTimes(FollowRemoved::class, 2);
});

test('an unfollow before any transaction event dispatches', function () {
    $user = User::create();
    $post = Post::create();
    Follow::withoutFollowEvents(function () use ($user, $post) {
        $user->follow($post);
    });

    // A fresh tracker has seen no transaction event yet: the unfollow's
    // delete opens none, so the test's level must be recognized by itself.
    app()->forgetInstance(Transactions::class);
    Event::fake([FollowCreated::class, FollowRemoved::class]);

    expect($user->unfollow($post))->toBeTrue();

    Event::assertDispatchedTimes(FollowRemoved::class, 1);
});

test('events wait for the outermost commit of the test', function () {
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

        expect($levels)->toBe([]);
    });

    expect($levels)->toBe([1]);
});

test('a rolled back transaction of the test dispatches nothing', function () {
    Event::fake([FollowCreated::class, FollowRemoved::class]);
    $user = User::create();
    $post = Post::create();

    expect(fn () => DB::transaction(function () use ($user, $post) {
        $user->follow($post);

        throw new RuntimeException('roll back');
    }))->toThrow(RuntimeException::class, 'roll back');

    DB::beginTransaction();
    DB::transaction(function () use ($user, $post) {
        $user->follow($post);
    });
    DB::rollBack();

    expect(Follow::query()->count())->toBe(0);
    Event::assertNotDispatched(FollowCreated::class);
});
