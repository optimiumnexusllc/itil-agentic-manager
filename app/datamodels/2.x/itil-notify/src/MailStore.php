<?php

namespace ItilSuite\Notify;

use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Config;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Réglages de messagerie, tenus dans la configuration native : toutes les fonctions qui envoient des e-mails en profitent */
class MailStore
{
	public const SECURITY = ['ssl', 'tls', 'none'];

	private static function Raw(): array
	{
		$oConfig = MetaModel::GetConfig();

		return [
			'host' => $oConfig->Get('email_transport') === 'SMTP' ? (string) $oConfig->Get('email_transport_smtp.host') : '',
			'port' => (int) $oConfig->Get('email_transport_smtp.port'),
			'security' => match (strtolower((string) $oConfig->Get('email_transport_smtp.encryption'))) {
				'ssl' => 'ssl', 'tls' => 'tls', default => 'none',
			},
			'verify' => (bool) $oConfig->Get('email_transport_smtp.verify_peer'),
			'username' => (string) $oConfig->Get('email_transport_smtp.username'),
			'password' => (string) $oConfig->Get('email_transport_smtp.password'),
			'from' => (string) $oConfig->Get('email_default_sender_address'),
			'from_label' => (string) $oConfig->Get('email_default_sender_label'),
			'background' => (bool) $oConfig->Get('email_asynchronous'),
		];
	}

	/** Pour l'interface : le mot de passe n'est jamais renvoyé */
	public static function ForUi(): array
	{
		$a = self::Raw();

		return ['password' => '', 'has_password' => $a['password'] !== ''] + $a + ['ready' => $a['host'] !== '' && $a['from'] !== ''];
	}

	public static function Validate(array $aIn): array
	{
		$aOld = self::Raw();
		$fnFail = static fn (string $sFr, string $sEn) => throw new UserError(Ui::T($sFr, $sEn));
		$a = [];
		foreach (['host', 'username', 'from', 'from_label'] as $sKey) {
			$a[$sKey] = trim((string) ($aIn[$sKey] ?? ''));
			!preg_match('/[\x00-\x1f]/', $a[$sKey]) || $fnFail('Caractère interdit.', 'Forbidden character.');
		}
		preg_match('/^([A-Za-z0-9][A-Za-z0-9.-]{0,252}|\[[0-9a-fA-F:]+\])$/', $a['host']) || $fnFail('Serveur : indiquez un nom d\'hôte ou une adresse IP.', 'Server: give a host name or an IP address.');
		$a['port'] = (int) ($aIn['port'] ?? 0);
		($a['port'] > 0 && $a['port'] < 65536) || $fnFail('Port invalide.', 'Invalid port.');
		$a['security'] = (string) ($aIn['security'] ?? '');
		in_array($a['security'], self::SECURITY, true) || $fnFail('Sécurité invalide.', 'Invalid security.');
		filter_var($a['from'], FILTER_VALIDATE_EMAIL) !== false || $fnFail('Adresse d\'expédition invalide.', 'Invalid sender address.');
		$a['verify'] = (bool) ($aIn['verify'] ?? true);
		$a['background'] = (bool) ($aIn['background'] ?? false);
		$a['password'] = (string) ($aIn['password'] ?? '');
		if ($a['password'] === '' && $a['username'] !== '' && $aOld['password'] !== '') {
			// Un mot de passe enregistré n'est pas envoyé à un autre serveur
			$a['host'] === $aOld['host'] && $a['username'] === $aOld['username'] || $fnFail('Le serveur ou le compte a changé : saisissez de nouveau le mot de passe.', 'The server or account changed: enter the password again.');
			$a['password'] = $aOld['password'];
		}
		$a['username'] !== '' && $a['password'] === '' && $fnFail('Mot de passe absent.', 'Password missing.');
		if ($a['username'] === '') {
			$a['password'] = '';
		}

		return $a;
	}

	public static function Save(array $aIn): void
	{
		$a = self::Validate($aIn);
		$aNative = [
			'email_transport' => 'SMTP', 'email_transport_smtp.host' => $a['host'], 'email_transport_smtp.port' => $a['port'],
			'email_transport_smtp.encryption' => $a['security'] === 'none' ? '' : $a['security'], 'email_transport_smtp.verify_peer' => $a['verify'],
			'email_transport_smtp.username' => $a['username'], 'email_transport_smtp.password' => $a['password'],
			'email_default_sender_address' => $a['from'], 'email_default_sender_label' => $a['from_label'], 'email_asynchronous' => $a['background'],
		];
		Config::Update(static function (\Config $oConfig) use ($aNative): void {
			foreach ($aNative as $sKey => $value) {
				$oConfig->Set($sKey, $value, 'itil-notify');
				MetaModel::GetConfig()->Set($sKey, $value, 'itil-notify');
			}
		});
	}

	/** Derniers envois, tous canaux confondus, et file d'attente */
	public static function Journal(): array
	{
		$aOut = [];
		foreach (['EventNotificationEmail' => 'email', 'EventWebhook' => 'webhook'] as $sClass => $sChannel) {
			if (!MetaModel::IsValidClass($sClass)) {
				continue;
			}
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass"), ['date' => false]);
			$oSet->SetLimit(100);
			while ($o = $oSet->Fetch()) {
				$sMessage = trim((string) $o->Get('message'));
				$aOut[] = [
					'at' => $o->Get('date'), 'channel' => $sChannel, 'subject' => $sChannel === 'email' ? (string) $o->Get('subject') : (string) $o->Get('trigger_id_friendlyname'),
					'to' => $sChannel === 'email' ? trim(implode(', ', array_filter([$o->Get('to'), $o->Get('cc'), $o->Get('bcc')]))) : (string) parse_url((string) $o->Get('webhook_url'), PHP_URL_HOST),
					'message' => mb_substr($sMessage, 0, 300), 'failed' => preg_match('/fail|error|erreur|échec|wrong|unable|no recipient|aucun destinataire/i', $sMessage) === 1, 'url' => Ui::ObjectUrl($sClass, $o->GetKey()),
				];
			}
		}
		usort($aOut, static fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
		$aQueue = ['planned' => Ui::Count("SELECT AsyncSendEmail WHERE status IN ('planned', 'running')"), 'error' => Ui::Count("SELECT AsyncSendEmail WHERE status = 'error'")];

		return ['items' => array_slice($aOut, 0, 120), 'queue' => $aQueue];
	}

	/** Remet en file les envois abandonnés */
	public static function Retry(): int
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT AsyncSendEmail WHERE status = 'error'"));
		$i = 0;
		while ($o = $oSet->Fetch()) {
			$o->Set('status', 'planned');
			$o->Set('remaining_retries', 3);
			$o->Set('started', null);
			$o->DBUpdate();
			$i++;
		}

		return $i;
	}
}
