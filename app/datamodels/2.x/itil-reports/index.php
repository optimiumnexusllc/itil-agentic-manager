<?php

use ItilSuite\Db;
use ItilSuite\Reports\Forecast;
use ItilSuite\Reports\Report;
use ItilSuite\Reports\ReportProcess;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLogin();
if (UserRights::IsPortalUser() || UserRights::IsActionAllowed('UserRequest', UR_ACTION_BULK_READ) === UR_ALLOWED_NO) {
	http_response_code(403);
	die(Ui::T('Page réservée au support.', 'Page for support only.'));
}
$bAdmin = UserRights::IsAdministrator();
$fnAdmin = static function () use ($bAdmin): void {
	$bAdmin || throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
};
if (isset($_GET['pdf'])) {
	try {
		$sPdf = Report::Pdf(Report::Build((string) $_GET['pdf'], (int) ($_GET['org'] ?? 0)));
	} catch (UserError $e) {
		http_response_code(400);
		die(Ui::E($e->getMessage()));
	}
	header('Content-Type: application/pdf');
	header('Content-Disposition: attachment; filename="'.ReportProcess::FileName((string) $_GET['pdf']).'"');
	header('Cache-Control: no-store');
	die($sPdf);
}
$fnSchedules = static fn (): array => ['schedules' => Report::Store()->ForUi(), 'sent' => Db::Rows('SELECT ReportDelivery', ['report_label', 'period', 'sent_at', 'recipients', 'error'], ['sent_at' => false], 40)];
Ui::HandleActions([
	'month' => static fn (array $a) => Report::Build((string) ($a['month'] ?? ''), (int) ($a['org'] ?? 0)),
	'forecast' => static fn () => ['deadlines' => Forecast::Deadlines(), 'volume' => Forecast::Volume()],
	'save_costs' => static function (array $a) use ($fnAdmin): array {
		$fnAdmin();
		Report::SaveCosts((array) ($a['costs'] ?? []));

		return Report::Costs();
	},
	'save' => static function (array $a) use ($fnAdmin, $fnSchedules): array {
		$fnAdmin();
		Report::Store()->Save(Report::Check((array) ($a['schedule'] ?? [])));

		return $fnSchedules();
	},
	'delete' => static function (array $a) use ($fnAdmin, $fnSchedules): array {
		$fnAdmin();
		Report::Store()->Delete((string) ($a['id'] ?? ''));

		return $fnSchedules();
	},
	'send_now' => static function (array $a) use ($fnAdmin, $fnSchedules): array {
		$fnAdmin();
		$aSchedule = Report::Store()->Get((string) ($a['id'] ?? ''));
		$sMonth = date('Y-m', strtotime('first day of last month'));
		$sError = ReportProcess::Send($aSchedule, $sMonth, Db::One('SELECT ReportDelivery WHERE report_id = :r AND period = :p', ['r' => $aSchedule['id'], 'p' => $sMonth]));
		$sError === null || throw new UserError($sError);

		return $fnSchedules();
	},
]);
$aMonths = [];
for ($i = 0; $i < 13; $i++) {
	$s = date('Y-m', strtotime("first day of -$i month"));
	$aMonths[$s] = Report::MonthName($s);
}
$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"), ['friendlyname' => true]);
$oSet->SetLimit(500);
$aOrgs = [];
while ($o = $oSet->Fetch()) {
	$aOrgs[$o->GetKey()] = $o->GetRawName();
}
Ui::Page(Ui::T('Rapports et prévisions', 'Reports and forecasts'), Ui::T('Ce qui s\'est passé, ce que cela coûte, ce qui va déborder.', 'What happened, what it costs, what will overrun.'), '<div id="its-app"></div>', 'itil-reports', 'assets/reports.js', ['report' => Report::Build(date('Y-m'), 0), 'months' => $aMonths, 'orgs' => (object) $aOrgs, 'admin' => $bAdmin, 'costs' => Report::Costs(), 'url' => Ui::PageUrl('itil-reports', 'index.php')] + ($bAdmin ? $fnSchedules() : []));
