<?php

declare(strict_types=1);

/**
 * What a payroll means for the books. The application works out the salaries,
 * the tax and the insurance.
 */
return [
    // Gross salaries by where people work, and what is kept back from them.
    // Together, net, tax and employee_insurance are the gross salaries.
    'payroll.accrued' => [
        'debit' => [
            'salaries_expense' => 'administration',
            'manufacturing_overhead' => 'production',
            'social_insurance_expense' => 'employer_insurance',
        ],
        'credit' => [
            'salaries_payable' => 'net',
            'payroll_tax_payable' => 'tax',
            'social_insurance_payable' => ['employee_insurance', 'employer_insurance'],
        ],
    ],

    // The salaries are paid.
    'payroll.paid' => ['debit' => ['salaries_payable' => 'net'], 'credit' => ['main_bank' => 'net']],

    // The tax office and the insurance get theirs. Give both, zero for none.
    'payroll.remitted' => [
        'debit' => ['payroll_tax_payable' => 'tax', 'social_insurance_payable' => 'insurance'],
        'credit' => ['main_bank' => ['tax', 'insurance']],
    ],
];
