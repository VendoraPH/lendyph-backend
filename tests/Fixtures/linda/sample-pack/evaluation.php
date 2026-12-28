<?php

/** The sample pack's question set, in the shape of ../evaluation.php, plus `choice`: the expected choice, or null. */
$case = fn (string $question, string|array|null $period, ?string $branch = null, ?string $choice = null, string $language = 'en', array $earlier = []): array => [
    'question' => $question,
    'earlier' => $earlier,
    'intent' => 'savings_maturities',
    'period' => $period,
    'branch' => $branch,
    'choice' => $choice,
    'language' => $language,
];
$visits = ['field visits by method next month', 'savings_maturities'];

return [
    $case('How many field visits are planned next month?', 'next_month'),
    $case('Show the field visits', 'this_month'),
    $case('Field visits by date this week', 'this_week', null, 'date'),
    $case('Kindly forecast field visits by method tomorrow', 'tomorrow', null, 'method'),
    $case('field visits in Main branch in the next 30 days', ['from' => 'today', 'to' => '+30 days'], 'main'),
    $case('Ilan ang bisita sa field sa susunod na buwan?', 'next_month', null, null, 'tl'),
    $case('Ilan ang bisita sa field bukas kada petsa?', 'tomorrow', null, 'date', 'tl'),
    $case('Pila ang duaw sa field sunod semana?', 'next_week', null, null, 'ceb'),
    $case('Pila ang duaw sa field matag paagi karong bulana?', 'this_month', null, 'method', 'ceb'),
    $case('by date', 'next_month', null, 'date', 'en', [$visits]),
    $case('how about next quarter?', 'next_quarter', null, 'method', 'en', [$visits]),
    // A near miss: a topic the pack doesn't answer.
    ['question' => 'How much have we collected this month?', 'intent' => 'collection_summary', 'period' => 'this_month', 'branch' => null, 'language' => 'en'],
];
