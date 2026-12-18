<?php

/*
	Test del package senza chiamare Aruba: un trasporto finto restituisce risposte preparate e registra le richieste.
	Uso: php test/test-offline.php            (solo logica, nessuna rete)
	     php test/test-offline.php --tls      (in più: solo handshake TLS con demows, senza credenziali, per
	                                           verificare che la verifica del certificato funzioni su questo PHP)
*/

require dirname(__DIR__) . '/autoload.php';

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;
use Itajackass\ArubaFe\Eccezioni\ErroreAutenticazione;
use Itajackass\ArubaFe\Eccezioni\LimiteChiamate;
use Itajackass\ArubaFe\Http\Risposta;
use Itajackass\ArubaFe\Http\Trasporto;
use Itajackass\ArubaFe\Http\TrasportoCurl;
use Itajackass\ArubaFe\Token;
use Itajackass\ArubaFe\Utilita;

final class TrasportoFinto implements Trasporto
{
	/** @var Risposta[] */
	public array $risposte = [];
	public array $richieste = [];

	public function invia(string $metodo, string $url, array $intestazioni, ?string $corpo, int $timeoutSecondi): Risposta
	{
		$this->richieste[] = ['metodo' => $metodo, 'url' => $url, 'intestazioni' => $intestazioni, 'corpo' => $corpo];
		if (!$this->risposte) {
			throw new RuntimeException("Richiesta non prevista: {$metodo} {$url}");
		}
		return array_shift($this->risposte);
	}
}

$esiti = ['ok' => 0, 'ko' => 0];

function verifica(bool $condizione, string $descrizione): void
{
	global $esiti;
	$esiti[$condizione ? 'ok' : 'ko']++;
	echo ($condizione ? '  ok  ' : '  KO  ') . $descrizione . PHP_EOL;
}

function login_ok(string $access = 'A1', string $refresh = 'R1', string $expires = 'Thu, 17 Dec 2026 10:30:00 GMT'): Risposta
{
	return new Risposta(200, [], json_encode([
		'access_token' => $access, 'token_type' => 'bearer', 'expires_in' => 1800, 'refresh_token' => $refresh,
		'.issued' => 'Thu, 17 Dec 2026 10:00:00 GMT', '.expires' => $expires,
	]));
}

function json_ok(array $dati, int $stato = 200, array $intestazioni = []): Risposta
{
	return new Risposta($stato, $intestazioni, json_encode($dati));
}

// orologio finto: parte alle 10:00 UTC del 17/12/2026 e avanza solo con l'attesa
$ora = (float) (new DateTimeImmutable('2026-12-17 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
$attese = [];
function opzioni(TrasportoFinto $t, array $altre = []): array
{
	return array_merge([
		'trasporto' => $t,
		'orologio' => static function (): float {
			return $GLOBALS['ora'];
		},
		'attesa' => static function (float $secondi): void {
			$GLOBALS['attese'][] = $secondi;
			$GLOBALS['ora'] += $secondi;
		},
	], $altre);
}

echo "Token" . PHP_EOL;
$t = Token::daRispostaAruba(json_decode(login_ok()->corpo(), true));
verifica($t->scadenza()->format('Y-m-d H:i:s') === '2026-12-17 10:30:00', 'scadenza letta da .expires in UTC');
$t2 = Token::daArray($t->toArray());
verifica($t2 !== null && $t2->toArray() === $t->toArray(), 'toArray / daArray conservano il token');
verifica(Token::daArray(['access_token' => '', 'scadenza' => '2026-12-17 10:30:00']) === null, 'daArray senza access token = null');
verifica(Token::daArray(['access_token' => 'x', 'scadenza' => '']) === null, 'daArray senza scadenza = null');
$adesso = new DateTimeImmutable('2026-12-17 10:20:00', new DateTimeZone('UTC'));
verifica($t->isUtilizzabile($adesso, 300), 'utilizzabile a 10 minuti dalla scadenza');
verifica(!$t->isUtilizzabile(new DateTimeImmutable('2026-12-17 10:26:00', new DateTimeZone('UTC')), 300), 'non utilizzabile a 4 minuti (margine 5)');
verifica($t->isRinnovabile(new DateTimeImmutable('2026-12-17 10:50:00', new DateTimeZone('UTC'))), 'rinnovabile 20 minuti dopo la scadenza');
verifica(!$t->isRinnovabile(new DateTimeImmutable('2026-12-17 11:00:00', new DateTimeZone('UTC'))), 'non rinnovabile 30 minuti dopo la scadenza');

echo PHP_EOL . "Login e token" . PHP_EOL;
$tr = new TrasportoFinto();
$salvati = [];
$client = new Client('utente', 'p&ss+w=rd', Ambiente::DEMO, opzioni($tr, [
	'quando_cambia_token' => static function (Token $token) use (&$salvati): void {
		$salvati[] = $token->accessToken();
	},
]));
$tr->risposte = [login_ok(), json_ok(['username' => 'utente'])];
$info = $client->account()->userInfo();
verifica($info['username'] === 'utente', 'userInfo restituisce i dati');
verifica($tr->richieste[0]['url'] === 'https://demoauth.fatturazioneelettronica.aruba.it/auth/signin', 'login sull\'host auth della demo');
parse_str($tr->richieste[0]['corpo'], $campi);
verifica($campi['password'] === 'p&ss+w=rd' && $campi['grant_type'] === 'password', 'password con & + = arriva intera (codificata nel corpo)');
verifica(strpos($tr->richieste[0]['url'], 'p&ss') === false, 'credenziali non nella URL');
verifica(in_array('Authorization: Bearer A1', $tr->richieste[1]['intestazioni'], true), 'GET con il token del login');
verifica($salvati === ['A1'], 'quando_cambia_token chiamata una volta');

$tr->richieste = [];
$tr->risposte = [json_ok(['username' => 'utente'])];
$client->account()->userInfo();
verifica(count($tr->richieste) === 1, 'token valido riutilizzato senza login');

echo PHP_EOL . "Rinnovo" . PHP_EOL;
$ora += 26 * 60; // 10:26, dentro il margine di 5 minuti
$tr->richieste = [];
$tr->risposte = [login_ok('A2', 'R2', 'Thu, 17 Dec 2026 10:56:00 GMT'), json_ok(['username' => 'utente'])];
$client->account()->userInfo();
parse_str($tr->richieste[0]['corpo'], $campi);
verifica($campi['grant_type'] === 'refresh_token' && $campi['refresh_token'] === 'R1', 'vicino alla scadenza usa il refresh token');
verifica($salvati === ['A1', 'A2'], 'nuovo token passato a quando_cambia_token');

$ora += 40 * 60; // 11:06: scaduto ma refresh ancora valido; Aruba rifiuta il refresh
$tr->richieste = [];
$tr->risposte = [json_ok(['error' => 'invalid_grant', 'error_description' => 'scaduto'], 400), login_ok('A3', 'R3', 'Thu, 17 Dec 2026 11:36:00 GMT'), json_ok(['username' => 'utente'])];
$client->account()->userInfo();
parse_str($tr->richieste[1]['corpo'], $campi);
verifica(count($tr->richieste) === 3 && $campi['grant_type'] === 'password', 'refresh rifiutato: login con la password');

echo PHP_EOL . "401 e 429" . PHP_EOL;
$tr->richieste = [];
$tr->risposte = [new Risposta(401, [], ''), login_ok('A4', 'R4', 'Thu, 17 Dec 2026 11:40:00 GMT'), json_ok(['username' => 'utente'])];
$client->account()->userInfo();
verifica(count($tr->richieste) === 3 && in_array('Authorization: Bearer A4', $tr->richieste[2]['intestazioni'], true), '401: nuovo login e una ripetizione');

$tr->richieste = [];
$tr->risposte = [new Risposta(401, [], ''), login_ok('A5', 'R5', 'Thu, 17 Dec 2026 11:40:00 GMT'), new Risposta(401, [], '')];
try {
	$client->account()->userInfo();
	verifica(false, 'secondo 401 deve dare errore');
} catch (ErroreAutenticazione $e) {
	verifica(count($tr->richieste) === 3, 'secondo 401: ErroreAutenticazione, nessun altro tentativo');
}

$tr->richieste = [];
$tr->risposte = [new Risposta(429, ['Retry-After' => '60'], '')];
try {
	$client->account()->userInfo();
	verifica(false, '429 deve dare errore');
} catch (LimiteChiamate $e) {
	verifica(count($tr->richieste) === 1 && $e->riprovaTraSecondi() === 60, '429: LimiteChiamate con Retry-After, nessuna ripetizione');
}

$trLogin = new TrasportoFinto();
$trLogin->risposte = [json_ok(['error' => 'invalid_grant', 'error_description' => 'The user name or password is incorrect.'], 400)];
try {
	(new Client('u', 'segreta123', Ambiente::PRODUZIONE, opzioni($trLogin)))->account()->userInfo();
	verifica(false, 'login errato deve dare errore');
} catch (ErroreAutenticazione $e) {
	verifica(strpos($e->getMessage(), 'incorrect') !== false && strpos($e->getMessage(), 'segreta123') === false, 'login errato: messaggio di Aruba, senza la password');
}

echo PHP_EOL . "Pausa tra le chiamate" . PHP_EOL;
$tr->richieste = [];
$attese = [];
$tr->risposte = [json_ok([]), json_ok([]), json_ok([])];
$client2 = new Client('u', 'p', Ambiente::DEMO, opzioni($tr, ['token' => new Token('T', 'R', new DateTimeImmutable('2026-12-17 23:00:00', new DateTimeZone('UTC')))]));
$client2->account()->userInfo();
$client2->account()->userInfo();
$client2->account()->userInfo();
verifica(count($attese) === 2 && abs($attese[0] - 5.0) < 0.001, 'tre chiamate di fila: due attese di 5 secondi');
verifica(count($tr->richieste) === 3, 'token passato con l\'opzione: nessun login');

echo PHP_EOL . "Finestre di ricerca" . PHP_EOL;
$roma = new DateTimeZone('Europe/Rome');
$f = Utilita::finestre(new DateTimeImmutable('2026-10-24 00:00:00', $roma), new DateTimeImmutable('2026-10-29 00:00:00', $roma), 2);
verifica(count($f) === 3, '5 giorni (con il cambio dell\'ora) = 3 finestre');
$durateOk = true;
foreach ($f as [$i, $fi]) {
	if ($fi->getTimestamp() - $i->getTimestamp() > 48 * 3600) {
		$durateOk = false;
	}
}
verifica($durateOk, 'nessuna finestra oltre 48 ore, anche al cambio dell\'ora legale');
verifica($f[1][0] == $f[0][1] && $f[2][1]->format('Y-m-d H:i') === '2026-10-28 23:00', 'finestre consecutive, fine in UTC');
verifica(Utilita::finestre(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-01')) === [], 'intervallo vuoto = nessuna finestra');
verifica(Utilita::dataIso(new DateTimeImmutable('2026-12-01 00:00:00', $roma)) === '2026-11-30T23:00:00.000Z', 'dataIso in UTC con millisecondi');

echo PHP_EOL . "cercaTutte" . PHP_EOL;
$tr->richieste = [];
$tr->risposte = [
	json_ok(['content' => [['id' => 'L1'], ['id' => 'L2']], 'totalPages' => 2]),   // finestra 1, pagina 1
	json_ok(['content' => [['id' => 'L3']], 'totalPages' => 2]),                  // finestra 1, pagina 2
	json_ok(['content' => [], 'totalPages' => 0]),                                // finestra 2 vuota
	json_ok(['content' => [['id' => 'L3'], ['id' => 'L4']], 'totalPages' => 1]),  // finestra 3: L3 a cavallo
];
$completate = [];
$lotti = [];
$client4 = new Client('u', 'p', Ambiente::PRODUZIONE, opzioni($tr, [
	'pausa_chiamate' => 0,
	'token' => new Token('T', 'R', new DateTimeImmutable('2026-12-31 00:00:00', new DateTimeZone('UTC'))),
]));
$generatore = $client4->fattureRicevute()->cercaTutte(
	new DateTimeImmutable('2026-12-01 00:00:00', $roma),
	new DateTimeImmutable('2026-12-06 00:00:00', $roma),
	['receiverCountry' => 'IT', 'receiverVatcode' => '01234567890'],
	['quando_finestra_completata' => static function (DateTimeImmutable $fine) use (&$completate): void {
		$completate[] = $fine->format('Y-m-d H:i');
	}]
);
foreach ($generatore as $lotto) {
	$lotti[] = $lotto['id'];
}
verifica($lotti === ['L1', 'L2', 'L3', 'L4'], 'tutti i lotti, pagine lette, doppione a cavallo saltato');
verifica($completate === ['2026-12-02 23:00', '2026-12-04 23:00', '2026-12-05 23:00'], 'finestra completata avvisata anche se vuota');
$url = $tr->richieste[1]['url'];
verifica(strpos($url, 'https://ws.fatturazioneelettronica.aruba.it/api/v2/invoices-in?') === 0, 'ricerca ricevute sul percorso v2 di produzione');
parse_str(parse_url($url, PHP_URL_QUERY), $q);
verifica($q['page'] === '2' && $q['size'] === '100' && $q['receiverVatcode'] === '01234567890', 'parametri di pagina e filtri');
verifica($q['creationStartDate'] === '2026-11-30T23:00:00.000Z' && $q['creationEndDate'] === '2026-12-02T23:00:00.000Z', 'date della finestra in ISO UTC');

echo PHP_EOL . "Dettaglio, pdd, chiavi" . PHP_EOL;
$tr->richieste = [];
$tr->risposte = [json_ok(['id' => 'L1', 'file' => base64_encode('<xml/>')])];
$d = $client4->fattureRicevute()->dettaglio(['id' => 'L1'], ['includeUnsignedFile' => true, 'includePdf' => false]);
parse_str(parse_url($tr->richieste[0]['url'], PHP_URL_QUERY), $q);
verifica($q === ['id' => 'L1', 'includeUnsignedFile' => 'true', 'includePdf' => 'false'], 'dettaglio con booleani "true"/"false"');
verifica(Utilita::decodificaFile($d['file']) === '<xml/>', 'decodifica del file');
try {
	$client4->fattureInviate()->dettaglio(['id' => 'L1'], ['includeUnsignedFile' => true]);
	verifica(false, 'includeUnsignedFile non vale per le inviate');
} catch (InvalidArgumentException $e) {
	verifica(true, 'includeUnsignedFile rifiutata per le inviate');
}
try {
	$client4->fattureRicevute()->dettaglio(['id' => 'L1', 'filename' => 'x.xml']);
	verifica(false, 'due chiavi devono dare errore');
} catch (InvalidArgumentException $e) {
	verifica(true, 'due riferimenti insieme rifiutati');
}
$tr->risposte = [new Risposta(404, [], '')];
verifica($client4->fattureInviate()->pdd(['filename' => 'x.xml.p7m']) === null, 'pdd non disponibile (404) = null');

echo PHP_EOL . "Decodifica file" . PHP_EOL;
$xml = '<?xml version="1.0"?><p:FatturaElettronica>€</p:FatturaElettronica>';
verifica(Utilita::decodificaFile(base64_encode(base64_encode($xml))) === $xml, 'file codificato due volte');
verifica(Utilita::decodificaFile(base64_encode($xml)) === $xml, 'file codificato una volta');
$binario = "\x30\x82\x01\x0a\x06\x09" . random_bytes(64);
verifica(Utilita::decodificaFile(base64_encode($binario)) === $binario, 'p7m binario non decodificato due volte');

echo PHP_EOL . "Simulatore SdI (POST)" . PHP_EOL;
try {
	$client4->simulatore();
	verifica(false, 'simulatore con un client di produzione deve dare errore');
} catch (LogicException $e) {
	verifica(true, 'simulatore rifiutato in produzione, prima di qualsiasi chiamata');
}
$trSim = new TrasportoFinto();
$clientDemo = new Client('u', 'p', Ambiente::DEMO, opzioni($trSim, [
	'pausa_chiamate' => 0,
	'token' => new Token('T', 'R', new DateTimeImmutable('2026-12-31 00:00:00', new DateTimeZone('UTC'))),
]));
$trSim->risposte = [new Risposta(401, [], ''), login_ok('S1', 'RS', 'Thu, 31 Dec 2026 10:30:00 GMT'), json_ok(['invoiceFileName' => 'IT55586781434_ICCqO.xml', 'vatcodeReceiver' => '12345678966'], 201)];
$r = $clientDemo->simulatore()->fatturaRicevuta('IT', '12345678966');
$ultima = end($trSim->richieste);
verifica($r['invoiceFileName'] === 'IT55586781434_ICCqO.xml', 'fattura ricevuta simulata: risposta 201 letta');
verifica($ultima['metodo'] === 'POST' && $ultima['url'] === 'https://demows.fatturazioneelettronica.aruba.it/services/sdisimulator/invoiceIn', 'POST su invoiceIn della demo');
verifica(json_decode($ultima['corpo'], true) === ['countryReceiver' => 'IT', 'vatcodeReceiver' => '12345678966', 'fiscalcodeReceiver' => null], 'corpo JSON con i nomi di Aruba');
verifica(in_array('Content-Type: application/json;charset=UTF-8', $ultima['intestazioni'], true) && in_array('Authorization: Bearer S1', $ultima['intestazioni'], true), 'POST: Content-Type JSON e token del nuovo login dopo il 401');
$trSim->richieste = [];
$trSim->risposte = [json_ok(['notificationFileName' => 'ITIT01879020517_aBcDe_356.xml'], 201)];
$clientDemo->simulatore()->notificaFatturaInviata('IT01879020517_aBcDe.xml.p7m', 'NE_EC01');
verifica(json_decode($trSim->richieste[0]['corpo'], true) === ['invoiceFileName' => 'IT01879020517_aBcDe.xml.p7m', 'notificationType' => 'NE_EC01'], 'notifica simulata: corpo JSON');
try {
	$clientDemo->simulatore()->notificaFatturaInviata('IT01879020517_aBcDe.xml.p7m', 'MT');
	verifica(false, 'tipo di notifica non previsto deve dare errore');
} catch (InvalidArgumentException $e) {
	verifica(count($trSim->richieste) === 1, 'tipo di notifica non previsto rifiutato senza chiamate');
}

echo PHP_EOL . "Caricamento fatture (upload)" . PHP_EOL;
$inviate = $clientDemo->fattureInviate();
$trSim->richieste = [];
$trSim->risposte = [json_ok(['errorCode' => '0000', 'errorDescription' => 'Operazione effettuata', 'uploadFileName' => ''])];
$r = $inviate->carica('<FatturaElettronica/>', ['dryRun' => true, 'skipExtraSchema' => false, 'senderPIVA' => '']);
$corpo = json_decode($trSim->richieste[0]['corpo'], true);
verifica($trSim->richieste[0]['url'] === 'https://demows.fatturazioneelettronica.aruba.it/services/invoice/upload', 'upload sull\'host ws della demo');
verifica($corpo === ['dataFile' => base64_encode('<FatturaElettronica/>'), 'dryRun' => true, 'skipExtraSchema' => false], 'corpo: file in base64, booleani veri, opzioni vuote tolte');
verifica($r['errorCode'] === '0000', 'esito 0000 restituito');

$trSim->risposte = [json_ok(['errorCode' => '0092', 'errorDescription' => 'Errore validazione XSD (id 123)'])];
try {
	$inviate->carica('<x/>');
	verifica(false, 'errorCode 0092 deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ErroreInvio $e) {
	verifica($e->codiceAruba() === '0092' && strpos($e->getMessage(), 'XSD') !== false, 'rifiuto con HTTP 200: ErroreInvio con codice e descrizione');
}
$trSim->risposte = [json_ok(['errorCode' => '0094', 'errorDescription' => 'IdTrasmittente'], 400)];
try {
	$inviate->carica('<x/>');
	verifica(false, 'errorCode con HTTP 400 deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ErroreInvio $e) {
	verifica($e->codiceAruba() === '0094' && $e->statoHttp() === 400, 'rifiuto con HTTP 400: ErroreInvio con il codice di Aruba');
}
$trSim->richieste = [];
try {
	$inviate->carica(str_repeat('x', 5 * 1024 * 1024 + 1));
	verifica(false, 'file oltre 5 MB deve dare errore');
} catch (InvalidArgumentException $e) {
	verifica(count($trSim->richieste) === 0, 'file oltre 5 MB rifiutato senza chiamate');
}
try {
	$inviate->caricaFirmata('p7m', ['credential' => 'x']);
	verifica(false, 'credential non vale per uploadSigned');
} catch (InvalidArgumentException $e) {
	verifica(count($trSim->richieste) === 0, 'opzione non ammessa per uploadSigned rifiutata senza chiamate');
}
$trSim->risposte = [json_ok(['errorCode' => '', 'errorDescription' => '', 'uploadFileName' => 'IT01879020517_abcde.xml.p7m'])];
$r = $inviate->caricaFirmata("\x30\x82firmato");
verifica(end($trSim->richieste)['url'] === 'https://demows.fatturazioneelettronica.aruba.it/services/invoice/uploadSigned' && $r['uploadFileName'] === 'IT01879020517_abcde.xml.p7m', 'uploadSigned: errorCode vuoto accettato come nell\'esempio della documentazione');

echo PHP_EOL . "Esito committente" . PHP_EOL;
$ricevute = $clientDemo->fattureRicevute();
$trSim->richieste = [];
$trSim->risposte = [json_ok(['errorCode' => '000', 'errorDescription' => 'Operazione effettuata', 'esitoFileName' => 'IT01879020517_jtlk1_EC_001.xml'])];
$r = $ricevute->inviaEsito('IT01879020517_jtlk1.xml.p7m', 1263, 'EC02', ['descrizione' => 'Importo errato', 'anno' => '2026', 'numero' => '', 'messageId' => null]);
verifica($trSim->richieste[0]['url'] === 'https://demows.fatturazioneelettronica.aruba.it/services/invoice/in/sendEsitoCommittente', 'esito sul percorso della documentazione');
verifica(json_decode($trSim->richieste[0]['corpo'], true) === ['filename' => 'IT01879020517_jtlk1.xml.p7m', 'sdiId' => 1263, 'esito' => 'EC02', 'descrizione' => 'Importo errato', 'anno' => 2026], 'corpo: sdiId e anno numerici, campi vuoti tolti');
verifica($r['esitoFileName'] === 'IT01879020517_jtlk1_EC_001.xml', 'esito 000 restituito con il nome del file');
$trSim->risposte = [json_ok(['errorCode' => '002', 'errorDescription' => 'Fattura non FPA12'])];
try {
	$ricevute->inviaEsito('x.xml', 1, 'EC01');
	verifica(false, 'errorCode 002 deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ErroreEsito $e) {
	verifica($e->codiceAruba() === '002', 'rifiuto: ErroreEsito con il codice di Aruba');
}
$trSim->richieste = [];
try {
	$ricevute->inviaEsito('x.xml', 1, 'EC03');
	verifica(false, 'esito non valido deve dare errore');
} catch (InvalidArgumentException $e) {
	verifica(count($trSim->richieste) === 0, 'esito diverso da EC01/EC02 rifiutato senza chiamate');
}
$trSim->risposte = [json_ok(['filename' => 'IT01879020517_jtlk1_EC_001.xml', 'status' => 'OK'])];
$r = $ricevute->statoEsito('IT01879020517_jtlk1_EC_001.xml');
verifica($trSim->richieste[0]['metodo'] === 'GET' && $trSim->richieste[0]['url'] === 'https://demows.fatturazioneelettronica.aruba.it/services/invoice/in/sendEsitoCommittente/IT01879020517_jtlk1_EC_001.xml' && $r['status'] === 'OK', 'stato dell\'esito in GET con il nome del file nel percorso');

if (in_array('--tls', $argv, true)) {
	echo PHP_EOL . "TLS reale (demows, nessuna credenziale)" . PHP_EOL;
	try {
		$r = (new TrasportoCurl())->invia('GET', 'https://demows.fatturazioneelettronica.aruba.it/api/v2/invoices-in', ['Accept: application/json'], null, 20);
		verifica(true, 'certificato verificato, Aruba risponde HTTP ' . $r->stato() . ' (senza token è atteso 401)');
	} catch (Throwable $e) {
		verifica(false, 'handshake TLS: ' . $e->getMessage());
	}
}

echo PHP_EOL . "Totale: {$esiti['ok']} ok, {$esiti['ko']} KO" . PHP_EOL;
exit($esiti['ko'] ? 1 : 0);
