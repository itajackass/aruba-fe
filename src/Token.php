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

	private string $accessToken;
	private string $refreshToken;
	private \DateTimeImmutable $scadenza;

	public function __construct(string $accessToken, string $refreshToken, \DateTimeInterface $scadenza)
	{
		$this->accessToken = $accessToken;
		$this->refreshToken = $refreshToken;
		$this->scadenza = \DateTimeImmutable::createFromInterface($scadenza)->setTimezone(new \DateTimeZone('UTC'));
	}

	/**
	 * Token dalla risposta di /auth/signin. La scadenza si prende da ".expires" (es. "Thu, 26 Nov 2026 09:18:53 GMT");
	 * se manca o non si legge, da "expires_in" (secondi) contati da adesso.
	 */
	public static function daRispostaAruba(array $risposta, ?\DateTimeImmutable $adesso = null): self
	{
		$accessToken = (string) ($risposta['access_token'] ?? '');
		if ($accessToken === '') {
			throw new ErroreAutenticazione('La risposta del login di Aruba non contiene access_token');
		}

		$scadenza = null;
		if (!empty($risposta['.expires'])) {
			try {
				$scadenza = new \DateTimeImmutable((string) $risposta['.expires']);
			} catch (\Exception $e) {
				$scadenza = null;
			}
		}
		if ($scadenza === null) {
			$adesso = $adesso ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$scadenza = $adesso->modify('+' . (int) ($risposta['expires_in'] ?? 1800) . ' seconds');
		}

		return new self($accessToken, (string) ($risposta['refresh_token'] ?? ''), $scadenza);
	}

	/**
	 * Token da un array salvato con toArray(). Restituisce null se manca l'access token o la scadenza non si legge:
	 * in quel caso il client farà un nuovo login.
	 */
	public static function daArray(array $dati): ?self
	{
		$accessToken = (string) ($dati['access_token'] ?? '');
		$scadenza = \DateTimeImmutable::createFromFormat('!' . self::FORMATO_SCADENZA, (string) ($dati['scadenza'] ?? ''), new \DateTimeZone('UTC'));
		if ($accessToken === '' || $scadenza === false) {
			return null;
		}
		return new self($accessToken, (string) ($dati['refresh_token'] ?? ''), $scadenza);
	}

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
