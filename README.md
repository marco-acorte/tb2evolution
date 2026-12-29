# tb2evolution

[Italiano](README.it.md)

Three command line tools:

- `tb2evolution.php` converts Thunderbird message filters (`msgFilterRules.dat`) to the Evolution format (`filters.xml`);
- `apply-rules.php` logs in to IMAP servers and [applies the rules of a `filters.xml`](#applying-the-rules-on-the-server);
- `apply-retention.php` [deletes old messages](#retention) from IMAP folders.

## Requirements

PHP 8.1 or later with the `dom` extension. The two IMAP tools also need `iconv`, `mbstring` and `openssl`; the `imap` extension is not used.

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

## Applying the rules on the server

```bash
mkdir -p ~/.config/tb2evolution
cp apply-rules.example.ini ~/.config/tb2evolution/accounts.ini   # then edit it
./apply-rules.php --dry-run -v    # shows what would happen
./apply-rules.php                 # does it
```

Neither Evolution nor Thunderbird has to be installed. Run `./apply-rules.php --help` for all the options.

### Accounts file

There is one section per account, see [apply-rules.example.ini](apply-rules.example.ini). `folder_uid` is the part after `folder://` in the folder URIs of `filters.xml`.

- An account runs the rules that move or copy into its own folders.
- A rule without a target folder (delete or flag only) runs only on the accounts that list its title in `rules[]`.

### Passwords and cron

The password is read from the environment variable named by `password_env`, otherwise it is asked for on the terminal. It is not accepted in the accounts file.

Cron cannot prompt, so for unattended runs the variable must be set, for example from a file readable only by you (`chmod 600`). Note that the password is then stored in clear text on disk.

```bash
# ~/.config/tb2evolution/env
export MAIL_PASSWORD_WORK='secret'
```

```cron
*/10 * * * * . $HOME/.config/tb2evolution/env && php /path/to/tb2evolution/apply-rules.php -q
```

With `-q` only errors are printed; without it, cron also mails every action. A run exits without doing anything while the previous one is still in progress.

### Behaviour

- All messages of the folder (INBOX by default) are checked at every run, not only new ones. A message you move back to it, or unflag, is processed again.
- "Delete" moves the message to the Trash folder.
- A message is copied only once: it is marked with a `tb2e-copied-…` keyword.
- Disabled and outgoing rules are ignored. An unsupported condition or action (such as running a program, forwarding or playing a sound) stops the run before anything is changed.
- Missing folders are detected before any message of the account is touched.
- "Body contains" uses the search of the IMAP server, whose results can differ from those of Evolution.
- Login is by password only: accounts that require OAuth2 are not supported.

## Retention

`apply-retention.php` deletes the messages that are older than a given number of days. It takes host and login from the accounts file above and the rules from a second file:

```bash
cp apply-retention.example.ini ~/.config/tb2evolution/retention.ini   # then edit it
./apply-retention.php --dry-run -v    # lists what would be deleted
./apply-retention.php                 # deletes it
```

```ini
[acortech]                ; a section of accounts.ini
rule[] = "30 INBOX/Cron"  ; days, then folder
rule[] = "60 Trash"
```

- Old messages are moved to Trash. A rule on `Trash`, the Trash folder of the account, deletes them **permanently**.
- The age counts from the date the server received the message, not from when it reached the folder. With the rules above, a message that is already more than 60 days old when it gets to Trash is destroyed by the next run.
- Unread messages are never deleted. Flagged ones are.
- Subfolders are not included: each folder needs its own rule.

It runs from cron like `apply-rules.php`, for example once a day:

```cron
30 3 * * * . $HOME/.config/tb2evolution/env && php /path/to/tb2evolution/apply-retention.php -q
```

## Tests

```bash
composer test
```

## License

[MIT](LICENSE)
