<?php

return [

    // Fixed currency list (decision D4). A request's currency must be one of these.
    'currencies' => ['EUR', 'USD', 'GBP'],

    // Field limits proposed in the API contract (§8, item 9).
    'limits' => [
        'title' => 200,
        'justification' => 2000,
        'item_description' => 500,
        'items' => 50,
        'page_size' => 25,
    ],

];
