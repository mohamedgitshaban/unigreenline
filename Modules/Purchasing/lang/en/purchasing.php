<?php

return [

    'errors' => [
        'incomplete_receipt' => 'Every purchase order line must have exactly one matching receipt entry.',
        'already_received' => 'This purchase order has already been received.',
        'pending_pricing' => 'This purchase order is pending pricing — an administrator must set the line costs first.',
        'cancelled_not_priceable' => 'A cancelled purchase order cannot be priced.',
        'nothing_owed_to_supplier' => 'Nothing is owed to :supplier.',
        'payment_exceeds_owed' => 'The payment of :amount is more than the :owed owed to :supplier.',
        'no_contract' => 'This supplier has no contract.',
        'no_supplier_invoice_file' => 'This purchase order has no supplier invoice file.',
        'batch_in_warehouse' => 'A batch called ":batch" is already in that warehouse.',
    ],
    'validation' => [
        'line_not_on_order' => 'That line does not belong to this purchase order.',
        'one_cost_field' => 'Send exactly one of cost_per_carton or cost_per_unit for each line.',
        'ordered_in_cartons' => 'This line was ordered in cartons — send cost_per_carton.',
        'every_line_priced' => 'Every line of the purchase order must be priced.',
        'supplier_required' => 'Say which supplier to order from. This product has none set.',
        'order_other_supplier' => 'That purchase order belongs to a different supplier.',
        'order_not_received' => 'Only a received purchase order can be paid — nothing is owed for it until then.',
        'costs_admin_only' => 'Only an administrator can set costs. Leave it out — the order will wait in pending pricing.',
        'batch_no_required' => 'Give this line a batch number: none was set when it was ordered.',
        'goods_expired' => 'These goods have already expired (or expire today), so they cannot be received: the expiry date has to be after today.',
        'made_after_today_or_expiry' => 'The production date cannot be in the future or after the expiry date.',
        'invoice_amount_mismatch' => 'The supplier\'s invoice is for :amount but this purchase order totals :total. Check the invoice amount.',
        'invoice_amount_outside_tolerance' => 'The supplier\'s invoice is for :amount but this purchase order totals :total, which is more than the :pct% difference the company allows.',
        'invoice_already_booked' => 'Invoice :invoice from :supplier has already been booked on another purchase order.',
    ],
    'import' => [
        'no_supplier' => 'No supplier named ":name".',
        'no_product_with_code' => 'No product with code ":code". Import the products first.',
        'no_warehouse' => 'No warehouse named ":name".',
    ],

];
