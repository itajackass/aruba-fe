<?php

namespace Itajackass\ArubaFe;

use Itajackass\ArubaFe\Eccezioni\ErroreAutenticazione;
use Itajackass\ArubaFe\Eccezioni\ErroreConnessione;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;
use Itajackass\ArubaFe\Eccezioni\InvioIncerto;
use Itajackass\ArubaFe\Eccezioni\LoginNonDisponibile;
use Itajackass\ArubaFe\Eccezioni\LimiteChiamate;
use Itajackass\ArubaFe\Http\Risposta;
use Itajackass\ArubaFe\Http\Trasporto;
use Itajackass\ArubaFe\Http\TrasportoCurl;
use Itajackass\ArubaFe\Servizi\Account;
use Itajackass\ArubaFe\Servizi\FattureInviate;
use Itajackass\ArubaFe\Servizi\FattureRicevute;
use Itajackass\ArubaFe\Servizi\Simulatore;

/**
 * Client delle API v2 di Fatturazione Elettronica di Aruba: ricerca e lettura delle fatture, caricamento delle fatture
 * da inviare (fattureInviate()->carica()), esito committente (fattureRicevute()->inviaEsito()) e simulatore SdI
 * dell'ambiente demo. Non ci sono le comunicazioni, i download in blocco e le callback.
 *
 * Il package non salva niente (né database né file): il token lo riceve chi usa il client con "quando_cambia_token"
 * e lo ripassa con "token".
 *
 * Opzioni del costruttore (tutte facoltative):
 * - token                 Token|null   token salvato in precedenza (evita un login a ogni esecuzione)
 * - quando_cambia_token   callable(Token): void   chiamata dopo ogni login o rinnovo, per salvare il token
 * - pausa_chiamate        float, secondi minimi tra due chiamate ai servizi di questo client (default 5, cioè 12 al
 *                         minuto come il limite delle ricerche). 0 per nessuna pausa
 * - margine_token         int, secondi prima della scadenza in cui il token si rinnova già (default 300)
 * - timeout               int, secondi per ogni richiesta (default 30)
 * - file_ca               string, percorso di un cacert.pem (vedi TrasportoCurl)
 * - verifica_ssl          bool, default true; false per non verificare il certificato di Aruba (sconsigliato: vedi
 *                         TrasportoCurl). Non vale se si passa "trasporto"
 * - trasporto             Trasporto, al posto di cURL (test)
 * - orologio              callable(): float, al posto di microtime(true) (test)
 * - attesa                callable(float $secondi): void, al posto di usleep (test)
 *
 * Un nome di opzione sconosciuto o un valore del tipo sbagliato lancia \InvalidArgumentException (vedi Opzioni): i
 * numeri possono essere anche stringhe numeriche, verifica_ssl solo true o false, null = opzione non indicata.
 */
final class Client
{
	private string $username;
	private string $password;
	private string $ambiente;
	private ?Token $token;
	/** @var callable|null */
	private $quandoCambiaToken;
	private float $pausaChiamate;
	private int $margineToken;
	private int $timeout;
	private Trasporto $trasporto;
	/** @var callable */
	private $orologio;
	/** @var callable */
	private $attesa;
	private ?float $ultimaChiamata = null;

	/** Nomi delle opzioni del costruttore: un nome fuori da questo elenco è un errore (vedi Opzioni::controllaNomi()). */
	private const OPZIONI = ['token', 'quando_cambia_token', 'pausa_chiamate', 'margine_token', 'timeout', 'file_ca', 'verifica_ssl', 'trasporto', 'orologio', 'attesa'];

	/**
	 * @throws \InvalidArgumentException credenziali vuote, ambiente inesistente, opzione sconosciuta o con un valore
	 *                                   del tipo sbagliato
	 */
	public function __construct(
		string $username,
		// #[\SensitiveParameter] (da PHP 8.2; con 8.0 e 8.1 è ignorato): nella traccia di un'eccezione nata qui
		// dentro, che PHP scrive nel log o a video, al posto del valore compare "Object(SensitiveParameterValue)".
		// Senza, la password si leggerebbe nella riga "Client->__construct('utente', 'password', ...)"
		#[\SensitiveParameter] string $password,
		string $ambiente = Ambiente::PRODUZIONE,
		#[\SensitiveParameter] array $opzioni = [] // contiene il token
	) {
		if ($username === '' || $password === '') {
			throw new \InvalidArgumentException('Username e password di Aruba sono obbligatori');
		}
		Ambiente::url($ambiente, Ambiente::HOST_WS); // controlla che l'ambiente esista

		// le opzioni si controllano tutte prima di usarle: un nome scritto male o un valore del tipo sbagliato non
		// deve passare in silenzio (con "pausa_chiamata" restavano i 5 secondi, 'verifica_ssl' => 'false' valeva true)
		Opzioni::controllaNomi($opzioni, self::OPZIONI, 'del client');

		$this->username = $username;
		$this->password = $password;
		$this->ambiente = $ambiente;
		$this->token = Opzioni::oggetto($opzioni, 'token', Token::class, 'usa Token::daArray()');
		$this->quandoCambiaToken = Opzioni::funzione($opzioni, 'quando_cambia_token');
		$this->pausaChiamate = (float) Opzioni::numero($opzioni, 'pausa_chiamate', 5.0, 0, false);
		$this->margineToken = Opzioni::numero($opzioni, 'margine_token', 300, 0, true);
		// almeno 1: per cURL 0 vorrebbe dire "senza limite", e una chiamata senza risposta resterebbe ferma per sempre
		$this->timeout = Opzioni::numero($opzioni, 'timeout', 30, 1, true);
		// file_ca e verifica_ssl si controllano anche quando c'è "trasporto", dove non hanno effetto: chi ha le
		// opzioni in un array solo e nei test cambia il trasporto non deve toglierle
		$fileCa = Opzioni::testo($opzioni, 'file_ca');
		$verificaSsl = Opzioni::booleano($opzioni, 'verifica_ssl', true);
		$this->trasporto = Opzioni::oggetto($opzioni, 'trasporto', Trasporto::class) ?? new TrasportoCurl($fileCa, $verificaSsl);
		$this->orologio = Opzioni::funzione($opzioni, 'orologio') ?? static function (): float {
			return microtime(true);
		};
		$this->attesa = Opzioni::funzione($opzioni, 'attesa') ?? static function (float $secondi): void {
			usleep((int) round($secondi * 1000000));
		};
	}

	public function ambiente(): string
	{
		return $this->ambiente;
	}

	public function fattureRicevute(): FattureRicevute
	{
		return new FattureRicevute($this);
	}

	public function fattureInviate(): FattureInviate
	{
		return new FattureInviate($this);
	}

	public function account(): Account
	{
		return new Account($this);
	}

	/** Simulatore SdI: solo con Ambiente::DEMO, altrimenti \LogicException. */
	public function simulatore(): Simulatore
	{
		return new Simulatore($this);
	}

	/**
	 * Quello che mostrano print_r() e var_dump() del client (e dei servizi, che lo contengono): senza la password. Il
	 * token lo nasconde Token::__debugInfo(). Un client stampato per capire un problema finisce in una pagina, in un
	 * log o in un ticket: lì le credenziali non devono arrivare.
	 *
	 * Non vale per var_export() e per la conversione (array), che leggono le proprietà direttamente.
	 */
	public function __debugInfo(): array
	{
		return [
			'username' => $this->username,
			'password' => '(nascosta)',
			'ambiente' => $this->ambiente,
			'token' => $this->token,
			'quandoCambiaToken' => $this->quandoCambiaToken !== null ? '(funzione)' : null,
			'pausaChiamate' => $this->pausaChiamate,
			'margineToken' => $this->margineToken,
			'timeout' => $this->timeout,
			'trasporto' => $this->trasporto,
		];
	}

	/** Token attuale (null se non c'è ancora stato un login). */
	public function token(): ?Token
	{
		return $this->token;
	}

	/**
	 * Restituisce un token valido: quello che c'è se manca più del margine alla scadenza, altrimenti lo rinnova con
	 * il refresh token (se ancora valido) o fa un nuovo login con la password.
	 *
	 * @param bool $nuovoLogin true per ignorare il token attuale (es. dopo un 401)
	 */
	public function autentica(bool $nuovoLogin = false): Token
	{
		$adesso = $this->adesso();

		if (!$nuovoLogin && $this->token !== null && $this->token->isUtilizzabile($adesso, $this->margineToken)) {
			return $this->token;
		}

		if (!$nuovoLogin && $this->token !== null && $this->token->isRinnovabile($adesso)) {
			try {
				return $this->impostaToken($this->signin([
					'grant_type' => 'refresh_token',
					'refresh_token' => $this->token->refreshToken(),
				]));
			} catch (ErroreAutenticazione $e) {
				// refresh rifiutato (invalid_grant, es. già usato da un altro processo): si prova con la password.
				// Solo questo caso: se Aruba è in errore (LoginNonDisponibile) o ha risposto 429 l'eccezione esce,
				// perché un secondo login subito dopo fallirebbe uguale e conterebbe nel limite di 1 al minuto
			}
		}

		return $this->impostaToken($this->signin([
			'grant_type' => 'password',
			'username' => $this->username,
			'password' => $this->password,
		]));
	}

	/**
	 * GET su un servizio di Aruba, con token, pausa tra le chiamate e un nuovo login se il token risulta non valido.
	 * Usato dai servizi del package; pubblico per chiamare endpoint di lettura non ancora coperti.
	 *
	 * @param string $host Ambiente::HOST_WS o Ambiente::HOST_AUTH
	 * @param array $query i valori null o "" non si mandano
	 */
	public function get(string $host, string $percorso, array $query = []): Risposta
	{
		$url = Ambiente::url($this->ambiente, $host) . $percorso;
		$query = array_filter($query, static function ($valore): bool {
			return $valore !== null && $valore !== '';
		});
		if ($query) {
			$url .= '?' . http_build_query($query);
		}

		return $this->richiesta('GET', $url, null);
	}

	/**
	 * POST con corpo JSON, con le stesse regole di get() (token, pausa, un nuovo login dopo un 401). Oggi la usa solo
	 * il simulatore SdI della demo; pubblico come get() per endpoint non ancora coperti.
	 *
	 * Ripetere dopo un 401 è sicuro anche per una scrittura: Aruba controlla il token prima di eseguire la richiesta.
	 *
	 * @param string $host Ambiente::HOST_WS o Ambiente::HOST_AUTH
	 * @param array $corpo campi del corpo, mandati come JSON
	 */
	public function post(string $host, string $percorso, array $corpo): Risposta
	{
		$json = json_encode($corpo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($json === false) {
			throw new \InvalidArgumentException('Corpo della richiesta non convertibile in JSON: ' . json_last_error_msg());
		}

		return $this->richiesta('POST', Ambiente::url($this->ambiente, $host) . $percorso, $json);
	}

	/** Esegue la richiesta: GET se $corpoJson è null, altrimenti il metodo dato con il corpo JSON. */
	private function richiesta(string $metodo, string $url, ?string $corpoJson): Risposta
	{
		$intestazioni = ['Accept: application/json'];
		if ($corpoJson !== null) {
			$intestazioni[] = 'Content-Type: application/json;charset=UTF-8';
		}

		$tentativo = 1;
		while (true) {
			$token = $this->autentica($tentativo > 1);
			$this->rispettaPausa();

			try {
				$risposta = $this->trasporto->invia($metodo, $url, array_merge($intestazioni, [
					'Authorization: Bearer ' . $token->accessToken(),
				]), $corpoJson, $this->timeout);
			} catch (ErroreConnessione $e) {
				// scrittura partita ma senza risposta (es. timeout): Aruba può averla ricevuta lo stesso, quindi non
				// è un "non raggiungibile" da ripetere. Solo se il trasporto garantisce che non è mai partita
				// (false) resta un ErroreConnessione. Il login non passa di qui: un suo errore non è mai incerto
				if ($metodo !== 'GET' && $e->richiestaInviata() !== false) {
					throw new InvioIncerto(
						'La risposta di Aruba non è arrivata, ma la richiesta era partita: non si sa se Aruba l\'ha ricevuta. '
						. 'Non ripeterla senza aver controllato (' . $e->getMessage() . ')',
						null,
						'',
						$e
					);
				}
				throw $e;
			}

			// 401 = token non più valido anche se non scaduto (es. sostituito da un login fatto altrove):
			// un solo nuovo login e si riprova; un secondo 401 è un errore vero. Non per il 401 dei permessi
			// (vedi rifiutoPerPermessi): lì il token è buono e un nuovo login non cambierebbe niente
			if ($risposta->stato() === 401 && $tentativo === 1 && !self::rifiutoPerPermessi($risposta)) {
				$tentativo++;
				continue;
			}
			break;
		}

		$this->controllaStato($risposta);

		return $risposta;
	}

	// $campi contiene la password o il refresh token: non devono comparire nella traccia di un errore del login
	private function signin(#[\SensitiveParameter] array $campi): Token
	{
		// le credenziali vanno nel corpo, codificate: una password con & o + nella query o non codificata
		// romperebbe la richiesta (e Aruba blocca i login con le credenziali nella query string)
		$risposta = $this->trasporto->invia('POST', Ambiente::url($this->ambiente, Ambiente::HOST_AUTH) . '/auth/signin', [
			'Content-Type: application/x-www-form-urlencoded;charset=UTF-8',
			'Accept: application/json',
		], http_build_query($campi), $this->timeout);

		if ($risposta->stato() === 429) {
			throw $this->limiteChiamate($risposta, 'login');
		}

		$stato = $risposta->stato();
		$dati = json_decode($risposta->corpo(), true);

		if ($stato === 200 && is_array($dati) && !empty($dati['access_token'])) {
			return Token::daRispostaAruba($dati, $this->adesso());
		}

		// Rifiuto di Aruba (credenziali errate, refresh token non più valido, account disattivato): stato 4xx, o un
		// suo "error" nel JSON. Solo questo è un ErroreAutenticazione
		if (($stato >= 400 && $stato < 500) || (is_array($dati) && !empty($dati['error']))) {
			$dettaglio = is_array($dati) ? trim(($dati['error'] ?? '') . ' ' . ($dati['error_description'] ?? '')) : '';
			throw new ErroreAutenticazione(
				'Login Aruba non riuscito (HTTP ' . $stato . ')' . ($dettaglio !== '' ? ': ' . $dettaglio : ''),
				$stato,
				// con stato 200 il corpo non si allega mai: potrebbe contenere un token
				$stato !== 200 ? $risposta->corpo() : ''
			);
		}

		// Tutto il resto è un guasto di Aruba e non dice niente sulle credenziali: errore del server (5xx) o una
		// risposta 200 che non è il JSON con il token (pagina di manutenzione, risposta troncata). Con stato 200 il
		// testo non si riporta e non si allega: una risposta troncata può contenere un pezzo di token
		throw new LoginNonDisponibile(
			'Login Aruba non disponibile (HTTP ' . $stato . '): '
			. ($stato === 200 ? 'la risposta non contiene il token' : 'errore del server di Aruba, non delle credenziali')
			. ', riprovare più tardi' . ($stato !== 200 ? $this->estrattoErrore($risposta) : ''),
			$stato,
			$stato !== 200 ? $risposta->corpo() : ''
		);
	}

	private function impostaToken(Token $token): Token
	{
		$this->token = $token;
		if ($this->quandoCambiaToken !== null) {
			($this->quandoCambiaToken)($token);
		}
		return $token;
	}

	private function controllaStato(Risposta $risposta): void
	{
		$stato = $risposta->stato();

		if ($stato >= 200 && $stato < 300) {
			return;
		}
		if ($stato === 429) {
			throw $this->limiteChiamate($risposta, 'servizio');
		}
		if ($stato === 401 && !self::rifiutoPerPermessi($risposta)) {
			throw new ErroreAutenticazione('Aruba rifiuta il token anche dopo un nuovo login (HTTP 401)', $stato, $risposta->corpo());
		}

		throw new ErroreRisposta('Aruba ha risposto con un errore (HTTP ' . $stato . ')' . $this->estrattoErrore($risposta), $stato, $risposta->corpo());
	}

	/**
	 * Un 401 che non riguarda il token ma i permessi dell'utente. Aruba usa il 401 per due cose diverse (visto sulla
	 * demo, dicembre 2026):
	 * - token non valido: intestazione WWW-Authenticate: Bearer error="invalid_token" e corpo vuoto;
	 * - utente senza permesso per quella richiesta, es. ricerca con la partita IVA di un cedente non registrato
	 *   sull'account: nessuna WWW-Authenticate e un JSON con il motivo ("Detail": "Non autorizzato: delega FAW-IN
	 *   non presente").
	 * Nel secondo caso il token è buono: rifare il login non serve, consuma il limite di 1 login al minuto (anche
	 * nella demo) e, se quel limite è già raggiunto, trasforma l'errore in un 429 che nasconde il motivo vero. Si
	 * riconosce solo il caso sicuro (niente WWW-Authenticate e un JSON nel corpo): ogni altro 401 resta "token non
	 * valido", come prima. Diventa un ErroreRisposta con stato 401 e il motivo scritto da Aruba.
	 */
	private static function rifiutoPerPermessi(Risposta $risposta): bool
	{
		if ($risposta->stato() !== 401 || $risposta->intestazione('WWW-Authenticate') !== null) {
			return false;
		}
		$dati = json_decode($risposta->corpo(), true);

		return is_array($dati) && $dati !== [];
	}

	private function limiteChiamate(Risposta $risposta, string $tipo): LimiteChiamate
	{
		$riprova = $risposta->intestazione('Retry-After');
		// preg_match e non ctype_digit: ctype è un'estensione che il package non richiede
		$riprova = ($riprova !== null && preg_match('/^\d+$/', $riprova) === 1) ? (int) $riprova : null;

		return new LimiteChiamate(
			'Limite di chiamate ad Aruba superato (' . $tipo . ', HTTP 429): riprovare più tardi' . ($riprova !== null ? " (tra {$riprova} secondi)" : ''),
			429,
			$risposta->corpo(),
			$riprova
		);
	}

	/** Messaggio di errore leggibile dal corpo, se c'è: la v2 non documenta un formato unico per gli errori. */
	private function estrattoErrore(Risposta $risposta): string
	{
		$dati = json_decode($risposta->corpo(), true);
		if (is_array($dati)) {
			// Detail: gli errori dei servizi v2 visti sulla demo (400 parametro mancante, 401 senza delega) sono
			// {"Type", "Title", "Status", "Detail", "Instance", "Message"}, con il motivo in Detail
			foreach (['errorDescription', 'error_description', 'Detail', 'detail', 'message', 'error', 'Title'] as $campo) {
				if (!empty($dati[$campo]) && is_string($dati[$campo])) {
					return ': ' . $dati[$campo];
				}
			}
		}
		$testo = trim(strip_tags($risposta->corpo()));
		return $testo !== '' ? ': ' . self::primiCaratteri($testo, 200) : '';
	}

	/**
	 * Primi $quanti caratteri di un testo, senza mb_substr: mbstring è un'estensione che il package non richiede, e
	 * senza di lei un errore di Aruba non in JSON diventava un errore fatale di PHP. Con /u si contano i caratteri
	 * UTF-8 (una lettera accentata non viene spezzata a metà); se il testo non è UTF-8 valido preg_match non trova
	 * niente e si tagliano i byte.
	 */
	private static function primiCaratteri(string $testo, int $quanti): string
	{
		if (preg_match('/^.{0,' . $quanti . '}/su', $testo, $trovato) === 1) {
			return $trovato[0];
		}
		return substr($testo, 0, $quanti);
	}

	private function rispettaPausa(): void
	{
		if ($this->pausaChiamate > 0 && $this->ultimaChiamata !== null) {
			$attendere = $this->ultimaChiamata + $this->pausaChiamate - ($this->orologio)();
			if ($attendere > 0) {
				($this->attesa)($attendere);
			}
		}
		$this->ultimaChiamata = ($this->orologio)();
	}

	private function adesso(): \DateTimeImmutable
	{
		$istante = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', ($this->orologio)()));
		return $istante->setTimezone(new \DateTimeZone('UTC'));
	}
}
