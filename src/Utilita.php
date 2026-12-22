<?php

namespace Itajackass\ArubaFe;

use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;

/**
 * Funzioni di servizio senza stato: date per Aruba, finestre di ricerca, decodifica dei file.
 */
final class Utilita
{
	/**
	 * Data nel formato ISO 8601 degli esempi della documentazione v2 ("2026-11-26T09:18:52.904Z"), sempre in UTC
	 * perché la documentazione non dice in che fuso legge le date senza fuso.
	 */
	public static function dataIso(\DateTimeInterface $data): string
	{
		return \DateTimeImmutable::createFromInterface($data)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
	}

	/**
	 * Divide l'intervallo [da, a] in finestre consecutive di $giorni giorni: la ricerca v2 vuole creationStartDate e
	 * creationEndDate e accetta al massimo 2 giorni. I conti si fanno in UTC, così al cambio dell'ora legale una
	 * finestra resta di 48 ore esatte (in ora locale "+2 days" farebbe 47 o 49 ore, e 49 verrebbe rifiutata).
	 *
	 * @return array<int, array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> coppie [inizio, fine]; l'inizio di
	 *         ogni finestra è la fine della precedente
	 */
	public static function finestre(\DateTimeInterface $da, \DateTimeInterface $a, int $giorni = 2): array
	{
		if ($giorni < 1) {
			throw new \InvalidArgumentException('Le finestre di ricerca devono essere di almeno un giorno');
		}

		$utc = new \DateTimeZone('UTC');
		$inizio = \DateTimeImmutable::createFromInterface($da)->setTimezone($utc);
		$fineTotale = \DateTimeImmutable::createFromInterface($a)->setTimezone($utc);

		if ($inizio > $fineTotale) {
			throw new \InvalidArgumentException('La data iniziale è successiva alla data finale');
		}

		$finestre = [];
		while ($inizio < $fineTotale) {
			$fine = $inizio->modify('+' . ($giorni * 24) . ' hours');
			if ($fine > $fineTotale) {
				$fine = $fineTotale;
			}
			$finestre[] = [$inizio, $fine];
			$inizio = $fine;
		}

		return $finestre;
	}

	/**
	 * Contenuto di un campo file di Aruba (file, unsignedFile, pdfFile) decodificato.
	 *
	 * Alcuni file arrivano codificati due volte in base64: se dopo la prima decodifica il testo è ancora base64
	 * puro, si decodifica di nuovo. Un XML (contiene "<") o un p7m (binario) non possono essere scambiati per base64.
	 *
	 * @throws ErroreRisposta se il testo non è base64: è un dato sbagliato arrivato da Aruba, non un argomento
	 *                        sbagliato di chi chiama, quindi è un ArubaException come le altre risposte non leggibili
	 *                        (prima era un \InvalidArgumentException, che catch (ArubaException) non prende)
	 */
	public static function decodificaFile(?string $base64): string
	{
		if ($base64 === null || $base64 === '') {
			return '';
		}

		$contenuto = base64_decode($base64, true);
		if ($contenuto === false) {
			// il contenuto non si allega all'eccezione: può essere un file di qualche MB
			throw new ErroreRisposta('Il file ricevuto da Aruba non è un base64 valido');
		}

		$compatto = preg_replace('/\s+/', '', $contenuto);
		if ($compatto !== '' && strlen($compatto) % 4 === 0 && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $compatto)) {
			$seconda = base64_decode($compatto, true);
			if ($seconda !== false && $seconda !== '') {
				return $seconda;
			}
		}

		return $contenuto;
	}
}
