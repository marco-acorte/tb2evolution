<?php

declare(strict_types=1);

define('TB2EVOLUTION_TEST', true);
require __DIR__ . '/apply-rules.php';

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
    }
}

$headers = parseHeaders(
    "From: =?UTF-8?Q?Ren=C3=A9_Doe?= <rene@example.com>\r\n"
    . "To: a@example.com, \"Doe, Jane\" <jane@example.com>\r\n"
    . "Subject: =?UTF-8?B?UmVwb3J0IGVt?=\r\n =?UTF-8?B?YWlsIMOo?=\r\n"
);
check('address is', true, headerMatches($headers, 'From', 'is', 'RENE@example.com'));
check('display name is decoded', true, headerMatches($headers, 'From', 'is', 'René Doe'));
check('"is" never matches several addresses', false, headerMatches($headers, 'To', 'is', 'a@example.com'));
check('address in a list', true, headerMatches($headers, 'To', 'ends with', 'jane@example.com'));
check('folded encoded subject', true, headerMatches($headers, 'Subject', 'is', 'report email è'));

$folder = fn (string $uid, string $path) => "<value name=\"folder\" type=\"folder\"><folder uri=\"folder://$uid/$path\"/></value>";
$rule = fn (string $title, string $condition, string $word, string $actions, string $type = 'contains') => <<<XML
<rule enabled="true" grouping="all" source="incoming"><title>$title</title>
<partset><part name="$condition"><value name="$condition-type" type="option" value="$type"/>
<value name="$condition" type="string"><string>$word</string></value></part></partset>
<actionset>$actions</actionset></rule>
XML;
$xml = '<filteroptions><ruleset>'
    . $rule('Flag', 'subject', 'report', '<part name="set-status"><value name="flag" type="option" value="Flagged"/></part>')
    . $rule('Move', 'sender', 'rene@', '<part name="move-to-folder">' . $folder('u1', 'INBOX/Caf%c3%a9') . '</part><part name="stop"/>')
    . $rule('Later', 'subject', 'report', '<part name="delete"/>')
    . $rule('Other account', 'subject', 'report', '<part name="move-to-folder">' . $folder('u2', 'X') . '</part>')
    . '</ruleset></filteroptions>';
$rules = loadRules($xml);
$account = ['name' => 'test', 'folder_uid' => 'u1', 'folder' => 'INBOX', 'trash' => null, 'rules' => ['Flag', 'Later']];
$selected = rulesForAccount($rules, $account);
check('own rules plus listed folderless ones', ['Flag', 'Move', 'Later'], array_column($selected, 'title'));

try {
    loadRules(str_replace('name="delete"', 'name="shell"', $xml));
    check('unsupported action is refused', true, false);
} catch (RuntimeException) {
}

final class FakeImap extends Imap
{
    public array $sent = [];

    public function __construct(private array $replies, array $capabilities)
    {
        $this->capabilities = $capabilities;
    }

    public function command(string|Literal ...$parts): array
    {
        $line = implode(' ', array_map(fn ($part) => $part instanceof Literal ? $part->value : $part, $parts));
        $this->sent[] = $line;
        foreach ($this->replies as $prefix => $reply) {
            if (str_starts_with($line, $prefix)) {
                return array_map(fn (array $r) => self::tokenize($r[0], array_slice($r, 1)), $reply);
            }
        }

        return [];
    }
}

$replies = [
    'LIST' => [
        ['LIST (\HasNoChildren) "." INBOX'],
        ['LIST () "." "INBOX.Caf&AOk-"'],
        ['LIST (\Trash) "." "Bin"'],
    ],
    'UID SEARCH' => [['SEARCH 7']],
    'UID FETCH' => [[
        "1 FETCH (UID 7 FLAGS (\\Seen) RFC822.SIZE 10 BODY[HEADER.FIELDS (FROM SUBJECT)] \x01)",
        "From: rene@example.com\r\nSubject: report\r\n\r\n",
    ]],
];
$changes = fn (FakeImap $imap) => array_values(preg_grep('/^UID (STORE|MOVE|COPY|EXPUNGE)/', $imap->sent));
$silent = fn (string $line) => null;

$imap = new FakeImap($replies, ['MOVE']);
applyRules($imap, $selected, $account, false, $silent);
check('flag, move, then stop', ['UID STORE 7 +FLAGS.SILENT (\Flagged)', 'UID MOVE 7 "INBOX.Caf&AOk-"'], $changes($imap));

$imap = new FakeImap($replies, ['UIDPLUS']);
applyRules($imap, $selected, $account, false, $silent);
check('move without MOVE expunges only that message', [
    'UID STORE 7 +FLAGS.SILENT (\Flagged)', 'UID COPY 7 "INBOX.Caf&AOk-"',
    'UID STORE 7 +FLAGS.SILENT (\Deleted)', 'UID EXPUNGE 7',
], $changes($imap));

$imap = new FakeImap($replies, ['MOVE']);
applyRules($imap, $selected, $account, true, $silent);
check('dry run changes nothing', [], $changes($imap));
check('dry run opens read-only', true, in_array('EXAMINE "INBOX"', $imap->sent, true));

$imap = new FakeImap(['LIST' => [['LIST () "." INBOX']]], ['MOVE']);
try {
    applyRules($imap, $selected, $account, false, $silent);
    check('missing folder stops the account', true, false);
} catch (RuntimeException) {
    check('nothing selected when a folder is missing', ['LIST "" "*"'], $imap->sent);
}

echo $failures ? "$failures tests failed\n" : "All tests passed\n";
exit($failures ? 1 : 0);
