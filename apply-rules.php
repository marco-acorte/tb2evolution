#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Logs in to IMAP accounts and applies the incoming rules of an Evolution filters.xml.
 */

const APPLY_HELP = <<<'TXT'
Usage: apply-rules.php [options]

  -c, --config FILE    accounts file (default: ~/.config/tb2evolution/accounts.ini)
  -f, --filters FILE   rules file (overrides "filters" in the accounts file)
  -a, --account NAME   process only this account section. Repeatable.
      --folder NAME    folder to process (overrides "folder", default: INBOX)
  -n, --dry-run        show what would happen, change nothing
  -q, --quiet          print errors only
  -v, --verbose        also print the rules in use and a summary
  -h, --help           show this help

Passwords come from the environment variable named by "password_env",
otherwise they are asked for on the terminal.

TXT;

const FLAGS = [
    'Seen' => '\\Seen',
    'Flagged' => '\\Flagged',
    'Answered' => '\\Answered',
    'Draft' => '\\Draft',
    'Deleted' => '\\Deleted',
    'Junk' => '$Junk',
];

const ADDRESS_HEADERS = ['from', 'to', 'cc', 'bcc', 'reply-to', 'resent-from', 'resent-to', 'resent-cc', 'resent-bcc'];

const TEXT_OPERATORS = ['contains', 'is', 'starts with', 'ends with', 'exists'];

/* ---------------------------------------------------------------- rules */

/** @return list<array{title:string,any:bool,conditions:list<array>,actions:list<array>}> */
function loadRules(string $xml): array
{
    $document = new DOMDocument();
    if (trim($xml) === '' || !@$document->loadXML($xml) || $document->documentElement->nodeName !== 'filteroptions') {
        throw new RuntimeException('the rules file is not a valid filters.xml');
    }
    $xpath = new DOMXPath($document);

    $rules = [];
    foreach ($xpath->query('/filteroptions/ruleset/rule') as $node) {
        if ($node->getAttribute('enabled') === 'false' || !in_array($node->getAttribute('source'), ['', 'incoming'], true)) {
            continue;
        }
        $title = $xpath->evaluate('string(title)', $node);
        $rule = ['title' => $title, 'any' => $node->getAttribute('grouping') === 'any', 'conditions' => [], 'actions' => []];
        foreach (['partset' => 'conditions', 'actionset' => 'actions'] as $set => $key) {
            foreach ($xpath->query("$set/part", $node) as $part) {
                $values = [];
                foreach ($xpath->query('value', $part) as $value) {
                    $values[$value->getAttribute('name')] = match ($value->getAttribute('type')) {
                        'option' => $value->getAttribute('value'),
                        'integer' => (int) $value->getAttribute('integer'),
                        'folder' => parseEvolutionUri($xpath->evaluate('string(folder/@uri)', $value)),
                        'datespec' => [
                            (int) $xpath->evaluate('string(datespec/@type)', $value),
                            (int) $xpath->evaluate('string(datespec/@value)', $value),
                        ],
                        default => $xpath->evaluate('string(*)', $value),
                    };
                }
                $item = ['name' => $part->getAttribute('name'), 'values' => $values];
                $key === 'conditions' ? validateCondition($item, $title) : validateAction($item, $title);
                $rule[$key][] = $item;
            }
        }
        if (!$rule['conditions']) {
            throw new RuntimeException("rule \"$title\" has no conditions");
        }
        $rules[] = $rule;
    }

    return $rules;
}

/** An unsupported part must stop the run: ignoring it would change what the rules do. */
function validateCondition(array $condition, string $title): void
{
    ['name' => $name, 'values' => $values] = $condition;
    $positive = fn (string $operator) => preg_replace('/^not /', '', $operator);
    $valid = match ($name) {
        'all' => true,
        'sender' => in_array($positive($values['sender-type'] ?? ''), TEXT_OPERATORS, true),
        'subject' => in_array($positive($values['subject-type'] ?? ''), TEXT_OPERATORS, true),
        'to', 'cc', 'senderto' => in_array($positive($values['recipient-type'] ?? ''), TEXT_OPERATORS, true),
        'header' => in_array($positive($values['header-type'] ?? ''), TEXT_OPERATORS, true),
        'body' => $positive($values['body-type'] ?? '') === 'contains',
        'sent-date' => in_array($values['date-spec-type'] ?? '', ['is', 'is-not', 'before', 'after'], true),
        'size' => in_array($values['size-type'] ?? '', ['greater-than', 'less-than'], true),
        'status' => isset(FLAGS[$values['flag'] ?? '']),
        'label' => in_array($values['label-type'] ?? '', ['is', 'is-not'], true),
        'attachments' => in_array($values['match-type'] ?? '', ['exist', 'not exist'], true),
        default => false,
    };
    if (!$valid) {
        throw new RuntimeException("rule \"$title\": unsupported condition \"$name\"");
    }
}

function validateAction(array $action, string $title): void
{
    ['name' => $name, 'values' => $values] = $action;
    $valid = match ($name) {
        'move-to-folder', 'copy-to-folder' => isset($values['folder']),
        'set-status', 'unset-status' => isset(FLAGS[$values['flag'] ?? '']),
        'label' => ($values['label'] ?? '') !== '',
        'delete', 'stop' => true,
        default => false,
    };
    if (!$valid) {
        throw new RuntimeException("rule \"$title\": unsupported action \"$name\"");
    }
}

/** @return array{uid:string,path:string} */
function parseEvolutionUri(string $uri): array
{
    if (!preg_match('#^folder://([^/]+)/(.+)$#', $uri, $m)) {
        throw new RuntimeException("unrecognized folder: $uri");
    }

    return ['uid' => rawurldecode($m[1]), 'path' => rawurldecode($m[2])];
}

/**
 * A rule belongs to the account that owns its target folders.
 * Rules without a folder run only where the account lists their title.
 */
function rulesForAccount(array $rules, array $account): array
{
    $unknown = array_diff($account['rules'], array_column($rules, 'title'));
    if ($unknown) {
        throw new RuntimeException('no enabled rule is titled "' . implode('", "', $unknown) . '"');
    }

    return array_values(array_filter($rules, function (array $rule) use ($account): bool {
        $uids = array_column(array_column(array_column($rule['actions'], 'values'), 'folder'), 'uid');
        if (!$uids) {
            return in_array($rule['title'], $account['rules'], true);
        }
        if (!in_array($account['folder_uid'], $uids, true)) {
            return false;
        }
        if (array_diff($uids, [$account['folder_uid']])) {
            throw new RuntimeException("rule \"{$rule['title']}\" uses folders of two accounts");
        }

        return true;
    }));
}

/* ---------------------------------------------------------------- matching (as in Camel) */

function toUtf8(string $text): string
{
    return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
}

function decodeHeader(string $value): string
{
    if (str_contains($value, '=?')) {
        $decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        $value = $decoded === false ? $value : $decoded;
    }

    return toUtf8($value);
}

/** @return list<array{name:string,address:string}> */
function parseAddresses(string $value): array
{
    preg_match_all('/(?:"(?:\\\\.|[^"\\\\])*"|<[^>]*>|\((?:\\\\.|[^)\\\\])*\)|[^,"<(])+/', $value, $matches);
    $addresses = [];
    foreach ($matches[0] as $item) {
        $item = trim($item);
        if ($item === '') {
            continue;
        }
        if (preg_match('/^(.*)<([^>]*)>/s', $item, $m)) {
            $name = preg_replace('/\\\\(.)/', '$1', trim(trim($m[1]), '"'));
            $addresses[] = ['name' => decodeHeader($name), 'address' => trim($m[2])];
        } else {
            $addresses[] = ['name' => '', 'address' => trim(preg_replace('/\([^)]*\)/', '', $item))];
        }
    }

    return $addresses;
}

function textMatches(string $value, string $needle, string $operator): bool
{
    $value = mb_strtolower($value);
    $needle = mb_strtolower($needle);

    return match ($operator) {
        'contains' => str_contains($value, $needle),
        'is' => $value === $needle,
        'starts with' => str_starts_with($value, $needle),
        'ends with' => str_ends_with($value, $needle),
    };
}

/** @param list<array{0:string,1:string}> $headers */
function headerMatches(array $headers, string $field, string $operator, string $needle): bool
{
    $field = strtolower($field);
    foreach ($headers as [$name, $value]) {
        if (strtolower($name) !== $field) {
            continue;
        }
        if ($operator === 'exists' || $needle === '') {
            return true;
        }
        $value = ltrim($value);
        if (!in_array($field, ADDRESS_HEADERS, true)) {
            if (textMatches(decodeHeader($value), $needle, $operator)) {
                return true;
            }
            continue;
        }
        if (textMatches(toUtf8($value), $needle, $operator)) {
            return true;
        }
        $addresses = parseAddresses($value);
        // "is" never matches a list of several addresses
        if ($operator === 'is' && count($addresses) > 1) {
            continue;
        }
        foreach ($addresses as $address) {
            foreach ($address as $text) {
                if ($text !== '' && textMatches(toUtf8($text), $needle, $operator)) {
                    return true;
                }
            }
        }
    }

    // Camel matches an empty string even when the header is missing
    return $needle === '' && $operator !== 'exists';
}

/** @param callable(string):bool $bodyContains */
function conditionMatches(array $condition, array $message, callable $bodyContains): bool
{
    ['name' => $name, 'values' => $values] = $condition;

    $text = function (array $fields, string $operator, string $needle) use ($message): bool {
        $negated = str_starts_with($operator, 'not ');
        $operator = $negated ? substr($operator, 4) : $operator;
        $found = false;
        foreach ($fields as $field) {
            $found = $found || headerMatches($message['headers'], $field, $operator, $needle);
        }

        return $found !== $negated;
    };
    $hasFlag = fn (string $flag) => in_array(strtolower($flag), $message['flags'], true);

    switch ($name) {
        case 'all':
            return true;
        case 'sender':
            return $text(['From'], $values['sender-type'], $values['sender']);
        case 'subject':
            return $text(['Subject'], $values['subject-type'], $values['subject']);
        case 'to':
            return $text(['To', 'Cc'], $values['recipient-type'], $values['recipient']);
        case 'cc':
            return $text(['Cc'], $values['recipient-type'], $values['recipient']);
        case 'senderto':
            return $text(['From', 'To', 'Cc'], $values['recipient-type'], $values['recipient']);
        case 'header':
            return $text([$values['header-field']], $values['header-type'], $values['word'] ?? '');
        case 'body':
            return $bodyContains($values['word']) === ($values['body-type'] === 'contains');
        case 'sent-date':
            $sent = false;
            foreach ($message['headers'] as [$header, $value]) {
                if (strtolower($header) === 'date') {
                    $sent = strtotime(trim($value));
                    break;
                }
            }
            if ($sent === false) {
                return false;
            }
            [$type, $value] = $values['versus'];
            $target = match ($type) {
                1 => $value,
                2 => time() - $value,
                3 => time() + $value,
                default => time(),
            };
            $order = date('Ymd', $sent) <=> date('Ymd', $target);
            return match ($values['date-spec-type']) {
                'is' => $order === 0,
                'is-not' => $order !== 0,
                'before' => $order < 0,
                'after' => $order > 0,
            };
        case 'size':
            $size = intdiv($message['size'], 1024);
            return $values['size-type'] === 'greater-than' ? $size > $values['versus'] : $size < $values['versus'];
        case 'status':
            return $hasFlag(FLAGS[$values['flag']]) === ($values['match-type'] === 'is');
        case 'label':
            $label = $values['versus'];
            return ($hasFlag("\$Label$label") || $hasFlag($label)) === ($values['label-type'] === 'is');
        case 'attachments':
            return $message['attachments'] === ($values['match-type'] === 'exist');
    }

    return false;
}

function ruleMatches(array $rule, array $message, callable $bodyContains): bool
{
    foreach ($rule['conditions'] as $condition) {
        if (conditionMatches($condition, $message, $bodyContains) === $rule['any']) {
            return $rule['any'];
        }
    }

    return !$rule['any'];
}

/* ---------------------------------------------------------------- IMAP */

/** A string that must be sent as an IMAP literal. */
final class Literal
{
    public function __construct(public readonly string $value)
    {
    }
}

class Imap
{
    /** @var resource */
    private $stream;
    private int $tag = 0;
    /** @var list<string> */
    public array $capabilities = [];

    public function connect(string $host, int $port, string $security): void
    {
        $address = ($security === 'ssl' ? 'ssl' : 'tcp') . "://$host:$port";
        $context = stream_context_create(['ssl' => ['peer_name' => $host]]);
        $stream = @stream_socket_client($address, $code, $error, 30, STREAM_CLIENT_CONNECT, $context);
        if (!$stream) {
            throw new RuntimeException("cannot connect to $host:$port" . ($error ? ": $error" : ' (check the TLS certificate)'));
        }
        stream_set_timeout($stream, 120);
        $this->stream = $stream;
        $this->readResponse();

        if ($security === 'starttls') {
            $this->command('STARTTLS');
            if (@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException("STARTTLS with $host failed (check the TLS certificate)");
            }
        }
    }

    public function login(string $user, string $password): void
    {
        $this->readCapabilities();
        if (in_array('AUTH=PLAIN', $this->capabilities, true)) {
            $this->command('AUTHENTICATE PLAIN', new Literal(base64_encode("\0$user\0$password")));
        } else {
            $this->command('LOGIN', new Literal($user), new Literal($password));
        }
        $this->readCapabilities();
    }

    private function readCapabilities(): void
    {
        foreach ($this->command('CAPABILITY') as $response) {
            if (strtoupper((string) ($response[0] ?? '')) === 'CAPABILITY') {
                $this->capabilities = array_map('strtoupper', array_slice($response, 1));
            }
        }
    }

    /**
     * @return list<array> untagged responses, each one as a list of tokens
     */
    public function command(string|Literal ...$parts): array
    {
        $tag = 'A' . ++$this->tag;
        $sasl = $parts[0] === 'AUTHENTICATE PLAIN';
        $line = $tag;
        $untagged = [];

        foreach ($parts as $part) {
            if (!$part instanceof Literal) {
                $line .= " $part";
                continue;
            }
            // SASL data follows the "+" as a plain line, other literals announce their length
            $this->write($line . ($sasl ? '' : ' {' . strlen($part->value) . '}') . "\r\n");
            $reply = $this->readLine();
            while (str_starts_with($reply, '* ')) {
                $reply = $this->readLine();
            }
            if (!str_starts_with($reply, '+')) {
                throw new RuntimeException('server refused the command: ' . trim(substr($reply, strlen($tag))));
            }
            $line = $part->value;
        }
        $this->write("$line\r\n");

        while (true) {
            $response = $this->readResponse();
            if (($response[0] ?? null) === '*') {
                $untagged[] = array_slice($response, 1);
            } elseif (($response[0] ?? null) === $tag) {
                if (strtoupper((string) $response[1]) !== 'OK') {
                    $name = $parts[0] instanceof Literal ? '' : strtok($parts[0], ' ');
                    $detail = implode(' ', array_filter(array_slice($response, 1), 'is_string'));
                    throw new RuntimeException("$name failed: $detail");
                }

                return $untagged;
            }
        }
    }

    private function write(string $data): void
    {
        for ($sent = 0; $sent < strlen($data); $sent += $written) {
            $written = fwrite($this->stream, substr($data, $sent));
            if (!$written) {
                throw new RuntimeException('connection lost');
            }
        }
    }

    private function readLine(): string
    {
        $line = fgets($this->stream);
        if ($line === false || !str_ends_with($line, "\n")) {
            throw new RuntimeException('connection lost or timed out');
        }

        return $line;
    }

    private function readResponse(): array
    {
        $text = '';
        $literals = [];
        while (preg_match('/\{(\d+)\}\r\n$/', $line = $this->readLine(), $m)) {
            $text .= substr($line, 0, -strlen($m[0])) . "\x01";
            $data = '';
            while (strlen($data) < (int) $m[1]) {
                $chunk = fread($this->stream, (int) $m[1] - strlen($data));
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('connection lost or timed out');
                }
                $data .= $chunk;
            }
            $literals[] = $data;
        }

        return self::tokenize($text . rtrim($line, "\r\n"), $literals);
    }

    /** Parenthesized lists become nested arrays; \x01 marks where a literal goes. */
    public static function tokenize(string $text, array $literals = []): array
    {
        preg_match_all('/[()]|"(?:\\\\.|[^"\\\\])*"|\x01|[^\s()"\x01\[]*\[[^\]]*\][^\s()"\x01]*|[^\s()"\x01]+/', $text, $matches);
        $stack = [[]];
        foreach ($matches[0] as $token) {
            if ($token === '(') {
                $stack[] = [];
                continue;
            }
            if ($token === ')' && count($stack) > 1) {
                $token = array_pop($stack);
            } elseif ($token === "\x01") {
                $token = array_shift($literals);
            } elseif ($token[0] === '"') {
                $token = preg_replace('/\\\\(.)/', '$1', substr($token, 1, -1));
            }
            $stack[count($stack) - 1][] = $token;
        }

        return $stack[0];
    }
}

/** Mailbox name as a quoted command argument. */
function quoteMailbox(string $name): string
{
    if (preg_match('/[\r\n\0]/', $name)) {
        throw new RuntimeException('invalid folder name');
    }

    return '"' . addcslashes($name, '"\\') . '"';
}

/** Converts an Evolution folder path to the name used by the server. */
function serverFolder(string $path, string $delimiter): string
{
    return mb_convert_encoding(str_replace('/', $delimiter, $path), 'UTF7-IMAP', 'UTF-8');
}

/* ---------------------------------------------------------------- applying */

/** @return array{delimiter:string,names:array<string,true>,trash:?string} */
function listFolders(Imap $imap): array
{
    $folders = ['delimiter' => '/', 'names' => [], 'trash' => null];
    foreach ($imap->command('LIST "" "*"') as $response) {
        if (strtoupper((string) $response[0]) !== 'LIST') {
            continue;
        }
        [, $attributes, $delimiter, $name] = $response;
        $attributes = array_map('strtolower', $attributes);
        if ($delimiter !== 'NIL') {
            $folders['delimiter'] = $delimiter;
        }
        if (!array_intersect($attributes, ['\\noselect', '\\nonexistent'])) {
            $folders['names'][strcasecmp($name, 'INBOX') === 0 ? 'INBOX' : $name] = true;
            if (in_array('\\trash', $attributes, true)) {
                $folders['trash'] = $name;
            }
        }
    }

    return $folders;
}

/** Server name of the Trash folder, null if there is none. */
function trashFolder(array $folders, array $account): ?string
{
    return $account['trash'] !== null
        ? serverFolder($account['trash'], $folders['delimiter'])
        : ($folders['trash'] ?? (isset($folders['names']['Trash']) ? 'Trash' : null));
}

/** @return array<string,mixed> FETCH items by upper-case name */
function fetchItems(array $list): array
{
    $items = [];
    for ($i = 0; $i + 1 < count($list); $i += 2) {
        $key = strtoupper($list[$i]);
        $items[str_starts_with($key, 'BODY[') ? 'HEADERS' : $key] = $list[$i + 1];
    }

    return $items;
}

/** @return list<array{0:string,1:string}> */
function parseHeaders(string $block): array
{
    $headers = [];
    foreach (preg_split('/\r?\n/', preg_replace('/\r?\n(?=[ \t])/', '', $block)) as $line) {
        if (str_contains($line, ':')) {
            $headers[] = explode(':', $line, 2);
        }
    }

    return $headers;
}

function hasAttachment(array $structure): bool
{
    foreach ($structure as $item) {
        if (is_array($item) ? hasAttachment($item) : strcasecmp($item, 'attachment') === 0) {
            return true;
        }
    }

    return false;
}

/**
 * @param callable(string):void $log
 * @return array{checked:int,changed:int,failed:int}
 */
function applyRules(Imap $imap, array $rules, array $account, bool $dryRun, callable $log): array
{
    $summary = ['checked' => 0, 'changed' => 0, 'failed' => 0];
    if (!$rules) {
        return $summary;
    }

    $folders = listFolders($imap);
    $source = serverFolder($account['folder'], $folders['delimiter']);
    $trash = trashFolder($folders, $account);

    // every problem must show up before the first message is touched
    $required = [$source];
    $fields = ['FROM', 'TO', 'CC', 'SUBJECT', 'DATE'];
    $moves = $structure = false;
    foreach ($rules as $rule) {
        foreach ($rule['actions'] as $action) {
            if (isset($action['values']['folder'])) {
                $required[] = serverFolder($action['values']['folder']['path'], $folders['delimiter']);
                $moves = $moves || $action['name'] === 'move-to-folder';
            }
            if ($action['name'] === 'delete') {
                $required[] = $trash ?? throw new RuntimeException('no Trash folder found: set "trash" in the accounts file');
                $moves = true;
            }
        }
        foreach ($rule['conditions'] as $condition) {
            $structure = $structure || $condition['name'] === 'attachments';
            if ($condition['name'] === 'header') {
                $field = strtoupper($condition['values']['header-field']);
                if (!preg_match('/^[!-9;-~]+$/', $field) || strpbrk($field, '()"{}[]\\%*') !== false) {
                    throw new RuntimeException("invalid header name: $field");
                }
                $fields[] = $field;
            }
        }
    }
    $missing = array_filter(array_unique($required), fn (string $name) => !isset($folders['names'][$name]));
    if ($missing) {
        throw new RuntimeException('folders not found on the server: ' . implode(', ', $missing));
    }
    $canMove = in_array('MOVE', $imap->capabilities, true);
    if ($moves && !$canMove && !in_array('UIDPLUS', $imap->capabilities, true)) {
        throw new RuntimeException('the server supports neither MOVE nor UIDPLUS: messages cannot be moved safely');
    }

    $imap->command(($dryRun ? 'EXAMINE ' : 'SELECT ') . quoteMailbox($source));

    $search = function (string ...$criteria) use ($imap): array {
        $uids = [];
        foreach ($imap->command(...$criteria) as $response) {
            if (strtoupper((string) $response[0]) === 'SEARCH') {
                array_push($uids, ...array_map('intval', array_filter(array_slice($response, 1), 'ctype_digit')));
            }
        }

        return $uids;
    };
    $uids = $search('UID SEARCH UNDELETED');

    $bodies = [];
    $bodyMatches = function (string $word) use ($imap, &$bodies): array {
        if (!isset($bodies[$word])) {
            $found = [];
            foreach ($imap->command('UID SEARCH CHARSET UTF-8 BODY', new Literal($word)) as $response) {
                if (strtoupper((string) $response[0]) === 'SEARCH') {
                    $found += array_flip(array_map('intval', array_slice($response, 1)));
                }
            }
            $bodies[$word] = $found;
        }

        return $bodies[$word];
    };

    $items = 'UID FLAGS RFC822.SIZE BODY.PEEK[HEADER.FIELDS (' . implode(' ', array_unique($fields)) . ')]'
        . ($structure ? ' BODYSTRUCTURE' : '');

    foreach (array_chunk($uids, 200) as $chunk) {
        foreach ($imap->command('UID FETCH ' . implode(',', $chunk) . " ($items)") as $response) {
            if (strtoupper((string) ($response[1] ?? '')) !== 'FETCH') {
                continue;
            }
            $data = fetchItems($response[2]);
            if (!isset($data['UID'], $data['HEADERS'])) {
                continue;
            }
            $message = [
                'uid' => (int) $data['UID'],
                'flags' => array_map('strtolower', $data['FLAGS'] ?? []),
                'size' => (int) ($data['RFC822.SIZE'] ?? 0),
                'headers' => parseHeaders($data['HEADERS'] === 'NIL' ? '' : $data['HEADERS']),
                'attachments' => hasAttachment($data['BODYSTRUCTURE'] ?? []),
            ];
            $summary['checked']++;

            try {
                $changed = processMessage(
                    $imap,
                    $rules,
                    $message,
                    fn (string $word) => isset($bodyMatches($word)[$message['uid']]),
                    ['source' => $source, 'trash' => $trash, 'delimiter' => $folders['delimiter'], 'move' => $canMove],
                    $dryRun,
                    $log,
                );
                $summary['changed'] += $changed ? 1 : 0;
            } catch (RuntimeException $e) {
                $summary['failed']++;
                fwrite(STDERR, "{$account['name']}: message UID {$message['uid']}: {$e->getMessage()}\n");
            }
        }
    }

    return $summary;
}

/** Runs the rules in order on one message and returns whether anything had to change. */
function processMessage(
    Imap $imap,
    array $rules,
    array $message,
    callable $bodyContains,
    array $context,
    bool $dryRun,
    callable $log,
): bool {
    $uid = $message['uid'];
    $subject = '';
    foreach ($message['headers'] as [$name, $value]) {
        if (strtolower($name) === 'subject') {
            // control characters in a subject must not reach the terminal
            $subject = preg_replace('/[\x00-\x1f\x7f]+/', ' ', toUtf8(decodeHeader(trim($value))));
            break;
        }
    }
    $changed = false;
    $report = function (string $what, string $rule) use (&$changed, $log, $uid, $subject, $dryRun): void {
        $changed = true;
        $log(($dryRun ? '[dry-run] ' : '') . "UID $uid \"$subject\": $what (rule \"$rule\")");
    };
    $run = function (string ...$command) use ($imap, $dryRun): void {
        if (!$dryRun) {
            $imap->command(...$command);
        }
    };
    $move = function (string $target) use ($run, $context, $uid): void {
        if ($context['move']) {
            $run("UID MOVE $uid " . quoteMailbox($target));
            return;
        }
        // each step runs only if the previous one succeeded
        $run("UID COPY $uid " . quoteMailbox($target));
        $run("UID STORE $uid +FLAGS.SILENT (\\Deleted)");
        $run("UID EXPUNGE $uid");
    };

    foreach ($rules as $rule) {
        if (!ruleMatches($rule, $message, $bodyContains)) {
            continue;
        }
        foreach ($rule['actions'] as ['name' => $name, 'values' => $values]) {
            $target = isset($values['folder']) ? serverFolder($values['folder']['path'], $context['delimiter']) : null;
            switch ($name) {
                case 'set-status':
                case 'unset-status':
                case 'label':
                    $flag = $name === 'label' ? '$Label' . $values['label'] : FLAGS[$values['flag']];
                    if (!preg_match('/^\\\\?[^\s(){}%*"\\\\\]]+$/', $flag)) {
                        throw new RuntimeException("invalid label: $flag");
                    }
                    $set = $name !== 'unset-status';
                    if (in_array(strtolower($flag), $message['flags'], true) !== $set) {
                        $report(($set ? 'set ' : 'remove ') . $flag, $rule['title']);
                        $run("UID STORE $uid " . ($set ? '+' : '-') . "FLAGS.SILENT ($flag)");
                        $message['flags'] = $set
                            ? [...$message['flags'], strtolower($flag)]
                            : array_values(array_diff($message['flags'], [strtolower($flag)]));
                    }
                    break;
                case 'copy-to-folder':
                    // the keyword prevents another copy on the next run
                    $marker = 'tb2e-copied-' . hash('crc32b', $target);
                    if ($target !== $context['source'] && !in_array($marker, $message['flags'], true)) {
                        $report("copy to {$values['folder']['path']}", $rule['title']);
                        $run("UID STORE $uid +FLAGS.SILENT ($marker)");
                        try {
                            $run("UID COPY $uid " . quoteMailbox($target));
                        } catch (RuntimeException $e) {
                            $run("UID STORE $uid -FLAGS.SILENT ($marker)");
                            throw $e;
                        }
                        $message['flags'][] = $marker;
                    }
                    break;
                case 'move-to-folder':
                    if ($target !== $context['source']) {
                        $report("move to {$values['folder']['path']}", $rule['title']);
                        $move($target);
                        return true;
                    }
                    break;
                case 'delete':
                    if ($context['trash'] !== $context['source']) {
                        $report('move to Trash', $rule['title']);
                        $move($context['trash']);
                        return true;
                    }
                    break;
                case 'stop':
                    return $changed;
            }
        }
    }

    return $changed;
}

/* ---------------------------------------------------------------- command line */

/** @return array{filters:?string,accounts:list<array>} */
function loadAccounts(string $file): array
{
    $ini = is_file($file) ? parse_ini_file($file, true, INI_SCANNER_RAW) : false;
    if ($ini === false) {
        throw new RuntimeException("cannot read the accounts file $file (see apply-rules.example.ini)");
    }

    $accounts = [];
    foreach ($ini as $name => $section) {
        if (!is_array($section)) {
            continue;
        }
        if (isset($section['password'])) {
            throw new RuntimeException("[$name]: passwords do not go in this file, use password_env");
        }
        foreach (['host', 'user', 'folder_uid'] as $key) {
            if (($section[$key] ?? '') === '') {
                throw new RuntimeException("[$name]: \"$key\" is missing");
            }
        }
        $security = strtolower($section['security'] ?? 'ssl');
        if (!in_array($security, ['ssl', 'starttls', 'none'], true)) {
            throw new RuntimeException("[$name]: security must be ssl, starttls or none");
        }
        $accounts[] = [
            'name' => (string) $name,
            'host' => $section['host'],
            'port' => (int) ($section['port'] ?? ($security === 'ssl' ? 993 : 143)),
            'security' => $security,
            'user' => $section['user'],
            'folder_uid' => $section['folder_uid'],
            'folder' => $section['folder'] ?? 'INBOX',
            'trash' => $section['trash'] ?? null,
            'password_env' => $section['password_env'] ?? null,
            'rules' => (array) ($section['rules'] ?? []),
        ];
    }
    if (!$accounts) {
        throw new RuntimeException("no account sections in $file");
    }

    return ['filters' => $ini['filters'] ?? null, 'accounts' => $accounts];
}

function readPassword(array $account): string
{
    $variable = $account['password_env'];
    if ($variable !== null && ($password = getenv($variable)) !== false && $password !== '') {
        return $password;
    }
    if (!stream_isatty(STDIN)) {
        throw new RuntimeException('no password: set the environment variable ' . ($variable ?? 'named by password_env'));
    }

    fwrite(STDERR, "Password for {$account['user']} on {$account['host']}: ");
    $state = trim((string) shell_exec('stty -g'));
    shell_exec('stty -echo');
    try {
        return rtrim((string) fgets(STDIN), "\r\n");
    } finally {
        shell_exec('stty ' . escapeshellarg($state));
        fwrite(STDERR, "\n");
    }
}

function applyMain(array $argv): int
{
    $config = rtrim((string) getenv('HOME'), '/') . '/.config/tb2evolution/accounts.ini';
    $filters = $folder = null;
    $only = [];
    $dryRun = $quiet = $verbose = false;

    $arguments = array_slice($argv, 1);
    while (($argument = array_shift($arguments)) !== null) {
        $value = function () use (&$arguments, $argument): string {
            return array_shift($arguments) ?? throw new RuntimeException("missing value after $argument");
        };
        switch ($argument) {
            case '-h': case '--help': echo APPLY_HELP; return 0;
            case '-c': case '--config': $config = $value(); break;
            case '-f': case '--filters': $filters = $value(); break;
            case '-a': case '--account': $only[] = $value(); break;
            case '--folder': $folder = $value(); break;
            case '-n': case '--dry-run': $dryRun = true; break;
            case '-q': case '--quiet': $quiet = true; break;
            case '-v': case '--verbose': $verbose = true; break;
            default: throw new RuntimeException("unknown option: $argument (see --help)");
        }
    }

    $settings = loadAccounts($config);
    $unknown = array_diff($only, array_column($settings['accounts'], 'name'));
    if ($unknown) {
        throw new RuntimeException('unknown account: ' . implode(', ', $unknown));
    }

    // prevents cron runs from overlapping
    $lock = fopen($config, 'r');
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        if ($verbose) {
            echo "Another run is still in progress.\n";
        }
        return 0;
    }

    $filters ??= $settings['filters'] ?? throw new RuntimeException('no rules file: set "filters" or use --filters');
    $xml = @file_get_contents($filters);
    if ($xml === false) {
        throw new RuntimeException("cannot read $filters");
    }
    $rules = loadRules($xml);

    $status = 0;
    foreach ($settings['accounts'] as $account) {
        if ($only && !in_array($account['name'], $only, true)) {
            continue;
        }
        $account['folder'] = $folder ?? $account['folder'];
        try {
            $selected = rulesForAccount($rules, $account);
            if ($verbose) {
                echo "{$account['name']}: " . count($selected) . ' rules: ' . implode(', ', array_column($selected, 'title')) . "\n";
            }
            if (!$selected) {
                continue;
            }
            $imap = new Imap();
            $imap->connect($account['host'], $account['port'], $account['security']);
            $imap->login($account['user'], readPassword($account));
            $summary = applyRules($imap, $selected, $account, $dryRun, function (string $line) use ($account, $quiet): void {
                if (!$quiet) {
                    echo "{$account['name']}: $line\n";
                }
            });
            $imap->command('LOGOUT');
            if ($verbose) {
                echo "{$account['name']}: {$summary['checked']} checked, {$summary['changed']} "
                    . ($dryRun ? 'would change' : 'changed') . ", {$summary['failed']} failed\n";
            }
            $status = $summary['failed'] ? 1 : $status;
        } catch (RuntimeException $e) {
            fwrite(STDERR, "{$account['name']}: {$e->getMessage()}\n");
            $status = 1;
        }
    }

    return $status;
}

// tests and apply-retention.php define a constant to load the functions only
if (PHP_SAPI === 'cli' && !defined('TB2EVOLUTION_TEST') && !defined('TB2EVOLUTION_LIBRARY')) {
    try {
        exit(applyMain($_SERVER['argv']));
    } catch (RuntimeException $e) {
        fwrite(STDERR, "Error: {$e->getMessage()}\n");
        exit(1);
    }
}
