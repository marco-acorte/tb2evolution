#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Converte i filtri messaggi di Thunderbird (msgFilterRules.dat)
 * nel formato di Evolution (filters.xml).
 */

const HELP = <<<'TXT'
Uso: tb2evolution.php [opzioni] [PROFILO | msgFilterRules.dat ...]

Senza argomenti usa il profilo predefinito di Thunderbird.

  -o, --output FILE   scrive il risultato in FILE (predefinito: stdout)
  -i, --install       unisce i filtri in ~/.config/evolution/mail/filters.xml
                      (Evolution deve essere chiuso; viene creata una copia di backup)
  -m, --map ACC=UID   associa l'account Thunderbird ACC (utente@server) all'account
                      Evolution UID ("local" = Sul computer locale). Ripetibile.
  -h, --help          mostra questo aiuto

TXT;

const OPERATORS = [
    'contains' => 'contains',
    "doesn't contain" => 'not contains',
    'is' => 'is',
    "isn't" => 'is not',
    'begins with' => 'starts with',
    'ends with' => 'ends with',
];

const LABELS = [
    '$label1' => 'important',
    '$label2' => 'work',
    '$label3' => 'personal',
    '$label4' => 'todo',
    '$label5' => 'later',
];

/* ---------------------------------------------------------------- lettura Thunderbird */

/** @return list<array{name:string,enabled:bool,type:int,condition:string,actions:list<array{0:string,1:string}>}> */
function parseFilterFile(string $content): array
{
    $rules = [];
    $current = null;

    foreach (preg_split('/\r\n|\n|\r/', $content) as $line) {
        if (!preg_match('/^\s*(\w+)="(.*)"\s*$/s', $line, $m)) {
            continue;
        }
        [, $key, $value] = $m;
        $value = preg_replace('/\\\\(["\\\\])/', '$1', $value);

        if ($key === 'name') {
            if ($current !== null) {
                $rules[] = $current;
            }
            $current = ['name' => $value, 'enabled' => true, 'type' => 17, 'condition' => '', 'actions' => []];
        } elseif ($current === null) {
            continue;
        } elseif ($key === 'enabled') {
            $current['enabled'] = $value === 'yes';
        } elseif ($key === 'type') {
            $current['type'] = (int) $value;
        } elseif ($key === 'condition') {
            $current['condition'] = $value;
        } elseif ($key === 'action') {
            $current['actions'][] = [$value, ''];
        } elseif ($key === 'actionValue' && $current['actions']) {
            $current['actions'][array_key_last($current['actions'])][1] = $value;
        }
    }
    if ($current !== null) {
        $rules[] = $current;
    }

    return $rules;
}

/**
 * Stessa scansione di nsMsgFilterList::ParseCondition.
 *
 * @return list<array{bool:string,attr:string,custom:bool,op:string,value:string}|null> null = tutti i messaggi
 */
function parseCondition(string $condition): array
{
    if ($condition === 'ALL') {
        return [null];
    }

    $terms = [];
    $pos = 0;
    $length = strlen($condition);

    while (($open = strpos($condition, '(', $pos)) !== false) {
        $bool = str_contains(substr($condition, $pos, $open - $pos), 'OR') ? 'OR' : 'AND';
        $inQuote = false;
        for ($i = $open + 1; $i < $length; $i++) {
            $char = $condition[$i];
            if ($char === '\\' && ($condition[$i + 1] ?? '') === '"') {
                $i++;
            } elseif ($char === '"') {
                $inQuote = !$inQuote;
            } elseif ($char === ')' && !$inQuote) {
                break;
            }
        }
        if ($i >= $length) {
            throw new UnexpectedValueException("condizione non valida: $condition");
        }
        $term = str_replace('\\"', '"', substr($condition, $open + 1, $i - $open - 1));
        $pos = $i + 1;

        if (!preg_match('/^\s*(?:"([^"]*)"|([^,]*)),([^,]*),(.*)$/s', $term, $m)) {
            throw new UnexpectedValueException("condizione non valida: $term");
        }
        $value = ltrim($m[4]);
        if (str_starts_with($value, '"')) {
            $value = substr($value, 1, str_ends_with($value, '"') && strlen($value) > 1 ? -1 : null);
        }
        $custom = $m[1] !== '';
        $terms[] = ['bool' => $bool, 'attr' => $custom ? $m[1] : $m[2], 'custom' => $custom, 'op' => $m[3], 'value' => $value];
    }

    return $terms;
}

/* ---------------------------------------------------------------- conversione */

/** Parte di una regola Evolution: nome + valori [tipo, nome, contenuto...]. */
function part(string $name, array ...$values): array
{
    return ['name' => $name, 'values' => $values];
}

/** Restituisce null se Evolution non ha una condizione equivalente. */
function convertTerm(?array $term): ?array
{
    if ($term === null) {
        return part('all');
    }

    ['attr' => $attr, 'op' => $op, 'value' => $value] = $term;
    $match = OPERATORS[$op] ?? null;
    $header = fn (string $field, string $type, string $word) => part(
        'header',
        ['string', 'header-field', $field],
        ['option', 'header-type', $type],
        ['string', 'word', $word],
    );
    $headerName = $term['custom'] ? $attr : (['from' => 'From', 'to' => 'To', 'cc' => 'Cc', 'subject' => 'Subject'][$attr] ?? null);

    if ($headerName !== null && in_array($op, ['is empty', "isn't empty"], true)) {
        return $header($headerName, $op === 'is empty' ? 'not exists' : 'exists', '');
    }

    if ($term['custom']) {
        return $match === null ? null : $header($attr, $match, $value);
    }

    switch ($attr) {
        case 'from':
            return $match === null ? null : part('sender', ['option', 'sender-type', $match], ['string', 'sender', $value]);
        case 'subject':
            return $match === null ? null : part('subject', ['option', 'subject-type', $match], ['string', 'subject', $value]);
        case 'to':
            // la parte "to" di Evolution controlla anche Cc: serve l'intestazione specifica
            return $match === null ? null : $header('To', $match, $value);
        case 'cc':
        case 'to or cc':
        case 'all addresses':
            $name = ['cc' => 'cc', 'to or cc' => 'to', 'all addresses' => 'senderto'][$attr];
            return $match === null ? null : part($name, ['option', 'recipient-type', $match], ['address', 'recipient', $value]);
        case 'body':
            return in_array($match, ['contains', 'not contains'], true)
                ? part('body', ['option', 'body-type', $match], ['string', 'word', $value]) : null;
        case 'date':
            $type = ['is' => 'is', "isn't" => 'is-not', 'is before' => 'before', 'is after' => 'after'][$op] ?? null;
            $time = strtotime($value);
            return $type === null || $time === false ? null
                : part('sent-date', ['option', 'date-spec-type', $type], ['datespec', 'versus', 1, $time]);
        case 'age in days':
            $type = ['is greater than' => 'before', 'is less than' => 'after'][$op] ?? null;
            return $type === null ? null
                : part('sent-date', ['option', 'date-spec-type', $type], ['datespec', 'versus', 2, (int) $value * 86400]);
        case 'size':
            $type = ['is greater than' => 'greater-than', 'is less than' => 'less-than'][$op] ?? null;
            return $type === null ? null
                : part('size', ['option', 'size-type', $type], ['integer', 'versus', (int) $value]);
        case 'status':
            $flag = ['read' => 'Seen', 'replied' => 'Answered', 'flagged' => 'Flagged'][$value] ?? null;
            return $flag === null || !in_array($match, ['is', 'is not'], true) ? null
                : part('status', ['option', 'match-type', $match], ['option', 'flag', $flag]);
        case 'junk status':
            if (!in_array($match, ['is', 'is not'], true)) {
                return null;
            }
            $junk = ($value === '2') === ($match === 'is');
            return part('status', ['option', 'match-type', $junk ? 'is' : 'is not'], ['option', 'flag', 'Junk']);
        case 'tag':
            $label = LABELS[$value] ?? null;
            $type = ['contains' => 'is', 'is' => 'is', "doesn't contain" => 'is-not', "isn't" => 'is-not'][$op] ?? null;
            return $label === null || $type === null ? null
                : part('label', ['option', 'label-type', $type], ['option', 'versus', $label]);
        case 'has attachment status':
            $type = ['is' => 'exist', "isn't" => 'not exist'][$op] ?? null;
            return $type === null ? null : part('attachments', ['option', 'match-type', $type]);
        default:
            return null;
    }
}

/** Stessa codifica di camel_url_encode(). */
function camelEncode(string $text, string $extra): string
{
    return preg_replace_callback(
        '/[\x00-\x20"#%<>\[\\\\\]^`{|}\x7f-\xff' . preg_quote($extra, '/') . ']/',
        fn (array $m) => sprintf('%%%02x', ord($m[0])),
        $text,
    );
}

/** @return array{account:string,path:string} account nella forma utente@server, oppure "local" */
function parseFolderUri(string $uri): array
{
    if (!preg_match('#^(imap|mailbox)://(?:([^/]*)@)?([^/@]+)/(.+)$#', $uri, $m)) {
        throw new UnexpectedValueException("cartella non riconosciuta: $uri");
    }
    [, $scheme, $user, $host, $path] = $m;
    $host = rawurldecode($host);
    $account = $scheme === 'mailbox' && strcasecmp($host, 'Local Folders') === 0
        ? 'local'
        : strtolower(rawurldecode($user) . '@' . $host);

    return ['account' => $account, 'path' => rawurldecode($path)];
}

/**
 * @param array<string,string> $accounts utente@server => UID Evolution
 */
function folderUri(string $tbUri, array $accounts): string
{
    ['account' => $account, 'path' => $path] = parseFolderUri($tbUri);
    $uid = $account === 'local' ? 'local' : ($accounts[$account] ?? null);
    if ($uid === null) {
        throw new UnexpectedValueException(
            "account $account non presente in Evolution (aggiungilo, oppure usa --map $account=UID)"
        );
    }

    return 'folder://' . camelEncode($uid, ':;@/') . '/' . camelEncode($path, ':;@?#');
}

/**
 * @param list<string> $warnings
 * @return list<array> azioni nell'ordine in cui Evolution deve eseguirle
 */
function convertActions(array $actions, array $accounts, array &$warnings): array
{
    $flags = $copies = $final = [];
    $stop = false;
    $status = fn (string $action, string $flag) => part($action, ['option', 'flag', $flag]);

    foreach ($actions as [$action, $value]) {
        switch ($action) {
            case 'Move to folder':
                $final[] = part('move-to-folder', ['folder', 'folder', folderUri($value, $accounts)]);
                $stop = true;
                break;
            case 'Copy to folder':
                $copies[] = part('copy-to-folder', ['folder', 'folder', folderUri($value, $accounts)]);
                break;
            case 'Delete':
                $final[] = part('delete');
                $stop = true;
                break;
            case 'Stop execution':
                $stop = true;
                break;
            case 'Mark read':
                $flags[] = $status('set-status', 'Seen');
                break;
            case 'Mark unread':
                $flags[] = $status('unset-status', 'Seen');
                break;
            case 'Mark flagged':
                $flags[] = $status('set-status', 'Flagged');
                break;
            case 'JunkScore':
                $flags[] = $status((int) $value >= 50 ? 'set-status' : 'unset-status', 'Junk');
                break;
            case 'AddTag':
                if (isset(LABELS[$value])) {
                    $flags[] = part('label', ['option', 'label', LABELS[$value]]);
                } else {
                    $warnings[] = "etichetta personalizzata '$value' non convertita";
                }
                break;
            default:
                $warnings[] = "azione '$action" . ($value !== '' ? " $value" : '') . "' non supportata";
        }
    }

    // Camel sposta subito il messaggio: stato ed etichette vanno impostati prima
    $result = [...$flags, ...$copies, ...$final];
    if ($stop) {
        $result[] = part('stop');
    }

    return $result;
}

/**
 * @param list<string> $warnings
 * @return list<array> regole Evolution (vuoto se il filtro non è convertibile)
 */
function convertRule(array $rule, array $accounts, array &$warnings): array
{
    $local = [];
    $skip = function (string $reason) use (&$warnings, &$local, $rule): array {
        foreach ($local as $message) {
            $warnings[] = "«{$rule['name']}»: $message";
        }
        $warnings[] = "«{$rule['name']}»: NON CONVERTITO, $reason";
        return [];
    };

    try {
        $terms = parseCondition($rule['condition']);
        $bools = array_unique(array_column(array_filter($terms), 'bool'));
        if (count($bools) > 1) {
            return $skip('mescola condizioni AND e OR');
        }
        $grouping = ($bools[0] ?? 'AND') === 'OR' ? 'any' : 'all';

        $conditions = [];
        foreach ($terms as $term) {
            $converted = convertTerm($term);
            if ($converted !== null) {
                $conditions[] = $converted;
                continue;
            }
            $text = "condizione ({$term['attr']},{$term['op']},{$term['value']}) non supportata";
            // togliere una condizione da un AND allargherebbe il filtro
            if ($grouping === 'all') {
                return $skip($text);
            }
            $local[] = "$text, ignorata";
        }
        if (!$conditions) {
            return $skip('nessuna condizione utilizzabile');
        }

        $actions = convertActions($rule['actions'], $accounts, $local);
        if (!$actions) {
            return $skip('nessuna azione utilizzabile');
        }
    } catch (UnexpectedValueException $e) {
        return $skip($e->getMessage());
    }

    $type = $rule['type'];
    $sources = [];
    if ($type & (1 | 32)) {
        $sources[] = 'incoming';
    }
    if ($type & 64) {
        $sources[] = 'outgoing';
    }
    $enabled = $rule['enabled'];
    if (!$sources) {
        if (!($type & 16)) {
            return $skip("tipo di filtro $type non supportato");
        }
        $sources = ['incoming'];
        $enabled = false;
        $local[] = 'filtro solo manuale: creato disattivato';
    }
    foreach ($local as $message) {
        $warnings[] = "«{$rule['name']}»: $message";
    }

    return array_map(fn (string $source) => [
        'title' => $rule['name'],
        'enabled' => $enabled,
        'grouping' => $grouping,
        'source' => $source,
        'conditions' => $conditions,
        'actions' => $actions,
    ], $sources);
}

/* ---------------------------------------------------------------- XML di Evolution */

function element(DOMNode $parent, string $name, array $attributes = [], ?string $text = null): DOMElement
{
    $document = $parent instanceof DOMDocument ? $parent : $parent->ownerDocument;
    $node = $parent->appendChild($document->createElement($name));
    foreach ($attributes as $key => $value) {
        $node->setAttribute($key, (string) $value);
    }
    if ($text !== null) {
        $node->appendChild($document->createTextNode($text));
    }

    return $node;
}

function appendPart(DOMElement $set, array $part): void
{
    $node = element($set, 'part', ['name' => $part['name']]);
    foreach ($part['values'] as $value) {
        [$type, $name, $content] = $value;
        $attributes = ['name' => $name, 'type' => $type];
        switch ($type) {
            case 'option':
                element($node, 'value', $attributes + ['value' => $content]);
                break;
            case 'integer':
                element($node, 'value', $attributes + ['integer' => $content]);
                break;
            case 'datespec':
                element(element($node, 'value', $attributes), 'datespec', ['type' => $content, 'value' => $value[3]]);
                break;
            case 'folder':
                element(element($node, 'value', $attributes), 'folder', ['uri' => $content]);
                break;
            default:
                element(element($node, 'value', $attributes), $type, [], $content);
        }
    }
}

/**
 * Aggiunge le regole al documento, sostituendo quelle con lo stesso titolo e origine
 * (così ripetere la conversione non crea doppioni).
 */
function buildXml(array $rules, ?string $existing = null): string
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $document->preserveWhiteSpace = false;
    $document->formatOutput = true;

    if ($existing !== null && trim($existing) !== '') {
        if (!@$document->loadXML($existing) || $document->documentElement->nodeName !== 'filteroptions') {
            throw new RuntimeException('il filters.xml esistente non è valido: nessuna modifica effettuata');
        }
        $root = $document->documentElement;
    } else {
        $root = element($document, 'filteroptions');
    }
    $xpath = new DOMXPath($document);
    $ruleset = $xpath->query('ruleset', $root)->item(0) ?? element($root, 'ruleset');

    $old = [];
    foreach ($xpath->query('rule', $ruleset) as $node) {
        $old[$node->getAttribute('source') . "\0" . $xpath->evaluate('string(title)', $node)] = $node;
    }

    foreach ($rules as $rule) {
        $node = element($ruleset, 'rule', [
            'enabled' => $rule['enabled'] ? 'true' : 'false',
            'grouping' => $rule['grouping'],
            'source' => $rule['source'],
        ]);
        element($node, 'title', [], $rule['title']);
        $partset = element($node, 'partset');
        foreach ($rule['conditions'] as $part) {
            appendPart($partset, $part);
        }
        $actionset = element($node, 'actionset');
        foreach ($rule['actions'] as $part) {
            appendPart($actionset, $part);
        }

        $key = $rule['source'] . "\0" . $rule['title'];
        if (isset($old[$key])) {
            $ruleset->replaceChild($node, $old[$key]);
            unset($old[$key]);
        }
    }

    return $document->saveXML();
}

/** Evolution identifica le regole per titolo: i doppioni vanno distinti. */
function uniqueTitles(array $rules): array
{
    $seen = [];
    foreach ($rules as &$rule) {
        $title = $rule['title'];
        if (isset($seen[$rule['source']][$title])) {
            $title .= " ({$rule['account']})";
        }
        for ($base = $title, $n = 2; isset($seen[$rule['source']][$title]); $n++) {
            $title = "$base $n";
        }
        $seen[$rule['source']][$title] = true;
        $rule['title'] = $title;
    }

    return $rules;
}

/* ---------------------------------------------------------------- ambiente */

function homeDir(): string
{
    return rtrim((string) getenv('HOME'), '/');
}

function evolutionConfigDir(): string
{
    return (getenv('XDG_CONFIG_HOME') ?: homeDir() . '/.config') . '/evolution';
}

function findProfile(): ?string
{
    foreach (['/.thunderbird', '/snap/thunderbird/common/.thunderbird', '/.var/app/org.mozilla.Thunderbird/.thunderbird'] as $dir) {
        $root = homeDir() . $dir;
        foreach (['installs.ini', 'profiles.ini'] as $file) {
            $sections = is_file("$root/$file") ? parse_ini_file("$root/$file", true, INI_SCANNER_RAW) : [];
            foreach ($sections ?: [] as $section) {
                $path = $file === 'installs.ini'
                    ? ($section['Default'] ?? null)
                    : (($section['Default'] ?? '') === '1' ? ($section['Path'] ?? null) : null);
                if ($path === null) {
                    continue;
                }
                $path = str_starts_with($path, '/') ? $path : "$root/$path";
                if (is_file("$path/prefs.js")) {
                    return $path;
                }
            }
        }
    }

    return null;
}

/**
 * Solo gli account ancora configurati: le cartelle di account rimossi vengono ignorate.
 *
 * @return array<string,string> etichetta account => percorso di msgFilterRules.dat
 */
function profileFilterFiles(string $profile): array
{
    $prefs = [];
    preg_match_all('/^user_pref\("([^"]+)",\s*(.*)\);\s*$/m', (string) file_get_contents("$profile/prefs.js"), $matches, PREG_SET_ORDER);
    foreach ($matches as [, $key, $value]) {
        $prefs[$key] = json_decode($value);
    }

    $files = [];
    foreach (explode(',', $prefs['mail.accountmanager.accounts'] ?? '') as $account) {
        $server = 'mail.server.' . ($prefs["mail.account.$account.server"] ?? '');
        $relative = $prefs["$server.directory-rel"] ?? null;
        $dir = $relative !== null
            ? str_replace('[ProfD]', "$profile/", $relative)
            : ($prefs["$server.directory"] ?? null);
        if ($dir !== null && is_file("$dir/msgFilterRules.dat")) {
            $label = ($prefs["$server.userName"] ?? '') . '@' . ($prefs["$server.hostname"] ?? '');
            $files[$label] = "$dir/msgFilterRules.dat";
        }
    }

    return $files;
}

/** @return list<array{uid:string,host:string,user:string,enabled:bool}> */
function evolutionAccounts(string $configDir): array
{
    $accounts = [];
    foreach (glob("$configDir/sources/*.source") ?: [] as $file) {
        $data = [];
        $section = '';
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\[(.*)\]$/', $line, $m)) {
                $section = $m[1];
            } elseif (preg_match('/^([\w-]+)=(.*)$/', $line, $m)) {
                $data[$section][$m[1]] = $m[2];
            }
        }
        $backend = $data['Mail Account']['BackendName'] ?? '';
        if (in_array($backend, ['imapx', 'pop'], true) && isset($data['Authentication']['Host'])) {
            $accounts[] = [
                'uid' => basename($file, '.source'),
                'host' => strtolower($data['Authentication']['Host']),
                'user' => strtolower($data['Authentication']['User'] ?? ''),
                'enabled' => ($data['Data Source']['Enabled'] ?? 'true') === 'true',
            ];
        }
    }
    // gli account attivi hanno la precedenza
    usort($accounts, fn ($a, $b) => $b['enabled'] <=> $a['enabled']);

    return $accounts;
}

/** Associa gli account citati nei filtri a quelli di Evolution (server e utente). */
function matchAccounts(array $wanted, array $evolution): array
{
    $map = [];
    foreach ($wanted as $account) {
        $at = strrpos($account, '@');
        if ($at === false) {
            continue;
        }
        $user = substr($account, 0, $at);
        $host = substr($account, $at + 1);
        foreach ($evolution as $candidate) {
            if ($candidate['host'] === $host && in_array($candidate['user'], [$user, "$user@$host"], true)) {
                $map[$account] = $candidate['uid'];
                break;
            }
        }
    }

    return $map;
}

function evolutionIsRunning(): bool
{
    foreach (glob('/proc/[0-9]*') ?: [] as $process) {
        if (trim((string) @file_get_contents("$process/comm")) === 'evolution'
            && @fileowner($process) === (function_exists('posix_getuid') ? posix_getuid() : @fileowner($process))) {
            return true;
        }
    }

    return false;
}

function writeFile(string $path, string $content): void
{
    $temporary = "$path.tmp";
    if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $path)) {
        throw new RuntimeException("impossibile scrivere $path");
    }
}

/* ---------------------------------------------------------------- riga di comando */

function main(array $argv): int
{
    $output = null;
    $install = false;
    $overrides = [];
    $inputs = [];

    $arguments = array_slice($argv, 1);
    while (($argument = array_shift($arguments)) !== null) {
        switch ($argument) {
            case '-h':
            case '--help':
                echo HELP;
                return 0;
            case '-i':
            case '--install':
                $install = true;
                break;
            case '-o':
            case '--output':
                $output = array_shift($arguments) ?? throw new RuntimeException("manca il file dopo $argument");
                break;
            case '-m':
            case '--map':
                $pair = explode('=', array_shift($arguments) ?? '', 2);
                if (count($pair) !== 2 || $pair[0] === '' || $pair[1] === '') {
                    throw new RuntimeException('--map richiede utente@server=UID');
                }
                $overrides[strtolower($pair[0])] = $pair[1];
                break;
            default:
                if (str_starts_with($argument, '-')) {
                    throw new RuntimeException("opzione sconosciuta: $argument (vedi --help)");
                }
                $inputs[] = $argument;
        }
    }

    if (!$inputs) {
        $inputs = [findProfile() ?? throw new RuntimeException('profilo Thunderbird non trovato: indicalo come argomento')];
    }

    $files = [];
    foreach ($inputs as $input) {
        if (is_file($input)) {
            $files[] = [basename(dirname((string) realpath($input))), $input];
        } elseif (is_file("$input/prefs.js")) {
            foreach (profileFilterFiles(rtrim($input, '/')) as $label => $file) {
                $files[] = [$label, $file];
            }
        } else {
            throw new RuntimeException("$input non è un profilo né un file di filtri");
        }
    }

    $sources = [];
    $wanted = [];
    foreach ($files as [$label, $file]) {
        $content = file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException("impossibile leggere $file");
        }
        foreach (parseFilterFile($content) as $rule) {
            $sources[] = [$label, $rule];
            foreach ($rule['actions'] as [$action, $value]) {
                if (in_array($action, ['Move to folder', 'Copy to folder'], true)
                    && preg_match('#^(imap|mailbox)://#', $value)) {
                    $wanted[] = parseFolderUri($value)['account'];
                }
            }
        }
    }
    $evolution = evolutionAccounts(evolutionConfigDir());
    $accounts = $overrides + matchAccounts(array_unique($wanted), $evolution);

    $rules = [];
    $warnings = [];
    $disabled = array_column(array_filter($evolution, fn ($a) => !$a['enabled']), 'uid');
    foreach (array_intersect($accounts, $disabled) as $account => $uid) {
        $warnings[] = "l'account $account è disattivato in Evolution: riattivalo prima di usare i filtri";
    }
    $converted = 0;
    foreach ($sources as [$label, $rule]) {
        $messages = [];
        $result = convertRule($rule, $accounts, $messages);
        $converted += $result ? 1 : 0;
        foreach ($result as $item) {
            $rules[] = $item + ['account' => $label];
        }
        foreach ($messages as $message) {
            $warnings[] = "[$label] $message";
        }
    }
    $rules = uniqueTitles($rules);

    foreach ($warnings as $warning) {
        fwrite(STDERR, "! $warning\n");
    }
    fwrite(STDERR, sprintf("Convertiti %d filtri su %d.\n", $converted, count($sources)));
    if (!$rules) {
        fwrite(STDERR, "Niente da scrivere.\n");
        return 1;
    }

    if ($install) {
        if (evolutionIsRunning()) {
            throw new RuntimeException('Evolution è in esecuzione: chiudilo (evolution --quit) e riprova');
        }
        $target = evolutionConfigDir() . '/mail/filters.xml';
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
            throw new RuntimeException('impossibile creare ' . dirname($target));
        }
        $existing = is_file($target) ? (string) file_get_contents($target) : null;
        $xml = buildXml($rules, $existing);
        if ($existing !== null) {
            $backup = $target . '.bak-' . date('Ymd-His');
            if (!copy($target, $backup)) {
                throw new RuntimeException("impossibile creare il backup $backup");
            }
            fwrite(STDERR, "Backup: $backup\n");
        }
        writeFile($target, $xml);
        fwrite(STDERR, "Installato in $target\n");
    }

    if ($output !== null) {
        writeFile($output, buildXml($rules));
    } elseif (!$install) {
        echo buildXml($rules);
    }

    return 0;
}

// i test definiscono la costante per caricare solo le funzioni
if (PHP_SAPI === 'cli' && !defined('TB2EVOLUTION_TEST')) {
    try {
        exit(main($_SERVER['argv']));
    } catch (RuntimeException $e) {
        fwrite(STDERR, "Errore: {$e->getMessage()}\n");
        exit(1);
    }
}
