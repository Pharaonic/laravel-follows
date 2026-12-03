<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Events;

use Illuminate\Database\Eloquent\Model;
use Pharaonic\Laravel\Follows\Models\Follow;

/**
 * Dispatched once for each follow this package inserts through follow(),
 * followBy() or toggleFollow(): right after the insert, or once the outermost
 * transaction commits when there is one. None when it rolls back.
 */
final class FollowCreated
{
    public function __construct(
        public Follow $follow,
        public Model $follower,
        public Model $followable,
    ) {
    }
}
