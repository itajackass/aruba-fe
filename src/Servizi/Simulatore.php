<?php

namespace Itajackass\ArubaFe\Servizi;

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;

/**
 * Simulatore del Sistema di Interscambio (/services/sdisimulator), che Aruba offre solo nell'ambiente demo: genera
 * fatture ricevute finte e notifiche finte sulle fatture inviate, per provare il ciclo completo senza lo SdI vero.
 *
 * Il controllo sull'ambiente è nel costruttore: con un client di produzione l'oggetto non si crea nemmeno, così un
 * errore di configurazione non può mandare una chiamata del simulatore al servizio vero.
 */
final class Simulatore
{
	/**
	 * Notifiche che il simulatore sa generare (documentazione v2): NE_EC01 = esito Accettata, NE_EC02 = Rifiutata.
	 * La ricevuta di consegna al destinatario (MT) delle fatture ricevute non è tra queste.
	 */
	public const NOTIFICHE = ['RC', 'NS', 'MC', 'AT', 'NE_EC01', 'NE_EC02', 'DT'];

	private Client $client;

	public function __construct(Client $client)
	{
		if ($client->ambiente() !== Ambiente::DEMO) {
			throw new \LogicException("Il simulatore SdI esiste solo nell'ambiente demo");
		}
		$this->client = $client;
	}

	/**
	 * Fa arrivare una fattura ricevuta (passiva) generata da Aruba a partire da un modello scelto a caso, con il
	 * cessionario/committente indicato. Poi si trova con fattureRicevute()->cerca() come una fattura vera.
	 *
	 * @param string $paese codice nazione del destinatario, es. IT
	 * @param string $partitaIva partita IVA del destinatario (per un account Premium, uno dei suoi cedenti)
	 * @param string|null $codiceFiscale se indicato compare nella fattura
	 * @return array invoiceFileName (nome del file generato), countryReceiver, vatcodeReceiver, fiscalcodeReceiver
	 */
	public function fatturaRicevuta(string $paese, string $partitaIva, ?string $codiceFiscale = null): array
	{
		if ($paese === '' || $partitaIva === '') {
			throw new \InvalidArgumentException('Nazione e partita IVA del destinatario sono obbligatorie');
		}

		return $this->client->post(Ambiente::HOST_WS, '/services/sdisimulator/invoiceIn', [
			'countryReceiver' => $paese,
			'vatcodeReceiver' => $partitaIva,
			'fiscalcodeReceiver' => ($codiceFiscale !== null && $codiceFiscale !== '') ? $codiceFiscale : null,
		])->json();
	}

	/**
	 * Genera una notifica SdI su una fattura inviata.
	 *
	 * @param string $filenameFattura nome del file assegnato da Aruba all'invio (es. IT01879020517_aBcDe.xml.p7m)
	 * @param string $tipo uno di self::NOTIFICHE
	 * @return array invoiceFileName, notificationFileName, notificationType
	 */
	public function notificaFatturaInviata(string $filenameFattura, string $tipo): array
	{
		if ($filenameFattura === '') {
			throw new \InvalidArgumentException('Nome del file della fattura obbligatorio');
		}
		if (!in_array($tipo, self::NOTIFICHE, true)) {
			throw new \InvalidArgumentException('Tipo di notifica non previsto dal simulatore: ' . $tipo . ' (ammessi: ' . implode(', ', self::NOTIFICHE) . ')');
		}

		return $this->client->post(Ambiente::HOST_WS, '/services/sdisimulator/notificationOut', [
			'invoiceFileName' => $filenameFattura,
			'notificationType' => $tipo,
		])->json();
	}
}
