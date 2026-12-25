<?php

return [

    'movement_types' => [
        'opening_balance' => 'رصيد افتتاحي',
        'goods_receipt' => 'استلام بضاعة',
        'purchase_receipt' => 'استلام أمر شراء',
        'transfer_in' => 'تحويل وارد',
        'transfer_out' => 'تحويل صادر',
        'sale' => 'بيع',
        'sale_cancel' => 'إلغاء بيع (أُعيد المخزون)',
        'sale_return' => 'مرتجع عميل (أُعيد للمخزون)',
        'sale_return_cancel' => 'حذف مرتجع عميل (سُحب المخزون)',
        'return_to_supplier' => 'مرتجع إلى المورّد',
        'write_off' => 'إعدام',
        'production_consumption' => 'مستهلك في الإنتاج',
        'production_output' => 'ناتج الإنتاج',
        'production_by_product' => 'ناتج ثانوي',
        'adjustment' => 'تسوية',
        'unit_change' => 'تغيير وحدات التعبئة (إعادة عدّ المخزون)',
    ],
    'stock_request_statuses' => [
        'requested' => 'قيد الطلب',
        'fulfilled' => 'منفَّذ',
        'rejected' => 'مرفوض',
        'cancelled' => 'ملغى',
    ],
    'errors' => [
        'unit_not_packaging_unit' => 'هذه الوحدة ليست من وحدات تعبئة :product.',
        'qty_not_whole_cartons' => ':qty من هذه الوحدة تساوي :base_units وحدة أساسية، وهذا ليس عدداً صحيحاً من الكراتين (:carton_qty في الكرتونة).',
        'units_locked_by_open_documents' => 'لا يمكن تغيير حجم الكرتونة بينما لهذا المنتج مخزون محجوز أو أمر شراء لم يُستلم بعد. أنهِ تلك المستندات أو ألغها أولاً.',
        'insufficient_stock' => 'المخزون غير كافٍ لتلبية جميع البنود.',
        'gift_batch_conflict' => 'رقم التشغيلة :batch_no موجود بالفعل لهذا المنتج وهذا المخزن كنوع مختلف من المخزون (هدية مجانية مقابل مدفوع). استخدم رقم تشغيلة مختلفاً.',
        'batch_cost_mismatch' => 'التشغيلة :batch_no موجودة بالفعل في هذا المخزن بتكلفة :recorded للكرتونة، بينما هذا الاستلام بتكلفة :received. للتشغيلة تكلفة واحدة: استلمها بتكلفة :recorded أو استخدم رقم تشغيلة مختلفاً.',
        'stock_request_not_open' => 'هذا الطلب :status بالفعل.',
        'stock_request_no_handler' => 'لا يوجد ما يعالج طلباً موجّهاً إلى :source.',
        'cannot_decide_request' => 'لا يمكنك البت في هذا الطلب.',
    ],
    'validation' => [
        'product_unavailable' => 'هذا المنتج غير نشط أو غير موجود، لذلك لا يمكن استخدامه.',
        'goods_expired' => 'انتهت صلاحية هذه البضاعة (أو تنتهي اليوم) فلا يمكن استلامها: يجب أن يكون تاريخ الانتهاء بعد اليوم.',
        'made_after_today_or_expiry' => 'لا يمكن أن يكون تاريخ الإنتاج في المستقبل أو بعد تاريخ الانتهاء.',
        'damaged_exceeds_received' => 'عدد الكراتين المسجّلة تالفة أو معدومة أكبر من الكراتين المستلَمة.',
        'category_under_itself' => 'لا يمكن أن تكون الفئة تابعة لنفسها.',
        'class_has_subclasses' => 'لهذه الفئة فئات فرعية خاصة بها، لذلك لا يمكن أن تصبح فئة فرعية.',
        'largest_unit_contains_nothing' => 'أول وحدة (الأكبر) ليس فوقها وحدة أخرى — اترك حقل contains فارغاً.',
        'unit_contains_required' => 'حدّد كم وحدة من هذا النوع تحتويها الوحدة التي فوقها.',
        'min_price_above_price' => 'لا يمكن أن يكون الحد الأدنى لسعر البيع أعلى من سعر البيع.',
        'selling_below_cost' => 'سعر البيع هذا أقل من تكلفة المنتج، فكل عملية بيع ستكون بخسارة. أرسل confirm_below_cost لحفظه رغم ذلك.',
        'request_for_own_warehouse' => 'يمكنك طلب مخزون لمخزن تعمل فيه فقط.',
        'warehouse_not_assigned' => 'هذا المخزن غير مُسنَد إليك.',
        'cannot_receive_into_warehouse' => 'لا يمكنك استلام مخزون في هذا المخزن.',
    ],
    'import' => [
        'no_category' => 'لا توجد فئة منتجات باسم أو رمز ":name".',
        'no_supplier' => 'لا يوجد مورّد باسم ":name".',
        'no_user_with_email' => 'لا يوجد مستخدم بالبريد الإلكتروني :email.',
    ],
    'notifications' => [
        'low_stock' => [
            'title' => 'المخزون أقل من الحد الأدنى',
            'body' => 'تبقّى من :product :on_hand كرتونة، وهو أقل من حده الأدنى :minimum.:lead_time',
            'lead_time' => ' تستغرق إعادة التخزين نحو :days يوم.',
        ],
        'expiry' => [
            'title' => 'تشغيلة تقترب من انتهاء الصلاحية',
            'body' => 'تنتهي صلاحية التشغيلة :batch_no من :product في :warehouse بتاريخ :date.',
        ],
        'stock_requested' => [
            'title' => 'طلب مخزون من مخزنك',
            'body' => 'طلب :warehouse :qty كرتونة من :product (:number).',
        ],
        'stock_request_granted' => [
            'title' => 'تمت الموافقة على طلب المخزون',
            'body' => 'تمت الموافقة على طلبك :number.',
        ],
        'stock_request_rejected' => [
            'title' => 'تم رفض طلب المخزون',
            'body' => 'تم رفض طلبك :number: :reason',
        ],
    ],

];
