<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Base di tutti gli errori del package: un solo catch (ArubaException $e) li prende tutti.
 */
class ArubaException extends \RuntimeException
{
	private ?int $statoHttp;
	private string $corpoRisposta;

	public function __construct(string $messaggio, ?int $statoHttp = null, string $corpoRisposta = '', ?\Throwable $precedente = null)
	{
		parent::__construct($messaggio, $statoHttp ?? 0, $precedente);
		$this->statoHttp = $statoHttp;
		$this->corpoRisposta = $corpoRisposta;
	}

	/** Codice HTTP della risposta di Aruba, null se la risposta non è arrivata. */
	public function statoHttp(): ?int
	{
		return $this->statoHttp;
	}

	/** Testo della risposta di Aruba così come è arrivato (vuoto se non c'è). */
	public function corpoRisposta(): string
	{
		return $this->corpoRisposta;
	}
}
