<?php

declare(strict_types=1);

define('TB2EVOLUTION_TEST', true);
require __DIR__ . '/apply-retention.php';

date_default_timezone_set('UTC');

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
    }
}

final class FakeImap extends Imap
{
    public array $sent = [];

    public function __construct(array $capabilities)
    {
        $this->capabilities = $capabilities;
    }

    public function command(string|Literal ...$parts): array
    {
        $this->sent[] = $parts[0];
        if (str_starts_with($parts[0], 'LIST')) {
            return array_map(self::tokenize(...), [
                'LIST () "." INBOX',
                'LIST () "." "INBOX.Cron"',
                'LIST (\Trash) "." "Bin"',
            ]);
        }

        return str_starts_with($parts[0], 'UID SEARCH') ? [self::tokenize('SEARCH 3 5')] : [];
    }
}

$parse = function (string $ini): array|string {
    $file = tempnam(sys_get_temp_dir(), 'tb2e');
    file_put_contents($file, $ini);
    try {
        return loadRetention($file);
    } catch (RuntimeException) {
        return 'refused';
    } finally {
        unlink($file);
    }
};
$rules = $parse("[a]\nrule[] = \"30 INBOX/Cron\"\nrule[] = \"60 Trash\"\n")['a'];
check('rules are parsed', [['folder' => 'INBOX/Cron', 'days' => 30], ['folder' => 'Trash', 'days' => 60]], $rules);
check('zero days is refused', 'refused', $parse("[a]\nrule[] = \"0 INBOX\"\n"));
check('unknown key is refused', 'refused', $parse("[a]\nrules[] = \"30 INBOX\"\n"));

$account = ['trash' => null];
$silent = fn (string $line) => null;
$now = strtotime('2026-03-15 12:00 UTC');
$run = function (array $capabilities, bool $dryRun = false, ?array $use = null) use ($rules, $account, $silent, $now): array {
    $imap = new FakeImap($capabilities);
    try {
        applyRetention($imap, $use ?? $rules, $account, $dryRun, $silent, null, $now);
    } catch (RuntimeException) {
        $imap->sent[] = 'refused';
    }

    return array_slice($imap->sent, 1);
};

check('Trash is purged first, other folders move to it', [
    'SELECT "Bin"',
    'UID SEARCH UNDELETED SEEN BEFORE 14-Jan-2026',
    'UID STORE 3,5 +FLAGS.SILENT (\Deleted)',
    'UID EXPUNGE 3,5',
    'SELECT "INBOX.Cron"',
    'UID SEARCH UNDELETED SEEN BEFORE 13-Feb-2026',
    'UID MOVE 3,5 "Bin"',
], $run(['MOVE', 'UIDPLUS']));
check('move without MOVE', [
    'UID COPY 3,5 "Bin"', 'UID STORE 3,5 +FLAGS.SILENT (\Deleted)', 'UID EXPUNGE 3,5',
], array_slice($run(['UIDPLUS']), -3));
check('dry run is read-only', [
    'EXAMINE "Bin"', 'UID SEARCH UNDELETED SEEN BEFORE 14-Jan-2026',
    'EXAMINE "INBOX.Cron"', 'UID SEARCH UNDELETED SEEN BEFORE 13-Feb-2026',
], $run(['MOVE', 'UIDPLUS'], true));
check('no permanent delete without UIDPLUS', ['refused'], $run(['MOVE']));
check('missing folder stops the account', ['refused'],
    $run(['MOVE', 'UIDPLUS'], false, [...$rules, ['folder' => 'Nope', 'days' => 1]]));

echo $failures ? "$failures tests failed\n" : "All tests passed\n";
exit($failures ? 1 : 0);
