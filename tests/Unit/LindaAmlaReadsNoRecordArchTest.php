<?php

/**
 * Linda speaks of AMLA only in fixed texts, so none of the files that hold
 * them can reach an AMLA record. They import and call only what $allowed
 * lists: no model but the user, no service, no database, configuration or
 * file. Nor do they write an audit trail or a log, or send anything.
 *
 * Every file under app/Services/Linda whose name or code names AMLA must be
 * listed here, so a new one can't go unnoticed. The scan reads tokens, so
 * comments don't count.
 */
$root = dirname(__DIR__, 2);

/** The files that hold the fixed texts and their switch. */
$texts = [
    'app/Services/Linda/Guides/AmlaRules.php',
    'app/Services/Linda/Guides/AmlaWords.php',
    'app/Services/Linda/Guides/LindaAmla.php',
    'app/Services/Linda/Guides/PrepareCtrGuide.php',
    'app/Services/Linda/Guides/PrepareStrGuide.php',
    'app/Services/Linda/Guides/ReviewAlertGuide.php',
    'app/Services/Linda/Guides/ScreenMemberGuide.php',
    'app/Services/Linda/Tools/Packs/AmlaPack.php',
];

/** @var array<string, list<string>> the shared files that lead to them, and every AMLA name each may hold */
$shared = [
    'app/Services/Linda/LindaAssistant.php' => ['$amla', 'LindaAmla'],
    'app/Services/Linda/Tools/Packs/LindaPacks.php' => ['AmlaPack', 'amla'],
];

/** The file's code without its comments and docblocks. */
$codeOf = function (string $file) use ($root): string {
    $code = '';

    foreach (token_get_all((string) file_get_contents($root.'/'.$file)) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
};

/** @var list<string> everything the fixed texts may import, call, create or read from an object: their own files, the reply and plain text functions */
$allowed = [
    'use App\Models\User', 'use App\Services\Linda\LindaIntent', 'use App\Services\Linda\LindaReply', 'use App\Services\Linda\LindaText',
    'use App\Services\Linda\LindaVisibility', 'use App\Services\Linda\Tools\Packs\LindaPacks',
    'extends LindaGuide', 'extends LindaPack', '\SensitiveParameter',
    'AmlaRules::asked()', 'AmlaRules::text()', 'AmlaRules::withoutFillers()', 'AmlaWords::read()', 'AmlaWords::speakOfAmla()',
    'ReviewAlertGuide::class', 'PrepareCtrGuide::class', 'PrepareStrGuide::class', 'ScreenMemberGuide::class', 'new $class', '$guide::PAGE',
    '->answers()', '->canOpen()', '->text()',
    'app(LindaPacks :: class)', 'LindaPacks::class', '->active()', '->visibility', '->hidesPage()', '->turnedOff()', '->can()',
    'new LindaReply', 'LindaIntent::HowTo', '->value', 'LindaText::clean()', 'LindaText::fold()', 'LindaText::words()',
    'array_all()', 'array_diff()', 'array_intersect()', 'array_shift()', 'implode()', 'in_array()', 'preg_match()', 'preg_replace()',
];

/**
 * Everything the code imports, extends, calls, creates or reads from an
 * object or another class, a call through a variable or a string included.
 * Calls to self are left out: the code they run is in the same file.
 *
 * @return list<string>
 */
$usesOf = function (string $code): array {
    $skipped = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG];
    $tokens = array_values(array_filter(
        token_get_all(str_starts_with(ltrim($code), '<?php') ? $code : '<?php '.$code),
        fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], $skipped, true),
    ));
    $text = fn (int $at): string => is_array($tokens[$at] ?? '') ? $tokens[$at][1] : ($tokens[$at] ?? '');
    $is = fn (int $at, int ...$kinds): bool => is_array($tokens[$at] ?? '') && in_array($tokens[$at][0], $kinds, true);
    $until = function (int $at, string $end) use ($tokens, $text): string {
        for ($found = []; $at < count($tokens) && $text($at) !== $end; $at++) {
            $found[] = $text($at);
        }

        return implode(' ', $found);
    };
    $found = [];

    for ($at = 0; $at < count($tokens); $at++) {
        $before = $text($at - 1);
        $call = $text($at + 2) === '(' ? '()' : '';

        if ($is($at, T_NAMESPACE)) {
            $at++;
        } elseif ($is($at, T_USE) && $text($at + 1) !== '(') {
            $found[] = $until($at, ';');
            $at += substr_count(end($found), ' ');
        } elseif ($is($at, T_NEW, T_EXTENDS, T_IMPLEMENTS)) {
            $found[] = $text($at).' '.$text($at + 1);
        } elseif ($is($at, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR)) {
            $found[] = '->'.$text($at + 1).$call;
        } elseif ($is($at, T_DOUBLE_COLON) && ($is($at + 1, T_VARIABLE) || ! ($before === 'self' || ($before === 'static' && $call === '')))) {
            $found[] = $before.'::'.$text($at + 1).$call;
        } elseif ($is($at, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL) || $text($at) === '`') {
            $found[] = $text($at);
        } elseif ($is($at, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NAME_RELATIVE)) {
            $found[] = $text($at);
        } elseif ($text($at) === '(' && ! $is($at - 2, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW)) {
            if ($before === 'app') {
                $found[] = 'app('.$until($at + 1, ')').')';
            } elseif ($is($at - 1, T_STRING, T_VARIABLE, T_CONSTANT_ENCAPSED_STRING) || in_array($before, [')', ']', '}', '"'], true)) {
                $found[] = $before.'()';
            }
        }
    }

    return array_values(array_unique($found));
};

/** @return list<string> the ways the code could reach an AMLA record */
$reaches = function (string $code): array {
    $ways = [
        'an AMLA model' => '/\bAmla(?!Rules\b|Words\b|Pack\b)[A-Z]\w*|\bModels\\\\\{?[^;]*\bAmla/',
        'the AMLA services' => '/\bAmla\s*\\\\/i',
        'an AMLA table' => '/\bamla_/i',
        'the database' => '/\bDB\b|\bIlluminate\\\\Database\b/i',
    ];

    return array_keys(array_filter($ways, fn (string $pattern): bool => preg_match($pattern, $code) === 1));
};

/**
 * The channels AmlaConfidentialityArchTest keeps AMLA code out of, all but
 * Linda, with its patterns. That test finds its files by path, and a guide's
 * path doesn't name AMLA.
 *
 * @return list<string>
 */
$channelsOf = function (string $code): array {
    $channels = [
        'the main audit trail' => '/\bAuditable\b|\bAuditLog\b|\bAuditLogService\b|\baudit_logs\b/',
        'the member portal' => '/\\\\Portal\w*\\\\|\bPortal[A-Z]\w*|\bportal_\w+|\bauth:portal\b|\bguard\s*\(\s*[\'"]portal[\'"]|(?<![\w>:$\\\\])auth\s*\(\s*[\'"]portal[\'"]/',
        'reminders' => '/\bReminder\w*|\breminders?:/i',
        'SMS' => '/\bSms\w*|\bsemaphore\b|\btwilio\b/i',
        'mail' => '/\bMail::|Illuminate\\\\Support\\\\Facades\\\\Mail\b|\bMailable\b|\bMailer\b|Illuminate\\\\Contracts\\\\Mail\\\\|(?<![\w>:$\\\\])mail\s*\(/i',
        'notifications' => '/\bNotification::|\bStaffNotification\b|\bStaffRecipients\b|->notify(?:Now)?\s*\(|Illuminate\\\\Notifications\\\\|Services\\\\Notifications\b|\bNotifications::|\b\w+Notices\b/',
        'the application log' => '/\bLog::|Illuminate\\\\Support\\\\Facades\\\\Log\b|(?<![\w>:$\\\\])logger\s*\(|\bLoggerInterface\b|\bLogManager\b|\b(?:app|resolve)\s*\(\s*[\'"]log[\'"]\s*\)|->\s*make\s*\(\s*[\'"]log[\'"]\s*\)/',
        'the environment' => '/(?<![\w>:$\\\\])env\s*\(|\bgetenv\s*\(|\$_ENV\b|\$_SERVER\b/',
        'outbound calls' => '/\bHttp::|Illuminate\\\\Http\\\\Client\\\\|GuzzleHttp\\\\|\bcurl_\w+\s*\(/',
    ];
    $found = array_keys(array_filter($channels, fn (string $pattern): bool => preg_match($pattern, $code) === 1));

    // The log helpers are looked for outside the strings: "transaction report (CTR)" is wording, not report().
    $withoutStrings = implode('', array_map(
        fn (array|string $token): string => is_array($token) ? (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) ? "''" : $token[1]) : $token,
        token_get_all(str_starts_with(ltrim($code), '<?php') ? $code : '<?php '.$code),
    ));

    if (preg_match('/(?<![\w>:$\\\\])(?:info|report|report_if|report_unless|rescue|logs|error_log)\s*\(/', $withoutStrings) === 1) {
        $found[] = 'the global log helpers';
    }

    return $found;
};

// Not the two shared files: LindaAssistant serves Linda's other topics too, reminders and SMS among them.
it('keeps the fixed texts out of the audit trail, outbound channels, notices, logs and the environment', function () use ($texts, $codeOf, $channelsOf) {
    $found = [];

    foreach ($texts as $file) {
        foreach ($channelsOf($codeOf($file)) as $channel) {
            $found[] = "{$file} uses {$channel}";
        }
    }

    expect($found)->toBe([]);
});

it('catches every channel', function (string $code, string $channel) use ($channelsOf) {
    expect($channelsOf($code))->toBe([$channel]);
})->with([
    'audit trail' => ['AuditLog::query()->create([]);', 'the main audit trail'],
    'portal' => ["Auth::guard('portal')->user();", 'the member portal'],
    'reminders' => ['ReminderDispatcher::send();', 'reminders'],
    'SMS' => ['SmsDriver::send();', 'SMS'],
    'mail' => ["Mail::raw('x', fn () => null);", 'mail'],
    'notifications' => ['$user->notify($notice);', 'notifications'],
    'application log' => ["Log::info('x');", 'the application log'],
    'log helper' => ['report($exception);', 'the global log helpers'],
    'environment' => ["env('AMLA_MONITORING_ENABLED');", 'the environment'],
    'outbound call' => ["Http::post('https://x.test');", 'outbound calls'],
]);

it('lets the wording about reports through', function () use ($channelsOf) {
    expect($channelsOf("'in a covered transaction report (CTR).'"))->toBe([]);
});

it('knows every Linda file that names AMLA', function () use ($root, $texts, $shared, $codeOf) {
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Services/Linda', FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = substr($file->getPathname(), strlen($root) + 1);

        if (str_ends_with($relative, '.php') && preg_match('/amla/i', $relative.$codeOf($relative)) === 1) {
            $found[] = $relative;
        }
    }

    expect($found)->toEqualCanonicalizing([...$texts, ...array_keys($shared)]);
});

it('lets the fixed texts import and call only what is listed', function () use ($texts, $codeOf, $usesOf, $allowed) {
    $found = array_merge(...array_map(fn (string $file): array => $usesOf($codeOf($file)), $texts));

    expect(array_values(array_unique($found)))->toEqualCanonicalizing($allowed);
});

it('catches whatever is not listed', function (string $code, string $use) use ($usesOf, $allowed) {
    expect(array_values(array_diff($usesOf($code), $allowed)))->toContain($use);
})->with([
    'model import' => ['use App\Models\AmlaAlert;', 'use App\Models\AmlaAlert'],
    'model in a group' => ['use App\Models\{User, AmlaCase};', 'use App\Models \ { User , AmlaCase }'],
    'model by full name' => ['\App\Models\AmlaScreeningMatch::count();', '\App\Models\AmlaScreeningMatch::count()'],
    'relation' => ['$user->amlaAlerts()->exists();', '->amlaAlerts()'],
    'relation as a property' => ['$user->amlaAlerts;', '->amlaAlerts'],
    'relation named by a variable' => ['$user->$relation();', '->$relation()'],
    'service that reads one' => ['app(MemberProfile::class)->of($member);', 'app(MemberProfile :: class)'],
    'service by its name' => ["app('App\\Services\\Amla'.\$rest);", "app('App\\Services\\Amla' . \$rest)"],
    'service injected' => ['$this->cases->find(1);', '->cases'],
    'configuration' => ["config('amla.monitoring');", 'config()'],
    'class name in two parts' => ["\$class = 'App\\Models\\Am'.'laAlert'; \$class::query();", '$class::query()'],
    'class created from a name' => ["new ('App\\Models\\Am'.'laAlert');", 'new ('],
    'function named by a variable' => ['$read($member);', '$read()'],
    'function named by a string' => ["'cache'('alerts');", "'cache'()"],
    'member query' => ['Borrower::query()->count();', 'Borrower::query()'],
    'database' => ["DB::table('borrowers')->count();", 'DB::table()'],
    'command' => ["Artisan::call('amla:screen');", 'Artisan::call()'],
    'cache' => ["Cache::get('alerts');", 'Cache::get()'],
    'cache helper' => ["cache('alerts');", 'cache()'],
    'file' => ["file_get_contents('alerts.csv');", 'file_get_contents()'],
    'included file' => ["require 'alerts.php';", 'require'],
    'trait' => ['class A { use ReadsAlerts; }', 'use ReadsAlerts'],
]);

it('keeps every AMLA record out of reach of the fixed texts', function () use ($texts, $shared, $codeOf, $reaches) {
    $found = [];

    foreach ([...$texts, ...array_keys($shared)] as $file) {
        foreach ($reaches($codeOf($file)) as $way) {
            $found[] = "{$file} reaches {$way}";
        }
    }

    expect($found)->toBe([]);
});

it('lets the shared files name only what leads to the fixed texts', function () use ($shared, $codeOf) {
    foreach ($shared as $file => $names) {
        preg_match_all('/\$?\w*amla\w*/i', $codeOf($file), $found);

        expect(array_values(array_unique($found[0])))->toEqualCanonicalizing($names);
    }
});

it('catches every way to an AMLA record', function (string $code, string $way) use ($reaches) {
    expect($reaches($code))->toContain($way);
})->with([
    'model import' => ['use App\Models\AmlaAlert;', 'an AMLA model'],
    'model in a group' => ['use App\Models\{User, AmlaCase};', 'an AMLA model'],
    'model call' => ['AmlaReport::query()->exists();', 'an AMLA model'],
    'model by full name' => ['\App\Models\AmlaScreeningMatch::count();', 'an AMLA model'],
    'service import' => ['use App\Services\Amla\Cases\CaseRecords;', 'the AMLA services'],
    'service in a group' => ['use App\Services\{Amla\Reports\AmlaReports};', 'the AMLA services'],
    'service by full name' => ['app(\App\Services\Amla\Foundation\AmlaAccess::class);', 'the AMLA services'],
    'table name' => ["\$query->from('amla_reports');", 'an AMLA table'],
    'raw SQL' => ["'select 1 from `amla_alerts`'", 'an AMLA table'],
    'DB call' => ["DB::table('borrowers')->count();", 'the database'],
    'DB import' => ['use Illuminate\Support\Facades\DB;', 'the database'],
    'database from the container' => ["app('db')->select('select 1');", 'the database'],
    'connection injected' => ['use Illuminate\Database\ConnectionInterface;', 'the database'],
]);

it('lets the fixed texts, their permissions and their pages through', function () use ($reaches) {
    expect($reaches("AmlaRules::text(\$rule); AmlaWords::read(\$question); ['amla' => AmlaPack::class]; \$user->can('amla:view'); '/amla/alerts';"))->toBe([]);
});
