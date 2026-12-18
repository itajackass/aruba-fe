<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * HTTP 429: superato un limite di Aruba (per IP: 1 login al minuto, 12 ricerche al minuto per servizio; per account:
 * le richieste orarie del tier, 100 download al giorno).
 *
 * Il package NON riprova da solo: secondo la documentazione ogni chiamata respinta allunga il blocco ("TTL touch"),
 * quindi chi riceve questa eccezione deve fermarsi e riprovare al giro successivo.
 */
class LimiteChiamate extends ArubaException
{
	private ?int $riprovaTraSecondi;

	public function __construct(string $messaggio, ?int $statoHttp = null, string $corpoRisposta = '', ?int $riprovaTraSecondi = null)
	{
		parent::__construct($messaggio, $statoHttp, $corpoRisposta);
		$this->riprovaTraSecondi = $riprovaTraSecondi;
	}

	/** Secondi indicati da Aruba nell'intestazione Retry-After, null se non c'era. */
	public function riprovaTraSecondi(): ?int
	{
		return $this->riprovaTraSecondi;
	}
}
