# tb2evolution

[English](README.md)

Tre strumenti a riga di comando:

- `tb2evolution.php` converte i filtri messaggi di Thunderbird (`msgFilterRules.dat`) nel formato di Evolution (`filters.xml`);
- `apply-rules.php` accede ai server IMAP e [applica le regole di un `filters.xml`](#applicare-le-regole-sul-server);
- `apply-retention.php` [elimina i messaggi vecchi](#conservazione) dalle cartelle IMAP.

## Requisiti

PHP 8.1 o successivo con l'estensione `dom`. I due strumenti IMAP richiedono anche `iconv`, `mbstring` e `openssl`; l'estensione `imap` non è usata.

## Uso

```bash
./tb2evolution.php -o filters.xml   # anteprima, dal profilo predefinito di Thunderbird
evolution --quit
./tb2evolution.php --install        # unisce in ~/.config/evolution/mail/filters.xml
```

Si possono indicare un profilo o singoli file `msgFilterRules.dat` come argomenti.

| Opzione | Effetto |
|---|---|
| `-o`, `--output FILE` | scrive il risultato in `FILE` (predefinito: stdout) |
| `-i`, `--install` | unisce ai filtri di Evolution, con backup del file esistente |
| `-m`, `--map utente@server=UID` | associa un account Thunderbird a un account Evolution (`local` = Sul computer locale) |
| `-h`, `--help` | mostra l'aiuto |

Gli account vengono associati automaticamente per server e utente, quindi vanno prima configurati in Evolution.
L'UID di un account è il nome del suo file in `~/.config/evolution/sources/`, senza `.source`.

In installazione, una regola con lo stesso titolo e la stessa origine di una esistente la sostituisce.

## Regole di conversione

- Dopo "sposta" o "elimina" viene aggiunto "interrompi elaborazione", come fa Thunderbird.
- "A" controlla solo il campo To, non anche Cc.
- Stato ed etichette vengono applicati prima dello spostamento.
- Se una condizione non è convertibile, un filtro "tutte le condizioni" viene scartato; in un filtro "almeno una" viene ignorata solo quella condizione.
- I filtri solo manuali vengono creati disattivati.
- Ogni problema viene segnalato con un avviso su stderr.

## Limiti

- In Thunderbird un filtro vale per un solo account; in Evolution vale per la posta di tutti gli account.
- "Cambia priorità", etichette personalizzate, risposte automatiche, inoltri e azioni sul server POP3 non vengono convertiti.

## Applicare le regole sul server

```bash
mkdir -p ~/.config/tb2evolution
cp apply-rules.example.ini ~/.config/tb2evolution/accounts.ini   # poi modificalo
./apply-rules.php --dry-run -v    # mostra cosa succederebbe
./apply-rules.php                 # lo esegue
```

Non serve che Evolution o Thunderbird siano installati. `./apply-rules.php --help` elenca tutte le opzioni.

### File degli account

C'è una sezione per account, vedi [apply-rules.example.ini](apply-rules.example.ini). `folder_uid` è la parte dopo `folder://` negli URI delle cartelle di `filters.xml`.

- Un account esegue le regole che spostano o copiano nelle sue cartelle.
- Una regola senza cartella di destinazione (solo elimina o contrassegna) viene eseguita solo sugli account che ne indicano il titolo in `rules[]`.

### Password e cron

La password viene letta dalla variabile d'ambiente indicata da `password_env`, altrimenti viene chiesta sul terminale. Non è accettata nel file degli account.

Cron non può chiederla, quindi per le esecuzioni automatiche la variabile deve essere impostata, per esempio da un file leggibile solo da te (`chmod 600`). In questo caso la password è salvata in chiaro su disco.

```bash
# ~/.config/tb2evolution/env
export MAIL_PASSWORD_WORK='segreta'
```

```cron
*/10 * * * * . $HOME/.config/tb2evolution/env && php /percorso/di/tb2evolution/apply-rules.php -q
```

Con `-q` vengono stampati solo gli errori; senza, cron invia per mail anche ogni azione. Un'esecuzione termina senza fare nulla se la precedente è ancora in corso.

### Comportamento

- A ogni esecuzione vengono controllati tutti i messaggi della cartella (predefinita: INBOX), non solo quelli nuovi. Un messaggio che vi riporti, o a cui togli il contrassegno, viene elaborato di nuovo.
- "Elimina" sposta il messaggio nel cestino.
- Un messaggio viene copiato una sola volta: viene marcato con una parola chiave `tb2e-copied-…`.
- Le regole disattivate e quelle in uscita sono ignorate. Una condizione o azione non supportata (come eseguire un programma, inoltrare o riprodurre un suono) ferma l'esecuzione prima di qualsiasi modifica.
- Le cartelle mancanti vengono rilevate prima di toccare i messaggi dell'account.
- "Il corpo contiene" usa la ricerca del server IMAP, i cui risultati possono differire da quelli di Evolution.
- L'accesso avviene solo con password: gli account che richiedono OAuth2 non sono supportati.

## Conservazione

`apply-retention.php` elimina i messaggi più vecchi di un certo numero di giorni. Prende server e accesso dal file degli account qui sopra e le regole da un secondo file:

```bash
cp apply-retention.example.ini ~/.config/tb2evolution/retention.ini   # poi modificalo
./apply-retention.php --dry-run -v    # elenca cosa verrebbe eliminato
./apply-retention.php                 # elimina
```

```ini
[acortech]                ; una sezione di accounts.ini
rule[] = "30 INBOX/Cron"  ; giorni, poi cartella
rule[] = "60 Trash"
```

- I messaggi vecchi vengono spostati nel cestino. Una regola su `Trash`, il cestino dell'account, li elimina **definitivamente**.
- L'età si conta da quando il server ha ricevuto il messaggio, non da quando è arrivato nella cartella. Con le regole qui sopra, un messaggio che ha già più di 60 giorni quando arriva nel cestino viene distrutto dall'esecuzione successiva.
- I messaggi non letti non vengono mai eliminati. Quelli contrassegnati sì.
- Le sottocartelle non sono incluse: ogni cartella richiede la sua regola.

Si esegue da cron come `apply-rules.php`, per esempio una volta al giorno:

```cron
30 3 * * * . $HOME/.config/tb2evolution/env && php /percorso/di/tb2evolution/apply-retention.php -q
```

## Test

```bash
composer test
```

## Licenza

[MIT](LICENSE)
