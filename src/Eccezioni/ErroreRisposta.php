<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Aruba ha risposto con un errore (400, 403, 404, 413, 500...) oppure con un testo che non è il JSON atteso.
 */
class ErroreRisposta extends ArubaException
{
}
