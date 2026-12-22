<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Una scrittura (carica(), caricaFirmata(), inviaEsito(), simulatore) è partita verso Aruba ma non si sa com'è
 * finita: la risposta non è arrivata (timeout, connessione caduta) oppure Aruba ha risposto con un errore del server
 * (HTTP 5xx) senza un suo codice di errore. Aruba può aver ricevuto e registrato la richiesta lo stesso.
 *
 * NON ripetere subito l'invio: se la prima è arrivata, la seconda viene rifiutata da Aruba (0034, file già inviato) o
 * scartata dallo SdI come duplicata (00404), e si rischia di tenere come riferimento il nome file sbagliato. Prima
 * controllare se è arrivata (per una fattura: cercarla tra le inviate, vedi README).
 *
 * Non estende ErroreConnessione apposta: chi ripete l'operazione dopo un ErroreConnessione non deve ripetere anche
 * questa. getPrevious() restituisce l'errore di partenza (ErroreConnessione o ErroreRisposta); statoHttp() è null se
 * la risposta non è arrivata.
 */
class InvioIncerto extends ArubaException
{
}
