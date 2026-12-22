<?php

namespace Itajackass\ArubaFe\Eccezioni;

/**
 * Il login o il rinnovo del token non è riuscito per un problema di Aruba, non delle credenziali: errore del server
 * (HTTP 5xx) oppure una risposta che non è quella attesa. Le credenziali possono essere giuste: riprovare più tardi.
 *
 * È un ErroreRisposta (un catch generico la prende come ogni altro errore del server); chi elabora molti documenti
 * in un ciclo può prenderla a parte per fermarsi: senza token falliscono anche tutte le chiamate successive, e ogni
 * tentativo in più è un altro login contato nel limite di Aruba (1 al minuto per IP).
 */
class LoginNonDisponibile extends ErroreRisposta
{
}
