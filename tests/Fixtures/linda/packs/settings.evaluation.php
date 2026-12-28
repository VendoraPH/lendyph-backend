<?php

/** The settings pack's question set, in the shape of ../evaluation.php. */
$case = fn (string $question, string|array|null $period = null, ?string $branch = null, string $language = 'en', array $earlier = []): array => [
    'question' => $question,
    'earlier' => $earlier,
    'intent' => 'loan_setting_changes',
    'period' => $period,
    'branch' => $branch,
    'language' => $language,
];
$changes = ['recent changes to loan products', 'loan_setting_changes'];

return [
    $case('Show recent changes to loan interest settings'),
    $case('Who changed the interest rate this month?', 'this_month'),
    $case('What changed in the loan products last month?', 'last_month'),
    $case('List the changes to our fees and penalties this year', 'this_year'),
    $case('Were there any changes to loan products, fees and penalties from November 1 to 5?', ['from' => '2026-11-01', 'to' => '2026-11-05']),
    $case('recent changes to loan fees in Main branch', null, 'main'),
    // The model path: a word the matcher doesn't know.
    $case('Kindly narrate recent changes to penalties yesterday', 'yesterday'),
    $case('Sino ang nagbago ng interest rate?', null, null, 'tl'),
    $case('Ano ang mga binago sa loan products noong isang buwan?', 'last_month', null, 'tl'),
    $case('May pagbabago ba sa mga fees ngayong buwan?', 'this_month', null, 'tl'),
    $case('Sino ang nagpalit ng interest rate?', null, null, 'tl'),
    $case('Unsa ang giusab sa loan products niaging semana?', 'last_week', null, 'ceb'),
    $case('Naa bay kausaban sa interest rate karong bulana?', 'this_month', null, 'ceb'),
    $case('Kinsa ang nag-usab sa interest rate?', null, null, 'ceb'),
    $case('Kinsay nagbag-o sa interest rate?', null, null, 'ceb'),
    $case('Ipakita ang bag-ong kausaban sa loan interest settings', null, null, 'ceb'),
    $case('What are the latest changes to loan fees?'),
    $case('Who updated the interest rate?'),
    $case('Show changes made to loan products'),
    $case('loan product change history'),
    $case('how about last week?', 'last_week', null, 'en', [$changes]),
    // Near misses: topics of other modules that name interest, fees or a rate.
    ['question' => 'How much interest income did we earn this month?', 'intent' => 'income_summary', 'period' => 'this_month', 'branch' => null, 'language' => 'en'],
    ['question' => 'What is our collection rate this month?', 'intent' => 'collection_efficiency', 'period' => 'this_month', 'branch' => null, 'language' => 'en'],
    ['question' => 'How do I change the interest rate of a loan product?', 'intent' => 'how_to', 'period' => null, 'branch' => null, 'language' => 'en'],
];
