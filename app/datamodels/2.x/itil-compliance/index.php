<?php

use ItilSuite\Compliance\Compliance;
use ItilSuite\Compliance\Controls;
use ItilSuite\Db;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
if (!Compliance::MayUse()) {
	http_response_code(403);
	die(Ui::T('Page réservée aux administrateurs et à l\'équipe de sécurité.', 'Page for administrators and the security team.'));
}
$bAdmin = UserRights::IsAdministrator();
if (isset($_GET['pdf']) && in_array($_GET['pdf'], ['iso27001', 'nis2'], true)) {
	header('Content-Type: application/pdf');
	header('Content-Disposition: attachment; filename="'.$_GET['pdf'].'-'.date('Y-m-d').'.pdf"');
	header('Cache-Control: no-store');
	die(Compliance::Pdf($_GET['pdf']));
}
Ui::HandleActions([
	'controls' => static fn (array $a) => Compliance::Controls((string) ($a['framework'] ?? '')),
	'save_control' => static function (array $a): array {
		Compliance::SaveControl((array) ($a['control'] ?? []));

		return Compliance::Controls((string) $a['control']['framework']);
	},
	'add_evidence' => static function (array $a): array {
		Compliance::AddEvidence((array) ($a['evidence'] ?? []));

		return Compliance::Controls((string) $a['evidence']['framework']);
	},
	'delete_evidence' => static function (array $a): array {
		Compliance::DeleteEvidence((int) ($a['id'] ?? 0));

		return Compliance::Controls((string) ($a['framework'] ?? ''));
	},
	'snapshot' => static function (array $a): array {
		Compliance::Snapshot(UserRights::GetUserFriendlyName());

		return Compliance::Controls((string) ($a['framework'] ?? ''));
	},
	'save_risk' => static function (array $a): array {
		Compliance::SaveRisk((array) ($a['risk'] ?? []));

		return Compliance::Risks();
	},
	'declare' => static function (array $a): array {
		Compliance::Declare((array) ($a['incident'] ?? []));

		return Compliance::Significant();
	},
	'step' => static function (array $a): array {
		Compliance::Step((int) ($a['id'] ?? 0), (string) ($a['step'] ?? ''), $a['when'] ?? '');

		return Compliance::Significant();
	},
	'save_settings' => static function (array $a) use ($bAdmin): array {
		$bAdmin || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
		Compliance::SaveSettings((array) ($a['settings'] ?? []));

		return Compliance::Settings();
	},
]);
$s = Compliance::Settings();
$sFirst = $s['iso27001'] ? 'iso27001' : 'nis2';
Ui::Page(Ui::T('Conformité et risques', 'Compliance and risks'), Ui::T('Ce qui menace, ce qui protège, et de quoi le montrer à un auditeur.', 'What threatens, what protects, and how to show it to an auditor.'), '<div id="its-app"></div>', 'itil-compliance', 'assets/compliance.js', [
	'risks' => Compliance::Risks(), 'framework' => $sFirst, 'controls' => Compliance::Controls($sFirst), 'names' => ['iso27001' => Controls::Name('iso27001'), 'nis2' => Controls::Name('nis2')], 'significant' => Compliance::Significant(), 'settings' => $s, 'admin' => $bAdmin,
	'orgs' => (object) Db::Options("SELECT Organization WHERE status = 'active'"), 'people' => (object) Db::Options("SELECT Person WHERE status = 'active'"), 'teams' => (object) Db::Options("SELECT Team WHERE status = 'active'"), 'documents' => (object) Db::Options("SELECT Document WHERE status = 'published'"), 'url' => Ui::PageUrl('itil-compliance', 'index.php'),
]);
