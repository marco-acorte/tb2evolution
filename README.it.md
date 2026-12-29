# tb2evolution

[English](README.md)

Converte i filtri messaggi di Thunderbird (`msgFilterRules.dat`) nel formato di Evolution (`filters.xml`).

## Requisiti

PHP 8.1 o successivo con l'estensione `dom`.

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

## Test

```bash
composer test
```

## Licenza

[MIT](LICENSE)
