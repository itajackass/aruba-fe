<?php

namespace Itajackass\ArubaFe\Servizi;

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;
use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;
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

	/**
	 * Una pagina di ricerca (findInvoices). Aruba vuole l'intervallo di creazione (data di arrivo sul portale) e
	 * accetta al massimo 2 giorni: per intervalli più lunghi usare cercaTutte().
	 *
	 * @param array $filtri altri parametri con i nomi di Aruba (vedi le classi figlie); le date si possono passare
	 *                      come DateTimeInterface
	 * @param int $pagina da 1
	 * @param int $dimensione da 1 a 100
	 * @return array pagina di Aruba: content[], totalPages, totalElements, number, size, first, last, numberOfElements
	 */
	public function cerca(\DateTimeInterface $da, \DateTimeInterface $a, array $filtri = [], int $pagina = 1, int $dimensione = 100): array
	{
		if ($pagina < 1 || $dimensione < 1 || $dimensione > 100) {
			throw new \InvalidArgumentException('Pagina da 1 in su, dimensione da 1 a 100');
		}

		foreach ($filtri as $nome => $valore) {
			if ($valore instanceof \DateTimeInterface) {
				$filtri[$nome] = Utilita::dataIso($valore);
			}
		}

		return $this->client->get(Ambiente::HOST_WS, $this->percorso(), array_merge($filtri, [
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
	 */
	public function cercaTutte(\DateTimeInterface $da, \DateTimeInterface $a, array $filtri = [], array $opzioni = []): \Generator
	{
		$giorni = (int) ($opzioni['giorni_finestra'] ?? 2);
		$dimensione = (int) ($opzioni['dimensione'] ?? 100);
		$quandoFinestraCompletata = $opzioni['quando_finestra_completata'] ?? null;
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
