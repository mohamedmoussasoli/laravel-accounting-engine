<?php

declare(strict_types=1);

/**
 * From raw materials to goods that are sold. The application works out what an
 * order costs. Wages, power and depreciation of the factory are debited to
 * manufacturing_overhead when they are accrued, and orders take their part from
 * there: what stays is what no order absorbed.
 */
return [
    // Materials arrive, with or without their bill. Give both amounts, zero for none.
    'factory.materials_received' => [
        'debit' => ['raw_materials' => 'materials', 'supplies' => 'supplies'],
        'credit' => ['goods_received' => ['materials', 'supplies']],
    ],

    // Materials go to an order, and what is left over comes back.
    'factory.materials_issued' => [
        'debit' => ['work_in_progress' => ['materials', 'supplies']],
        'credit' => ['raw_materials' => 'materials', 'supplies' => 'supplies'],
    ],
    'factory.materials_returned' => [
        'debit' => ['raw_materials' => 'materials', 'supplies' => 'supplies'],
        'credit' => ['work_in_progress' => ['materials', 'supplies']],
    ],

    // An order takes its part of wages and other costs of the factory.
    'factory.costs_absorbed' => [
        'debit' => ['work_in_progress' => ['labour', 'overhead']],
        'credit' => ['manufacturing_overhead' => ['labour', 'overhead']],
    ],

    // Goods are ready.
    'factory.completed' => ['debit' => ['finished_goods' => 'cost'], 'credit' => ['work_in_progress' => 'cost']],

    // Goods are spoiled beyond what is normal.
    'factory.scrapped' => ['debit' => ['production_variances' => 'cost'], 'credit' => ['work_in_progress' => 'cost']],

    // An order is closed and what it cost differs from the standard. Give both, zero for none.
    'factory.order_closed' => [
        'debit' => ['production_variances' => 'unfavourable', 'work_in_progress' => 'favourable'],
        'credit' => ['work_in_progress' => 'unfavourable', 'production_variances' => 'favourable'],
    ],

    // Goods go to a customer, and come back.
    'factory.delivered' => ['debit' => ['cost_of_goods_sold' => 'cost'], 'credit' => ['finished_goods' => 'cost']],
    'factory.taken_back' => ['debit' => ['finished_goods' => 'cost'], 'credit' => ['cost_of_goods_sold' => 'cost']],
];
