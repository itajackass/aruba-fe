<?php

namespace Itajackass\ArubaFe\Http;

use Itajackass\ArubaFe\Eccezioni\ErroreConnessione;

/**
 * Trasporto con cURL. Il certificato del server è verificato, salvo $verificaSsl = false: va spenta solo se non c'è
 * altro modo, perché nella login passano username e password e senza verifica chiunque si metta in mezzo (rete,
 * proxy) può leggerli.
 *
 * Certificati delle autorità (CA): se non si passa $fileCa, cURL usa quelli configurati in PHP (curl.cainfo) o quelli
 * del sistema (Linux). Su Windows PHP spesso non ne ha nessuno (WAMP ha curl.cainfo commentato): in quel caso si
 * chiede a cURL di usare l'archivio certificati di Windows (CURLSSLOPT_NATIVE_CA, da PHP 8.2), invece di spegnere la
 * verifica.
 */
final class TrasportoCurl implements Trasporto
{
	private ?string $fileCa;
	private bool $verificaSsl;

	/**
	 * @param string|null $fileCa percorso di un file cacert.pem da usare al posto di quelli di sistema
	 * @param bool $verificaSsl false per non verificare il certificato di Aruba (sconsigliato, vedi sopra)
	 */
	public function __construct(?string $fileCa = null, bool $verificaSsl = true)
	{
		$this->fileCa = $fileCa;
		$this->verificaSsl = $verificaSsl;
	}

	// #[\SensitiveParameter] (da PHP 8.2): le intestazioni contengono il token ("Authorization: Bearer ...") e il
	// corpo del login la password; non devono comparire nella traccia di un ErroreConnessione
	public function invia(string $metodo, string $url, #[\SensitiveParameter] array $intestazioni, #[\SensitiveParameter] ?string $corpo, int $timeoutSecondi): Risposta
	{
		$ch = curl_init($url);
		$ricevute = [];

		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $metodo,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => $intestazioni,
			CURLOPT_TIMEOUT => $timeoutSecondi,
			CURLOPT_CONNECTTIMEOUT => min(15, $timeoutSecondi),
			CURLOPT_SSL_VERIFYPEER => $this->verificaSsl,
			CURLOPT_SSL_VERIFYHOST => $this->verificaSsl ? 2 : 0,
			// i redirect non si seguono: il 302 del download asincrono porta a un link esterno (S3) e va gestito a parte
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_HEADERFUNCTION => static function ($ch, string $riga) use (&$ricevute): int {
				$posizione = strpos($riga, ':');
				if ($posizione !== false) {
					$ricevute[strtolower(trim(substr($riga, 0, $posizione)))] = trim(substr($riga, $posizione + 1));
				}
				return strlen($riga);
			},
		]);

		if ($corpo !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
		}

		if (!$this->verificaSsl) {
			// niente certificati da cercare
		} elseif ($this->fileCa !== null && $this->fileCa !== '') {
			curl_setopt($ch, CURLOPT_CAINFO, $this->fileCa);
		} elseif (PHP_OS_FAMILY === 'Windows' && (string) ini_get('curl.cainfo') === '' && defined('CURLSSLOPT_NATIVE_CA')) {
			curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
		}

		$corpoRisposta = curl_exec($ch);

		if ($corpoRisposta === false) {
			// CURLINFO_REQUEST_SIZE = byte della richiesta già spediti: 0 se la connessione non si è mai aperta (DNS,
			// connessione rifiutata, certificato, timeout di connessione), maggiore di 0 se la richiesta era partita e
			// manca solo la risposta. Serve al client per capire se un invio può essere arrivato lo stesso (InvioIncerto)
			throw new ErroreConnessione(
				'Connessione ad Aruba non riuscita (cURL ' . curl_errno($ch) . '): ' . curl_error($ch),
				(int) curl_getinfo($ch, CURLINFO_REQUEST_SIZE) > 0
			);
		}

		return new Risposta((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $ricevute, (string) $corpoRisposta);
	}
}
