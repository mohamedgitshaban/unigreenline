<?php

return [

    'errors' => [
        'not_draft' => 'لا يمكن تعديل إلا سجلات الإعدام المسوّدة.',
        'stock_shortage' => 'التشغيلة :batch_no لم يتبقَّ منها سوى :available كرتونة، بينما يُعدم السجل :requested.',
    ],
    'validation' => [
        'no_warehouse_access' => 'ليس لديك صلاحية الوصول إلى هذا المخزن.',
    ],
    'reasons' => [
        'expired' => 'منتهي الصلاحية',
        'damaged' => 'تالف',
        'lost' => 'مفقود',
        'recall' => 'سحب من السوق',
        'other' => 'أخرى',
    ],

];
