<?php

return [

    'lifecycle' => [
        'purchase_ordered' => 'Purchase order raised with :supplier',
        'purchase_received' => 'Received into :warehouse',
        'transferred' => 'Transferred :from → :to',
        'production_consumed' => 'Used as a component in manufacturing',
        'production_output' => 'Manufactured',
        'sold' => 'Sold to :customer',
        'return_from' => ':type from :name',
        'return_to' => ':type to :name',
        'written_off' => 'Written off (:reason)',
    ],
    'return_types' => [
        'Sales Return' => 'Sales Return',
        'Purchase Return' => 'Purchase Return',
    ],

];
