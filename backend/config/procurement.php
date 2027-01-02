<?php

return [

    // Fixed currency list (decision D4). A request's currency must be one of these.
    'currencies' => ['EUR', 'USD', 'GBP'],

    // DEMO POLICY, not a real business rule. A selected quotation at or above the threshold of its
    // own currency needs two Manager approvals, below it one. The equal figures are not an
    // exchange-rate equivalence: amounts are never converted. Every currency above needs an entry, a
    // string with exactly two decimals. A change affects only requests forwarded after it (the
    // threshold is frozen on the request); with a cached config, run `php artisan config:clear`.
    'approval_thresholds' => [
        'EUR' => '10000.00',
        'USD' => '10000.00',
        'GBP' => '10000.00',
    ],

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
        // Finance's reason for creating a budget or changing its amount.
        'budget_reason' => 2000,
        // Why an order was never placed or was cancelled, or why that is withdrawn or declined (staff-only).
        'order_reason' => 2000,
        // Not in the contract: supplier limits follow the title/justification limits.
        'supplier_name' => 200,
        'contact_details' => 2000,
        'page_size' => 25,
    ],

];
