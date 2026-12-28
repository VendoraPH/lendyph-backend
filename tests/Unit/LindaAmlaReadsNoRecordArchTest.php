<?php

/**
 * Linda speaks of AMLA only in fixed texts, so none of the files that hold
 * them can reach an AMLA record: no AMLA model, nothing under
 * App\Services\Amla, no AMLA table and no database call.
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
