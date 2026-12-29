<?php

declare(strict_types=1);

define('TB2EVOLUTION_TEST', true);
require __DIR__ . '/tb2evolution.php';

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
    }
}

$dat = <<<'DAT'
version="9"
logging="no"
name="Prova \"uno\""
enabled="yes"
type="17"
action="Move to folder"
actionValue="imap://mario%40example.it@mail.example.it/INBOX/Fatture e ricevute"
action="Mark read"
condition="OR (subject,contains,\"[x] (test)\") OR (to,is,a@example.it) OR (priority,is,Highest)"
DAT;
$accounts = ['mario@example.it@mail.example.it' => 'abc'];

$rule = parseFilterFile($dat)[0];
check('name with quotes', 'Prova "uno"', $rule['name']);
check('value with parentheses', '[x] (test)', parseCondition($rule['condition'])[0]['value']);

$warnings = [];
[$converted] = convertRule($rule, $accounts, $warnings);
check('OR: unsupported condition ignored', 2, count($converted['conditions']));
check('OR: warning', 1, count($warnings));
check('To does not include Cc', 'header', $converted['conditions'][1]['name']);
check('status before move, then stop', ['set-status', 'move-to-folder', 'stop'], array_column($converted['actions'], 'name'));
check('folder URI', 'folder://abc/INBOX/Fatture%20e%20ricevute', $converted['actions'][1]['values'][0][2]);

$rule['condition'] = 'AND (subject,contains,x) AND (priority,is,Highest)';
$warnings = [];
check('AND: unsupported condition skips the filter', [], convertRule($rule, $accounts, $warnings));
$rule['condition'] = 'AND (subject,contains,x)';
check('missing account skips the filter', [], convertRule($rule, [], $warnings));

check('user without domain', ['bob@example.org' => 'u1'], matchAccounts(
    ['bob@example.org'],
    [['uid' => 'u1', 'host' => 'example.org', 'user' => 'bob@example.org', 'enabled' => true]],
));

$existing = '<filteroptions><ruleset><rule enabled="true" grouping="all" source="incoming"><title>Mio</title></rule></ruleset></filteroptions>';
$once = buildXml([$converted], $existing);
check('idempotent merge', $once, buildXml([$converted], $once));
check('existing rules preserved', 2, substr_count($once, '<rule '));

// every generated part and option must exist in the installed Evolution definition
$definition = '/usr/share/evolution/filtertypes.xml';
if (is_file($definition)) {
    $types = new DOMDocument();
    $types->load($definition);
    $xpath = new DOMXPath($types);
    $terms = [];
    foreach (['from', 'subject', 'to', 'cc', 'to or cc', 'all addresses', 'body'] as $attr) {
        foreach (array_keys(OPERATORS) as $op) {
            $terms[] = ['attr' => $attr, 'op' => $op, 'value' => 'x', 'custom' => false];
        }
    }
    foreach ([
        ['date', 'is before', '10-Dec-2024'], ['age in days', 'is greater than', '3'], ['size', 'is less than', '5'],
        ['status', "isn't", 'read'], ['junk status', 'is', '2'], ['tag', 'contains', '$label1'],
        ['has attachment status', 'is', 'true'], ['subject', 'is empty', ''],
    ] as [$attr, $op, $value]) {
        $terms[] = compact('attr', 'op', 'value') + ['custom' => false];
    }
    $parts = array_filter(array_map(convertTerm(...), [...$terms, null]));
    $messages = [];
    $actions = convertActions([
        ['Copy to folder', 'mailbox://nobody@Local%20Folders/A'], ['Delete', ''], ['Mark unread', ''],
        ['Mark flagged', ''], ['JunkScore', '100'], ['AddTag', '$label2'],
    ], [], $messages);

    foreach (['partset' => $parts, 'actionset' => $actions] as $set => $list) {
        foreach ($list as $part) {
            $base = "//$set/part[@name='{$part['name']}']";
            check("part {$part['name']}", 1, $xpath->query($base)->length);
            foreach ($part['values'] as [$type, $name, $content]) {
                $input = "$base/input[@name='$name']";
                check("field {$part['name']}/$name", 1, $xpath->query($input)->length);
                // labels are options generated at runtime
                if ($type === 'option' && !$xpath->query("$input/dynamic")->length) {
                    check("option {$part['name']}/$content", 1, $xpath->query("$input/option[@value='$content']")->length);
                }
            }
        }
    }
}

echo $failures ? "$failures tests failed\n" : "All tests passed\n";
exit($failures ? 1 : 0);
