<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * La risposta non è arrivata: DNS, timeout, certificato SSL non verificato, connessione rifiutata.
 *
 * Per una lettura si può riprovare. Per una scrittura (invio di una fattura o di un esito) il client lancia questa
 * eccezione solo se la richiesta non è mai partita; se è partita lancia InvioIncerto.
 */
class ErroreConnessione extends ArubaException
{
	private ?bool $richiestaInviata;

	/**
	 * @param bool|null $richiestaInviata true se la richiesta era già partita verso Aruba quando la connessione si è
	 *                                    interrotta, false se non è mai partita, null se il trasporto non lo sa dire
	 */
	public function __construct(string $messaggio, ?bool $richiestaInviata = null, ?\Throwable $precedente = null)
	{
		parent::__construct($messaggio, null, '', $precedente);
		$this->richiestaInviata = $richiestaInviata;
	}

	/** true = richiesta partita (Aruba può averla ricevuta), false = mai partita, null = non si sa. */
	public function richiestaInviata(): ?bool
	{
		return $this->richiestaInviata;
	}
}
