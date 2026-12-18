<?php

namespace Itajackass\ArubaFe;

/**
 * Indirizzi dei due ambienti di Aruba.
 *
 * Ogni ambiente ha due host: il login (signin, userInfo, multicedenti) risponde su "auth", tutti gli altri servizi
 * su "ws". Lo dice la documentazione sia della v1 sia della v2.
 */
final class Ambiente
{
	public const DEMO = 'demo';
	public const PRODUZIONE = 'produzione';

	public const HOST_AUTH = 'auth';
	public const HOST_WS = 'ws';

	private const URL = [
		self::DEMO => [
			self::HOST_AUTH => 'https://demoauth.fatturazioneelettronica.aruba.it',
			self::HOST_WS => 'https://demows.fatturazioneelettronica.aruba.it',
		],
		self::PRODUZIONE => [
			self::HOST_AUTH => 'https://auth.fatturazioneelettronica.aruba.it',
			self::HOST_WS => 'https://ws.fatturazioneelettronica.aruba.it',
		],
	];

	public static function url(string $ambiente, string $host): string
	{
		if (!isset(self::URL[$ambiente][$host])) {
			throw new \InvalidArgumentException("Ambiente o host Aruba sconosciuto: {$ambiente} / {$host}");
		}
		return self::URL[$ambiente][$host];
	}
}
