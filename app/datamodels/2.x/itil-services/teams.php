<?php

/** Webhook sortant de Microsoft Teams : la signature du message fait foi */

use ItilSuite\Services\Teams;
use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
header('Content-Type: application/json; charset=utf-8');
$sBody = (string) file_get_contents('php://input', false, null, 0, 262144);
$aHeaders = function_exists('getallheaders') ? array_change_key_case(getallheaders()) : [];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Teams::Verify($sBody, (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $aHeaders['authorization'] ?? ''))) {
	http_response_code(401);
	die('{"type":"message","text":"Signature"}');
}
UserRights::Login('svc-scheduler');
try {
	$a = Teams::Reply((array) json_decode($sBody, true));
} catch (Throwable $e) {
	IssueLog::Error('Teams : '.$e->getMessage());
	$a = ['type' => 'message', 'text' => Ui::T('Je ne peux pas répondre pour le moment.', 'I cannot answer right now.')];
}
echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
