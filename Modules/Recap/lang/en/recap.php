<?php

return [

    'errors' => [
        'not_draft' => 'Only draft recaps can be changed.',
        'stock_shortage' => 'Batch :batch_no has only :available carton(s) left; the recap writes off :requested.',
    ],
    'validation' => [
        'no_warehouse_access' => 'You do not have access to this warehouse.',
    ],
    'reasons' => [
        'expired' => 'expired',
        'damaged' => 'damaged',
        'lost' => 'lost',
        'recall' => 'recall',
        'other' => 'other',
    ],

];
