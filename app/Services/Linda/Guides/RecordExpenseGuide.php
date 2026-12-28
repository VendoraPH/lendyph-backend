<?php

namespace App\Services\Linda\Guides;

final class RecordExpenseGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Expenses & Payables', 'parents' => ['Accounting'], 'route' => '/accounting/expenses', 'needsAnyOf' => ['expenses:view'], 'needsAllOf' => ['accounting:view']];

    protected const ACTIONS = [...self::ADDING, 'post', 'ilista', 'maglista', 'paglista'];

    protected const THINGS = ['expense', 'gasto', 'gastusin', 'galastuhan'];

    protected const STEPS = [
        'Click New Expense. Only staff who can add expenses can do this.',
        'Fill in the Date, the Amount and Paid to.',
        'Choose the Expense category.',
        'If it is paid already, keep Paid now? on and choose Paid from. If not, turn Paid now? off.',
        'Click Record expense.',
    ];
}
