<?php

declare(strict_types=1);

return [
    'unsaved' => 'النموذج :side [:class] غير محفوظ: احفظه قبل أن يُتابِع أو يُتابَع.',
    'no_key' => 'النموذج :side [:class] ليس له مفتاح أساسي صالح.',
    'key_too_long' => 'طول مفتاح النموذج :side [:class] هو :length حرفًا؛ وجدول المتابعات يخزن مفاتيح لا يزيد طولها على :max حرفًا.',
    'type_too_long' => 'طول نوع الربط المتعدد للنموذج :side [:class] هو :length حرفًا؛ وجدول المتابعات يخزن أنواعًا لا يزيد طولها على :max حرفًا. سجّل اسمًا مستعارًا أقصر باستخدام Relation::morphMap().',
    'table_exists' => 'الجدول [:table] موجود بالفعل، لذلك لا تستطيع الحزمة pharaonic/laravel-follows إنشاءه. اضبط pharaonic.follows.table على اسم آخر، أو انقل الجدول الموجود.',
    'sides' => [
        'follower' => 'المُتابِع',
        'followable' => 'المُتابَع',
    ],
];
