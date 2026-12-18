<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Esito committente rifiutato da Aruba (sendEsitoCommittente): errorCode diverso da 000. L'esito NON è stato inviato.
 *
 * Codici della documentazione v2 (11.1): 001 fattura ricevuta da più di 15 giorni, 002 fattura non FPA12 (l'esito
 * vale solo per le fatture verso la Pubblica Amministrazione), 003 deleghe non trovate, 004 fattura non trovata o
 * ricevuta da più di 30 giorni, 999 errore generico.
 */
class ErroreEsito extends ArubaException
{
	private string $codiceAruba;
	private string $descrizioneAruba;

	public function __construct(string $codiceAruba, string $descrizioneAruba, ?int $statoHttp = null, string $corpoRisposta = '')
	{
		parent::__construct(
			"Aruba ha rifiutato l'esito committente (codice " . $codiceAruba . ')' . ($descrizioneAruba !== '' ? ': ' . $descrizioneAruba : ''),
			$statoHttp,
			$corpoRisposta
		);
		$this->codiceAruba = $codiceAruba;
		$this->descrizioneAruba = $descrizioneAruba;
	}

	/** errorCode di Aruba, es. "002". */
	public function codiceAruba(): string
	{
		return $this->codiceAruba;
	}

	public function descrizioneAruba(): string
	{
		return $this->descrizioneAruba;
	}
}
