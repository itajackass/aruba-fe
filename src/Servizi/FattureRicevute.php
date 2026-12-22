<?php

namespace Itajackass\ArubaFe\Servizi;

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Eccezioni\ErroreEsito;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;

/**
 * Fatture ricevute (passive): ricerca e lettura su /api/v2/invoices-in, esito committente su
 * /services/invoice/in/sendEsitoCommittente (lo stesso in v1 e v2).
 *
 * Filtri di ricerca (nomi di Aruba): receiverCountry e receiverVatcode (obbligatori per gli account Premium, cioè con
 * più cedenti), senderCountry, senderVatcode, senderFiscalcode, documentType, modifiedStartDate, modifiedEndDate.
 * Un nome fuori da questo elenco (es. senderVatcod) è rifiutato prima di chiamare Aruba, che lo ignorerebbe senza
 * errori; le maiuscole non contano (senderVatCode vale senderVatcode), come per Aruba. "status" vale solo per le fatture inviate.
 *
 * Nell'elenco i file non ci sono (file = null): il contenuto si chiede con dettaglio(). Con
 * ['includeUnsignedFile' => true] il dettaglio contiene anche unsignedFile, l'XML senza firma (signed dice se
 * l'originale era firmato).
 */
final class FattureRicevute extends RicercaFatture
{
	public const ESITO_ACCETTATA = 'EC01';
	public const ESITO_RIFIUTATA = 'EC02';

	/** Campi facoltativi dell'esito, con il tipo che vuole Aruba. */
	private const CAMPI_ESITO = [
		'numero' => 'string',       // numero della fattura a cui si riferisce l'esito (file con più fatture)
		'anno' => 'int',            // anno della fattura
		'posizione' => 'int',       // posizione della fattura nel file
		'descrizione' => 'string',  // motivo, utile soprattutto per il rifiuto
		'messageId' => 'string',
	];

	protected function percorso(): string
	{
		return '/api/v2/invoices-in';
	}

	protected function opzioniDettaglio(): array
	{
		return ['includeFile', 'includePdf', 'includeUnsignedFile'];
	}

	protected function filtriRicerca(): array
	{
		return ['receiverCountry', 'receiverVatcode', 'senderCountry', 'senderVatcode', 'senderFiscalcode', 'documentType', 'modifiedStartDate', 'modifiedEndDate'];
	}

	protected function nomeFatture(): string
	{
		return 'delle fatture ricevute';
	}

	/**
	 * Manda allo SdI l'esito committente (accettazione o rifiuto) di una fattura ricevuta.
	 *
	 * Vale solo per le fatture in formato FPA12 (verso la Pubblica Amministrazione) ricevute da meno di 15 giorni:
	 * per le fatture tra privati (FPR12) Aruba risponde con il codice 002. ATTENZIONE: in produzione l'esito arriva
	 * davvero allo SdI e al fornitore.
	 *
	 * @param string $filename nome del file della fattura ricevuta (campo filename della ricerca o del dettaglio)
	 * @param int $idSdi identificativo SdI della fattura ricevuta (campo idSdi)
	 * @param string $esito self::ESITO_ACCETTATA (EC01) o self::ESITO_RIFIUTATA (EC02)
	 * @param array $altri facoltativi: numero, anno, posizione, descrizione, messageId
	 * @return array errorCode ("000"), errorDescription, esitoFileName (nome del file dell'esito, per statoEsito())
	 * @throws ErroreEsito se Aruba rifiuta l'esito
	 * @throws \Itajackass\ArubaFe\Eccezioni\InvioIncerto se la richiesta è partita ma non si sa se Aruba l'ha
	 *         registrata: prima di ripeterla guardare lo stato della fattura
	 */
	public function inviaEsito(string $filename, int $idSdi, string $esito, array $altri = []): array
	{
		if ($filename === '' || $idSdi <= 0) {
			throw new \InvalidArgumentException("Nome del file e identificativo SdI della fattura sono obbligatori");
		}
		if ($esito !== self::ESITO_ACCETTATA && $esito !== self::ESITO_RIFIUTATA) {
			throw new \InvalidArgumentException("Esito non valido: {$esito} (EC01 accettata, EC02 rifiutata)");
		}

		$corpo = ['filename' => $filename, 'sdiId' => $idSdi, 'esito' => $esito];
		foreach ($altri as $nome => $valore) {
			if (!isset(self::CAMPI_ESITO[$nome])) {
				throw new \InvalidArgumentException("Campo dell'esito sconosciuto: {$nome}");
			}
			if ($valore === null || $valore === '') {
				continue;
			}
			$corpo[$nome] = self::CAMPI_ESITO[$nome] === 'int' ? (int) $valore : (string) $valore;
		}

		try {
			$risposta = $this->client->post(Ambiente::HOST_WS, '/services/invoice/in/sendEsitoCommittente', $corpo);
		} catch (ErroreRisposta $e) {
			// come per l'upload: se il corpo dell'errore ha un errorCode di Aruba, quello dice il motivo
			$dati = json_decode($e->corpoRisposta(), true);
			if (is_array($dati) && !empty($dati['errorCode'])) {
				throw new ErroreEsito((string) $dati['errorCode'], (string) ($dati['errorDescription'] ?? ''), $e->statoHttp(), $e->corpoRisposta());
			}
			throw $this->erroreScrittura($e);
		}

		$dati = $risposta->json();
		// qui il codice di successo ha tre cifre ("000"), non quattro come nell'upload
		$codice = (string) ($dati['errorCode'] ?? '');
		if ($codice !== '000' && $codice !== '') {
			throw new ErroreEsito($codice, (string) ($dati['errorDescription'] ?? ''), $risposta->stato(), $risposta->corpo());
		}

		return $dati;
	}

	/**
	 * Stato di un esito committente inviato.
	 *
	 * @param string $filenameEsito esitoFileName restituito da inviaEsito()
	 * @return array filename, sdiId, esito, numero, anno, posizione, descrizione, messageId, status (OK, In
	 *               elaborazione, Errore Creazione, Errore SDI, Errore Archiviazione, Errore Elaborazione),
	 *               errorDescription
	 */
	public function statoEsito(string $filenameEsito): array
	{
		if ($filenameEsito === '') {
			throw new \InvalidArgumentException("Nome del file dell'esito obbligatorio");
		}
		return $this->client->get(Ambiente::HOST_WS, '/services/invoice/in/sendEsitoCommittente/' . rawurlencode($filenameEsito))->json();
	}
}
