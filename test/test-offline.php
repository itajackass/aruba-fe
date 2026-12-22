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
use Itajackass\ArubaFe\Eccezioni\ErroreConnessione;
use Itajackass\ArubaFe\Eccezioni\InvioIncerto;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;
use Itajackass\ArubaFe\Eccezioni\LimiteChiamate;
use Itajackass\ArubaFe\Eccezioni\LoginNonDisponibile;
use Itajackass\ArubaFe\Http\Risposta;
use Itajackass\ArubaFe\Http\Trasporto;
use Itajackass\ArubaFe\Http\TrasportoCurl;
use Itajackass\ArubaFe\Token;
use Itajackass\ArubaFe\Utilita;

final class TrasportoFinto implements Trasporto
{
	/** @var array<Risposta|Throwable> una Risposta viene restituita, un'eccezione viene lanciata */
	public array $risposte = [];
	public array $richieste = [];

	public function invia(string $metodo, string $url, array $intestazioni, ?string $corpo, int $timeoutSecondi): Risposta
	{
		$this->richieste[] = ['metodo' => $metodo, 'url' => $url, 'intestazioni' => $intestazioni, 'corpo' => $corpo];
		if (!$this->risposte) {
			throw new RuntimeException("Richiesta non prevista: {$metodo} {$url}");
		}
		$risposta = array_shift($this->risposte);
		if ($risposta instanceof Throwable) {
			throw $risposta;
		}
		return $risposta;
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
$alle10 = new DateTimeImmutable('2026-12-17 10:00:00', new DateTimeZone('UTC'));
$t = Token::daRispostaAruba(json_decode(login_ok()->corpo(), true), $alle10);
verifica($t->scadenza()->format('Y-m-d H:i:s') === '2026-12-17 10:30:00', 'scadenza = ora locale + expires_in, in UTC');
// l'ora assoluta di Aruba (.expires) non conta: conta la durata, dall'ora di questo computer
$risposta = ['access_token' => 'A', 'refresh_token' => 'R', '.issued' => 'Thu, 17 Dec 2026 09:20:00 GMT', '.expires' => 'Thu, 17 Dec 2026 09:50:00 GMT'];
verifica(Token::daRispostaAruba($risposta + ['expires_in' => 1800], $alle10)->scadenza()->format('H:i:s') === '10:30:00', 'orologio locale avanti di 40 minuti: il token vale 30 minuti lo stesso');
verifica(Token::daRispostaAruba($risposta + ['expires_in' => '900'], $alle10)->scadenza()->format('H:i:s') === '10:15:00', 'expires_in come testo');
verifica(Token::daRispostaAruba($risposta, $alle10)->scadenza()->format('H:i:s') === '10:30:00', 'senza expires_in: durata da .expires meno .issued');
verifica(Token::daRispostaAruba(['.issued' => 'Thu, 17 Dec 2026 09:20:00 GMT', '.expires' => 'Thu, 17 Dec 2026 09:40:00 GMT', 'expires_in' => 0] + $risposta, $alle10)->scadenza()->format('H:i:s') === '10:20:00', 'expires_in a zero: durata da .expires meno .issued (20 minuti)');
verifica(Token::daRispostaAruba(['access_token' => 'A', '.expires' => 'non una data', 'expires_in' => -5], $alle10)->scadenza()->format('H:i:s') === '10:30:00', 'senza durata leggibile: i 30 minuti della documentazione');
$t2 = Token::daArray($t->toArray());
verifica($t2 !== null && $t2->toArray() === $t->toArray(), 'toArray / daArray conservano il token');
verifica(Token::daArray(['access_token' => '', 'scadenza' => '2026-12-17 10:30:00']) === null, 'daArray senza access token = null');
verifica(Token::daArray(['access_token' => 'x', 'scadenza' => '']) === null, 'daArray senza scadenza = null');
verifica(Token::daArray(null) === null && Token::daArray(false) === null && Token::daArray('testo') === null && Token::daArray([]) === null, 'daArray con null (json_decode fallito), false (PDO senza righe), un testo o un array vuoto = null (prima TypeError)');
verifica(Token::daArray(json_decode('{rovinato', true)) === null, 'daArray con il JSON di un file rovinato = null');
verifica(Token::daArray(['access_token' => ['x'], 'scadenza' => '2026-12-17 10:30:00']) === null, 'daArray con un access token che non è un testo = null, senza avvisi');
$t3 = Token::daArray(['access_token' => 'x', 'refresh_token' => ['y'], 'scadenza' => '2026-12-17 10:30:00']);
verifica($t3 !== null && $t3->refreshToken() === '' && $t3->accessToken() === 'x', 'daArray con un refresh token non leggibile: token senza refresh');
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

echo PHP_EOL . "401 che non riguarda il token (permessi)" . PHP_EOL;
// le due risposte 401 viste sulla demo di Aruba (dicembre 2026)
$senzaDelega = static function (): Risposta {
	return new Risposta(401, ['Content-Type' => 'application/json'], '{"Type":"https://tools.ietf.org/html/rfc7231#section-6.5.1","Title":"Unauthorized","Status":401,"Detail":"Non autorizzato: delega FAW-IN non presente","Instance":"/api/v2/invoices-in","Message":null}');
};
$tokenNonValido = static function (): Risposta {
	return new Risposta(401, ['WWW-Authenticate' => 'Bearer error="invalid_token", error_description="The token expired"'], '');
};
$trPer = new TrasportoFinto();
$nuovo_client_permessi = static function () use ($trPer): Client {
	$trPer->richieste = [];
	return new Client('u', 'p', Ambiente::DEMO, opzioni($trPer, ['pausa_chiamate' => 0, 'token' => new Token('T', 'R', new DateTimeImmutable('2026-12-31 00:00:00', new DateTimeZone('UTC')))]));
};
$filtriPer = ['receiverCountry' => 'IT', 'receiverVatcode' => '01234567890'];
$daPer = new DateTimeImmutable('2026-12-01', new DateTimeZone('UTC'));
$aPer = new DateTimeImmutable('2026-12-02', new DateTimeZone('UTC'));

$trPer->risposte = [$senzaDelega()];
try {
	$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer, $filtriPer);
	verifica(false, '401 senza delega deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
	verifica(get_class($e) === ErroreRisposta::class && $e->statoHttp() === 401, '401 senza delega: ErroreRisposta con stato 401 (prima: nuovo login)');
	verifica(count($trPer->richieste) === 1, '401 senza delega: una sola chiamata, nessun login');
	verifica($e->getMessage() === 'Aruba ha risposto con un errore (HTTP 401): Non autorizzato: delega FAW-IN non presente' && str_contains($e->corpoRisposta(), 'FAW-IN'), '401 senza delega: il messaggio riporta il motivo scritto da Aruba');
}
$trPer->risposte = [$tokenNonValido(), login_ok('A9', 'R9'), json_ok(['content' => [], 'totalPages' => 0])];
$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer, $filtriPer);
verifica(count($trPer->richieste) === 3 && str_contains($trPer->richieste[1]['url'], '/auth/signin') && in_array('Authorization: Bearer A9', $trPer->richieste[2]['intestazioni'], true), '401 con WWW-Authenticate (token non valido): nuovo login e ripetizione, come prima');
$trPer->risposte = [new Risposta(401, ['WWW-Authenticate' => 'Bearer error="invalid_token"'], '{"Detail":"token scaduto"}'), login_ok('A9', 'R9'), json_ok(['content' => [], 'totalPages' => 0])];
$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer, $filtriPer);
verifica(count($trPer->richieste) === 3, '401 con WWW-Authenticate e un JSON nel corpo: resta un problema di token, nuovo login');
$trPer->risposte = [new Risposta(401, [], '<html>Unauthorized</html>'), login_ok('A9', 'R9'), json_ok(['content' => [], 'totalPages' => 0])];
$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer, $filtriPer);
verifica(count($trPer->richieste) === 3, '401 senza WWW-Authenticate ma senza JSON: non riconosciuto, nuovo login come prima');
// token sostituito altrove e, dopo il nuovo login, cedente senza delega: l'errore finale è quello dei permessi
$trPer->risposte = [$tokenNonValido(), login_ok('A9', 'R9'), $senzaDelega()];
try {
	$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer, $filtriPer);
	verifica(false, '401 senza delega dopo il nuovo login deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
	verifica(get_class($e) === ErroreRisposta::class && count($trPer->richieste) === 3, 'token non valido, poi senza delega: un solo login e ErroreRisposta 401, non ErroreAutenticazione');
}
$trPer->risposte = [$tokenNonValido(), login_ok('A9', 'R9'), $tokenNonValido()];
try {
	$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer, $filtriPer);
	verifica(false, 'secondo 401 del token deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
	verifica($e instanceof ErroreAutenticazione && count($trPer->richieste) === 3, 'token rifiutato anche dopo il nuovo login: ErroreAutenticazione, come prima');
}
// in un invio il 401 dei permessi non è un esito incerto: Aruba ha risposto che non l'ha eseguito
$trPer->risposte = [$senzaDelega()];
try {
	$nuovo_client_permessi()->fattureInviate()->carica('<x/>');
	verifica(false, '401 senza delega su un invio deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
	verifica(get_class($e) === ErroreRisposta::class && $e->statoHttp() === 401 && count($trPer->richieste) === 1, 'invio con 401 dei permessi: ErroreRisposta 401, nessun login e nessun InvioIncerto');
}
$trPer->risposte = [json_ok(['Type' => 'x', 'Title' => 'Bad request', 'Status' => 400, 'Detail' => "Parametro obbligatorio. (Parameter 'receiverCountry')"], 400)];
try {
	$nuovo_client_permessi()->fattureRicevute()->cerca($daPer, $aPer);
	verifica(false, '400 deve dare errore');
} catch (ErroreRisposta $e) {
	verifica($e->getMessage() === "Aruba ha risposto con un errore (HTTP 400): Parametro obbligatorio. (Parameter 'receiverCountry')", 'errore 400 dei servizi v2: nel messaggio il campo Detail (prima il JSON grezzo)');
}

echo PHP_EOL . "Login e rinnovo con Aruba in errore" . PHP_EOL;
// client con un token a 2 minuti dalla scadenza (dentro il margine: va rinnovato) e risposte preparate
$conTokenDaRinnovare = static function (array $risposte): array {
	$t = new TrasportoFinto();
	$t->risposte = $risposte;
	$scadenza = (new DateTimeImmutable('@' . (int) $GLOBALS['ora']))->modify('+2 minutes');
	$salvati = 0;
	$c = new Client('u', 'segreta123', Ambiente::DEMO, opzioni($t, [
		'token' => new Token('AV', 'RV', $scadenza),
		'quando_cambia_token' => static function () use (&$salvati): void {
			$salvati++;
		},
	]));
	try {
		$c->account()->userInfo();
		$errore = null;
	} catch (Throwable $e) {
		$errore = $e;
	}
	return [$errore, $t, $c, $salvati];
};
[$e, $t] = $conTokenDaRinnovare([new Risposta(503, [], '<html>Service Unavailable</html>')]);
verifica($e instanceof LoginNonDisponibile && !$e instanceof ErroreAutenticazione && count($t->richieste) === 1, 'rinnovo con HTTP 503: LoginNonDisponibile, nessun login con la password subito dopo');
verifica($e instanceof ErroreRisposta && $e->statoHttp() === 503 && strpos($e->getMessage(), 'non delle credenziali') !== false && strpos($e->getMessage(), 'Service Unavailable') !== false, 'il messaggio dice che non dipende dalle credenziali e riporta il testo di Aruba');
[$e, $t, $c, $salvati] = $conTokenDaRinnovare([new Risposta(500, [], '')]);
verifica($e instanceof LoginNonDisponibile && $c->token()->accessToken() === 'AV' && $salvati === 0, 'rinnovo con HTTP 500: il token di prima resta, quando_cambia_token non chiamata');
[$e, $t] = $conTokenDaRinnovare([new Risposta(429, ['Retry-After' => '60'], '')]);
verifica($e instanceof LimiteChiamate && count($t->richieste) === 1, 'rinnovo con HTTP 429: LimiteChiamate, nessun login con la password');
[$e, $t] = $conTokenDaRinnovare([new ErroreConnessione('Connessione ad Aruba non riuscita (cURL 28)', true)]);
verifica($e instanceof ErroreConnessione && count($t->richieste) === 1, 'rinnovo senza risposta: ErroreConnessione, nessun login con la password');
[$e, $t, $c] = $conTokenDaRinnovare([json_ok(['error' => 'invalid_grant'], 400), login_ok('AN', 'RN', 'Thu, 17 Dec 2026 13:00:00 GMT'), json_ok(['username' => 'utente'])]);
parse_str($t->richieste[1]['corpo'] ?? '', $campi);
verifica($e === null && count($t->richieste) === 3 && ($campi['grant_type'] ?? '') === 'password' && $c->token()->accessToken() === 'AN', 'rinnovo rifiutato (400): login con la password, come prima');
[$e, $t] = $conTokenDaRinnovare([json_ok(['error' => 'invalid_grant'], 400), new Risposta(502, [], '')]);
verifica($e instanceof LoginNonDisponibile && $e->statoHttp() === 502 && count($t->richieste) === 2, 'rinnovo rifiutato e login con HTTP 502: LoginNonDisponibile');

// login con la password (nessun token salvato)
$esitoLogin = static function (Risposta $risposta): ?Throwable {
	$t = new TrasportoFinto();
	$t->risposte = [$risposta];
	try {
		(new Client('u', 'segreta123', Ambiente::DEMO, opzioni($t)))->account()->userInfo();
	} catch (Throwable $e) {
		return $e;
	}
	return null;
};
$e = $esitoLogin(new Risposta(503, [], ''));
verifica($e instanceof LoginNonDisponibile && !$e instanceof ErroreAutenticazione, 'login con HTTP 503: LoginNonDisponibile, non ErroreAutenticazione');
$e = $esitoLogin(json_ok(['message' => 'An error has occurred.'], 500));
verifica($e instanceof LoginNonDisponibile && substr($e->getMessage(), -24) === ': An error has occurred.' && $e->corpoRisposta() !== '', 'login con HTTP 500 e JSON: nel messaggio il testo di Aruba');
$e = $esitoLogin(new Risposta(200, [], '{"access_token":"SEGRETO-TRONC'));
verifica($e instanceof LoginNonDisponibile && $e->corpoRisposta() === '' && strpos($e->getMessage(), 'SEGRETO') === false, 'login con risposta 200 troncata: LoginNonDisponibile, senza il pezzo di token nel messaggio o nel corpo');
$e = $esitoLogin(new Risposta(200, [], '<html>Manutenzione</html>'));
verifica($e instanceof LoginNonDisponibile && $e->statoHttp() === 200, 'login con una pagina HTML (200): LoginNonDisponibile');
$e = $esitoLogin(json_ok(['error' => 'invalid_grant', 'error_description' => 'The user name or password is incorrect.'], 400));
verifica($e instanceof ErroreAutenticazione && $e->statoHttp() === 400 && strpos($e->getMessage(), 'segreta123') === false, 'login con HTTP 400: resta ErroreAutenticazione');
$e = $esitoLogin(new Risposta(401, [], ''));
verifica($e instanceof ErroreAutenticazione, 'login con HTTP 401 senza corpo: ErroreAutenticazione');
$e = $esitoLogin(json_ok(['error' => 'invalid_client']));
verifica($e instanceof ErroreAutenticazione && $e->corpoRisposta() === '', 'login con HTTP 200 e "error" di Aruba: ErroreAutenticazione');

echo PHP_EOL . "Orologio del computer diverso da quello di Aruba" . PHP_EOL;
// tre chiamate di fila con un token la cui scadenza secondo Aruba (.expires) è $scarto minuti lontana dall'ora locale
$loginPerTreChiamate = static function (int $scartoMinuti): int {
	$t = new TrasportoFinto();
	$scadenzaAruba = (new DateTimeImmutable('@' . (int) $GLOBALS['ora']))->modify(($scartoMinuti >= 0 ? '+' : '') . $scartoMinuti . ' minutes');
	$t->risposte = [login_ok('AO', 'RO', $scadenzaAruba->format('D, d M Y H:i:s') . ' GMT'), json_ok([]), json_ok([]), json_ok([])];
	$c = new Client('u', 'p', Ambiente::DEMO, opzioni($t));
	try {
		for ($i = 0; $i < 3; $i++) {
			$c->account()->userInfo();
		}
	} catch (Throwable $e) {
		return -1; // una richiesta non prevista: ha tentato un altro login
	}
	return count(array_filter($t->richieste, static function (array $r): bool {
		return strpos($r['url'], '/auth/signin') !== false;
	}));
};
verifica($loginPerTreChiamate(-10) === 1, 'computer avanti di 40 minuti (per Aruba il token scade 10 minuti fa): un solo login per tre chiamate');
verifica($loginPerTreChiamate(3) === 1, 'computer avanti di 27 minuti (scadenza di Aruba dentro il margine): un solo login');
verifica($loginPerTreChiamate(70) === 1, 'computer indietro di 40 minuti: un solo login');

echo PHP_EOL . "Errori di Aruba (senza mbstring e ctype, che il package non richiede)" . PHP_EOL;
// stato 500 con una pagina HTML: nel messaggio vanno i primi 200 caratteri del testo, senza spezzare una lettera accentata
$erroreDi = static function (Risposta $risposta): ?Throwable {
	$t = new TrasportoFinto();
	$t->risposte = [login_ok(), $risposta];
	try {
		(new Client('u', 'p', Ambiente::DEMO, opzioni($t)))->account()->userInfo();
	} catch (Throwable $e) {
		return $e;
	}
	return null;
};
$e = $erroreDi(new Risposta(500, [], '<html><body>' . str_repeat('è', 300) . '</body></html>'));
verifica($e instanceof ErroreRisposta && preg_match('/\(HTTP 500\): (è{200})$/u', $e->getMessage()) === 1, 'errore HTML: ErroreRisposta con i primi 200 caratteri (lettere accentate intere)');
$e = $erroreDi(new Risposta(500, [], str_repeat("\xE8", 300)));
verifica($e instanceof ErroreRisposta && substr($e->getMessage(), -200) === str_repeat("\xE8", 200) && substr($e->getMessage(), -202, 2) === ': ', 'errore con testo non UTF-8: ErroreRisposta con i primi 200 byte');
$e = $erroreDi(json_ok(['message' => 'Servizio non disponibile'], 503));
verifica($e instanceof ErroreRisposta && $e->statoHttp() === 503 && substr($e->getMessage(), -26) === ': Servizio non disponibile', 'errore JSON: nel messaggio il testo di Aruba');
$e = $erroreDi(new Risposta(429, ['Retry-After' => 'Thu, 17 Dec 2026 10:05:00 GMT'], ''));
verifica($e instanceof LimiteChiamate && $e->riprovaTraSecondi() === null, '429 con Retry-After non numerico: LimiteChiamate senza secondi');
$e = $erroreDi(new Risposta(429, ['Retry-After' => '120'], ''));
verifica($e instanceof LimiteChiamate && $e->riprovaTraSecondi() === 120, '429 con Retry-After numerico: 120 secondi');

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
try {
	Utilita::decodificaFile('questo non è base64 !!');
	verifica(false, 'base64 non valido deve dare errore');
} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
	verifica($e instanceof ErroreRisposta && $e->statoHttp() === null && $e->corpoRisposta() === '', 'base64 non valido: ErroreRisposta, preso da catch (ArubaException) (prima InvalidArgumentException)');
}
verifica(Utilita::decodificaFile(null) === '' && Utilita::decodificaFile('') === '', 'file assente (null o vuoto): stringa vuota, come prima');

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
} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
	verifica(count($trSim->richieste) === 0, 'file oltre 5 MB rifiutato senza chiamate');
	verifica($e instanceof \Itajackass\ArubaFe\Eccezioni\ErroreInvio && $e->codiceAruba() === '0033' && $e->statoHttp() === null, 'file oltre 5 MB: ErroreInvio con il codice 0033 di Aruba e statoHttp null (prima InvalidArgumentException)');
	verifica(str_contains($e->getMessage(), 'Fattura non inviata (codice 0033): Il file della fattura supera i 5 MB') && str_contains($e->getMessage(), 'Aruba non è stata chiamata') && !str_contains($e->getMessage(), 'ha rifiutato'), 'il messaggio dice che Aruba non è stata chiamata');
}
foreach (['carica', 'caricaFirmata'] as $metodo) {
	try {
		$inviate->$metodo('');
		verifica(false, 'file vuoto deve dare errore');
	} catch (\Itajackass\ArubaFe\Eccezioni\ArubaException $e) {
		verifica($e instanceof \Itajackass\ArubaFe\Eccezioni\ErroreInvio && $e->codiceAruba() === '0002' && $e->descrizioneAruba() === 'Il file della fattura è vuoto' && count($trSim->richieste) === 0, $metodo . ' con il file vuoto: ErroreInvio 0002 senza chiamate');
	}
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

echo PHP_EOL . "Invio dall'esito incerto" . PHP_EOL;
// cosa esce da un invio quando il trasporto fallisce o Aruba risponde con un errore
$esitoInvio = static function ($risposta, ?callable $operazione = null): Throwable {
	$t = new TrasportoFinto();
	$t->risposte = [login_ok(), $risposta];
	$c = new Client('u', 'p', Ambiente::DEMO, opzioni($t));
	try {
		$operazione ? $operazione($c) : $c->fattureInviate()->carica('<x/>');
	} catch (Throwable $e) {
		return $e;
	}
	return new LogicException('nessun errore');
};
$timeout = 'Connessione ad Aruba non riuscita (cURL 28): Operation timed out';
$e = $esitoInvio(new ErroreConnessione($timeout, true));
verifica($e instanceof InvioIncerto && !$e instanceof ErroreConnessione && $e->getPrevious() instanceof ErroreConnessione && $e->statoHttp() === null && strpos($e->getMessage(), 'cURL 28') !== false, 'invio partito senza risposta: InvioIncerto (non ErroreConnessione), con l\'errore di partenza');
$e = $esitoInvio(new ErroreConnessione($timeout));
verifica($e instanceof InvioIncerto, 'trasporto che non sa dire se la richiesta era partita: InvioIncerto');
$e = $esitoInvio(new ErroreConnessione('Connessione ad Aruba non riuscita (cURL 7): Failed to connect', false));
verifica($e instanceof ErroreConnessione && $e->richiestaInviata() === false, 'invio mai partito: resta ErroreConnessione');
$e = $esitoInvio(new ErroreConnessione($timeout, true), static function (Client $c): void {
	$c->account()->userInfo();
});
verifica($e instanceof ErroreConnessione, 'lettura senza risposta: resta ErroreConnessione (si può riprovare)');
$tLogin = new TrasportoFinto();
$tLogin->risposte = [new ErroreConnessione($timeout, true)];
try {
	(new Client('u', 'p', Ambiente::DEMO, opzioni($tLogin)))->fattureInviate()->carica('<x/>');
	verifica(false, 'login senza risposta deve dare errore');
} catch (Throwable $e) {
	verifica($e instanceof ErroreConnessione && count($tLogin->richieste) === 1, 'login senza risposta prima di un invio: ErroreConnessione, la fattura non è partita');
}
foreach ([500, 502, 504] as $stato) {
	$e = $esitoInvio(new Risposta($stato, [], '<html>errore</html>'));
	verifica($e instanceof InvioIncerto && $e->statoHttp() === $stato && $e->getPrevious() instanceof ErroreRisposta, "invio con HTTP {$stato} senza codice di Aruba: InvioIncerto");
}
$e = $esitoInvio(json_ok(['errorCode' => '0096', 'errorDescription' => 'extra-schema'], 500));
verifica($e instanceof \Itajackass\ArubaFe\Eccezioni\ErroreInvio && $e->codiceAruba() === '0096', 'invio con HTTP 500 e codice di Aruba: ErroreInvio (rifiuto certo)');
foreach ([503, 413, 400] as $stato) {
	$e = $esitoInvio(new Risposta($stato, [], '<html>errore</html>'));
	verifica($e instanceof ErroreRisposta && $e->statoHttp() === $stato, "invio con HTTP {$stato}: ErroreRisposta (non eseguito)");
}
$e = $esitoInvio(new Risposta(504, [], ''), static function (Client $c): void {
	$c->fattureRicevute()->inviaEsito('IT01879020517_jtlk1.xml.p7m', 1263, 'EC01');
});
verifica($e instanceof InvioIncerto && $e->statoHttp() === 504, 'esito committente con HTTP 504: InvioIncerto');
$e = $esitoInvio(new ErroreConnessione($timeout, true), static function (Client $c): void {
	$c->fattureInviate()->caricaFirmata('p7m');
});
verifica($e instanceof InvioIncerto, 'uploadSigned partito senza risposta: InvioIncerto');

// cURL vero su questo computer (nessuna rete esterna): una porta in ascolto che non risponde riceve la richiesta
// (la accetta il sistema operativo), una porta chiusa no
if (extension_loaded('curl')) {
	$porta = stream_socket_server('tcp://127.0.0.1:0');
	$indirizzo = stream_socket_get_name($porta, false);
	try {
		(new TrasportoCurl())->invia('POST', 'http://' . $indirizzo . '/x', ['Content-Type: application/json'], '{"a":1}', 1);
		verifica(false, 'cURL: una porta che non risponde deve dare errore');
	} catch (ErroreConnessione $e) {
		verifica($e->richiestaInviata() === true, 'cURL: timeout dopo aver spedito la richiesta = richiesta partita');
	}
	fclose($porta);
	try {
		(new TrasportoCurl())->invia('POST', 'http://' . $indirizzo . '/x', ['Content-Type: application/json'], '{"a":1}', 2);
		verifica(false, 'cURL: una porta chiusa deve dare errore');
	} catch (ErroreConnessione $e) {
		verifica($e->richiestaInviata() === false, 'cURL: connessione rifiutata = richiesta mai partita');
	}
} else {
	echo '  --  prove con cURL saltate: estensione curl non caricata' . PHP_EOL;
}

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

echo PHP_EOL . "Opzioni scritte male o del tipo sbagliato" . PHP_EOL;
$trOpz = new TrasportoFinto();
$tokenOpz = new Token('T', 'R', new DateTimeImmutable('2026-12-17 23:00:00', new DateTimeZone('UTC')));
// messaggio dell'InvalidArgumentException lanciata dal costruttore, null se il client si crea
$errore_opzioni = static function (array $opzioni) use ($trOpz): ?string {
	try {
		new Client('u', 'p', Ambiente::DEMO, opzioni($trOpz, $opzioni));
		return null;
	} catch (InvalidArgumentException $e) {
		return $e->getMessage();
	}
};

$m = (string) $errore_opzioni(['pausa_chiamata' => 0]);
verifica(str_contains($m, '"pausa_chiamata"') && str_contains($m, 'forse "pausa_chiamate"?') && str_contains($m, 'Opzioni valide: token, quando_cambia_token'), 'nome scritto male: errore con il nome giusto suggerito e l\'elenco dei nomi validi');
verifica(str_contains((string) $errore_opzioni(['verificaSsl' => false]), 'forse "verifica_ssl"?'), 'verificaSsl: suggerita verifica_ssl');
verifica(str_contains((string) $errore_opzioni(['Timeout' => 10]), 'forse "timeout"?'), 'Timeout con la maiuscola: suggerita timeout');
$m = (string) $errore_opzioni(['proxy' => 'x', 'pausa_chiamata' => 0]);
verifica(str_contains($m, 'Opzioni del client sconosciute: "proxy", "pausa_chiamata" (forse'), 'due nomi sbagliati: elencati tutti e due, nessun suggerimento a caso');
verifica(str_contains((string) $errore_opzioni([0 => $tokenOpz]), 'sconosciuta: "0"'), 'array senza nomi: rifiutato');

$m = (string) $errore_opzioni(['verifica_ssl' => 'false']);
verifica(str_contains($m, '"verifica_ssl" deve essere true o false') && str_contains($m, 'la stringa "false"'), "'verifica_ssl' => 'false' (stringa): rifiutata, prima valeva true");
verifica($errore_opzioni(['verifica_ssl' => 0]) !== null && $errore_opzioni(['verifica_ssl' => 'no']) !== null, 'verifica_ssl 0 e "no": rifiutate');
verifica($errore_opzioni(['verifica_ssl' => false, 'file_ca' => null]) === null && $errore_opzioni(['verifica_ssl' => true]) === null, 'verifica_ssl true / false insieme a un trasporto: accettate (null = opzione non indicata)');
verifica($errore_opzioni(['file_ca' => '']) !== null && $errore_opzioni(['file_ca' => 123]) !== null && $errore_opzioni(['file_ca' => 'C:/cacert.pem']) === null, 'file_ca: solo una stringa non vuota');

verifica(str_contains((string) $errore_opzioni(['timeout' => 0]), 'non inferiore a 1'), 'timeout 0: rifiutato (prima diventava 1 secondo)');
verifica($errore_opzioni(['timeout' => 'un minuto']) !== null && $errore_opzioni(['timeout' => true]) !== null && $errore_opzioni(['timeout' => 30.5]) !== null && $errore_opzioni(['timeout' => [60]]) !== null, 'timeout con testo, booleano, decimali o array: rifiutato');
verifica($errore_opzioni(['timeout' => '60', 'margine_token' => 120.0, 'pausa_chiamate' => '2.5']) === null, 'numeri scritti come stringa ("60", "2.5"): accettati');
verifica(str_contains((string) $errore_opzioni(['pausa_chiamate' => -1]), 'non inferiore a 0') && $errore_opzioni(['margine_token' => -5]) !== null, 'pausa e margine negativi: rifiutati');
verifica($errore_opzioni(['pausa_chiamate' => NAN]) !== null && $errore_opzioni(['pausa_chiamate' => '5 secondi']) !== null, 'pausa NAN o con testo: rifiutata');

verifica(str_contains((string) $errore_opzioni(['quando_cambia_token' => 'funzione_che_non_esiste']), 'deve essere una funzione'), 'quando_cambia_token non richiamabile: rifiutata');
verifica($errore_opzioni(['orologio' => 12]) !== null && $errore_opzioni(['attesa' => 'x y']) !== null, 'orologio e attesa non richiamabili: rifiutati');
$m = (string) $errore_opzioni(['token' => 'eyJ-token-segreto']);
verifica(str_contains($m, 'Token::daArray()') && !str_contains($m, 'segreto'), 'token passato come stringa: errore che non riporta il token');
verifica(str_contains((string) $errore_opzioni(['trasporto' => new stdClass()]), 'deve essere un oggetto Trasporto'), 'trasporto che non è un Trasporto: InvalidArgumentException (prima TypeError)');
verifica(count($trOpz->richieste) === 0, 'tutti gli errori prima di qualsiasi chiamata');

// le opzioni accettate come stringa valgono davvero
$trOpz->risposte = [json_ok([]), json_ok([])];
$attese = [];
$clientOpz = new Client('u', 'p', Ambiente::DEMO, opzioni($trOpz, ['token' => $tokenOpz, 'pausa_chiamate' => '2.5']));
$clientOpz->account()->userInfo();
$clientOpz->account()->userInfo();
verifica(count($attese) === 1 && abs($attese[0] - 2.5) < 0.001, 'pausa_chiamate "2.5": attesa di 2,5 secondi');

// cercaTutte: stesso controllo; essendo un generator l'errore esce alla prima lettura
$trOpz->richieste = [];
$errore_cerca = static function (array $opzioni) use ($clientOpz): ?string {
	try {
		foreach ($clientOpz->fattureRicevute()->cercaTutte(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-02'), [], $opzioni) as $lotto) {
		}
		return null;
	} catch (InvalidArgumentException $e) {
		return $e->getMessage();
	}
};
$m = (string) $errore_cerca(['quando_finestra_completa' => static function (): void {
}]);
verifica(str_contains($m, 'Opzione di cercaTutte() sconosciuta') && str_contains($m, 'forse "quando_finestra_completata"?'), 'cercaTutte: nome scritto male rifiutato (prima il punto raggiunto non si salvava mai)');
verifica($errore_cerca(['dimensione' => 0]) !== null && $errore_cerca(['giorni_finestra' => 'due']) !== null && $errore_cerca(['quando_finestra_completata' => 'x y']) !== null, 'cercaTutte: dimensione 0, giorni con testo, funzione non richiamabile rifiutati');
verifica(count($trOpz->richieste) === 0, 'cercaTutte: errori senza chiamare Aruba');
$trOpz->risposte = [json_ok(['content' => [], 'totalPages' => 0])];
verifica($errore_cerca(['dimensione' => '50', 'giorni_finestra' => 2, 'quando_finestra_completata' => null]) === null && str_contains($trOpz->richieste[0]['url'], 'size=50'), 'cercaTutte: opzioni giuste accettate, dimensione "50" usata');

echo PHP_EOL . "Filtri di ricerca scritti male" . PHP_EOL;
$trFil = new TrasportoFinto();
$clientFil = new Client('u', 'p', Ambiente::DEMO, opzioni($trFil, ['pausa_chiamate' => 0, 'token' => new Token('T', 'R', new DateTimeImmutable('2026-12-17 23:00:00', new DateTimeZone('UTC')))]));
$daFil = new DateTimeImmutable('2026-12-01 00:00:00', new DateTimeZone('UTC'));
$aFil = new DateTimeImmutable('2026-12-02 00:00:00', new DateTimeZone('UTC'));
// messaggio dell'InvalidArgumentException di cerca(), null se la ricerca parte
$errore_filtri = static function ($servizio, array $filtri) use ($trFil, $daFil, $aFil): ?string {
	$trFil->risposte = [json_ok(['content' => [], 'totalPages' => 0])];
	try {
		$servizio->cerca($daFil, $aFil, $filtri);
		return null;
	} catch (InvalidArgumentException $e) {
		return $e->getMessage();
	}
};

$m = (string) $errore_filtri($clientFil->fattureRicevute(), ['senderVatcod' => '01234567890']);
verifica(str_contains($m, 'Filtro di ricerca delle fatture ricevute sconosciuto: "senderVatcod" (forse "senderVatcode"?)') && str_contains($m, 'Filtri validi: receiverCountry, receiverVatcode'), 'senderVatcod (errore di battitura): rifiutato con il nome giusto suggerito, prima arrivava ad Aruba che lo ignorava');
verifica(str_contains((string) $errore_filtri($clientFil->fattureInviate(), ['receiverFiscalcod' => 'X']), 'delle fatture inviate sconosciuto: "receiverFiscalcod" (forse "receiverFiscalcode"?)'), 'stesso controllo sulle fatture inviate');
// le maiuscole non contano, come per Aruba: il nome viene riportato a quello della documentazione
$trFil->richieste = [];
$esito = $errore_filtri($clientFil->fattureRicevute(), ['senderVatCode' => '01234567890', 'RECEIVERCOUNTRY' => 'IT', 'modifiedstartdate' => new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('UTC'))]);
parse_str((string) parse_url($trFil->richieste[0]['url'] ?? '', PHP_URL_QUERY), $q);
verifica($esito === null && ($q['senderVatcode'] ?? '') === '01234567890' && ($q['receiverCountry'] ?? '') === 'IT' && ($q['modifiedStartDate'] ?? '') === '2026-12-01T10:00:00.000Z' && !isset($q['senderVatCode'], $q['RECEIVERCOUNTRY']), 'senderVatCode, RECEIVERCOUNTRY, modifiedstartdate: accettati e mandati con il nome della documentazione');
verifica(str_contains((string) $errore_filtri($clientFil->fattureRicevute(), ['senderVatcode' => 'A', 'senderVatCode' => 'B']), 'Il filtro "senderVatcode" è indicato due volte'), 'lo stesso filtro con due maiuscole diverse: rifiutato');
verifica(str_contains((string) $errore_filtri($clientFil->fattureRicevute(), ['Page' => 3]), '"page" non si passa tra i filtri') && $errore_filtri($clientFil->fattureRicevute(), ['STATUS' => 'Inviata']) !== null, 'Page tra i filtri e STATUS sulle ricevute: rifiutati anche con altre maiuscole');
verifica($errore_filtri($clientFil->fattureRicevute(), ['status' => 'Inviata']) !== null && $errore_filtri($clientFil->fattureInviate(), ['status' => 'Inviata']) === null, 'status: solo per le inviate');
verifica($errore_filtri($clientFil->fattureInviate(), ['senderFiscalcode' => 'X']) !== null && $errore_filtri($clientFil->fattureRicevute(), ['senderFiscalcode' => 'X']) === null, 'senderFiscalcode: solo per le ricevute');
verifica($errore_filtri($clientFil->fattureRicevute(), ['receiverFiscalcode' => 'X']) !== null && $errore_filtri($clientFil->fattureInviate(), ['receiverFiscalcode' => 'X']) === null, 'receiverFiscalcode: solo per le inviate');
$m = (string) $errore_filtri($clientFil->fattureRicevute(), ['partitaIva' => 'X', 'senderVatcod' => 'Y']);
verifica(str_contains($m, 'Filtri di ricerca delle fatture ricevute sconosciuti: "partitaIva", "senderVatcod" (forse'), 'due filtri sbagliati: elencati tutti e due');
verifica(str_contains((string) $errore_filtri($clientFil->fattureRicevute(), ['page' => 3]), '"page" non si passa tra i filtri') && $errore_filtri($clientFil->fattureRicevute(), ['creationStartDate' => $daFil]) !== null && $errore_filtri($clientFil->fattureRicevute(), ['size' => 50]) !== null, 'page, size e date di creazione tra i filtri: rifiutati (prima erano sostituiti in silenzio)');
verifica(str_contains((string) $errore_filtri($clientFil->fattureInviate(), ['status' => ['Inviata', 'Consegnata']]), 'Il filtro "status" deve essere una stringa'), 'filtro con un array: rifiutato');
verifica($errore_filtri($clientFil->fattureRicevute(), ['senderCountry' => true]) !== null && $errore_filtri($clientFil->fattureRicevute(), ['documentType' => $daFil]) !== null, 'filtro booleano e data su un filtro che non è una data: rifiutati');
$trFil->richieste = [];
verifica($errore_filtri($clientFil->fattureRicevute(), ['modifiedStartDate' => 12.5]) !== null && count($trFil->richieste) === 0, 'tutti gli errori prima di chiamare Aruba');

$trFil->richieste = [];
$esito = $errore_filtri($clientFil->fattureRicevute(), [
	'receiverCountry' => 'IT',
	'receiverVatcode' => '01234567890',
	'senderVatcode' => '',                       // vuoto: non si manda
	'documentType' => null,                      // null: non si manda
	'modifiedStartDate' => new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('Europe/Rome')),
	'modifiedEndDate' => '2026-12-02T00:00:00.000Z',
]);
parse_str((string) parse_url($trFil->richieste[0]['url'] ?? '', PHP_URL_QUERY), $q);
ksort($q);
verifica($esito === null && $q === [
	'creationEndDate' => '2026-12-02T00:00:00.000Z',
	'creationStartDate' => '2026-12-01T00:00:00.000Z',
	'modifiedEndDate' => '2026-12-02T00:00:00.000Z',
	'modifiedStartDate' => '2026-12-01T09:00:00.000Z',
	'page' => '1',
	'receiverCountry' => 'IT',
	'receiverVatcode' => '01234567890',
	'size' => '100',
], 'filtri giusti: mandati come prima (data convertita in ISO UTC, vuoti e null non mandati)');

// cercaTutte: il filtro sbagliato esce anche con un intervallo vuoto, dove cerca() non viene chiamata
$trFil->richieste = [];
foreach ([[$daFil, $aFil], [$daFil, $daFil]] as [$inizio, $fine]) {
	try {
		foreach ($clientFil->fattureRicevute()->cercaTutte($inizio, $fine, ['senderVatcod' => 'X']) as $lotto) {
		}
		verifica(false, 'cercaTutte con un filtro sbagliato deve dare errore');
	} catch (InvalidArgumentException $e) {
		verifica(str_contains($e->getMessage(), 'forse "senderVatcode"?') && count($trFil->richieste) === 0, 'cercaTutte: filtro sbagliato rifiutato senza chiamate' . ($inizio == $fine ? ' (anche con un intervallo vuoto)' : ''));
	}
}

echo PHP_EOL . "Password e token nascosti" . PHP_EOL;
// valori finti e corti: nella traccia come testo PHP mostra i primi 15 caratteri di ogni stringa
$segreti = ['PW-SEGRETA', 'ACC-SEGRETO', 'REF-SEGRETO'];
$visibili = static function (string $testo) use ($segreti): array {
	return array_values(array_filter($segreti, static function (string $s) use ($testo): bool {
		return str_contains($testo, $s);
	}));
};
// tutto quello che un log può scrivere di un'eccezione: messaggio, traccia come testo, argomenti della traccia
$testo_eccezione = static function (Throwable $e): string {
	$testo = '';
	for (; $e !== null; $e = $e->getPrevious()) {
		$testo .= $e . PHP_EOL . print_r($e->getTrace(), true);
	}
	return $testo;
};
$trSeg = new TrasportoFinto();
$tokenSeg = new Token('ACC-SEGRETO', 'REF-SEGRETO', new DateTimeImmutable('2026-12-17 23:00:00', new DateTimeZone('UTC')));
$clientSeg = new Client('utente', 'PW-SEGRETA', Ambiente::DEMO, opzioni($trSeg, ['token' => $tokenSeg, 'pausa_chiamate' => 0]));

$stampa = print_r($clientSeg, true);
verifica($visibili($stampa) === [] && str_contains($stampa, '[username] => utente') && str_contains($stampa, '(nascosta)'), 'print_r del client: username sì, password e token no');
ob_start();
var_dump($clientSeg);
verifica($visibili((string) ob_get_clean()) === [], 'var_dump del client: nessun segreto');
verifica($visibili(print_r($clientSeg->fattureInviate(), true)) === [], 'print_r di un servizio (contiene il client): nessun segreto');
$stampa = print_r($tokenSeg, true);
verifica($visibili($stampa) === [] && str_contains($stampa, '2026-12-17 23:00:00 UTC'), 'print_r del token: la scadenza sì, i due token no');
verifica($tokenSeg->toArray() === ['access_token' => 'ACC-SEGRETO', 'refresh_token' => 'REF-SEGRETO', 'scadenza' => '2026-12-17 23:00:00'] && $tokenSeg->accessToken() === 'ACC-SEGRETO', 'toArray() e accessToken() danno ancora i valori veri: salvare il token funziona come prima');

if (PHP_VERSION_ID >= 80200) {
	// #[\SensitiveParameter] esiste da PHP 8.2
	try {
		new Client('utente', 'PW-SEGRETA', Ambiente::DEMO, ['token' => $tokenSeg, 'pausa_chiamata' => 0]);
		verifica(false, 'opzione scritta male deve dare errore');
	} catch (InvalidArgumentException $e) {
		verifica($visibili($testo_eccezione($e)) === [], 'eccezione del costruttore: né la password né il token nella traccia');
	}
	try {
		new Client('utente', 'PW-SEGRETA', Ambiente::DEMO, ['token' => 'ACC-SEGRETO']);
		verifica(false, 'token come stringa deve dare errore');
	} catch (InvalidArgumentException $e) {
		verifica($visibili($testo_eccezione($e)) === [], 'token passato come stringa: non compare né nel messaggio né nella traccia');
	}
	try {
		Token::daRispostaAruba(['refresh_token' => 'REF-SEGRETO']);
		verifica(false, 'risposta senza access_token deve dare errore');
	} catch (ErroreAutenticazione $e) {
		verifica($visibili($testo_eccezione($e)) === [], 'Token::daRispostaAruba in errore: la risposta di Aruba non compare nella traccia');
	}
	// errori nati dopo il login o il rinnovo: nella traccia ci sono signin() (password, refresh token) e il client
	$trSeg->risposte = [new Risposta(503, [], 'Service Unavailable')];
	try {
		(new Client('utente', 'PW-SEGRETA', Ambiente::DEMO, opzioni($trSeg)))->account()->userInfo();
		verifica(false, 'login con 503 deve dare errore');
	} catch (LoginNonDisponibile $e) {
		verifica($visibili($testo_eccezione($e)) === [], 'login non disponibile: la password non compare nella traccia');
	}
	$ora = (float) (new DateTimeImmutable('2026-12-17 23:10:00', new DateTimeZone('UTC')))->getTimestamp();   // token scaduto, rinnovabile
	$trSeg->richieste = [];
	$trSeg->risposte = [new Risposta(503, [], 'Service Unavailable')];
	try {
		(new Client('utente', 'PW-SEGRETA', Ambiente::DEMO, opzioni($trSeg, ['token' => $tokenSeg])))->account()->userInfo();
		verifica(false, 'rinnovo con 503 deve dare errore');
	} catch (LoginNonDisponibile $e) {
		verifica(str_contains((string) $trSeg->richieste[0]['corpo'], 'refresh_token=REF-SEGRETO') && $visibili($testo_eccezione($e)) === [], 'rinnovo non disponibile: il refresh token è stato mandato ma non compare nella traccia');
	}
	if (extension_loaded('curl')) {
		// TrasportoCurl vero verso una porta locale che non risponde (mai Aruba): intestazioni e corpo nella traccia
		$portaSeg = stream_socket_server('tcp://127.0.0.1:0');
		try {
			(new TrasportoCurl())->invia('POST', 'http://' . stream_socket_get_name($portaSeg, false) . '/x', ['Authorization: Bearer ACC-SEGRETO'], 'password=PW-SEGRETA', 1);
			verifica(false, 'cURL: una porta che non risponde deve dare errore');
		} catch (ErroreConnessione $e) {
			verifica($visibili($testo_eccezione($e)) === [], 'TrasportoCurl in errore: né il Bearer né il corpo del login nella traccia');
		}
		fclose($portaSeg);
	} else {
		echo "  --  TrasportoCurl non provato: manca l'estensione curl" . PHP_EOL;
	}
} else {
	echo "  --  tracce delle eccezioni non provate: #[\\SensitiveParameter] esiste da PHP 8.2 (questo è " . PHP_VERSION . ")" . PHP_EOL;
}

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
