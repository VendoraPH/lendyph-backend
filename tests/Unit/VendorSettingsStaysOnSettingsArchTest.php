<?php

/**
 * The Vendora Settings Link reads and writes settings only (contract §8): its
 * channel, pages and feature switches never touch member records, the
 * deploy's env, other connections or stores, files, or the network. Vendora
 * CRM must never receive member data through it, and the deploy's keys and
 * switches reach it only through config.
 *
 * No database and no application boot: this reads the source files.
 */
$sources = static function (): array {
    $root = dirname(__DIR__, 2).'/app/';
    $files = [
        ...glob($root.'Services/VendorSettings/*.php') ?: [],
        ...glob($root.'Services/VendorSettings/Pages/*.php') ?: [],
        ...glob($root.'Services/Modules/*.php') ?: [],
        ...glob($root.'Http/Middleware/VendorSettings/*.php') ?: [],
        $root.'Http/Controllers/Api/VendorSettingsApiController.php',
        $root.'Http/Controllers/Api/ModulesController.php',
        $root.'Providers/VendorSettingsServiceProvider.php',
    ];

    return array_values(array_filter($files, 'is_file'));
};

it('finds the channel\'s sources', function () use ($sources) {
    expect(count($sources()))->toBeGreaterThan(20);
});

it('never reads member records, env, other stores, files or the network', function () use ($sources) {
    $forbidden = [
        '/\benv\s*\(/' => 'env()',
        '/\bHttp::/' => 'the HTTP client',
        '/\bStorage::/' => 'file storage',
        '/\bDB::connection\s*\(/' => 'another database connection',
        '/\bCache::store\s*\(/' => 'another cache store',
        '/\bRedis::/' => 'Redis',
        '/\b(file_get_contents|file_put_contents|fopen|unlink|exec|shell_exec|proc_open|curl_init)\s*\(/' => 'files, processes or raw network calls',
        '/App\\\\Models\\\\(Borrower|Loan|LoanSchedule|Repayment|CoMaker|Collateral|SavingsAccount|SavingsTransaction|ShareCapitalLedger|PortalUser|GCashTransaction|GCashNonMember|LoanApplication)\b/' => 'a member record',
    ];

    $found = [];

    foreach ($sources() as $file) {
        $code = (string) file_get_contents($file);

        foreach ($forbidden as $pattern => $what) {
            if (preg_match($pattern, $code) === 1) {
                $found[] = basename($file).': '.$what;
            }
        }
    }

    expect($found)->toBe([]);
});
