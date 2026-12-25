<?php

return [

    'movement_types' => [
        'opening_balance' => 'Opening balance',
        'goods_receipt' => 'Goods receipt',
        'purchase_receipt' => 'Purchase order receipt',
        'transfer_in' => 'Transfer in',
        'transfer_out' => 'Transfer out',
        'sale' => 'Sale',
        'sale_cancel' => 'Sale cancelled (stock put back)',
        'sale_return' => 'Customer return (restocked)',
        'sale_return_cancel' => 'Customer return deleted (stock taken back)',
        'return_to_supplier' => 'Return to supplier',
        'write_off' => 'Write-off',
        'production_consumption' => 'Used in production',
        'production_output' => 'Produced',
        'production_by_product' => 'By-product',
        'adjustment' => 'Adjustment',
        'unit_change' => 'Packaging units changed (stock counted again)',
    ],
    'stock_request_statuses' => [
        'requested' => 'requested',
        'fulfilled' => 'fulfilled',
        'rejected' => 'rejected',
        'cancelled' => 'cancelled',
    ],
    'errors' => [
        'unit_not_packaging_unit' => 'That unit is not one of :product\'s packaging units.',
        'qty_not_whole_cartons' => ':qty of that unit is :base_units base units, which is not a whole number of cartons (:carton_qty per carton).',
        'units_locked_by_open_documents' => 'The carton size cannot change while this product has reserved stock or a purchase order that has not been received yet. Finish or cancel those first.',
        'insufficient_stock' => 'Insufficient stock to satisfy every line.',
        'gift_batch_conflict' => 'Batch number :batch_no already exists for this product and warehouse as a different kind of stock (free gift vs. paid). Use a different batch number.',
        'batch_cost_mismatch' => 'Batch :batch_no is already in this warehouse at :recorded a carton, but this receipt is at :received. A batch keeps one cost: receive it at :recorded, or use a different batch number.',
        'stock_request_not_open' => 'This request is already :status.',
        'stock_request_no_handler' => 'Nothing is set up to handle a request to :source.',
        'cannot_decide_request' => 'You cannot decide this request.',
    ],
    'validation' => [
        'product_unavailable' => 'This product is inactive or does not exist, so it cannot be used.',
        'goods_expired' => 'These goods have already expired (or expire today), so they cannot be received: the expiry date has to be after today.',
        'made_after_today_or_expiry' => 'The production date cannot be in the future or after the expiry date.',
        'damaged_exceeds_received' => 'More cartons are marked damaged or destroyed than were received.',
        'category_under_itself' => 'A category cannot sit under itself.',
        'class_has_subclasses' => 'This class has sub-classes of its own, so it cannot become a sub-class.',
        'largest_unit_contains_nothing' => 'The first (largest) unit has no unit above it — leave contains empty.',
        'unit_contains_required' => 'Say how many of this unit the unit above it holds.',
        'min_price_above_price' => 'The minimum selling price cannot be higher than the selling price.',
        'selling_below_cost' => 'This selling price is lower than the cost of the product, so every sale would lose money. Send confirm_below_cost to save it anyway.',
        'request_for_own_warehouse' => 'You can only ask for stock for a warehouse you work in.',
        'warehouse_not_assigned' => 'This warehouse is not assigned to you.',
        'cannot_receive_into_warehouse' => 'You cannot receive stock into this warehouse.',
    ],
    'import' => [
        'no_category' => 'No product category named or coded ":name".',
        'no_supplier' => 'No supplier named ":name".',
        'no_user_with_email' => 'No user with email :email.',
    ],
    'notifications' => [
        'low_stock' => [
            'title' => 'Stock below minimum',
            'body' => ':product has :on_hand carton(s) left, below its minimum of :minimum.:lead_time',
            'lead_time' => ' Restocking takes about :days day(s).',
        ],
        'expiry' => [
            'title' => 'Batch nearing expiry',
            'body' => 'Batch :batch_no of :product in :warehouse expires :date.',
        ],
        'stock_requested' => [
            'title' => 'Stock requested from your warehouse',
            'body' => ':warehouse asked for :qty carton(s) of :product (:number).',
        ],
        'stock_request_granted' => [
            'title' => 'Stock request granted',
            'body' => 'Your request :number was granted.',
        ],
        'stock_request_rejected' => [
            'title' => 'Stock request rejected',
            'body' => 'Your request :number was rejected: :reason',
        ],
    ],

];
