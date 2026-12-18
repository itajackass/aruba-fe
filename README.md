# itajackass/aruba-fe

Client PHP per le API v2 di Fatturazione Elettronica di Aruba
([documentazione v2](https://fatturazioneelettronica.aruba.it/apidoc/v2/docs.html)).

- PHP 8.0 o superiore, solo `ext-curl` ed `ext-json`, nessuna dipendenza.
- Non sa niente di database o file: il token lo salva e lo ripassa chi usa il client.
- Ricerca e lettura delle fatture ricevute e inviate, caricamento delle fatture da inviare (`upload`, `uploadSigned`,
  con `dryRun` per i soli controlli), simulatore SdI dell'ambiente demo.
- Esito committente (accettazione / rifiuto delle fatture ricevute in formato FPA12).
- Non ci sono le comunicazioni (liquidazioni IVA, dati fatture), i download in blocco e le callback.

## Installazione

```
composer require itajackass/aruba-fe
```

Senza composer basta includere `autoload.php`.

## Cosa copre

| Metodo | Endpoint Aruba |
|---|---|
| `account()->userInfo()` | `GET /auth/userInfo` |
| `account()->multicedenti()`, `multicedente($id)` | `GET /auth/multicedenti`, `/auth/multicedenti/{id}` |
| `fattureRicevute()->cerca()` / `fattureInviate()->cerca()` | `GET /api/v2/invoices-in` / `invoices-out` (una pagina) |
| `->cercaTutte()` | stessa ricerca, divisa in finestre di 2 giorni e tutte le pagine |
| `->dettaglio(['id' => ...])` | `GET .../detail` (anche `filename` o `idSdi`) |
| `->notifiche(['id' => ...])` | `GET .../notifications` |
| `->dettaglioNotifica($filename)` | `GET .../notifications/detail` |
| `->zip([...])`, `->pdd([...])` | `GET .../zip`, `.../pdd` (`pdd` restituisce null se non disponibile) |
| `fattureInviate()->carica($xml, ['dryRun' => true])` | `POST /services/invoice/upload` (XML non firmato) |
| `fattureInviate()->caricaFirmata($file)` | `POST /services/invoice/uploadSigned` (.xml.p7m CAdES o .xml XAdES) |
| `fattureRicevute()->inviaEsito($filename, $idSdi, 'EC01')` | `POST /services/invoice/in/sendEsitoCommittente` (solo FPA12, entro 15 giorni) |
| `fattureRicevute()->statoEsito($esitoFileName)` | `GET /services/invoice/in/sendEsitoCommittente/{filename}` |
| `simulatore()->fatturaRicevuta($paese, $partitaIva)` | `POST /services/sdisimulator/invoiceIn` (solo demo) |
| `simulatore()->notificaFatturaInviata($file, $tipo)` | `POST /services/sdisimulator/notificationOut` (solo demo: RC, NS, MC, AT, NE_EC01, NE_EC02, DT) |

`carica()` e `caricaFirmata()` ricevono il file così com'è (lo codifica in base64 il package), rifiutano senza chiamate
un file oltre 5 MB e, se Aruba risponde con un errorCode diverso da `0000`, lanciano `ErroreInvio` con il codice
(`codiceAruba()`, es. 0092 XSD, 0094 IdTrasmittente diverso da Aruba PEC 01879020517, 0034 file già inviato). Con
un client di produzione la fattura arriva davvero allo SdI: per le prove usare la demo o `dryRun`.

Il simulatore rifiuta un client di produzione (`LogicException`) prima di fare qualsiasi chiamata. `get()` e `post()`
del client sono pubblici per gli endpoint non ancora coperti.

Le risposte sono gli array di Aruba così come arrivano. I file (`file`, `unsignedFile`, `pdfFile`) si decodificano con
`Utilita::decodificaFile()`, che gestisce anche i file codificati due volte in base64.

## Uso

```php
use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;
use Itajackass\ArubaFe\Eccezioni\ArubaException;
use Itajackass\ArubaFe\Eccezioni\LimiteChiamate;
use Itajackass\ArubaFe\Token;
use Itajackass\ArubaFe\Utilita;

$client = new Client($username, $password, Ambiente::PRODUZIONE, [
	'token' => Token::daArray($tokenSalvato),               // null = nuovo login
	'quando_cambia_token' => function (Token $token) {
		salva_token($token->toArray());                     // access_token, refresh_token, scadenza (UTC)
	},
]);

try {
	$ricevute = $client->fattureRicevute();
	foreach ($ricevute->cercaTutte($da, $a, ['receiverCountry' => 'IT', 'receiverVatcode' => $piva], [
		'quando_finestra_completata' => function (DateTimeImmutable $fine) {
			salva_punto_raggiunto($fine);                   // anche quando la finestra è vuota
		},
	]) as $lotto) {
		$dettaglio = $ricevute->dettaglio(['id' => $lotto['id']], ['includeUnsignedFile' => true]);
		$xml = Utilita::decodificaFile($dettaglio['unsignedFile'] ?? $dettaglio['file']);
	}
} catch (LimiteChiamate $e) {
	// 429: fermarsi e riprovare al giro dopo (ogni chiamata respinta allunga il blocco)
} catch (ArubaException $e) {
	// ErroreAutenticazione, ErroreRisposta, ErroreConnessione, ErroreInvio (caricamento), ErroreEsito (esito)
}
```

## Opzioni del client

| Opzione | Default | A cosa serve |
|---|---|---|
| `token` | null | token salvato in precedenza |
| `quando_cambia_token` | - | `callable(Token)`, dopo ogni login o rinnovo |
| `pausa_chiamate` | 5 | secondi minimi tra due chiamate dello stesso client (12 al minuto) |
| `margine_token` | 300 | secondi prima della scadenza in cui il token si rinnova |
| `timeout` | 30 | secondi per richiesta |
| `file_ca` | - | `cacert.pem` da usare se il server non ha i certificati delle CA |
| `verifica_ssl` | true | false per non verificare il certificato di Aruba: sconsigliato, nella login passano le credenziali |
| `trasporto` | cURL | un'implementazione di `Http\Trasporto` al posto di cURL (test, proxy, log, regole proprie sulle chiamate) |

## Comportamento

- **Token**: lo riusa finché mancano più di 5 minuti alla scadenza, poi lo rinnova con il refresh token (valido fino a
  30 minuti dopo la scadenza), altrimenti nuovo login. Se un servizio risponde 401, un nuovo login e una sola
  ripetizione.
- **429**: eccezione `LimiteChiamate`, nessuna ripetizione automatica.
- **SSL**: certificato verificato (salvo `verifica_ssl` false). Su Windows senza `curl.cainfo` usa l'archivio
  certificati di Windows, quindi funziona anche su WAMP senza configurare niente.
- **Date**: inviate in UTC nel formato `2026-11-26T09:18:52.904Z`. Le finestre si calcolano in UTC (48 ore esatte
  anche al cambio dell'ora legale).

## Limiti di Aruba (documentazione)

Per IP: 1 login al minuto, 12 ricerche al minuto per servizio, upload 30 al minuto. Per account: richieste orarie
secondo il tier, 100 download al giorno. File al massimo 5 MB.

## Da verificare con le chiamate vere

- che la ricerca v2 accetti davvero intervalli fino a 2 giorni esatti (opzione `giorni_finestra` per ridurli);
- il formato delle date accettato (la documentazione mostra solo esempi);
- `signed` nel dettaglio delle ricevute: testo `"true"`/`"false"` secondo la documentazione.
- caricamento: se un rifiuto arriva con HTTP 200 o con un codice di errore (il package gestisce i due casi).
- **`dryRun`: nella demo (prova del 18/12/2026) ha CARICATO la fattura**: errorCode 0000, nome file assegnato, fattura
  nelle inviate con stato "Inviata"; il caricamento vero dello stesso file ha poi dato 0034. Confermato con una
  seconda fattura, solo con dryRun e senza caricamento: è comparsa nel pannello di Aruba. Il corpo mandato è quello
  della documentazione v2 (`"dryRun": true`, booleano). Da chiarire con Aruba prima di usarlo in produzione, dove
  la fattura arriverebbe allo SdI.

## Prove

- `php test/test-offline.php`: test della logica con un trasporto finto, senza rete. Con `--tls` prova anche
  l'handshake con `demows` (nessuna credenziale).

## Licenza

MIT, vedi [LICENSE](LICENSE). Il package non è un prodotto di Aruba né è collegato ad Aruba.
