<?php

use ItilSuite\Automation\Automation;
use ItilSuite\Automation\Runner;
use ItilSuite\Db;
use ItilSuite\Directory\DirectoryStore;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLoginEx(); // un responsable peut approuver depuis le portail
$bPortal = UserRights::IsPortalUser();
$bAdmin = UserRights::IsAdministrator();
$bAgent = !$bPortal && UserRights::IsActionAllowed('UserRequest', UR_ACTION_MODIFY) !== UR_ALLOWED_NO;
$fnAdmin = static function () use ($bAdmin): void {
	$bAdmin || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
};
// Le demandeur ne voit ni machine, ni compte, ni commande
$fnOffer = static fn (): array => array_values(array_map(static fn ($a) => ['id' => $a['id'], 'label' => $a['label'], 'help' => $a['help'], 'person' => str_starts_with($a['kind'], 'directory_') || $a['approval'] === 'manager', 'params' => $a['params'], 'approval' => $a['approval']], Automation::Allowed()));
Ui::HandleActions([
	'runs' => static fn () => Automation::Runs(),
	'request' => static fn (array $a) => Automation::Describe(Automation::Request($a)),
	'decide' => static function (array $a): array {
		Automation::Decide((int) ($a['id'] ?? 0), (bool) ($a['yes'] ?? false), (string) ($a['why'] ?? ''));

		return Automation::Runs();
	},
	'secret' => static fn (array $a) => Automation::TakeSecret((int) ($a['id'] ?? 0)),
	'find' => static function (array $a) use ($bAgent): array {
		$bAgent || throw new UserError(Ui::T('Recherche réservée au support.', 'Search is for support only.'));
		$sClass = ['person' => 'Person', 'ci' => 'FunctionalCI', 'ticket' => 'Ticket'][$a['what'] ?? ''] ?? throw new UserError('?');
		$oSearch = new DBObjectSearch($sClass);
		$oSearch->AddCondition('friendlyname', mb_substr(trim((string) ($a['text'] ?? '')), 0, 80), 'Contains');
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit(8);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'detail' => $sClass === 'Ticket' ? $o->Get('title') : ($sClass === 'Person' ? $o->Get('email') : MetaModel::GetName(get_class($o)))];
		}

		return $aOut;
	},
	'actions' => static function () use ($fnAdmin): array {
		$fnAdmin();

		return Automation::Store()->ForUi();
	},
	'save' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();
		Automation::Store()->Save(Automation::Check((array) ($a['action_def'] ?? [])));

		return Automation::Store()->ForUi();
	},
	'delete' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();
		Automation::Store()->Delete((string) ($a['id'] ?? ''));

		return Automation::Store()->ForUi();
	},
	'hostkey' => static function (array $a) use ($fnAdmin): string {
		$fnAdmin();
		preg_match('/^[A-Za-z0-9.\-:_]+$/', (string) ($a['host'] ?? '')) || throw new UserError(Ui::T('Indiquez la machine.', 'Give the machine.'));
		$r = Runner::CallSsh(['op' => 'key', 'host' => $a['host'], 'port' => (int) ($a['port'] ?? 22)]);
		$r['ok'] || throw new UserError($r['error']);

		return $r['hostkey'];
	},
]);
$aBoot = ['offer' => $fnOffer(), 'runs' => Automation::Runs(), 'admin' => $bAdmin, 'agent' => $bAgent, 'actions' => $bAdmin ? Automation::Store()->ForUi() : [], 'url' => Ui::PageUrl('itil-automation', 'index.php'), 'ticket' => $bAgent ? (int) ($_GET['ticket'] ?? 0) : 0];
if ($bAdmin) {
	$aBoot += ['teams' => Db::Options("SELECT Team WHERE status = 'active'"), 'directories' => array_map(static fn ($a) => $a['label'], DirectoryStore::All())];
}
if ($bPortal) {
	Ui::Standalone(Ui::T('Libre-service', 'Self-service'), 'itil-automation', 'assets/automation.js', $aBoot, [utils::GetAbsoluteUrlModulePage('itop-portal', 'index.php', ['portal_id' => 'itop-portal']) => Ui::T('Mes demandes', 'My requests')]);
	exit;
}
Ui::Page(Ui::T('Automatisation', 'Automation'), Ui::T('Des gestes courants, préparés une fois, approuvés par la bonne personne et exécutés par le serveur.', 'Common tasks, prepared once, approved by the right person and run by the server.'), '<div id="its-app"></div>', 'itil-automation', 'assets/automation.js', $aBoot);
