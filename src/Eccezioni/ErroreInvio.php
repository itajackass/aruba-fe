<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Fattura rifiutata da Aruba al caricamento (upload / uploadSigned): i controlli sincroni hanno dato un errorCode
 * diverso da 0000. La fattura NON è stata presa in carico, quindi si può correggere e ricaricare.
 *
 * Codici della documentazione v2 (7.6.1), i più utili: 0002 dataFile mancante o non valido, 0012 autenticazione,
 * 0033 file troppo grande, 0034 file già inviato di recente, 0092 errore di validazione XSD, 0093 deleghe non valide,
 * 0094 IdTrasmittente o contatti del trasmittente diversi da quelli di Aruba PEC, 0096 errore nei controlli
 * extra-schema, 0097 spazio insufficiente, 0098 Base64 non valido.
 */
class ErroreInvio extends ArubaException
{
	private string $codiceAruba;
	private string $descrizioneAruba;

	public function __construct(string $codiceAruba, string $descrizioneAruba, ?int $statoHttp = null, string $corpoRisposta = '')
	{
		parent::__construct(
			'Aruba ha rifiutato la fattura (codice ' . $codiceAruba . ')' . ($descrizioneAruba !== '' ? ': ' . $descrizioneAruba : ''),
			$statoHttp,
			$corpoRisposta
		);
		$this->codiceAruba = $codiceAruba;
		$this->descrizioneAruba = $descrizioneAruba;
	}

	/** errorCode di Aruba, es. "0092". */
	public function codiceAruba(): string
	{
		return $this->codiceAruba;
	}

	/** errorDescription di Aruba (contiene anche l'id della richiesta da dare all'assistenza). */
	public function descrizioneAruba(): string
	{
		return $this->descrizioneAruba;
	}
}
