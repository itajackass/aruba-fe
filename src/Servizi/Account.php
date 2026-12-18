<?php

namespace Itajackass\ArubaFe\Servizi;

use Itajackass\ArubaFe\Ambiente;
use Itajackass\ArubaFe\Client;

/**
 * Dati dell'account e cedenti gestiti (servizi sull'host di login).
 */
final class Account
{
	private Client $client;

	public function __construct(Client $client)
	{
		$this->client = $client;
	}

	/**
	 * Dati dell'utente: username, pec, userDescription, countryCode, vatCode, fiscalCode,
	 * accountStatus{expired, expirationDate}, usageStatus{usedSpaceKB, maxSpaceKB}.
	 */
	public function userInfo(): array
	{
		return $this->client->get(Ambiente::HOST_AUTH, '/auth/userInfo')->json();
	}

	/**
	 * Cedenti gestiti (solo account Premium).
	 *
	 * @param array $filtri countryCode, vatCode, status (ACTIVE, SUSPEND, INACTIVE, PENDING)
	 * @return array pagina di Aruba: content[] (id, description, countryCode, vatCode, usedSpaceKB, creationDate, status)
	 */
	public function multicedenti(array $filtri = [], int $pagina = 1, int $dimensione = 100): array
	{
		return $this->client->get(Ambiente::HOST_AUTH, '/auth/multicedenti', array_merge($filtri, [
			'page' => $pagina,
			'size' => $dimensione,
		]))->json();
	}

	public function multicedente(string $id): array
	{
		if ($id === '') {
			throw new \InvalidArgumentException('Id del cedente obbligatorio');
		}
		return $this->client->get(Ambiente::HOST_AUTH, '/auth/multicedenti/' . rawurlencode($id))->json();
	}
}
