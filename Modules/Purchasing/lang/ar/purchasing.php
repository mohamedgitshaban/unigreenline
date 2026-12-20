<?php

return [

    'errors' => [
        'incomplete_receipt' => 'يجب أن يكون لكل بند في أمر الشراء إدخال استلام واحد مطابق بالضبط.',
        'already_received' => 'تم استلام أمر الشراء هذا بالفعل.',
        'pending_pricing' => 'أمر الشراء هذا بانتظار التسعير — يجب أن يحدد مسؤول تكاليف البنود أولاً.',
        'cancelled_not_priceable' => 'لا يمكن تسعير أمر شراء ملغى.',
        'nothing_owed_to_supplier' => 'لا يوجد مستحق للمورّد :supplier.',
        'payment_exceeds_owed' => 'الدفعة البالغة :amount أكبر من المبلغ المستحق :owed للمورّد :supplier.',
        'no_contract' => 'لا يوجد عقد لهذا المورّد.',
        'no_supplier_invoice_file' => 'لا يوجد ملف فاتورة مورّد لأمر الشراء هذا.',
        'batch_in_warehouse' => 'توجد تشغيلة باسم ":batch" بالفعل في ذلك المخزن.',
    ],
    'validation' => [
        'line_not_on_order' => 'هذا البند لا يخص أمر الشراء هذا.',
        'one_cost_field' => 'أرسل واحداً فقط من cost_per_carton أو cost_per_unit لكل بند.',
        'ordered_in_cartons' => 'تم طلب هذا البند بالكراتين — أرسل cost_per_carton.',
        'every_line_priced' => 'يجب تسعير كل بنود أمر الشراء.',
        'supplier_required' => 'حدّد المورّد الذي سيُطلب منه. لا يوجد مورّد محدد لهذا المنتج.',
        'order_other_supplier' => 'أمر الشراء هذا يخص مورّداً آخر.',
        'order_not_received' => 'لا يمكن سداد إلا أمر شراء تم استلامه — لا يوجد مستحق عليه قبل ذلك.',
        'costs_admin_only' => 'يمكن للمسؤول فقط تحديد التكاليف. اتركها فارغة — سيبقى الطلب بانتظار التسعير.',
        'batch_no_required' => 'أدخل رقم تشغيلة لهذا البند: لم يُحدَّد أي رقم عند طلبه.',
    ],
    'import' => [
        'no_supplier' => 'لا يوجد مورّد باسم ":name".',
        'no_product_with_code' => 'لا يوجد منتج بالرمز ":code". استورد المنتجات أولاً.',
        'no_warehouse' => 'لا يوجد مخزن باسم ":name".',
    ],

];
