<?php

return [

    'lifecycle' => [
        'purchase_ordered' => 'تم إصدار أمر شراء لدى :supplier',
        'purchase_received' => 'تم الاستلام في :warehouse',
        'transferred' => 'تم النقل من :from إلى :to',
        'production_consumed' => 'استُخدم كمكوّن في التصنيع',
        'production_output' => 'تم تصنيعه',
        'sold' => 'بيع إلى :customer',
        'return_from' => ':type من :name',
        'return_to' => ':type إلى :name',
        'written_off' => 'تم إعدامه (:reason)',
    ],
    'return_types' => [
        'Sales Return' => 'مرتجع مبيعات',
        'Purchase Return' => 'مرتجع مشتريات',
    ],

];
