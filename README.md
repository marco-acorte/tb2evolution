# tb2evolution

[Italiano](README.it.md)

Converts Thunderbird message filters (`msgFilterRules.dat`) to the Evolution format (`filters.xml`).

## Requirements

PHP 8.1 or later with the `dom` extension.

## Usage

```bash
./tb2evolution.php -o filters.xml   # preview, from the default Thunderbird profile
evolution --quit
./tb2evolution.php --install        # merges into ~/.config/evolution/mail/filters.xml
```

You can pass a profile directory or individual `msgFilterRules.dat` files as arguments.

| Option | Effect |
|---|---|
| `-o`, `--output FILE` | writes the result to `FILE` (default: stdout) |
| `-i`, `--install` | merges into the Evolution filters, backing up the existing file |
| `-m`, `--map user@server=UID` | maps a Thunderbird account to an Evolution account (`local` = On This Computer) |
| `-h`, `--help` | shows the help |

Accounts are matched automatically by server and user, so set them up in Evolution first.
The UID of an account is the name of its file in `~/.config/evolution/sources/`, without `.source`.

When installing, a rule with the same title and source as an existing one replaces it.

## Conversion rules

- "Stop Processing" is added after "move" or "delete", as Thunderbird does.
- "To" checks the To field only, not Cc.
- Status and labels are applied before the message is moved.
- If a condition cannot be converted, a "match all" filter is skipped entirely; in a "match any" filter only that condition is ignored.
- Manual-only filters are created disabled.
- Every problem is reported as a warning on stderr.

## Limitations

- A Thunderbird filter applies to a single account; in Evolution it applies to the mail of all accounts.
- "Change priority", custom tags, automatic replies, forwarding and POP3 server actions are not converted.

## Tests

```bash
composer test
```

## License

[MIT](LICENSE)
