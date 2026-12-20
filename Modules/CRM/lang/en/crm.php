<?php

return [

    'validation' => [
        'visits_own_team_only' => 'You can only log visits under your own name or a member of your team.',
        'calls_own_team_only' => 'You can only log calls under your own name or a member of your team.',
        'customers_own_team_only' => 'You can only create customers under your own name or a member of your team.',
        'choose_self_or_team' => 'Choose yourself or a member of your team.',
        'assign_self_or_team' => 'You can only assign customers to yourself or a member of your team.',
        'pay_terms' => 'Pay terms must be Cash or Credit.',
    ],
    'import' => [
        'no_user' => 'No user with email or name :value.',
        'customers_own_team_only' => 'You can only import customers under your own name or a member of your team.',
    ],
    'errors' => [
        'duplicate_customer_owned' => 'A customer like this already exists and belongs to :owner.',
        'duplicate_customer' => 'A customer like this already exists.',
    ],

];
