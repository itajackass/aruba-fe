<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Login o rinnovo del token rifiutato da Aruba (credenziali errate, account disattivato), oppure 401 anche dopo un
 * nuovo login. Un guasto di Aruba durante il login (HTTP 5xx) non è questo errore: è LoginNonDisponibile.
 */
class ErroreAutenticazione extends ArubaException
{
}
