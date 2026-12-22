<?php

namespace Itajackass\ArubaFe;

use Itajackass\ArubaFe\Eccezioni\ErroreAutenticazione;

/**
 * Token di accesso di Aruba.
 *
 * Il package non lo salva da nessuna parte: chi usa il client lo riceve con l'opzione "quando_cambia_token" e lo
 * ripassa con l'opzione "token" (toArray() / daArray() per salvarlo come testo).
 *
 * Regole di Aruba: l'access token vale 30 minuti; il refresh token vale 60 minuti dall'emissione, quindi permette di
 * rinnovare fino a 30 minuti dopo la scadenza dell'access token. Oltre serve un nuovo login con la password.
 */
final class Token
{
	/** Formato della scadenza in toArray() / daArray(): data e ora UTC. */
	public const FORMATO_SCADENZA = 'Y-m-d H:i:s';

	/** Durata dell'access token secondo la documentazione di Aruba (30 minuti), usata se la risposta non la indica. */
	private const DURATA_PREDEFINITA = 1800;

	private string $accessToken;
	private string $refreshToken;
	private \DateTimeImmutable $scadenza;

	// #[\SensitiveParameter] (da PHP 8.2): i valori non compaiono nella traccia di un'eccezione, vedi Client
	public function __construct(#[\SensitiveParameter] string $accessToken, #[\SensitiveParameter] string $refreshToken, \DateTimeInterface $scadenza)
	{
		$this->accessToken = $accessToken;
		$this->refreshToken = $refreshToken;
		$this->scadenza = \DateTimeImmutable::createFromInterface($scadenza)->setTimezone(new \DateTimeZone('UTC'));
	}

	/**
	 * Token dalla risposta di /auth/signin. La scadenza è l'ora di questo computer ($adesso) più la durata del token:
	 * "expires_in" (secondi); se manca, la differenza tra ".expires" e ".issued"; se mancano anche quelle, i 30 minuti
	 * della documentazione di Aruba.
	 *
	 * L'ora assoluta di ".expires" non si usa apposta: è l'orologio di Aruba, e isUtilizzabile() la confronterebbe con
	 * l'orologio di questo computer. Con un server avanti di mezz'ora ogni token nuovo risulterebbe già scaduto: un
	 * login a ogni chiamata, quindi il blocco per troppi login (1 al minuto). Contando la durata dall'ora locale
	 * l'orologio può essere sbagliato quanto vuole, purché scorra.
	 */
	public static function daRispostaAruba(#[\SensitiveParameter] array $risposta, ?\DateTimeImmutable $adesso = null): self
	{
		$accessToken = (string) ($risposta['access_token'] ?? '');
		if ($accessToken === '') {
			throw new ErroreAutenticazione('La risposta del login di Aruba non contiene access_token');
		}

		$adesso = $adesso ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return new self($accessToken, (string) ($risposta['refresh_token'] ?? ''), $adesso->modify('+' . self::durataSecondi($risposta) . ' seconds'));
	}

	/** Durata dell'access token in secondi, dalla risposta di /auth/signin (vedi daRispostaAruba). */
	private static function durataSecondi(#[\SensitiveParameter] array $risposta): int
	{
		$durata = $risposta['expires_in'] ?? null;
		if ((is_int($durata) || (is_string($durata) && preg_match('/^\d+$/', $durata) === 1)) && (int) $durata > 0) {
			return (int) $durata;
		}

		// ".issued" e ".expires" sono sullo stesso orologio (quello di Aruba): la differenza è la durata
		if (!empty($risposta['.issued']) && !empty($risposta['.expires'])) {
			try {
				$durata = (new \DateTimeImmutable((string) $risposta['.expires']))->getTimestamp()
					- (new \DateTimeImmutable((string) $risposta['.issued']))->getTimestamp();
				if ($durata > 0) {
					return $durata;
				}
			} catch (\Exception $e) {
				// date non leggibili: si usa il valore della documentazione
			}
		}

		return self::DURATA_PREDEFINITA;
	}

	/**
	 * Token da un array salvato con toArray(). Restituisce null se manca l'access token o la scadenza non si legge:
	 * in quel caso il client farà un nuovo login.
	 *
	 * Restituisce null, senza errori, anche quando $dati non è un array: è quello che arriva da una lettura andata
	 * a vuoto (json_decode() di un file rovinato dà null, PDO::fetch() senza righe dà false). Un token salvato male
	 * non deve fermare il programma con un TypeError: basta rifare il login.
	 *
	 * @param array|null|false|mixed $dati access_token, refresh_token, scadenza (UTC, "Y-m-d H:i:s")
	 */
	public static function daArray(#[\SensitiveParameter] mixed $dati): ?self
	{
		if (!is_array($dati)) {
			return null;
		}

		// un valore che non è un testo (es. un array) vale come mancante, invece di un avviso "Array to string"
		$testo = static function (string $campo) use ($dati): string {
			return is_scalar($dati[$campo] ?? null) ? (string) $dati[$campo] : '';
		};

		$accessToken = $testo('access_token');
		$scadenza = \DateTimeImmutable::createFromFormat('!' . self::FORMATO_SCADENZA, $testo('scadenza'), new \DateTimeZone('UTC'));
		if ($accessToken === '' || $scadenza === false) {
			return null;
		}

		return new self($accessToken, $testo('refresh_token'), $scadenza);
	}

	/**
	 * Quello che mostrano print_r() e var_dump(): la scadenza sì, i due token no. Chi ha l'access token legge e
	 * invia fatture per mezz'ora, quindi non deve finire in un log o in una pagina di errore. Per salvarlo c'è
	 * toArray(), che li contiene.
	 */
	public function __debugInfo(): array
	{
		return [
			'accessToken' => '(nascosto)',
			'refreshToken' => $this->refreshToken !== '' ? '(nascosto)' : '(assente)',
			'scadenza' => $this->scadenza->format(self::FORMATO_SCADENZA) . ' UTC',
		];
	}

	/** I tre valori da salvare (access_token, refresh_token, scadenza UTC), da rileggere con daArray(). */
	public function toArray(): array
	{
		return [
			'access_token' => $this->accessToken,
			'refresh_token' => $this->refreshToken,
			'scadenza' => $this->scadenza->format(self::FORMATO_SCADENZA),
		];
	}

	public function accessToken(): string
	{
		return $this->accessToken;
	}

	public function refreshToken(): string
	{
		return $this->refreshToken;
	}

	/** Scadenza dell'access token, in UTC. */
	public function scadenza(): \DateTimeImmutable
	{
		return $this->scadenza;
	}

	/** Usabile così com'è: manca più del margine alla scadenza (il margine evita che scada a metà di una chiamata). */
	public function isUtilizzabile(\DateTimeImmutable $adesso, int $margineSecondi = 300): bool
	{
		return $adesso < $this->scadenza->modify('-' . $margineSecondi . ' seconds');
	}

	/** Rinnovabile con il refresh token: fino a 30 minuti dopo la scadenza, con un minuto di scarto. */
	public function isRinnovabile(\DateTimeImmutable $adesso): bool
	{
		return $this->refreshToken !== '' && $adesso < $this->scadenza->modify('+29 minutes');
	}
}
