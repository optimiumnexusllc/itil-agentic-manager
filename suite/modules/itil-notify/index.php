<?php

use ItilSuite\Notify\AlertBuilder;
use ItilSuite\Notify\AlertCatalog;
use ItilSuite\Notify\MailStore;
use ItilSuite\Notify\SmtpProbe;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
$fnEmail = static function (array $a): string {
	$sTo = trim((string) ($a['to'] ?? ''));

	return filter_var($sTo, FILTER_VALIDATE_EMAIL) !== false ? $sTo : throw new UserError(Ui::T('Adresse de destination invalide.', 'Invalid destination address.'));
};
Ui::HandleActions([
	'save_mail' => static function (array $a): array {
		MailStore::Save((array) ($a['settings'] ?? []));

		return MailStore::ForUi();
	},
	'test_mail' => static fn (array $a) => (new SmtpProbe(MailStore::Validate((array) ($a['settings'] ?? []))))->Run($fnEmail($a)),
	'alerts' => static fn () => AlertBuilder::ForUi(),
	'describe' => static function (array $a): array {
		$sClass = (string) ($a['class'] ?? '');

		return isset(AlertCatalog::Classes()[$sClass]) ? AlertCatalog::Describe($sClass) : throw new UserError(Ui::T('Objet inconnu.', 'Unknown object.'));
	},
	'lookup' => static function (array $a): array {
		$sClass = (string) ($a['class'] ?? '');
		if (!MetaModel::IsValidClass($sClass) || MetaModel::IsSameFamilyBranch($sClass, 'User')) {
			throw new UserError(Ui::T('Objet inconnu.', 'Unknown object.'));
		}
		$oSearch = new DBObjectSearch($sClass);
		if (isset($a['ids'])) {
			$oSearch->AddCondition('id', array_map('intval', (array) $a['ids']) ?: [0], 'IN');
		} else {
			$oSearch->AddCondition('friendlyname', mb_substr(trim((string) ($a['text'] ?? '')), 0, 80), 'Contains');
		}
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit(isset($a['ids']) ? 200 : 20);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'detail' => MetaModel::IsValidAttCode(get_class($o), 'email') ? (string) $o->Get('email') : ''];
		}

		return $aOut;
	},
	'preview' => static fn (array $a) => AlertBuilder::Preview((array) ($a['definition'] ?? [])),
	'send_test' => static function (array $a) use ($fnEmail): bool {
		$p = AlertBuilder::Preview((array) ($a['definition'] ?? []));
		$sError = ItilSuite\Mail::Send([$fnEmail($a)], '['.Ui::T('Essai', 'Test').'] '.$p['subject'], $p['html']);

		return $sError === null ? true : throw new UserError($sError);
	},
	'save_alert' => static function (array $a): array {
		AlertBuilder::Save((array) ($a['definition'] ?? []), (int) ($a['id'] ?? 0), (bool) ($a['active'] ?? true));

		return AlertBuilder::ForUi();
	},
	'delete_alert' => static function (array $a): array {
		AlertBuilder::Delete((int) ($a['id'] ?? 0));

		return AlertBuilder::ForUi();
	},
	// Met en service les alertes indispensables qui n'existent pas encore
	'essentials' => static function (): array {
		$aNames = array_column(AlertBuilder::ForUi()['alerts'], 'definition');
		$aExisting = array_map(static fn ($a) => $a['name'] ?? '', $aNames);
		foreach (AlertCatalog::Templates() as $aTemplate) {
			if (!empty($aTemplate['essential']) && !in_array($aTemplate['name'], $aExisting, true)) {
				AlertBuilder::Save($aTemplate, 0, true);
			}
		}

		return AlertBuilder::ForUi();
	},
	'journal' => static fn () => MailStore::Journal(),
	'retry' => static fn () => MailStore::Retry(),
]);
$oContact = UserRights::GetContactObject();
Ui::Page(
	Ui::T('Notifications et alertes', 'Notifications and alerts'),
	Ui::T('Le serveur de messagerie, ce qui déclenche un message, qui le reçoit, et ce qui est parti.', 'The mail server, what triggers a message, who gets it, and what was sent.'),
	'<div id="its-app"></div>',
	'itil-notify',
	'assets/notify.js',
	['mail' => MailStore::ForUi(), 'classes' => AlertCatalog::Classes(), 'events' => array_map(static fn ($a) => $a['label'], AlertCatalog::Events()), 'templates' => AlertCatalog::Templates(), 'me' => $oContact !== null && $oContact->Get('email') !== '' ? $oContact->Get('email') : '']
);
