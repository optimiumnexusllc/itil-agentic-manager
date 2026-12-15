<?php

/** Point d'accès des collecteurs : pas de session, chaque appel porte le jeton du collecteur */

use ItilSuite\Discovery\Planner;
use ItilSuite\Discovery\Settings;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$fnReply = static function (int $iCode, array $a): never {
	http_response_code($iCode);
	echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	$fnReply(405, ['ok' => false, 'error' => 'POST attendu']);
}
$oCollector = Settings::CollectorByToken((string) ($_SERVER['HTTP_X_COLLECTOR_TOKEN'] ?? ''));
if ($oCollector === null) {
	usleep(500000);
	$fnReply(401, ['ok' => false, 'error' => 'jeton refusé']);
}
// Les écritures sont faites au nom du compte de service, sans ouvrir de session
UserRights::Login('svc-scheduler');
CMDBObject::SetTrackInfo('Découverte du réseau : '.$oCollector->Get('name'));
$a = json_decode(file_get_contents('php://input'), true);
$a = is_array($a) ? $a : [];
set_time_limit(300);
try {
	$data = match ((string) ($a['action'] ?? '')) {
		'poll' => Planner::Poll($oCollector, $a),
		'hosts' => Planner::Hosts($oCollector, Planner::Run($oCollector, (int) ($a['job'] ?? 0)), (array) ($a['hosts'] ?? [])),
		'done' => Planner::Done($oCollector, Planner::Run($oCollector, (int) ($a['job'] ?? 0)), (array) ($a['result'] ?? [])),
		'failed' => Planner::Fail(Planner::Run($oCollector, (int) ($a['job'] ?? 0)), (string) ($a['error'] ?? '')),
		default => throw new UserError('action inconnue'),
	};
	$fnReply(200, ['ok' => true, 'data' => $data]);
} catch (UserError $e) {
	$fnReply(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
	IssueLog::Error('Collecteur : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
	$fnReply(500, ['ok' => false, 'error' => 'erreur interne, voir le journal de l\'application']);
}
