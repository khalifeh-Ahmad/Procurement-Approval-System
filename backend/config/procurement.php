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
        'recommendation_reason' => 2000,
        // Approval comment and rejection reason (the decision's audit note).
        'decision_note' => 2000,
        // Procurement's internal reason for assigning or changing the Manager (staff-only).
        'assignment_reason' => 2000,
        // Not in the contract: supplier limits follow the title/justification limits.
        'supplier_name' => 200,
        'contact_details' => 2000,
        'page_size' => 25,
    ],

];
