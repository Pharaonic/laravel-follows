<?php

declare(strict_types=1);

return [
    'unsaved' => 'The :side [:class] is not saved: save it before it follows or is followed.',
    'no_key' => 'The :side [:class] has no usable primary key.',
    'key_too_long' => 'The key of the :side [:class] is :length characters long; the follows table stores keys of up to :max characters.',
    'type_too_long' => 'The morph type of the :side [:class] is :length characters long; the follows table stores types of up to :max characters. Register a shorter alias with Relation::morphMap().',
    'table_exists' => 'The [:table] table already exists, so pharaonic/laravel-follows cannot create it. Set pharaonic.follows.table to another name, or move the existing table out of the way.',
    'sides' => [
        'follower' => 'follower',
        'followable' => 'followable',
    ],
];
