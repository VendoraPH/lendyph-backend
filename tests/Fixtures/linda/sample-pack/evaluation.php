<?php

/** The sample pack's question set, in the shape of ../evaluation.php. */
$case = fn (string $question, string|array|null $period, ?string $branch = null, string $language = 'en', array $earlier = []): array => [
    'question' => $question,
    'earlier' => $earlier,
    'intent' => 'savings_maturities',
    'period' => $period,
    'branch' => $branch,
    'language' => $language,
];
$visits = ['field visits last month', 'savings_maturities'];

return [
    $case('How many field visits are planned today?', 'today'),
    $case('Show the field visits', 'this_month'),
    $case('Field visits last week', 'last_week'),
    $case('Kindly forecast field visits this month', 'this_month'),
    $case('field visits in Main branch last month', 'last_month', 'main'),
    $case('Ilan ang bisita sa field noong isang buwan?', 'last_month', null, 'tl'),
    $case('Ilan ang bisita sa field ngayong linggo?', 'this_week', null, 'tl'),
    $case('Pila ang duaw sa field niaging semana?', 'last_week', null, 'ceb'),
    $case('Pila ang duaw sa field karong bulana?', 'this_month', null, 'ceb'),
    $case('how about today?', 'today', null, 'en', [$visits]),
    // A near miss: a topic the pack doesn't answer.
    ['question' => 'How much have we collected this month?', 'intent' => 'collection_summary', 'period' => 'this_month', 'branch' => null, 'language' => 'en'],
];
