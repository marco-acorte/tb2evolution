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
        echo "FAIL $name\n  atteso:  " . var_export($expected, true) . "\n  trovato: " . var_export($actual, true) . "\n";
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
check('nome con virgolette', 'Prova "uno"', $rule['name']);
check('valore con parentesi', '[x] (test)', parseCondition($rule['condition'])[0]['value']);

$warnings = [];
[$converted] = convertRule($rule, $accounts, $warnings);
check('OR: condizione non supportata ignorata', 2, count($converted['conditions']));
check('OR: avviso', 1, count($warnings));
check('To non include Cc', 'header', $converted['conditions'][1]['name']);
check('stato prima di sposta, poi stop', ['set-status', 'move-to-folder', 'stop'], array_column($converted['actions'], 'name'));
check('URI cartella', 'folder://abc/INBOX/Fatture%20e%20ricevute', $converted['actions'][1]['values'][0][2]);

$rule['condition'] = 'AND (subject,contains,x) AND (priority,is,Highest)';
$warnings = [];
check('AND: condizione non supportata scarta il filtro', [], convertRule($rule, $accounts, $warnings));
$rule['condition'] = 'AND (subject,contains,x)';
check('account mancante scarta il filtro', [], convertRule($rule, [], $warnings));

check('utente senza dominio', ['bob@example.org' => 'u1'], matchAccounts(
    ['bob@example.org'],
    [['uid' => 'u1', 'host' => 'example.org', 'user' => 'bob@example.org', 'enabled' => true]],
));

$existing = '<filteroptions><ruleset><rule enabled="true" grouping="all" source="incoming"><title>Mio</title></rule></ruleset></filteroptions>';
$once = buildXml([$converted], $existing);
check('unione idempotente', $once, buildXml([$converted], $once));
check('regole esistenti conservate', 2, substr_count($once, '<rule '));

// ogni parte e opzione generata deve esistere nella definizione di Evolution installata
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
            check("parte {$part['name']}", 1, $xpath->query($base)->length);
            foreach ($part['values'] as [$type, $name, $content]) {
                $input = "$base/input[@name='$name']";
                check("campo {$part['name']}/$name", 1, $xpath->query($input)->length);
                // le etichette sono opzioni generate a runtime
                if ($type === 'option' && !$xpath->query("$input/dynamic")->length) {
                    check("opzione {$part['name']}/$content", 1, $xpath->query("$input/option[@value='$content']")->length);
                }
            }
        }
    }
}

echo $failures ? "$failures test falliti\n" : "Tutti i test superati\n";
exit($failures ? 1 : 0);
