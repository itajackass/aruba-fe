<?php

namespace Itajackass\ArubaFe;

use Itajackass\ArubaFe\Eccezioni\ErroreAutenticazione;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;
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

	public function __construct(string $username, string $password, string $ambiente = Ambiente::PRODUZIONE, array $opzioni = [])
	{
		if ($username === '' || $password === '') {
			throw new \InvalidArgumentException('Username e password di Aruba sono obbligatori');
		}
		Ambiente::url($ambiente, Ambiente::HOST_WS); // controlla che l'ambiente esista

		$token = $opzioni['token'] ?? null;
		if ($token !== null && !$token instanceof Token) {
			throw new \InvalidArgumentException("L'opzione token deve essere un Token (usa Token::daArray())");
		}

		$this->username = $username;
		$this->password = $password;
		$this->ambiente = $ambiente;
		$this->token = $token;
		$this->quandoCambiaToken = $opzioni['quando_cambia_token'] ?? null;
		$this->pausaChiamate = max(0.0, (float) ($opzioni['pausa_chiamate'] ?? 5.0));
		$this->margineToken = max(0, (int) ($opzioni['margine_token'] ?? 300));
		$this->timeout = max(1, (int) ($opzioni['timeout'] ?? 30));
		$this->trasporto = $opzioni['trasporto'] ?? new TrasportoCurl($opzioni['file_ca'] ?? null, (bool) ($opzioni['verifica_ssl'] ?? true));
		$this->orologio = $opzioni['orologio'] ?? static function (): float {
			return microtime(true);
		};
		$this->attesa = $opzioni['attesa'] ?? static function (float $secondi): void {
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
				// refresh rifiutato (invalid_grant, es. già usato da un altro processo): si prova con la password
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

			$risposta = $this->trasporto->invia($metodo, $url, array_merge($intestazioni, [
				'Authorization: Bearer ' . $token->accessToken(),
			]), $corpoJson, $this->timeout);

			// 401 = token non più valido anche se non scaduto (es. sostituito da un login fatto altrove):
			// un solo nuovo login e si riprova; un secondo 401 è un errore vero
			if ($risposta->stato() === 401 && $tentativo === 1) {
				$tentativo++;
				continue;
			}
			break;
		}

		$this->controllaStato($risposta);

		return $risposta;
	}

	private function signin(array $campi): Token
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

		$dati = json_decode($risposta->corpo(), true);

		if ($risposta->stato() !== 200 || !is_array($dati) || empty($dati['access_token'])) {
			$dettaglio = is_array($dati) ? trim(($dati['error'] ?? '') . ' ' . ($dati['error_description'] ?? '')) : '';
			// il corpo si allega solo se è un errore: in caso di successo conterrebbe i token
			throw new ErroreAutenticazione(
				'Login Aruba non riuscito (HTTP ' . $risposta->stato() . ')' . ($dettaglio !== '' ? ': ' . $dettaglio : ''),
				$risposta->stato(),
				empty($dati['access_token']) ? $risposta->corpo() : ''
			);
		}

		return Token::daRispostaAruba($dati, $this->adesso());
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
		if ($stato === 401) {
			throw new ErroreAutenticazione('Aruba rifiuta il token anche dopo un nuovo login (HTTP 401)', $stato, $risposta->corpo());
		}

		throw new ErroreRisposta('Aruba ha risposto con un errore (HTTP ' . $stato . ')' . $this->estrattoErrore($risposta), $stato, $risposta->corpo());
	}

	private function limiteChiamate(Risposta $risposta, string $tipo): LimiteChiamate
	{
		$riprova = $risposta->intestazione('Retry-After');
		$riprova = ($riprova !== null && ctype_digit($riprova)) ? (int) $riprova : null;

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
			foreach (['errorDescription', 'error_description', 'message', 'error'] as $campo) {
				if (!empty($dati[$campo]) && is_string($dati[$campo])) {
					return ': ' . $dati[$campo];
				}
			}
		}
		$testo = trim(strip_tags($risposta->corpo()));
		return $testo !== '' ? ': ' . mb_substr($testo, 0, 200) : '';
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
