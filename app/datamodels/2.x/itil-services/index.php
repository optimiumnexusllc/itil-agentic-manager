<?php

use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\Services\Notices;
use ItilSuite\Services\Teams;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
$bAdmin = UserRights::IsAdministrator();
$fnAdmin = static function () use ($bAdmin): void {
	$bAdmin || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
};
Ui::HandleActions([
	'publish' => static function (array $a): array {
		Notices::Publish((array) ($a['notice'] ?? []));

		return Notices::Staff();
	},
	'update' => static function (array $a): array {
		Notices::Update((int) ($a['id'] ?? 0), (string) ($a['message'] ?? ''), (bool) ($a['end'] ?? false));

		return Notices::Staff();
	},
	'save_settings' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();
		Notices::SaveSettings((array) ($a['settings'] ?? []));

		return Notices::Settings();
	},
	'teams' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();
		$sKey = trim((string) ($a['secret'] ?? ''));
		$sKey === '' || strlen((string) base64_decode($sKey, true)) >= 16 || throw new UserError(Ui::T('Ce jeton n\'est pas celui que Teams affiche à la création du webhook sortant.', 'This token is not the one Teams shows when creating the outgoing webhook.'));
		Config::Save([Notices::MODULE => ['teams_secret' => $sKey]]);

		return ['on' => $sKey !== ''];
	},
]);
Ui::Page(Ui::T('État des services', 'Service status'), Ui::T('Dites ce qui se passe avant que les tickets ne s\'accumulent.', 'Say what is going on before tickets pile up.'), '<div id="its-app"></div>', 'itil-services', 'assets/services.js', [
	'notices' => Notices::Staff(), 'settings' => Notices::Settings(), 'may' => Notices::MayPublish(), 'admin' => $bAdmin, 'orgs' => (object) array_filter(Db::Options("SELECT Organization WHERE status = 'active'"), static fn ($i) => Db::AllowedOrgs() === null || in_array((int) $i, Db::AllowedOrgs(), true), ARRAY_FILTER_USE_KEY),
	'services' => array_values(Db::Options('SELECT Service')), 'status_url' => Ui::PageUrl('itil-services', 'status.php'), 'teams_url' => Ui::PageUrl('itil-services', 'teams.php'), 'teams' => $bAdmin && Teams::Secret() !== '',
]);
