<?php

namespace Itajackass\ArubaFe\Servizi;

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Eccezioni\ErroreInvio;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;

/**
 * Fatture inviate (attive): ricerca e lettura su /api/v2/invoices-out, caricamento su /services/invoice/upload e
 * uploadSigned (gli stessi in v1 e v2).
 *
 * Filtri di ricerca (nomi di Aruba): senderCountry e senderVatcode (obbligatori per gli account Premium),
 * receiverCountry, receiverVatcode, receiverFiscalcode, status, documentType, modifiedStartDate, modifiedEndDate.
 * Un nome fuori da questo elenco (es. senderVatcod) è rifiutato prima di chiamare Aruba, che lo ignorerebbe senza
 * errori; le maiuscole non contano (senderVatCode vale senderVatcode), come per Aruba.
 *
 * Stato di ogni fattura in invoices[].status: Presa in carico, Errore elaborazione (motivo in statusDescription),
 * Inviata, Scartata, Non consegnata, Recapito impossibile, Consegnata, Accettata, Rifiutata, Decorrenza termini.
 */
final class FattureInviate extends RicercaFatture
{
	/** Dimensione massima di un file da caricare (documentazione v2, SLA: 5 MB; oltre Aruba risponde 413). */
	public const DIMENSIONE_MASSIMA = 5 * 1024 * 1024;

	protected function percorso(): string
	{
		return '/api/v2/invoices-out';
	}

	protected function opzioniDettaglio(): array
	{
		return ['includeFile', 'includePdf'];
	}

	protected function filtriRicerca(): array
	{
		return ['senderCountry', 'senderVatcode', 'receiverCountry', 'receiverVatcode', 'receiverFiscalcode', 'status', 'documentType', 'modifiedStartDate', 'modifiedEndDate'];
	}

	protected function nomeFatture(): string
	{
		return 'delle fatture inviate';
	}

	/**
	 * Carica una fattura XML non firmata: Aruba la firma (se previsto) e la trasmette allo SdI.
	 *
	 * ATTENZIONE: in produzione la fattura arriva davvero allo SdI. Per provare usare l'ambiente demo.
	 *
	 * Con dryRun la fattura NON va allo SdI (confermato da Aruba, dicembre 2026), ma Aruba la registra lo stesso: la
	 * risposta ha un uploadFileName e la fattura compare tra le inviate con stato "Inviata", che resta così per sempre
	 * (non c'è uno stato apposta). Quel nome file non va quindi salvato come riferimento della fattura. Nella demo un
	 * caricamento vero dello stesso file subito dopo un dryRun è stato rifiutato con 0034 (file già inviato); ore dopo
	 * è stato accettato.
	 *
	 * @param string $xml contenuto del file XML (non in base64: lo codifica il package)
	 * @param array $opzioni nomi di Aruba:
	 *                       - dryRun (bool): solo controlli, la fattura non va allo SdI (vedi sopra)
	 *                       - skipExtraSchema (bool): salta i controlli extra-schema sincroni (lo SdI li fa comunque)
	 *                       - senderPIVA (string): solo per TD26, es. IT01234567890
	 *                       - credential, domain (string): credenziali della firma automatica, se l'utente le ha
	 * @return array errorCode ("0000"), errorDescription, uploadFileName (nome assegnato da Aruba: è la chiave per
	 *               ritrovare la fattura con dettaglio(['filename' => ...]) e per le notifiche)
	 * @throws ErroreInvio se Aruba rifiuta la fattura nei controlli sincroni, oppure se il file è vuoto o supera
	 *         5 MB (fermato dal package senza chiamare Aruba: statoHttp() null)
	 * @throws \Itajackass\ArubaFe\Eccezioni\InvioIncerto se la richiesta è partita ma non si sa se Aruba l'ha
	 *         registrata (risposta non arrivata, errore 500 / 502 / 504): non ricaricare senza aver controllato
	 * @throws \InvalidArgumentException opzione sconosciuta (errore nel codice, non nella fattura)
	 */
	public function carica(string $xml, array $opzioni = []): array
	{
		return $this->invia('/services/invoice/upload', $xml, $opzioni, ['dryRun', 'skipExtraSchema', 'senderPIVA', 'credential', 'domain']);
	}

	/**
	 * Carica una fattura già firmata: .xml.p7m (CAdES-BES) o .xml (XAdES-BES). Stesse avvertenze di carica().
	 *
	 * @param string $file contenuto del file firmato (binario, non in base64)
	 * @param array $opzioni dryRun, skipExtraSchema, senderPIVA (come carica())
	 * @return array errorCode, errorDescription, uploadFileName
	 * @throws ErroreInvio se Aruba rifiuta la fattura nei controlli sincroni, o se il file è vuoto o supera 5 MB
	 * @throws \Itajackass\ArubaFe\Eccezioni\InvioIncerto come carica()
	 */
	public function caricaFirmata(string $file, array $opzioni = []): array
	{
		return $this->invia('/services/invoice/uploadSigned', $file, $opzioni, ['dryRun', 'skipExtraSchema', 'senderPIVA']);
	}

	private function invia(string $percorso, string $contenuto, array $opzioni, array $ammesse): array
	{
		// Controlli prima della chiamata: Aruba respingerebbe comunque questi file, ma consumando una richiesta del
		// limite per IP. Sono ErroreInvio, con i codici di Aruba per gli stessi motivi (0002 dataFile mancante, 0033
		// file oltre la dimensione massima), e non \InvalidArgumentException: dipendono dal contenuto della fattura,
		// quindi devono finire nello stesso catch dei rifiuti di Aruba
		if ($contenuto === '') {
			throw ErroreInvio::primaDellaChiamata('0002', 'Il file della fattura è vuoto');
		}
		if (strlen($contenuto) > self::DIMENSIONE_MASSIMA) {
			throw ErroreInvio::primaDellaChiamata('0033', 'Il file della fattura supera i 5 MB ammessi da Aruba');
		}

		$corpo = ['dataFile' => base64_encode($contenuto)];
		foreach ($opzioni as $nome => $valore) {
			if (!in_array($nome, $ammesse, true)) {
				throw new \InvalidArgumentException("Opzione di caricamento sconosciuta: {$nome}");
			}
			if ($valore === null || $valore === '') {
				continue;
			}
			$corpo[$nome] = in_array($nome, ['dryRun', 'skipExtraSchema'], true) ? (bool) $valore : (string) $valore;
		}

		try {
			$risposta = $this->client->post(Ambiente::HOST_WS, $percorso, $corpo);
		} catch (ErroreRisposta $e) {
			// la documentazione non dice se un rifiuto arriva con HTTP 200 o con un codice di errore: se il corpo ha
			// un errorCode di Aruba si usa quello, che dice il motivo
			$dati = json_decode($e->corpoRisposta(), true);
			if (is_array($dati) && !empty($dati['errorCode'])) {
				throw new ErroreInvio((string) $dati['errorCode'], (string) ($dati['errorDescription'] ?? ''), $e->statoHttp(), $e->corpoRisposta());
			}
			throw $this->erroreScrittura($e);
		}

		$dati = $risposta->json();
		$codice = (string) ($dati['errorCode'] ?? '');
		// "0000" = operazione effettuata; l'esempio di uploadSigned nella documentazione ha errorCode vuoto
		if ($codice !== '0000' && $codice !== '') {
			throw new ErroreInvio($codice, (string) ($dati['errorDescription'] ?? ''), $risposta->stato(), $risposta->corpo());
		}

		return $dati;
	}
}
