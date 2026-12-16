<?php

/** Application installable sur téléphone : manifeste, et service worker qui ne garde que l'habillage et une page « hors ligne » */

use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
$sRoot = utils::GetAbsoluteUrlAppRoot();
if (($_GET['f'] ?? '') === 'manifest') {
	header('Content-Type: application/manifest+json; charset=utf-8');
	header('Cache-Control: max-age=3600');
	echo json_encode(['name' => ItilBrand::Name(), 'short_name' => mb_substr(ItilBrand::Name(), 0, 12), 'start_url' => Ui::PageUrl('itil-request', 'index.php'), 'scope' => $sRoot, 'display' => 'standalone', 'background_color' => '#ffffff', 'theme_color' => '#ffffff', 'icons' => [['src' => $sRoot.'images/app-icon-180.png', 'sizes' => '180x180', 'type' => 'image/png'], ['src' => Combodo\iTop\Application\Branding::GetMainFavIconAbsoluteUrl(), 'sizes' => 'any']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}
header('Content-Type: text/javascript; charset=utf-8');
header('Cache-Control: no-cache');
header('Service-Worker-Allowed: '.(parse_url($sRoot, PHP_URL_PATH) ?: '/'));
$sOffline = '<!DOCTYPE html><html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>'.Ui::E(ItilBrand::Name()).'</title><body style="font:17px/1.5 system-ui;margin:20vh auto;max-width:22em;padding:0 20px"><h1 style="font-size:24px">Pas de connexion</h1><p>Votre texte est conservé sur cet appareil. Reprenez dès que le réseau revient.</p><p><button onclick="location.reload()" style="font:inherit;padding:10px 18px">Réessayer</button></p></body></html>';
?>
const OFFLINE = <?= json_encode($sOffline, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
// Aucune donnée n'est gardée : seule une navigation qui échoue reçoit la page « hors ligne »
self.addEventListener('fetch', (e) => {
	if (e.request.mode === 'navigate') e.respondWith(fetch(e.request).catch(() => new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } })));
});
