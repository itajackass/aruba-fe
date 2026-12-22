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
 *
 * È un ErroreInvio anche la fattura che il package ferma da solo prima di chiamare Aruba (file vuoto, file oltre
 * 5 MB), con il codice che Aruba darebbe per lo stesso motivo: per chi invia è la stessa cosa (la fattura non è
 * partita, il file va corretto) e così basta un catch. In quel caso statoHttp() è null.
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

	/**
	 * Fattura fermata dal package prima di chiamare Aruba. Prima era un \InvalidArgumentException, che un
	 * catch (ArubaException) non prende: ma un file vuoto o troppo grande dipende dai dati della fattura, non da un
	 * errore nel codice di chi usa il package, e deve poter essere gestito come gli altri rifiuti.
	 *
	 * @param string $codiceAruba il codice che Aruba darebbe per lo stesso motivo (0002 file mancante, 0033 file
	 *                            troppo grande)
	 */
	public static function primaDellaChiamata(string $codiceAruba, string $descrizione): self
	{
		$errore = new self($codiceAruba, $descrizione);
		// il messaggio del costruttore direbbe "Aruba ha rifiutato", ma Aruba non è stata chiamata
		$errore->message = 'Fattura non inviata (codice ' . $codiceAruba . '): ' . $descrizione
			. '. Controllo fatto dal package: Aruba non è stata chiamata';

		return $errore;
	}

	/** errorCode di Aruba, es. "0092". */
	public function codiceAruba(): string
	{
		return $this->codiceAruba;
	}

	/**
	 * errorDescription di Aruba (contiene anche l'id della richiesta da dare all'assistenza). Per una fattura
	 * fermata dal package (statoHttp() null) è la descrizione scritta dal package.
	 */
	public function descrizioneAruba(): string
	{
		return $this->descrizioneAruba;
	}
}
