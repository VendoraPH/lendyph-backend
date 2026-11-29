<?php

use App\Models\PortalUser;
use App\Notifications\PortalNotice;

/**
 * The optional consent to electronic notices (owner pack, 2026-11-29). The
 * consent text covers notices, statements and announcements sent to a member
 * outside the portal, by SMS or email; it leaves out notices about the
 * member's own accounts in the portal and payment reminders under the loan
 * agreement. Today nothing in Lendy sends that kind of message, so nothing
 * has to read the consent yet. This keeps it that way until one does:
 *
 * - every class outside the reminder drivers that sends through them (SMS or
 *   email) is listed here, with why it doesn't depend on the consent. A new
 *   one fails this test until it reads PortalUser::acceptsElectronicNotices()
 *   (or is shown to be outside the consent) and is added below;
 * - portal notices stay in the portal (the database channel only);
 * - nothing sends mail.
 */
$root = dirname(__DIR__, 2);

/**
 * The classes that send through the reminder drivers, and why each is outside
 * the consent.
 *
 * @var array<string, string>
 */
$outsideTheConsent = [
    'app/Services/Reminders/ReminderDispatcher.php' => 'payment reminders: part of the loan agreement; each member has their own SMS and email switches',
    'app/Services/Reminders/Api/DeploymentMode.php' => 'reads which reminder driver is set',
    'app/Services/Portal/Auth/OtpSender.php' => 'a sign-in security code the member asked for',
    'app/Services/Portal/PortalSettings.php' => 'checks a driver can send sign-in codes before OTP is turned on',
    'app/Services/LoanOrigination/Intake/ApplicantOtp.php' => 'a code an applicant asked for on the public form, not a member notice',
    'app/Services/LoanOrigination/Intake/ApplicantSms.php' => 'sends that applicant code',
];

$phpFiles = function (string $folder) use ($root): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getPathname(), '.php')) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    sort($files);

    return $files;
};

/** The code of a PHP file without its comments, so a docblock naming a class doesn't count. */
$code = function (string $path) use ($root): string {
    $kept = '';

    foreach (PhpToken::tokenize((string) file_get_contents($root.'/'.$path)) as $token) {
        if (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
            $kept .= $token->text;
        }
    }

    return $kept;
};

it('lists every class that sends SMS or email to people, with why it is outside the consent', function () use ($phpFiles, $code, $outsideTheConsent) {
    $senders = [];

    foreach ($phpFiles('app') as $path) {
        if (str_starts_with($path, 'app/Services/Reminders/Drivers/')) {
            continue;
        }

        if (preg_match('/\b(?:DriverResolver|ReminderDriver|OutgoingReminder)\b/', $code($path)) === 1) {
            $senders[] = $path;
        }
    }

    expect($senders)->toEqualCanonicalizing(array_keys($outsideTheConsent));
});

it('keeps portal notices in the portal and sends no mail', function () use ($phpFiles, $code) {
    $notice = new PortalNotice('security', 'Title', 'Body', null);
    expect($notice->via(new PortalUser))->toBe(['database']);

    $mail = [];
    foreach ($phpFiles('app') as $path) {
        if (preg_match('/\bMail::|Facades\\\\Mail\b|\bMailable\b|toMail\s*\(/', $code($path)) === 1) {
            $mail[] = $path;
        }
    }

    expect($mail)->toBe([]);
});
