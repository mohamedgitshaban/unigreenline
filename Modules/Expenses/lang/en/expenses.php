<?php

return [

    'errors' => [
        'not_draft' => 'Only draft expenses can be changed.',
        'no_receipt' => 'This expense has no receipt.',
    ],
    'validation' => [
        'receipt_not_uploaded' => 'The :attribute must be a receipt uploaded via POST /expenses/receipts.',
        'receipt_already_attached' => 'The :attribute is already attached to another expense.',
    ],
    'import' => [
        'no_payment_method' => 'There is no payment method named ":name": use one from GET /collections/payment-methods.',
        'no_category' => 'No expense category named ":name".',
        'no_account_6200' => 'The chart of accounts has no account 6200 for a new expense category.',
    ],

];
