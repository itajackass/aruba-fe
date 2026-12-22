<?php

namespace Itajackass\ArubaFe;

/**
 * Controllo delle opzioni passate come array (costruttore del Client, cercaTutte(), filtri di ricerca): un nome
 * scritto male o un valore del tipo sbagliato deve dare subito un errore che dice cosa correggere. Prima passavano
 * in silenzio: con "pausa_chiamata" al posto di "pausa_chiamate" restava il valore predefinito, e
 * 'verifica_ssl' => 'false' (stringa) valeva true.
 *
 * Tutti gli errori sono \InvalidArgumentException, come gli altri argomenti sbagliati del package. Un valore null è
 * come l'opzione non indicata.
 *
 * L'array delle opzioni del client contiene il token: per questo è #[\SensitiveParameter] in tutti i metodi (da PHP
 * 8.2 non compare nella traccia di un'eccezione).
 *
 * @internal usata dal package, può cambiare senza preavviso
 */
final class Opzioni
{
	/** Parole del messaggio di controllaNomi(): singolare, plurale (%s = $dove) ed elenco dei nomi validi. */
	public const PAROLE_OPZIONI = ['Opzione %s sconosciuta', 'Opzioni %s sconosciute', 'Opzioni valide'];
	public const PAROLE_FILTRI = ['Filtro %s sconosciuto', 'Filtri %s sconosciuti', 'Filtri validi'];

	/**
	 * @param array $opzioni opzioni ricevute
	 * @param string[] $valide nomi ammessi
	 * @param string $dove a chi sono state passate, per il messaggio (es. "del client")
	 * @param string[] $parole self::PAROLE_OPZIONI o self::PAROLE_FILTRI
	 */
	public static function controllaNomi(#[\SensitiveParameter] array $opzioni, array $valide, string $dove, array $parole = self::PAROLE_OPZIONI): void
	{
		$sconosciute = [];
		foreach (array_keys($opzioni) as $nome) {
			// confronto tra stringhe: una chiave numerica (array senza nomi) è sconosciuta anche lei
			if (!in_array((string) $nome, $valide, true)) {
				$simile = self::nomeSimile((string) $nome, $valide);
				$sconosciute[] = '"' . self::accorcia((string) $nome) . '"' . ($simile !== null ? ' (forse "' . $simile . '"?)' : '');
			}
		}

		if ($sconosciute !== []) {
			throw new \InvalidArgumentException(
				sprintf($parole[count($sconosciute) === 1 ? 0 : 1], $dove) . ': '
				. implode(', ', $sconosciute) . '. ' . $parole[2] . ': ' . implode(', ', $valide)
			);
		}
	}

	/**
	 * Numero non inferiore a $minimo. Accetta anche una stringa numerica ("60"), perché i valori letti da un file di
	 * configurazione o da un database sono spesso stringhe; non accetta booleani né testo qualsiasi, che con un cast
	 * diventerebbero 0 o 1 senza avviso.
	 *
	 * @param int|float $predefinito
	 * @return int|float intero se $intero è true
	 */
	public static function numero(#[\SensitiveParameter] array $opzioni, string $nome, $predefinito, int $minimo, bool $intero)
	{
		$valore = $opzioni[$nome] ?? null;
		if ($valore === null) {
			return $predefinito;
		}

		$atteso = $intero ? 'un numero intero' : 'un numero';

		if (is_string($valore) && is_numeric($valore)) {
			$valore = $valore + 0;
		}
		if ((!is_int($valore) && !is_float($valore)) || (is_float($valore) && !is_finite($valore))) {
			throw new \InvalidArgumentException(self::messaggio($nome, $atteso, $opzioni[$nome]));
		}
		if ($intero && is_float($valore)) {
			if (floor($valore) !== $valore) {
				throw new \InvalidArgumentException(self::messaggio($nome, $atteso, $opzioni[$nome]));
			}
			$valore = (int) $valore;
		}
		if ($valore < $minimo) {
			throw new \InvalidArgumentException(self::messaggio($nome, $atteso . ' non inferiore a ' . $minimo, $opzioni[$nome]));
		}

		return $valore;
	}

	/** Funzione da chiamare (closure, nome di funzione, [oggetto, 'metodo']) oppure null se l'opzione non c'è. */
	public static function funzione(#[\SensitiveParameter] array $opzioni, string $nome): ?callable
	{
		$valore = $opzioni[$nome] ?? null;
		if ($valore !== null && !is_callable($valore)) {
			throw new \InvalidArgumentException(self::messaggio($nome, 'una funzione (callable)', $valore));
		}

		return $valore;
	}

	/** Solo true o false: una stringa come "false" o "0" letta da una configurazione non si interpreta. */
	public static function booleano(#[\SensitiveParameter] array $opzioni, string $nome, bool $predefinito): bool
	{
		$valore = $opzioni[$nome] ?? null;
		if ($valore === null) {
			return $predefinito;
		}
		if (!is_bool($valore)) {
			throw new \InvalidArgumentException(self::messaggio($nome, 'true o false (un booleano)', $valore));
		}

		return $valore;
	}

	/** Stringa non vuota oppure null se l'opzione non c'è. */
	public static function testo(#[\SensitiveParameter] array $opzioni, string $nome): ?string
	{
		$valore = $opzioni[$nome] ?? null;
		if ($valore !== null && (!is_string($valore) || $valore === '')) {
			throw new \InvalidArgumentException(self::messaggio($nome, 'una stringa non vuota', $valore));
		}

		return $valore;
	}

	/**
	 * Oggetto della classe o interfaccia $classe, oppure null se l'opzione non c'è. Del valore sbagliato si riporta
	 * solo il tipo: al posto di un Token può essere arrivato il token come stringa, che non va scritto in un errore.
	 *
	 * @param string $comeOttenerlo suggerimento da aggiungere al messaggio (es. "usa Token::daArray()")
	 */
	public static function oggetto(#[\SensitiveParameter] array $opzioni, string $nome, string $classe, string $comeOttenerlo = ''): ?object
	{
		$valore = $opzioni[$nome] ?? null;
		if ($valore !== null && !$valore instanceof $classe) {
			$parti = explode('\\', $classe);
			throw new \InvalidArgumentException(
				'L\'opzione "' . $nome . '" deve essere un oggetto ' . end($parti)
				. ($comeOttenerlo !== '' ? ' (' . $comeOttenerlo . ')' : '')
				. '. Valore ricevuto: ' . get_debug_type($valore)
			);
		}

		return $valore;
	}

	private static function messaggio(string $nome, string $atteso, mixed $valore): string
	{
		return 'L\'opzione "' . $nome . '" deve essere ' . $atteso . '. Valore ricevuto: ' . self::descrivi($valore);
	}

	private static function descrivi(mixed $valore): string
	{
		if (is_bool($valore)) {
			return $valore ? 'true' : 'false';
		}
		if (is_int($valore) || is_float($valore)) {
			return 'il numero ' . $valore;
		}
		if (is_string($valore)) {
			return 'la stringa "' . self::accorcia($valore) . '"';
		}

		return get_debug_type($valore);
	}

	/** Il nome valido più vicino a quello scritto (maiuscole, trattini o una lettera di differenza), se c'è. */
	private static function nomeSimile(string $nome, array $valide): ?string
	{
		$scritto = self::soloLettere($nome);
		if ($scritto === '' || strlen($scritto) > 60) {
			return null;
		}

		$simile = null;
		$minima = 3; // oltre due lettere di differenza il suggerimento sarebbe a caso
		foreach ($valide as $valida) {
			$distanza = levenshtein($scritto, self::soloLettere($valida));
			if ($distanza < $minima) {
				$minima = $distanza;
				$simile = $valida;
			}
		}

		return $simile;
	}

	private static function soloLettere(string $nome): string
	{
		return (string) preg_replace('/[^a-z0-9]/', '', strtolower($nome));
	}

	/** Al massimo 40 caratteri, senza tagliare a metà un carattere UTF-8 (senza mbstring, che il package non richiede). */
	private static function accorcia(string $testo): string
	{
		if (preg_match('/^.{0,40}/su', $testo, $trovato) === 1) {
			return $trovato[0] . (strlen($trovato[0]) < strlen($testo) ? '...' : '');
		}

		return substr($testo, 0, 40);
	}
}
