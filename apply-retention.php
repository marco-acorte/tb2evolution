#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Deletes the messages of IMAP folders that are older than a retention period.
 */

// loads the IMAP client and the accounts file handling
if (!defined('TB2EVOLUTION_LIBRARY')) {
    define('TB2EVOLUTION_LIBRARY', true);
}
require_once __DIR__ . '/apply-rules.php';

const RETENTION_HELP = <<<'TXT'
Usage: apply-retention.php [options]

  -c, --config FILE    accounts file (default: ~/.config/tb2evolution/accounts.ini)
  -r, --retention FILE retention rules (default: ~/.config/tb2evolution/retention.ini)
  -a, --account NAME   process only this account section. Repeatable.
  -n, --dry-run        show what would be deleted, change nothing
  -q, --quiet          print errors only
  -v, --verbose        also list every message concerned
  -h, --help           show this help

Messages older than the period are moved to Trash; a rule on the Trash folder
deletes them permanently. The age counts from the date the server received the
message. Unread messages are never deleted.

TXT;

/** @return array<string,list<array{folder:string,days:int}>> rules by account name */
function loadRetention(string $file): array
{
    $ini = is_file($file) ? parse_ini_file($file, true, INI_SCANNER_RAW) : false;
    if ($ini === false) {
        throw new RuntimeException("cannot read the retention file $file (see apply-retention.example.ini)");
    }

    $retention = [];
    foreach ($ini as $name => $section) {
        // a mistyped key must not silently change what gets deleted
        if (!is_array($section) || array_keys($section) !== ['rule'] || !is_array($section['rule'])) {
            throw new RuntimeException("$file: \"$name\" must be a section containing only rule[] lines");
        }
        foreach ($section['rule'] as $line) {
            if (!preg_match('/^\s*([1-9]\d{0,4})\s+(\S(?:.*\S)?)\s*$/', $line, $m)) {
                throw new RuntimeException("[$name]: a rule is \"DAYS FOLDER\", got \"$line\"");
            }
            $retention[(string) $name][] = ['folder' => $m[2], 'days' => (int) $m[1]];
        }
    }
    if (!$retention) {
        throw new RuntimeException("no retention rules in $file");
    }

    return $retention;
}

/**
 * @param callable(string):void $log
 * @param null|callable(string):void $detail receives one line per message
 * @return int number of messages deleted, or that would be
 */
function applyRetention(
    Imap $imap,
    array $rules,
    array $account,
    bool $dryRun,
    callable $log,
    ?callable $detail = null,
    ?int $now = null,
): int {
    $folders = listFolders($imap);
    $trash = trashFolder($folders, $account);

    // every problem must show up before the first message is deleted
    $plan = [];
    $missing = [];
    foreach ($rules as ['folder' => $folder, 'days' => $days]) {
        // "Trash" means the Trash folder of the account, whatever the server calls it
        $name = $folder === 'Trash' && $trash !== null ? $trash : serverFolder($folder, $folders['delimiter']);
        if (!isset($folders['names'][$name])) {
            $missing[] = $folder;
            continue;
        }
        if (isset($plan[$name])) {
            throw new RuntimeException("two retention rules for the folder $folder");
        }
        if ($name !== $trash && $trash === null) {
            throw new RuntimeException('no Trash folder found: set "trash" in the accounts file');
        }
        $plan[$name] = ['folder' => $folder, 'days' => $days];
    }
    if ($missing) {
        throw new RuntimeException('folders not found on the server: ' . implode(', ', $missing));
    }
    $canMove = in_array('MOVE', $imap->capabilities, true);
    $canExpunge = in_array('UIDPLUS', $imap->capabilities, true);
    foreach (array_keys($plan) as $name) {
        if (!$canExpunge && ($name === $trash || !$canMove)) {
            throw new RuntimeException('the server does not support UIDPLUS: messages cannot be deleted safely');
        }
    }

    // Trash goes first, so nothing is moved there and destroyed by the same run
    uksort($plan, fn ($a, $b) => ((string) $b === $trash) <=> ((string) $a === $trash));

    $total = 0;
    foreach ($plan as $name => ['folder' => $folder, 'days' => $days]) {
        $name = (string) $name;
        $imap->command(($dryRun ? 'EXAMINE ' : 'SELECT ') . quoteMailbox($name));

        $before = (new DateTimeImmutable('@' . ($now ?? time())))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->modify("-$days days")
            ->format('j-M-Y');
        $uids = [];
        // SEEN keeps unread messages
        foreach ($imap->command("UID SEARCH UNDELETED SEEN BEFORE $before") as $response) {
            if (strtoupper((string) $response[0]) === 'SEARCH') {
                array_push($uids, ...array_map('intval', array_filter(array_slice($response, 1), 'ctype_digit')));
            }
        }
        if (!$uids) {
            continue;
        }

        $permanent = $name === $trash;
        $log(($dryRun ? '[dry-run] ' : '') . "$folder: " . count($uids) . " messages older than $days days: "
            . ($permanent ? 'delete permanently' : 'move to Trash'));
        $total += count($uids);

        foreach (array_chunk($uids, 200) as $chunk) {
            $set = implode(',', $chunk);
            if ($detail) {
                listMessages($imap, $set, $detail);
            }
            if ($dryRun) {
                continue;
            }
            if (!$permanent && $canMove) {
                $imap->command("UID MOVE $set " . quoteMailbox($trash));
                continue;
            }
            // each step runs only if the previous one succeeded
            if (!$permanent) {
                $imap->command("UID COPY $set " . quoteMailbox($trash));
            }
            $imap->command("UID STORE $set +FLAGS.SILENT (\\Deleted)");
            $imap->command("UID EXPUNGE $set");
        }
    }

    return $total;
}

/** @param callable(string):void $detail */
function listMessages(Imap $imap, string $set, callable $detail): void
{
    foreach ($imap->command("UID FETCH $set (UID INTERNALDATE BODY.PEEK[HEADER.FIELDS (SUBJECT)])") as $response) {
        if (strtoupper((string) ($response[1] ?? '')) !== 'FETCH') {
            continue;
        }
        $data = fetchItems($response[2]);
        if (!isset($data['UID'], $data['INTERNALDATE'], $data['HEADERS'])) {
            continue;
        }
        $headers = parseHeaders($data['HEADERS'] === 'NIL' ? '' : $data['HEADERS']);
        // control characters in a subject must not reach the terminal
        $subject = preg_replace('/[\x00-\x1f\x7f]+/', ' ', decodeHeader(trim($headers[0][1] ?? '')));
        $detail("  UID {$data['UID']} " . strtok(trim($data['INTERNALDATE']), ' ') . " \"$subject\"");
    }
}

function retentionMain(array $argv): int
{
    $directory = rtrim((string) getenv('HOME'), '/') . '/.config/tb2evolution';
    $config = "$directory/accounts.ini";
    $file = "$directory/retention.ini";
    $only = [];
    $dryRun = $quiet = $verbose = false;

    $arguments = array_slice($argv, 1);
    while (($argument = array_shift($arguments)) !== null) {
        $value = function () use (&$arguments, $argument): string {
            return array_shift($arguments) ?? throw new RuntimeException("missing value after $argument");
        };
        switch ($argument) {
            case '-h': case '--help': echo RETENTION_HELP; return 0;
            case '-c': case '--config': $config = $value(); break;
            case '-r': case '--retention': $file = $value(); break;
            case '-a': case '--account': $only[] = $value(); break;
            case '-n': case '--dry-run': $dryRun = true; break;
            case '-q': case '--quiet': $quiet = true; break;
            case '-v': case '--verbose': $verbose = true; break;
            default: throw new RuntimeException("unknown option: $argument (see --help)");
        }
    }

    $accounts = array_column(loadAccounts($config)['accounts'], null, 'name');
    $retention = loadRetention($file);
    $unknown = array_diff([...$only, ...array_keys($retention)], array_keys($accounts));
    if ($unknown) {
        throw new RuntimeException('account not in the accounts file: ' . implode(', ', array_unique($unknown)));
    }

    // prevents cron runs from overlapping
    $lock = fopen($file, 'r');
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        if ($verbose) {
            echo "Another run is still in progress.\n";
        }
        return 0;
    }

    $status = 0;
    foreach ($retention as $name => $rules) {
        if ($only && !in_array((string) $name, $only, true)) {
            continue;
        }
        $account = $accounts[$name];
        $print = function (string $line) use ($name, $quiet): void {
            if (!$quiet) {
                echo "$name: $line\n";
            }
        };
        try {
            $imap = new Imap();
            $imap->connect($account['host'], $account['port'], $account['security']);
            $imap->login($account['user'], readPassword($account));
            $total = applyRetention($imap, $rules, $account, $dryRun, $print, $verbose ? $print : null);
            $imap->command('LOGOUT');
            if ($verbose) {
                $print("$total " . ($dryRun ? 'would be deleted' : 'deleted'));
            }
        } catch (RuntimeException $e) {
            fwrite(STDERR, "$name: {$e->getMessage()}\n");
            $status = 1;
        }
    }

    return $status;
}

// tests define the constant to load the functions only
if (PHP_SAPI === 'cli' && !defined('TB2EVOLUTION_TEST')) {
    try {
        exit(retentionMain($_SERVER['argv']));
    } catch (RuntimeException $e) {
        fwrite(STDERR, "Error: {$e->getMessage()}\n");
        exit(1);
    }
}
