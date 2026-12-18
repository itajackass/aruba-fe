# itajackass/aruba-fe

Client PHP per le **API v2 di Fatturazione Elettronica di Aruba**
([documentazione ufficiale](https://fatturazioneelettronica.aruba.it/apidoc/v2/docs.html)).

Con questo package un gestionale PHP può:

- inviare le fatture allo SdI tramite Aruba (XML da firmare o già firmato);
- leggere lo stato e le notifiche SdI delle fatture inviate;
- scaricare le fatture ricevute dai fornitori;
- mandare l'esito committente (accettazione o rifiuto) per le fatture ricevute dalla Pubblica Amministrazione;
- simulare lo SdI nell'ambiente demo di Aruba, per le prove.

Il package non salva niente da solo, né su database né su file: restituisce i dati e lascia a te dove conservarli.

> Package non ufficiale: non è un prodotto di Aruba S.p.A. e non è collegato ad Aruba.

## Indice

- [Requisiti](#requisiti)
- [Installazione](#installazione)
- [Primi passi](#primi-passi)
- [Il token di accesso](#il-token-di-accesso)
- [Inviare una fattura](#inviare-una-fattura)
- [Stato e notifiche di una fattura inviata](#stato-e-notifiche-di-una-fattura-inviata)
- [Scaricare le fatture ricevute](#scaricare-le-fatture-ricevute)
- [Esito committente](#esito-committente)
- [Ambiente demo e simulatore SdI](#ambiente-demo-e-simulatore-sdi)
- [Errori](#errori)
- [Limiti di Aruba](#limiti-di-aruba)
- [Opzioni del client](#opzioni-del-client)
- [Tutti i metodi](#tutti-i-metodi)
- [Dettagli tecnici](#dettagli-tecnici)
- [Avvertenze](#avvertenze)
- [Test](#test)
- [Licenza](#licenza)

## Requisiti

- PHP 8.0 o superiore
- estensioni `curl` e `json`
- un account Aruba Fatturazione Elettronica con accesso alle API (le credenziali sono quelle del servizio, non della
  PEC)

Nessun'altra dipendenza.

## Installazione

```bash
composer require itajackass/aruba-fe
```

Senza Composer basta includere il file `autoload.php` del package:

```php
require '/percorso/aruba-fe/autoload.php';
```

## Primi passi

```php
use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;

require 'vendor/autoload.php';

// Ambiente::DEMO per le prove, Ambiente::PRODUZIONE per il lavoro vero
$client = new Client('utente-aruba', 'password-aruba', Ambiente::DEMO);

$account = $client->account()->userInfo();

echo $account['userDescription'] . ' - P.IVA ' . $account['vatCode'];
```

Il client fa il login da solo alla prima chiamata. Tutte le risposte sono gli array di Aruba così come arrivano, con i
nomi dei campi della documentazione ufficiale.

## Il token di accesso

Al login Aruba restituisce un **token** che vale 30 minuti. Aruba permette un solo login al minuto per indirizzo IP:
se il tuo script crea un client nuovo a ogni esecuzione (una pagina, un cron) e fa ogni volta il login, presto riceve
l'errore 429.

La soluzione è salvare il token e ripassarlo al client la volta dopo. Il package:

- riusa il token che gli passi con l'opzione `token` finché è valido, poi lo rinnova da solo;
- fa un nuovo login solo se il token manca o non è più rinnovabile;
- ogni volta che ottiene un token nuovo (login o rinnovo) chiama la tua funzione `quando_cambia_token` e le passa
  quel token nuovo, che sostituisce quello di partenza: è lui che va salvato. Finché il token di partenza è valido la
  funzione non viene chiamata.

### Com'è fatto un `Token`

Un token non è una stringa sola: sono tre informazioni, e per riusarlo servono tutte.

| Dato            | Metodo            | A cosa serve                                                                       |
| --------------- | ----------------- | ---------------------------------------------------------------------------------- |
| access token    | `accessToken()`   | la chiave mandata ad Aruba a ogni chiamata; vale 30 minuti                         |
| refresh token   | `refreshToken()`  | serve a ottenere un access token nuovo senza la password, fino a 30 minuti dopo la scadenza |
| scadenza        | `scadenza()`      | quando scade l'access token (`DateTimeImmutable` in UTC): il package lo rinnova poco prima |

Per salvarlo, `$token->toArray()` restituisce un array di tre stringhe:

```php
$dati = $token->toArray();

// $dati contiene:
[
    'access_token'  => 'eyJhbGciOiJIUzI1NiIs...',
    'refresh_token' => '8f2c1d0b7a...',
    'scadenza'      => '2026-12-18 16:42:10',   // formato Token::FORMATO_SCADENZA (Y-m-d H:i:s), in UTC
];
```

`Token::daArray($array)` fa il contrario: riceve lo stesso array e restituisce il `Token`, oppure `null` se manca
l'access token o la scadenza non si legge (in quel caso il client fa un nuovo login). Le chiavi sono sempre quelle tre:
puoi salvarle come preferisci (un file, tre colonne di una tabella, una sessione) purché tu le rimetta nell'array con
gli stessi nomi.

### Esempio: il token in un file

Il caso più semplice è un file di testo con l'array scritto in JSON. Il file contiene una riga così:

```json
{"access_token":"eyJhbGciOiJIUzI1NiIs...","refresh_token":"8f2c1d0b7a...","scadenza":"2026-12-18 16:42:10"}
```

`json_encode()` trasforma l'array in questo testo e `json_decode(..., true)` lo ritrasforma in array:

```php
use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;
use Itajackass\ArubaFe\Token;

// fuori dalla cartella pubblica del sito: il token dà accesso alle fatture
$fileToken = '/percorso/privato/aruba-token.json';

$tokenSalvato = null;
if (is_file($fileToken)) {
    $tokenSalvato = Token::daArray(json_decode(file_get_contents($fileToken), true) ?: []);
}

$client = new Client('utente-aruba', 'password-aruba', Ambiente::PRODUZIONE, [
    'token' => $tokenSalvato,   // null: il client farà il login
    'quando_cambia_token' => function (Token $tokenNuovo) use ($fileToken) {
        // $tokenNuovo lo passa il client: è il token appena ottenuto con un login o un rinnovo
        file_put_contents($fileToken, json_encode($tokenNuovo->toArray()), LOCK_EX);
    },
]);
```

### Esempio: il token in una tabella

```php
// lettura: le tre colonne, con i nomi che vuole Token::daArray()
$riga = $pdo->query('SELECT access_token, refresh_token, scadenza FROM aruba_token WHERE id = 1')->fetch(PDO::FETCH_ASSOC);

$client = new Client('utente-aruba', 'password-aruba', Ambiente::PRODUZIONE, [
    'token' => $riga ? Token::daArray($riga) : null,
    'quando_cambia_token' => function (Token $tokenNuovo) use ($pdo) {
        // scrittura: una riga sola, sostituita a ogni login o rinnovo
        $dati = $tokenNuovo->toArray();
        $pdo->prepare('REPLACE INTO aruba_token (id, access_token, refresh_token, scadenza) VALUES (1, ?, ?, ?)')
            ->execute([$dati['access_token'], $dati['refresh_token'], $dati['scadenza']]);
    },
]);
```

La colonna `scadenza` può essere `DATETIME`: il formato `Y-m-d H:i:s` è quello di MySQL. Ricorda che è in UTC.

## Inviare una fattura

`carica()` riceve l'XML della fattura (FatturaPA) così com'è: la codifica in base64 la fa il package. Aruba firma il
file e lo trasmette allo SdI.

```php
use Itajackass\ArubaFe\Eccezioni\ErroreInvio;

$xml = file_get_contents('/percorso/IT01234567890_00001.xml');

try {
    $risposta = $client->fattureInviate()->carica($xml);

    // Il nome del file assegnato da Aruba (es. IT01879020517_aBcDe.xml.p7m): salvalo insieme alla fattura,
    // serve per leggerne lo stato e le notifiche.
    $nomeFileAruba = $risposta['uploadFileName'];

} catch (ErroreInvio $e) {
    // Aruba ha rifiutato il file nei controlli immediati: la fattura NON è partita
    echo 'Errore ' . $e->codiceAruba() . ': ' . $e->descrizioneAruba();
}
```

Codici di errore frequenti: `0092` XML non valido (schema), `0094` IdTrasmittente diverso da quello di Aruba
(IT01879020517), `0034` file già inviato.

Per un file già firmato (`.xml.p7m` CAdES o `.xml` XAdES) usa `caricaFirmata($contenutoBinario)`. Entrambi i metodi
rifiutano, senza chiamare Aruba, un file oltre 5 MB.

> **Attenzione**: con un client di produzione la fattura arriva davvero allo SdI e al cliente. Per le prove usa
> l'ambiente demo.

### Solo controlli: `dryRun`

Con `['dryRun' => true]` Aruba fa i controlli immediati (schema, IdTrasmittente...) ma **non manda la fattura allo
SdI**:

```php
try {
    $client->fattureInviate()->carica($xml, ['dryRun' => true]);
    // controlli superati
} catch (ErroreInvio $e) {
    // stessi codici di errore di un invio vero
}
```

Da sapere (confermato da Aruba):

- la fattura controllata compare comunque tra le inviate su Aruba, con stato **Inviata**, e ci resta per sempre: non
  esiste uno stato apposta per i controlli;
- la risposta contiene un `uploadFileName`: **non salvarlo** come riferimento della fattura, perché il suo stato non
  cambierà mai;
- nella demo un invio vero dello stesso file subito dopo il controllo è stato rifiutato con `0034` (file già inviato),
  mentre ore dopo è passato: se fai il controllo e poi l'invio, tieni conto di questo errore.

## Stato e notifiche di una fattura inviata

Con il nome del file restituito dall'invio basta una chiamata:

```php
$dettaglio = $client->fattureInviate()->dettaglio(
    ['filename' => $nomeFileAruba],
    ['includeFile' => false]    // non serve scaricare di nuovo il file
);

// un file può contenere più fatture: ognuna ha il suo stato
foreach ($dettaglio['invoices'] as $fattura) {
    echo $fattura['number'] . ' del ' . $fattura['invoiceDate'] . ': ' . $fattura['status'] . PHP_EOL;
}
```

Stati possibili: Presa in carico, Inviata, Errore elaborazione, Scartata, Non consegnata, Recapito impossibile,
Consegnata, Accettata, Rifiutata, Decorrenza termini.

Le notifiche dello SdI (RC ricevuta di consegna, NS scarto, MC mancata consegna, NE esito, DT decorrenza termini...):

```php
$risposta = $client->fattureInviate()->notifiche(['filename' => $nomeFileAruba]);

foreach ($risposta['notifications'] as $notifica) {
    echo $notifica['date'] . ' ' . $notifica['docType'] . ' ' . $notifica['result'] . PHP_EOL;
}

// il file XML di una notifica
$notifica = $client->fattureInviate()->dettaglioNotifica($risposta['notifications'][0]['filename']);
```

## Scaricare le fatture ricevute

La ricerca della v2 accetta al massimo **2 giorni** per volta (data di arrivo su Aruba). `cercaTutte()` divide da sola
un periodo qualsiasi in finestre di 2 giorni, legge tutte le pagine e restituisce i file uno alla volta. Ogni file
(lotto) può contenere una o più fatture dello stesso fornitore.

Un recupero periodico (per esempio un cron ogni 10 minuti) ha bisogno di ricordare **fin dove ha già controllato**,
per ripartire da lì la volta dopo. Per questo `cercaTutte()` chiama `quando_finestra_completata` ogni volta che ha
letto per intero una finestra, anche se vuota: è il momento giusto per salvare il punto raggiunto.

Esempio completo, con il punto raggiunto in un file JSON e le fatture salvate in una cartella:

```php
use Itajackass\ArubaFe\Eccezioni\ArubaException;
use Itajackass\ArubaFe\Eccezioni\LimiteChiamate;
use Itajackass\ArubaFe\Utilita;

$fileStato = '/percorso/privato/ricevute-stato.json';
$cartella  = '/percorso/privato/fatture-ricevute';

// fin dove ho già controllato (la prima volta: gli ultimi 30 giorni)
$stato = is_file($fileStato) ? json_decode(file_get_contents($fileStato), true) : [];
$da = new DateTimeImmutable($stato['controllate_fino_al'] ?? '-30 days');

$adesso = new DateTimeImmutable();

// Il punto salvato non va mai oltre "adesso meno un giorno": così l'ultimo giorno si ricontrolla a ogni giro e una
// fattura che Aruba rende visibile con qualche minuto di ritardo non va persa.
$limite = $adesso->modify('-1 day');

$ricevute = $client->fattureRicevute();

$filtri = [
    // obbligatori per gli account Premium (più aziende): la partita IVA dell'azienda che riceve
    'receiverCountry' => 'IT',
    'receiverVatcode' => '01234567890',
];

$opzioni = [
    'quando_finestra_completata' => function (DateTimeImmutable $fine) use ($fileStato, $limite) {
        $punto = $fine < $limite ? $fine : $limite;
        file_put_contents($fileStato, json_encode(['controllate_fino_al' => $punto->format(DATE_ATOM)]), LOCK_EX);
    },
];

try {
    foreach ($ricevute->cercaTutte($da, $adesso, $filtri, $opzioni) as $lotto) {

        // già scaricato in un giro precedente: nessuna chiamata
        $destinazione = $cartella . '/' . $lotto['id'] . '.xml';
        if (is_file($destinazione)) {
            continue;
        }

        // nella ricerca il file non c'è: si chiede con il dettaglio
        $dettaglio = $ricevute->dettaglio(['id' => $lotto['id']], ['includeUnsignedFile' => true]);

        // unsignedFile: l'XML senza firma anche quando il fornitore ha mandato un .p7m
        $base64 = !empty($dettaglio['unsignedFile']) ? $dettaglio['unsignedFile'] : $dettaglio['file'];

        file_put_contents($destinazione, Utilita::decodificaFile($base64));

        echo 'Scaricata ' . $lotto['filename'] . ' da ' . $lotto['sender']['description'] . PHP_EOL;
    }

} catch (LimiteChiamate $e) {
    // 429: fermati e riprova al giro successivo. Il punto salvato è l'inizio della finestra non finita.
} catch (ArubaException $e) {
    // rete, login o risposta inattesa: come sopra, si riprende dal punto salvato
}
```

Qui il controllo "già scaricata" è il file nella cartella; in un gestionale sarà di solito una query sul database con
`$lotto['id']` (l'identificativo del file su Aruba).

## Esito committente

Solo per le fatture ricevute in formato **FPA12** (cioè dalla Pubblica Amministrazione), entro 15 giorni dalla
ricezione. `filename` e `idSdi` sono quelli della fattura ricevuta (ricerca o dettaglio).

```php
use Itajackass\ArubaFe\Eccezioni\ErroreEsito;
use Itajackass\ArubaFe\Servizi\FattureRicevute;

try {
    $risposta = $client->fattureRicevute()->inviaEsito(
        $lotto['filename'],
        (int) $lotto['idSdi'],
        FattureRicevute::ESITO_RIFIUTATA,           // o ESITO_ACCETTATA
        ['descrizione' => 'Manca il codice CIG']    // facoltativo, utile per il rifiuto
    );

    // più tardi: lo stato dell'esito inviato
    $stato = $client->fattureRicevute()->statoEsito($risposta['esitoFileName']);

} catch (ErroreEsito $e) {
    echo $e->codiceAruba() . ': ' . $e->descrizioneAruba();
}
```

## Ambiente demo e simulatore SdI

Nell'ambiente demo nessuna fattura arriva allo SdI vero. Il simulatore permette di provare i flussi senza aspettare lo
SdI: crea fatture ricevute finte e notifiche finte sulle fatture inviate.

```php
$demo = new Client('utente-demo', 'password-demo', Ambiente::DEMO);

// una fattura ricevuta finta, intestata alla partita IVA indicata (arriva con la data di adesso)
$demo->simulatore()->fatturaRicevuta('IT', '01234567890');

// una notifica su una fattura inviata in demo: RC, NS, MC, AT, NE_EC01, NE_EC02 o DT
$demo->simulatore()->notificaFatturaInviata($nomeFileAruba, 'RC');
```

Il simulatore rifiuta un client di produzione (`LogicException`) prima di fare qualsiasi chiamata.

## Errori

Tutti gli errori del package estendono `ArubaException`, con `statoHttp()` e `corpoRisposta()` per i dettagli.

| Eccezione              | Quando                                                                                   |
| ---------------------- | ---------------------------------------------------------------------------------------- |
| `ErroreAutenticazione` | login o rinnovo del token rifiutato (credenziali errate, account disattivato)            |
| `ErroreConnessione`    | Aruba non raggiungibile (rete, DNS, timeout, certificato SSL)                            |
| `LimiteChiamate`       | HTTP 429, superato un limite di Aruba; `riprovaTraSecondi()` se Aruba lo indica          |
| `ErroreRisposta`       | qualsiasi altra risposta di errore (400, 404, 500...) o risposta non leggibile           |
| `ErroreInvio`          | `carica()` / `caricaFirmata()`: fattura rifiutata, con `codiceAruba()` e `descrizioneAruba()` |
| `ErroreEsito`          | `inviaEsito()`: esito rifiutato, con `codiceAruba()` e `descrizioneAruba()`              |

Gli argomenti sbagliati (chiave mancante, file oltre 5 MB, esito non valido) lanciano `InvalidArgumentException`
prima di chiamare Aruba.

## Limiti di Aruba

Dalla documentazione ufficiale:

| Limite                                                  | Valore                          |
| ------------------------------------------------------- | ------------------------------- |
| Login, per IP                                           | 1 al minuto                     |
| Ricerche, per IP e per servizio (inviate, ricevute, notifiche) | 12 al minuto             |
| Invio di fatture, per IP                                | 30 al minuto (non per chi ha un tier) |
| Richieste, per account                                  | orarie e annuali, secondo il tier dell'account |
| Download in blocco, per account                         | 100 al giorno                   |
| Dimensione di un file                                   | 5 MB                            |

Come aiuta il package:

- **pausa tra le chiamate**: di default 5 secondi tra due chiamate dello stesso client, cioè 12 al minuto
  (opzione `pausa_chiamate`);
- **token riusato**: con `token` e `quando_cambia_token` il login si fa solo quando serve;
- **nessun nuovo tentativo dopo un 429**: secondo la documentazione ogni chiamata respinta allunga il blocco, quindi il
  package lancia subito `LimiteChiamate` e lascia a te decidere quando riprovare.

Attenzione: i limiti per IP valgono per tutto il server. Se sullo stesso server girano più programmi (o più
installazioni dello stesso gestionale) che chiamano Aruba nello stesso momento, i limiti li condividono.

## Opzioni del client

Quarto argomento del costruttore, tutte facoltative:

| Opzione               | Default | A cosa serve                                                                                     |
| --------------------- | ------- | ------------------------------------------------------------------------------------------------ |
| `token`               | null    | token salvato in precedenza ([Il token di accesso](#il-token-di-accesso))                         |
| `quando_cambia_token` | -       | `function (Token $tokenNuovo)`, chiamata dopo ogni login o rinnovo per salvare il token          |
| `pausa_chiamate`      | 5       | secondi minimi tra due chiamate dello stesso client; 0 per nessuna pausa                         |
| `margine_token`       | 300     | secondi prima della scadenza in cui il token si rinnova già                                      |
| `timeout`             | 30      | secondi massimi per ogni richiesta                                                               |
| `file_ca`             | -       | percorso di un `cacert.pem`, se il server non ha i certificati delle autorità                    |
| `verifica_ssl`        | true    | false per non verificare il certificato di Aruba: sconsigliato, nel login passano le credenziali |
| `trasporto`           | cURL    | un'implementazione di `Http\Trasporto` al posto di cURL (test, proxy, log delle chiamate)        |
| `orologio`, `attesa`  | -       | solo per i test: sostituiscono `microtime()` e `usleep()`                                        |

## Tutti i metodi

| Metodo                                                     | Endpoint Aruba                                                                         |
| ---------------------------------------------------------- | -------------------------------------------------------------------------------------- |
| `account()->userInfo()`                                    | `GET /auth/userInfo`                                                                   |
| `account()->multicedenti()`, `multicedente($id)`           | `GET /auth/multicedenti`, `/auth/multicedenti/{id}` (account Premium)                  |
| `fattureRicevute()->cerca()` / `fattureInviate()->cerca()` | `GET /api/v2/invoices-in` / `invoices-out` (una pagina, al massimo 2 giorni)           |
| `->cercaTutte()`                                           | la stessa ricerca su un periodo qualsiasi, a finestre di 2 giorni, tutte le pagine     |
| `->dettaglio(['id' => ...])`                               | `GET .../detail` (oppure `filename` o `idSdi`)                                         |
| `->notifiche(['filename' => ...])`                         | `GET .../notifications` (oppure `id`)                                                  |
| `->dettaglioNotifica($filename)`                           | `GET .../notifications/detail`                                                         |
| `->zip([...])`, `->pdd([...])`                             | `GET .../zip`, `.../pdd` (`pdd` restituisce null se non è ancora disponibile)          |
| `fattureInviate()->carica($xml)`                           | `POST /services/invoice/upload` (XML non firmato)                                      |
| `fattureInviate()->caricaFirmata($file)`                   | `POST /services/invoice/uploadSigned` (`.xml.p7m` CAdES o `.xml` XAdES)                |
| `fattureRicevute()->inviaEsito($filename, $idSdi, $esito)` | `POST /services/invoice/in/sendEsitoCommittente`                                       |
| `fattureRicevute()->statoEsito($esitoFileName)`            | `GET /services/invoice/in/sendEsitoCommittente/{filename}`                             |
| `simulatore()->fatturaRicevuta($paese, $partitaIva)`       | `POST /services/sdisimulator/invoiceIn` (solo demo)                                    |
| `simulatore()->notificaFatturaInviata($file, $tipo)`       | `POST /services/sdisimulator/notificationOut` (solo demo)                              |

Per un endpoint non ancora coperto, `get()` e `post()` del client sono pubblici e gestiscono token, pausa e errori:

```php
$risposta = $client->get(Ambiente::HOST_WS, '/api/v2/invoices-in/detail', ['id' => $id])->json();
```

Non sono coperti: le comunicazioni (liquidazioni IVA, dati fatture), i download in blocco e le callback.

## Dettagli tecnici

- **Token**: riusato finché mancano più di 5 minuti alla scadenza, poi rinnovato con il refresh token (valido fino a
  30 minuti dopo la scadenza), altrimenti nuovo login. Se un servizio risponde 401: un nuovo login e una sola
  ripetizione della chiamata.
- **Date**: mandate ad Aruba in UTC (`2026-11-26T09:18:52.904Z`); puoi passare `DateTimeInterface` con qualsiasi fuso
  orario. Le finestre si calcolano in UTC: sempre 48 ore esatte, anche al cambio dell'ora legale. Le date nelle
  risposte sono come le scrive Aruba: convertile nel tuo fuso prima di salvarle.
- **File**: `file`, `unsignedFile` e `pdfFile` arrivano in base64; `Utilita::decodificaFile()` li decodifica e gestisce
  anche i file codificati due volte.
- **SSL**: il certificato di Aruba è sempre verificato (salvo `verifica_ssl` false). Su Windows, se PHP non ha
  `curl.cainfo` impostato, usa l'archivio dei certificati di Windows: funziona anche su WAMP/XAMPP senza configurare
  niente.

## Avvertenze

- **`dryRun` lascia traccia su Aruba**: la fattura controllata non va allo SdI ma resta tra le inviate con stato
  "Inviata" (vedi [Solo controlli: `dryRun`](#solo-controlli-dryrun)).
- **Nell'ambiente demo i limiti non sono applicati**: decine di ricerche in pochi secondi non danno 429. Il
  comportamento in caso di limite si può provare solo con un trasporto finto (vedi [Test](#test)).
- Alcuni campi sono descritti nella documentazione solo con un esempio; il package restituisce le risposte senza
  trasformarle proprio per non dipendere da quei dettagli.

## Test

```bash
php test/test-offline.php
```

Prova la logica del package con un trasporto finto, senza rete e senza credenziali. Con `--tls` prova anche la
connessione sicura con il server demo di Aruba.

## Licenza

MIT, vedi [LICENSE](LICENSE).
