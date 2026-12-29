<?php

declare(strict_types=1);

/**
 * Goods that are bought and sold, with their cost kept in the books. The
 * application works the cost out; bills and invoices are documents of their own.
 * Bill what was received on the goods_received role, which empties it again.
 */
return [
    // Goods arrive, with or without their bill.
    'inventory.received' => ['debit' => ['inventory' => 'cost'], 'credit' => ['goods_received' => 'cost']],

    // Goods go back to the supplier.
    'inventory.returned' => ['debit' => ['goods_received' => 'cost'], 'credit' => ['inventory' => 'cost']],

    // Goods go to a customer, and come back.
    'inventory.delivered' => ['debit' => ['cost_of_goods_sold' => 'cost'], 'credit' => ['inventory' => 'cost']],
    'inventory.taken_back' => ['debit' => ['inventory' => 'cost'], 'credit' => ['cost_of_goods_sold' => 'cost']],

    // A count found more or less than expected. Give both, zero for none.
    'inventory.counted' => [
        'debit' => ['inventory' => 'surplus', 'inventory_differences' => 'shortage'],
        'credit' => ['inventory_differences' => 'surplus', 'inventory' => 'shortage'],
    ],

    // Goods are broken, expired or lost.
    'inventory.written_off' => ['debit' => ['inventory_differences' => 'cost'], 'credit' => ['inventory' => 'cost']],
];
