<?php

/**
 * Ressources publiques de la marque (feuille de style et images), servies sans authentification :
 * elles sont nécessaires à la page de connexion. Aucune autre donnée n'est accessible par ce point d'entrée.
 */

require_once __DIR__.'/../application/brand.class.inc.php';

$sAction = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';
header('X-Content-Type-Options: nosniff');

if ($sAction === 'asset') {
	$sFile = is_string($_GET['f'] ?? null) ? $_GET['f'] : '';
	$sPath = ItilBrand::AssetPath($sFile);
	if ($sPath === null) {
		http_response_code(404);
		exit;
	}
	$aTypes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
	header('Content-Type: '.$aTypes[pathinfo($sPath, PATHINFO_EXTENSION)]);
	// Un SVG ouvert directement ne doit exécuter aucun script
	header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
	header('Cache-Control: public, max-age=31536000, immutable');
	header('Content-Length: '.filesize($sPath));
	readfile($sPath);
	exit;
}

if ($sAction === 'css' && in_array($_GET['s'] ?? '', ['console', 'portal', 'login'], true)) {
	header('Content-Type: text/css; charset=utf-8');
	header('Vary: Host');
	header('Cache-Control: public, max-age=86400');
	echo ItilBrand::Css($_GET['s']);
	exit;
}

http_response_code(404);
