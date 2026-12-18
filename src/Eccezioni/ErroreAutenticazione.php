<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Login o rinnovo del token rifiutato (credenziali errate, account disattivato), oppure 401 anche dopo un nuovo login.
 */
class ErroreAutenticazione extends ArubaException
{
}
