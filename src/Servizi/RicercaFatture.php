<?php

namespace Itajackass\ArubaFe\Servizi;

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;
use Itajackass\ArubaFe\Eccezioni\InvioIncerto;
use Itajackass\ArubaFe\Opzioni;
use Itajackass\ArubaFe\Utilita;

/**
 * Metodi comuni a fatture inviate (/api/v2/invoices-out) e ricevute (/api/v2/invoices-in): la v2 li espone con gli
 * stessi nomi e parametri sui due percorsi.
 *
 * Le risposte sono gli array di Aruba così come arrivano (nomi dei campi della documentazione v2): niente oggetti,
 * perché molti campi nella documentazione sono descritti solo con un esempio.
 */
abstract class RicercaFatture
{
	protected Client $client;

	public function __construct(Client $client)
	{
		$this->client = $client;
	}

	/** Percorso base, es. "/api/v2/invoices-in". */
	abstract protected function percorso(): string;

	/** Opzioni booleane accettate da detail. */
	abstract protected function opzioniDettaglio(): array;

	/** Nomi dei filtri accettati dalla ricerca (documentazione v2, tabella "Request parameters" di findInvoices). */
	abstract protected function filtriRicerca(): array;

	/** Come chiamare queste fatture in un messaggio di errore, es. "delle fatture ricevute". */
	abstract protected function nomeFatture(): string;

	/** Filtri che sono date: si possono passare come DateTimeInterface. */
	private const FILTRI_DATA = ['modifiedStartDate', 'modifiedEndDate'];

	/** Parametri della ricerca che non sono filtri: li scrive il package dagli argomenti di cerca(). */
	private const PARAMETRI_RISERVATI = ['creationStartDate', 'creationEndDate', 'page', 'size'];

	/**
	 * Una pagina di ricerca (findInvoices). Aruba vuole l'intervallo di creazione (data di arrivo sul portale) e
	 * accetta al massimo 2 giorni: per intervalli più lunghi usare cercaTutte().
	 *
	 * @param array $filtri altri parametri con i nomi di Aruba (vedi le classi figlie; le maiuscole non contano); le date
	 *                      (modifiedStartDate, modifiedEndDate) si possono passare come DateTimeInterface. Un filtro
	 *                      null o "" non si manda
	 * @param int $pagina da 1
	 * @param int $dimensione da 1 a 100
	 * @return array pagina di Aruba: content[], totalPages, totalElements, number, size, first, last, numberOfElements
	 * @throws \InvalidArgumentException filtro sconosciuto o con un valore non ammesso, pagina o dimensione fuori
	 *                                   dai limiti: prima di chiamare Aruba
	 */
	public function cerca(\DateTimeInterface $da, \DateTimeInterface $a, array $filtri = [], int $pagina = 1, int $dimensione = 100): array
	{
		if ($pagina < 1 || $dimensione < 1 || $dimensione > 100) {
			throw new \InvalidArgumentException('Pagina da 1 in su, dimensione da 1 a 100');
		}

		return $this->client->get(Ambiente::HOST_WS, $this->percorso(), array_merge($this->controllaFiltri($filtri), [
			'creationStartDate' => Utilita::dataIso($da),
			'creationEndDate' => Utilita::dataIso($a),
			'page' => $pagina,
			'size' => $dimensione,
		]))->json();
	}

	/**
	 * Tutti i risultati di un intervallo qualsiasi: lo divide in finestre di "giorni_finestra" giorni e per ognuna
	 * legge tutte le pagine. Restituisce i lotti uno alla volta (generator), dalla finestra più vecchia alla più
	 * recente; un lotto a cavallo di due finestre arriva una volta sola.
	 *
	 * Opzioni:
	 * - giorni_finestra             int, default 2 (il massimo della documentazione v2)
	 * - dimensione                  int, risultati per pagina, default 100
	 * - quando_finestra_completata  callable(\DateTimeImmutable $fine): void, chiamata quando una finestra è stata
	 *                               letta tutta, anche se vuota: chi recupera le fatture a intervalli ci salva il
	 *                               punto raggiunto, così una finestra senza fatture non blocca il recupero
	 *
	 * Se il ciclo che legge si interrompe a metà (break, eccezione) la finestra in corso non risulta completata.
	 *
	 * @throws \InvalidArgumentException opzione sconosciuta o con un valore del tipo sbagliato. Come ogni errore di
	 *                                   un generator, esce alla prima lettura (il primo giro del foreach), non alla
	 *                                   chiamata di cercaTutte()
	 */
	public function cercaTutte(\DateTimeInterface $da, \DateTimeInterface $a, array $filtri = [], array $opzioni = []): \Generator
	{
		// un nome scritto male non deve passare in silenzio: con "quando_finestra_completa" il punto raggiunto non
		// si salverebbe mai, senza nessun errore
		Opzioni::controllaNomi($opzioni, ['giorni_finestra', 'dimensione', 'quando_finestra_completata'], 'di cercaTutte()');
		$giorni = Opzioni::numero($opzioni, 'giorni_finestra', 2, 1, true);
		$dimensione = Opzioni::numero($opzioni, 'dimensione', 100, 1, true);
		$quandoFinestraCompletata = Opzioni::funzione($opzioni, 'quando_finestra_completata');
		// i filtri si controllano anche qui, non solo in cerca(): con un intervallo vuoto (nessuna finestra) cerca()
		// non viene chiamata e un filtro sbagliato passerebbe senza errori
		$filtri = $this->controllaFiltri($filtri);
		$visti = [];

		foreach (Utilita::finestre($da, $a, $giorni) as [$inizio, $fine]) {
			$pagina = 1;
			do {
				$risultato = $this->cerca($inizio, $fine, $filtri, $pagina, $dimensione);

				foreach ($risultato['content'] ?? [] as $lotto) {
					$id = (string) ($lotto['id'] ?? '');
					if ($id !== '') {
						if (isset($visti[$id])) {
							continue;
						}
						$visti[$id] = true;
					}
					yield $lotto;
				}

				$pagine = (int) ($risultato['totalPages'] ?? 0);
				$pagina++;
			} while ($pagina <= $pagine);

			if ($quandoFinestraCompletata !== null) {
				$quandoFinestraCompletata($fine);
			}
		}
	}

	/**
	 * Controlla i filtri di ricerca e converte le date. Un nome fuori dall'elenco della documentazione si rifiuta qui,
	 * invece di mandarlo ad Aruba, perché Aruba ignora in silenzio i parametri che non conosce (provato sulla demo,
	 * dicembre 2026): con "senderVatcod" o "partitaIva" risponde con le fatture di tutti i fornitori, senza errori.
	 *
	 * Le maiuscole invece non contano, come per Aruba ("senderVatCode" filtra come "senderVatcode"): il nome viene
	 * riportato a quello della documentazione. È un errore facile, perché nelle risposte i campi sono vatCode e
	 * fiscalCode.
	 *
	 * @return array filtri pronti per la richiesta (le date in ISO 8601 UTC)
	 */
	private function controllaFiltri(array $filtri): array
	{
		// nome in minuscolo => nome della documentazione, per i filtri e per i parametri riservati
		$nomi = [];
		foreach (array_merge($this->filtriRicerca(), self::PARAMETRI_RISERVATI) as $nome) {
			$nomi[strtolower($nome)] = $nome;
		}

		$ricevuti = $filtri;
		$filtri = [];
		foreach ($ricevuti as $nome => $valore) {
			$nome = $nomi[strtolower((string) $nome)] ?? $nome;
			if (array_key_exists($nome, $filtri)) {
				// es. senderVatcode e senderVatCode insieme: per Aruba sono lo stesso parametro
				throw new \InvalidArgumentException('Il filtro "' . $nome . '" è indicato due volte (le maiuscole non contano)');
			}
			$filtri[$nome] = $valore;
		}

		foreach (self::PARAMETRI_RISERVATI as $riservato) {
			if (array_key_exists($riservato, $filtri)) {
				throw new \InvalidArgumentException(
					'"' . $riservato . '" non si passa tra i filtri: l\'intervallo di creazione, la pagina e la dimensione '
					. 'sono gli argomenti di cerca() (in cercaTutte() le due date e l\'opzione "dimensione")'
				);
			}
		}

		Opzioni::controllaNomi($filtri, $this->filtriRicerca(), 'di ricerca ' . $this->nomeFatture(), Opzioni::PAROLE_FILTRI);

		foreach ($filtri as $nome => $valore) {
			if ($valore instanceof \DateTimeInterface && in_array($nome, self::FILTRI_DATA, true)) {
				$filtri[$nome] = Utilita::dataIso($valore);
			} elseif ($valore !== null && !is_string($valore) && !is_int($valore)) {
				// un array diventerebbe nome[0]=..., un booleano "1" o "": parametri che Aruba ignora o non capisce
				throw new \InvalidArgumentException(
					'Il filtro "' . $nome . '" deve essere una stringa'
					. (in_array($nome, self::FILTRI_DATA, true) ? ' o una data (DateTimeInterface)' : '')
					. '. Valore ricevuto: ' . get_debug_type($valore)
				);
			}
		}

		return $filtri;
	}

	/**
	 * Dettaglio di un file (lotto) con il contenuto (getInvoiceDetail).
	 *
	 * @param array $chiave uno solo tra ['id' => ...], ['filename' => ...], ['idSdi' => ...]
	 * @param array $opzioni booleani con i nomi di Aruba: includeFile (default true), includePdf (default false) e,
	 *                       solo per le ricevute, includeUnsignedFile (default false)
	 * @return array campi della ricerca più file (base64), pdfFile, unsignedFile, signed: decodificare i file con
	 *               Utilita::decodificaFile()
	 */
	public function dettaglio(array $chiave, array $opzioni = []): array
	{
		$query = $this->chiave($chiave, ['id', 'filename', 'idSdi']);

		foreach ($opzioni as $nome => $valore) {
			if (!in_array($nome, $this->opzioniDettaglio(), true)) {
				throw new \InvalidArgumentException("Opzione di dettaglio sconosciuta: {$nome}");
			}
			$query[$nome] = $valore ? 'true' : 'false';
		}

		return $this->client->get(Ambiente::HOST_WS, $this->percorso() . '/detail', $query)->json();
	}

	/**
	 * Notifiche SdI di un file (RC, NS, MC, AT, DT, NE, MT...).
	 *
	 * @param array $chiave uno solo tra ['id' => ...], ['filename' => ...] (filename del file della fattura)
	 * @return array count, notifications[] (date, docType, file, filename, invoiceId, notificationDate, number, result)
	 */
	public function notifiche(array $chiave): array
	{
		return $this->client->get(Ambiente::HOST_WS, $this->percorso() . '/notifications', $this->chiave($chiave, ['id', 'filename']))->json();
	}

	/** Una notifica con il suo file, dal nome del file della notifica. */
	public function dettaglioNotifica(string $filenameNotifica): array
	{
		if ($filenameNotifica === '') {
			throw new \InvalidArgumentException('Nome del file della notifica obbligatorio');
		}
		return $this->client->get(Ambiente::HOST_WS, $this->percorso() . '/notifications/detail', ['filename' => $filenameNotifica])->json();
	}

	/**
	 * ZIP con il file e tutte le sue notifiche (contenuto binario).
	 *
	 * @param array $chiave uno solo tra id, filename, idSdi
	 */
	public function zip(array $chiave): string
	{
		return $this->client->get(Ambiente::HOST_WS, $this->percorso() . '/zip', $this->chiave($chiave, ['id', 'filename', 'idSdi']))->corpo();
	}

	/**
	 * Pacchetto di conservazione (ZIP), null se non è ancora disponibile (Aruba risponde 404 finché pddAvailable è
	 * false).
	 *
	 * @param array $chiave uno solo tra id, filename, idSdi
	 */
	public function pdd(array $chiave): ?string
	{
		try {
			return $this->client->get(Ambiente::HOST_WS, $this->percorso() . '/pdd', $this->chiave($chiave, ['id', 'filename', 'idSdi']))->corpo();
		} catch (ErroreRisposta $e) {
			if ($e->statoHttp() === 404) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * Errore di Aruba in risposta a una scrittura (invio di una fattura o di un esito) quando non c'è un suo codice di
	 * errore: con 500, 502 e 504 l'errore può essere nato dopo che la richiesta è stata registrata (504 = il server
	 * dietro non ha risposto in tempo), quindi l'esito è incerto. Gli altri (400, 403, 413, 503 servizio non
	 * disponibile...) dicono che non è stata eseguita e restano ErroreRisposta.
	 */
	protected function erroreScrittura(ErroreRisposta $e): \Throwable
	{
		if (in_array($e->statoHttp(), [500, 502, 504], true)) {
			return new InvioIncerto(
				'Aruba ha risposto con un errore del server (HTTP ' . $e->statoHttp() . '): non si sa se ha registrato la richiesta. '
				. 'Non ripeterla senza aver controllato',
				$e->statoHttp(),
				$e->corpoRisposta(),
				$e
			);
		}
		return $e;
	}

	/** Controlla che ci sia esattamente una chiave tra quelle ammesse e non vuota. */
	protected function chiave(array $chiave, array $ammesse): array
	{
		$chiave = array_filter($chiave, static function ($valore): bool {
			return $valore !== null && $valore !== '';
		});

		if (count($chiave) !== 1 || !in_array(array_key_first($chiave), $ammesse, true)) {
			throw new \InvalidArgumentException('Serve uno solo di questi riferimenti: ' . implode(', ', $ammesse));
		}

		return $chiave;
	}
}
