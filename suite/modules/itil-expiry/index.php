<?php

use ItilSuite\Config;
use ItilSuite\Expiry\CertificateProbe;
use ItilSuite\Expiry\ExpiryEngine;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
if (UserRights::IsPortalUser()) {
	http_response_code(403);
	die(Ui::T('Page réservée à la console.', 'Console users only.'));
}
$bAdmin = UserRights::IsAdministrator();
$fnAdmin = static function (callable $fn) use ($bAdmin): callable {
	return static fn (array $a) => $bAdmin ? $fn($a) : throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
};
Ui::HandleActions([
	'list' => static function (): array {
		return ExpiryEngine::Upcoming(400, 90);
	},
	'ack' => static function (array $a): bool {
		ExpiryEngine::Acknowledge((string) ($a['class'] ?? ''), (int) ($a['key'] ?? 0), (string) ($a['date'] ?? ''), (string) ($a['comment'] ?? ''));

		return true;
	},
	'history' => $fnAdmin(static function (): array {
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT ExpiryNotification'), ['sent_at' => false]);
		$oSet->SetLimit(100);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['name' => $o->Get('object_name'), 'at' => $o->Get('sent_at'), 'status' => $o->Get('status'), 'label' => Ui::EnumLabel($o, 'status'), 'milestone' => (int) $o->Get('milestone'), 'to' => $o->Get('recipients'), 'error' => $o->Get('error'), 'ticket' => $o->Get('ticket_ref')];
		}

		return $aOut;
	}),
	'rules' => $fnAdmin(static function (): array {
		$oEngine = new ExpiryEngine();
		$aOut = [];
		foreach (ExpiryEngine::Rules(false) as $oRule) {
			$a = ['id' => (int) $oRule->GetKey(), 'name' => $oRule->Get('name'), 'active' => $oRule->Get('status') === 'active', 'milestones' => $oRule->Get('milestones'), 'mode' => Ui::EnumLabel($oRule, 'mode'), 'url' => Ui::ObjectUrl('ExpiryRule', $oRule->GetKey()), 'count' => 0, 'orphans' => 0, 'error' => null];
			try {
				$oSet = new DBObjectSet(ExpiryEngine::Search($oRule, 400));
				$a['count'] = $oSet->Count();
				$oSet->SetLimit(200);
				while ($oObj = $oSet->Fetch()) {
					$oEngine->Recipients($oRule, $oObj, 400) === [] && $a['orphans']++;
				}
			} catch (Throwable $e) {
				$a['error'] = $e->getMessage();
			}
			$aOut[] = $a;
		}

		return $aOut;
	}),
	'settings' => $fnAdmin(static function (array $a): array {
		$iHour = (int) ($a['send_hour'] ?? 7);
		if ($iHour < 0 || $iHour > 23) {
			throw new UserError(Ui::T('Heure invalide.', 'Invalid hour.'));
		}
		Config::Save(['itil-expiry' => ['enabled' => (bool) ($a['enabled'] ?? true), 'send_hour' => $iHour, 'fallback_emails' => implode(', ', ExpiryEngine::Emails((string) ($a['fallback_emails'] ?? '')))]]);

		return ['ok' => true];
	}),
	'test' => $fnAdmin(static function (array $a): string {
		$aTo = ExpiryEngine::Emails((string) ($a['to'] ?? ''));
		$aItems = [];
		foreach (array_slice(ExpiryEngine::Upcoming(400, 90)['items'], 0, 6) as $i) {
			$aItems[] = ['object' => MetaModel::GetObject($i['class'], $i['key']), 'date' => $i['date'], 'days' => $i['days']];
		}
		if ($aItems === []) {
			throw new UserError(Ui::T('Aucune échéance à montrer : renseignez d\'abord une date.', 'No expiration to show: fill in a date first.'));
		}
		[$sSubject, $sHtml] = (new ExpiryEngine())->Digest($aItems);
		$sError = Mail::Send($aTo, '[Test] '.$sSubject, $sHtml);
		if ($sError !== null) {
			throw new UserError(Ui::T('Envoi impossible : ', 'Sending failed: ').$sError);
		}

		return implode(', ', $aTo);
	}),
	'run' => $fnAdmin(static function (): array {
		CMDBObject::SetTrackInfo('Échéances');
		$iChecked = CertificateProbe::Refresh(time() + 60);

		return (new ExpiryEngine())->Run(time() + 120) + ['checked' => $iChecked];
	}),
]);
$sMail = UserRights::GetContactId() ? (string) MetaModel::GetObject('Contact', UserRights::GetContactId(), true, true)->Get('email') : '';
Ui::Page(
	Ui::T('Échéances', 'Expirations'),
	Ui::T('Licences, contrats, garanties, certificats et jetons qui arrivent à terme, et les rappels envoyés.', 'Licenses, contracts, warranties, certificates and tokens about to expire, and the reminders sent.'),
	'<div id="its-app"></div>',
	'itil-expiry',
	'assets/expiry.js',
	[
		'admin' => $bAdmin, 'mail' => $sMail, 'sender' => (string) MetaModel::GetConfig()->Get('email_default_sender_address'),
		'settings' => ['enabled' => (bool) Config::Get('itil-expiry', 'enabled', true), 'send_hour' => (int) Config::Get('itil-expiry', 'send_hour', 7), 'fallback_emails' => (string) Config::Get('itil-expiry', 'fallback_emails', '')],
		'newTracked' => utils::GetAbsoluteUrlAppRoot().'pages/UI.php?operation=new&class=TrackedExpiry', 'newRule' => utils::GetAbsoluteUrlAppRoot().'pages/UI.php?operation=new&class=ExpiryRule',
	]
);
