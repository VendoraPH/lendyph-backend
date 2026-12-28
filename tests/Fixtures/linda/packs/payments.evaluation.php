<?php

/** The payments pack's question set, in the shape of ../evaluation.php, plus `choice`. A question that names no period has none: the answer picks this month. */
$case = fn (string $question, string|array|null $period, ?string $branch = null, ?string $choice = null, string $language = 'en', array $earlier = []): array => [
    'question' => $question,
    'earlier' => $earlier,
    'intent' => 'payment_breakdown',
    'period' => $period,
    'branch' => $branch,
    'choice' => $choice,
    'language' => $language,
];
$total = ['Pila ang total collections karong bulana?', 'payment_breakdown'];
$byMethod = ['collections by method last month', 'payment_breakdown'];

return [
    $case('Who recorded the most recent payment?', null, null, 'latest'),
    $case('Who recorded the last payment in Main branch?', null, 'main', 'latest'),
    $case('Kinsa ang nag-record sa pinakabag-ong bayad?', null, null, 'latest', 'ceb'),
    $case('Sino ang nag-record ng pinakabagong bayad?', null, null, 'latest', 'tl'),
    $case('Pila ang total collections karong bulana?', 'this_month', null, null, 'ceb'),
    $case('Magkano ang total collections sa Riverside last week?', 'last_week', 'riverside', null, 'mixed'),
    $case('by date', 'this_month', null, 'date', 'en', [$total]),
    $case('by method', 'this_month', null, 'method', 'en', [$total]),
    $case('kada petsa', 'this_month', null, 'date', 'tl', [$total]),
    $case('how about this week?', 'this_week', null, 'method', 'en', [$byMethod]),
    $case('Breakdown of collections by payment method this week', 'this_week', null, 'method'),
    $case('Collections by day last week', 'last_week', null, 'date'),
    $case('Pila ang koleksyon niaging bulan matag paagi?', 'last_month', null, 'method', 'ceb'),
    $case('Magkano ang koleksyon ngayong buwan kada petsa?', 'this_month', null, 'date', 'tl'),
    $case('Kinsa ang nagtala sa pinakabag-ong bayad?', null, null, 'latest', 'ceb'),
    $case('Sino ang nagtala ng huling bayad?', null, null, 'latest', 'tl'),
    $case('Kinsa nag encode sa pinakabag-o nga bayad?', null, null, 'latest', 'ceb'),
    $case('How much did we collect by method this month?', 'this_month', null, 'method'),
    $case('How much was collected per day this month?', 'this_month', null, 'date'),
    // Words the matcher doesn't know, so the model reads it.
    $case('Kindly chart the collections by method yesterday', 'yesterday', null, 'method'),
    // Near misses: other topics' questions stay theirs.
    ['question' => 'How much have we collected this month?', 'intent' => 'collection_summary', 'period' => 'this_month', 'branch' => null, 'language' => 'en'],
    ['question' => 'Who paid yesterday?', 'intent' => 'collection_details', 'period' => 'yesterday', 'branch' => null, 'language' => 'en'],
    ['question' => 'Collections by branch this week', 'intent' => 'branch_performance', 'period' => 'this_week', 'branch' => null, 'language' => 'en'],
];
