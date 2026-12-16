<?php

use ItilSuite\Services\Satisfaction;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
UserRights::IsActionAllowed('UserRequest', UR_ACTION_BULK_READ) !== UR_ALLOWED_NO || die(Ui::T('Page réservée au support.', 'Page for support only.'));
Ui::HandleActions([
	'report' => static fn (array $a) => Satisfaction::Report(max(7, min(730, (int) ($a['days'] ?? 90)))),
	'save_settings' => static function (array $a): array {
		UserRights::IsAdministrator() || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
		Satisfaction::SaveSettings((array) ($a['settings'] ?? []));

		return Satisfaction::Settings();
	},
]);
Ui::Page(Ui::T('Satisfaction', 'Satisfaction'), Ui::T('Une question une heure après la résolution, une réponse en un geste.', 'One question an hour after resolution, one tap to answer.'), '<div id="its-app"></div>', 'itil-services', 'assets/satisfaction.js', ['report' => Satisfaction::Report(90), 'settings' => Satisfaction::Settings(), 'admin' => UserRights::IsAdministrator()]);
