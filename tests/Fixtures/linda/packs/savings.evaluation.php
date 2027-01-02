<?php

/** The savings pack's question set, in the shape of ../evaluation.php. */
$case = fn (string $question, string|array|null $period, ?string $branch = null, string $language = 'en', array $earlier = [], string $intent = 'savings_maturities'): array => [
    'question' => $question,
    'earlier' => $earlier,
    'intent' => $intent,
    'period' => $period,
    'branch' => $branch,
    'language' => $language,
];
$maturing = ['Which time deposits are maturing next month?', 'savings_maturities'];

return [
    $case('Which Time Deposits are maturing next month?', 'next_month'),
    $case('How many time deposits mature this week?', 'this_week'),
    $case('Time deposits maturing in the next 30 days', ['from' => 'today', 'to' => '+30 days']),
    $case('Show the time deposit maturities in Main branch next quarter', 'next_quarter', 'main'),
    $case('Which time deposits matured last month?', 'last_month'),
    $case('Show the maturing time deposits next week', 'next_week'),
    $case('Magkano ang magma-mature na time deposits bukas?', 'tomorrow', null, 'tl'),
    // Words the matcher doesn't know: the model path.
    $case('Kindly forecast which time deposits will mature tomorrow', 'tomorrow'),
    $case('Aling time deposits ang magma-mature sa susunod na buwan?', 'next_month', null, 'tl'),
    $case('Ilang time deposit ang magmature ngayong buwan?', 'this_month', null, 'tl'),
    $case('Magkano ang time deposits na nag-mature noong nakaraang buwan?', 'last_month', null, 'tl'),
    $case('Unsang time deposits ang mo-mature sunod bulan?', 'next_month', null, 'ceb'),
    $case('Pila ka time deposit ang mag-mature karong semanaha sa Main?', 'this_week', 'main', 'ceb'),
    $case('how about next quarter?', 'next_quarter', null, 'en', [$maturing]),
    // Missing data: no period is this month, and a past month with no year is asked back.
    $case('Which time deposits are maturing?', 'this_month'),
    $case('Which time deposits matured last October?', 'unclear'),
    $case('Which time deposits are maturing in December 2030?', 'refused'),
    // Near misses: the balances, the money taken out and another module's due dates.
    $case('How many time deposits do we have?', null, intent: 'savings_summary'),
    $case('How much was withdrawn last month?', 'last_month', intent: 'savings_summary'),
    $case('How much have we collected this month?', 'this_month', intent: 'collection_summary'),
];
