<?php

namespace Itajackass\ArubaFe\Http;

use Itajackass\ArubaFe\Eccezioni\ErroreRisposta;

/**
 * Risposta HTTP grezza: codice, intestazioni (nomi in minuscolo) e corpo.
 */
final class Risposta
{
	private int $stato;
	/** @var array<string, string> */
	private array $intestazioni;
	private string $corpo;

	public function __construct(int $stato, array $intestazioni, string $corpo)
	{
		$this->stato = $stato;
		$this->intestazioni = array_change_key_case($intestazioni, CASE_LOWER);
		$this->corpo = $corpo;
	}

	public function stato(): int
	{
		return $this->stato;
	}

	public function intestazione(string $nome): ?string
	{
		return $this->intestazioni[strtolower($nome)] ?? null;
	}

	public function corpo(): string
	{
		return $this->corpo;
	}

	/** Corpo decodificato come array associativo. */
	public function json(): array
	{
		$dati = json_decode($this->corpo, true);
		if (!is_array($dati)) {
			throw new ErroreRisposta('La risposta di Aruba non è in formato JSON', $this->stato, $this->corpo);
		}
		return $dati;
	}
}
