<?php

namespace Itajackass\ArubaFe\Http;

/**
 * Chi spedisce davvero la richiesta. Di serie TrasportoCurl; nei test se ne passa uno finto al client (opzione
 * "trasporto") per provare la logica senza chiamare Aruba.
 */
interface Trasporto
{
	/**
	 * @param string[] $intestazioni righe "Nome: valore". Contengono il token ("Authorization: Bearer ...") e, nel
	 *                               login, $corpo contiene la password: chi scrive un trasporto suo non li scriva nei
	 *                               log e li segni con #[\SensitiveParameter] (come TrasportoCurl), perché
	 *                               l'attributo non si eredita dall'interfaccia
	 * @throws \Itajackass\ArubaFe\Eccezioni\ErroreConnessione se la risposta non arriva. Il secondo argomento
	 *         dell'eccezione dice se la richiesta era già partita (true), non è mai partita (false) o non si sa (null):
	 *         con false il client sa che un invio non è arrivato di sicuro, negli altri casi lancia InvioIncerto
	 */
	public function invia(string $metodo, string $url, array $intestazioni, ?string $corpo, int $timeoutSecondi): Risposta;
}
