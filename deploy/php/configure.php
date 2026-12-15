<?php

/** Applique au fichier de configuration les réglages d'environnement (idempotent, à chaque démarrage). */

declare(strict_types=1);

require_once '/var/www/itil/approot.inc.php';
require_once APPROOT.'application/utils.inc.php';
require_once APPROOT.'core/config.class.inc.php';

$sFile = APPCONF.ITOP_DEFAULT_ENV.'/'.ITOP_CONFIG_FILE;
$oConfig = new Config($sFile);
$oDefaults = new Config();
$fnEnv = static fn (string $sName): ?string => ($v = getenv($sName)) === false || $v === '' ? null : $v;

$aSettings = [
	'app_root_url' => getenv('PUBLIC_URL').'/',
	'db_host' => getenv('DB_HOST'),
	'db_name' => getenv('DB_NAME'),
	'db_user' => getenv('DB_USER'),
	'db_pwd' => getenv('DB_PASSWORD'),
	'db_tls.enabled' => getenv('DB_TLS') === '1',
	'db_tls.ca' => $fnEnv('DB_TLS_CA'),
	'timezone' => $fnEnv('TZ'),
	'behind_reverse_proxy' => getenv('BEHIND_PROXY') === '1',
	'email_transport' => $fnEnv('SMTP_HOST') === null ? null : 'SMTP',
	'email_transport_smtp.host' => $fnEnv('SMTP_HOST'),
	'email_transport_smtp.port' => $fnEnv('SMTP_PORT') === null ? null : (int) $fnEnv('SMTP_PORT'),
	'email_transport_smtp.encryption' => $fnEnv('SMTP_ENCRYPTION'),
	'email_transport_smtp.username' => $fnEnv('SMTP_USER'),
	'email_transport_smtp.password' => $fnEnv('SMTP_PASSWORD'),
	'email_default_sender_address' => $fnEnv('MAIL_FROM'),
	'email_default_sender_label' => $fnEnv('MAIL_FROM_NAME'),
];
// La messagerie se règle aussi dans l'interface : .env ne l'emporte que lorsqu'il vient de changer
$aMail = array_filter(array_intersect_key($aSettings, array_flip(array_filter(array_keys($aSettings), static fn ($s) => str_starts_with($s, 'email_')))), static fn ($v) => $v !== null);
$sMail = $aMail === [] ? '' : hash('sha256', serialize($aMail));
if ($sMail !== '' && $sMail === $oConfig->GetModuleSetting('itil-notify', 'env', '')) {
	$aSettings = array_diff_key($aSettings, $aMail);
} elseif ($sMail !== '') {
	$oConfig->SetModuleSetting('itil-notify', 'env', $sMail);
}
foreach ($aSettings as $sKey => $value) {
	if ($value !== null) {
		// Sans origine déclarée, iTop n'écrit pas dans le fichier certaines clés (SMTP, TLS de la base)
		$oConfig->Set($sKey, $value, 'environment');
	}
}
// Une configuration importée d'un iTop existant porte encore ses valeurs par défaut d'origine
foreach (['online_help', 'app_icon_url', 'session_name', 'access_message'] as $sKey) {
	if (preg_match('#combodo\.com/itop|^iTop\b#', (string) $oConfig->Get($sKey))) {
		$oConfig->Set($sKey, $oDefaults->Get($sKey));
	}
}

$aModules = [
	'itop-backup' => [
		'enabled' => true,
		'week_days' => $fnEnv('BACKUP_DAYS'),
		'time' => $fnEnv('BACKUP_TIME'),
		'retention_count' => $fnEnv('BACKUP_RETENTION') === null ? null : (int) $fnEnv('BACKUP_RETENTION'),
	],
];
if ($fnEnv('AI_ENGINE') !== null) {
	$aModules['itomig-ai-base'] = [
		'ai_engine.name' => $fnEnv('AI_ENGINE'),
		'ai_engine.configuration' => array_filter([
			'url' => $fnEnv('AI_URL'), 'api_key' => $fnEnv('AI_API_KEY'), 'model' => $fnEnv('AI_MODEL'),
		], static fn ($v) => $v !== null),
	];
	// Les agents IA utilisent le même moteur, sauf réglage fait depuis leur page
	$aAgents = (array) ($oConfig->GetModuleSetting('itil-ai-agents', 'env', []));
	$aWanted = array_filter(['provider' => $fnEnv('AI_ENGINE') === 'OllamaAI' ? 'ollama' : 'openai', 'url' => $fnEnv('AI_URL'), 'api_key' => $fnEnv('AI_API_KEY'), 'model' => $fnEnv('AI_MODEL'), 'embed_model' => $fnEnv('AI_EMBED_MODEL')], static fn ($v) => $v !== null);
	if ($aAgents !== $aWanted && in_array($fnEnv('AI_ENGINE'), ['OllamaAI', 'OpenAI'], true)) {
		$aModules['itil-ai-agents'] = $aWanted + ['env' => $aWanted];
	}
	if ($fnEnv('AI_AGENTS') === '1' && $oConfig->GetModuleSetting('itil-ai-agents', 'since', '') === '') {
		$aModules['itil-ai-agents'] = ($aModules['itil-ai-agents'] ?? []) + ['enabled' => true, 'since' => date('Y-m-d H:i:s')];
	}
}
foreach ($aModules as $sModule => $aProperties) {
	foreach ($aProperties as $sProperty => $value) {
		if ($value !== null) {
			$oConfig->SetModuleSetting($sModule, $sProperty, $value);
		}
	}
}

chmod($sFile, 0640);
$oConfig->WriteToFile($sFile);
chmod($sFile, 0440);
