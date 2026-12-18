<?php

namespace Itajackass\ArubaFe\Http;

/**
 * Chi spedisce davvero la richiesta. Di serie TrasportoCurl; nei test se ne passa uno finto al client (opzione
 * "trasporto") per provare la logica senza chiamare Aruba.
 */
interface Trasporto
{
	/**
	 * @param string[] $intestazioni righe "Nome: valore"
	 * @throws \Itajackass\ArubaFe\Eccezioni\ErroreConnessione se la risposta non arriva
	 */
	public function invia(string $metodo, string $url, array $intestazioni, ?string $corpo, int $timeoutSecondi): Risposta;
}
