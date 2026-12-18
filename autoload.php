<?php

/*
	Autoload per usare il package senza composer (script di prova in esempi/ e test/).
	Con composer basta l'autoload PSR-4 di composer.json e questo file non serve.
*/

spl_autoload_register(static function (string $classe): void {
	$prefisso = 'Itajackass\\ArubaFe\\';
	if (strncmp($classe, $prefisso, strlen($prefisso)) !== 0) {
		return;
	}
	$file = __DIR__ . '/src/' . str_replace('\\', '/', substr($classe, strlen($prefisso))) . '.php';
	if (is_file($file)) {
		require $file;
	}
});
