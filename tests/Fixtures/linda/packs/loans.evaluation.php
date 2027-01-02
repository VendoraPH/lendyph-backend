<?php

/** The loans pack's question set, in the shape of ../evaluation.php, plus `choice`: the expected choice, or null. */
$case = fn (string $question, ?string $choice = 'for_approval', ?string $branch = null, string $language = 'en', array $earlier = [], ?string $period = null): array => [
    'question' => $question,
    'earlier' => $earlier,
    'intent' => 'loan_applications',
    'period' => $period,
    'branch' => $branch,
    'choice' => $choice,
    'language' => $language,
];
$core = fn (string $question, string $intent, ?string $period = null, string $language = 'en'): array => [
    'question' => $question, 'intent' => $intent, 'period' => $period, 'branch' => null, 'language' => $language,
];
$outstanding = ['How much is our total outstanding loan balance?', 'loan_summary'];
$inMain = ['How many active loans are there in Main branch?', 'loan_summary'];
$applications = ['How many loan applications are waiting for approval?', 'loan_applications'];
$rejected = ['How many rejected loans are there?', 'loan_applications'];
$covers = ['How many borrowers does that cover?', 'loan_applications'];

return [
    $case('How many loan applications are waiting for approval?'),
    $case('How many pending loans do we have?'),
    $case('Kindly tabulate the loan applications awaiting approval'),
    $case('loans for approval in Main branch', 'for_approval', 'main'),
    $case('Show the loan applications'),
    $case('How many approved loans are there?', 'approved'),
    $case('How many rejected loans this month?', 'rejected', null, 'en', [], 'this_month'),
    $case('how about drafts?', 'draft', null, 'en', [$applications]),
    $case('in Main branch', 'rejected', 'main', 'en', [$rejected]),
    $case('Ilan ang loans na naghihintay ng approval?', 'for_approval', null, 'tl'),
    $case('Ilang loan applications ang tinanggihan?', 'rejected', null, 'tl'),
    $case('Pila ka loan applications ang naghulat og approval?', 'for_approval', null, 'ceb'),

    // "How many borrowers does that cover?" takes the total before it, and its branch; no choice asks which loans.
    $case('How many borrowers does that cover?', 'borrowers', null, 'en', [$outstanding]),
    $case('How many members does that cover?', 'borrowers', 'main', 'en', [$inMain]),
    $case('How many borrowers does that cover?', 'for_approval', null, 'en', [$outstanding, $applications]),
    $case('how about Main branch?', 'borrowers', 'main', 'en', [$outstanding, $covers]),
    $case('How many borrowers does that cover?', null),
    $case('How many borrowers does that cover?', null, null, 'en', [$inMain, $outstanding]),
    $case('Ilang borrowers ang sakop niyan?', 'borrowers', null, 'tl', [$outstanding]),
    $case('Pila ka borrowers ang sakop ana?', 'borrowers', null, 'ceb', [$outstanding]),

    // Near misses: the loans already out stay with their own topics.
    $core('How many active loans do we have?', 'loan_summary'),
    $core('How much did we release this month?', 'disbursement_summary', 'this_month'),
];
