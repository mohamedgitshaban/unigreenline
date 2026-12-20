<?php

return [

    'errors' => [
        'not_draft' => 'لا يمكن تعديل إلا المصروفات المسوّدة.',
        'no_receipt' => 'لا يوجد إيصال لهذا المصروف.',
    ],
    'validation' => [
        'receipt_not_uploaded' => 'يجب أن يكون :attribute إيصالاً مرفوعاً عبر POST /expenses/receipts.',
        'receipt_already_attached' => ':attribute مرفق بالفعل بمصروف آخر.',
    ],
    'import' => [
        'no_payment_method' => 'لا توجد طريقة دفع باسم ":name": استخدم إحدى الطرق من GET /collections/payment-methods.',
        'no_category' => 'لا توجد فئة مصروفات باسم ":name".',
        'no_account_6200' => 'دليل الحسابات لا يحتوي على الحساب 6200 لفئة المصروفات الجديدة.',
    ],

];
