<?php

namespace ItilSuite\Automation;

use DBObject;
use iBackgroundProcess;
use ItilSuite\Db;
use ItilSuite\Directory\DirectoryStore;
use ItilSuite\Directory\DirectorySynchronizer;
use ItilSuite\Directory\LdapClient;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Exécute les actions approuvées, une seule fois chacune */
class Runner implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 60;
	}

	public function Process($iUnixTimeLimit)
	{
		\CMDBObject::SetTrackInfo(Ui::T('Automatisation', 'Automation'));
		Automation::Expire();
		$i = 0;
		foreach (Db::Set("SELECT AutomationRun WHERE state = 'approved'", [], ['id' => true], 50)->GetColumnAsArray('id', false) as $iRun) {
			if (time() > $iUnixTimeLimit) {
				break;
			}
			$oMutex = new \iTopMutex('itil-run-'.$iRun);
			$oMutex->Lock();
			try {
				$o = MetaModel::GetObject('AutomationRun', $iRun, true, true);
				if ($o->Get('state') !== 'approved') {
					continue;
				}
				$o->Set('state', 'running');
				$o->Set('decided_at', date('Y-m-d H:i:s'));
				$o->DBWrite();
			} finally {
				$oMutex->Unlock();
			}
			self::Execute($o);
			$i++;
		}

		return "$i action(s)";
	}

	private static function Execute(DBObject $o): void
	{
		try {
			$a = Automation::Store()->All()[$o->Get('action_id')] ?? throw new UserError(Ui::T('Action supprimée depuis la demande.', 'Action deleted since the request.'));
			$a['enabled'] || throw new UserError(Ui::T('Action désactivée depuis la demande.', 'Action disabled since the request.'));
			$aValues = (array) json_decode((string) $o->Get('params'), true);
			$sOutput = match ($a['kind']) {
				'ssh' => self::Ssh($a, $aValues), 'webhook' => self::Webhook($a, $aValues, $o), default => self::Directory($a, $o),
			};
			$o->Set('state', 'done');
		} catch (\Throwable $e) {
			$e instanceof UserError || \IssueLog::Error('Automatisation : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
			$sOutput = $e instanceof UserError ? $e->getMessage() : Ui::T('Erreur interne, voir le journal.', 'Internal error, see the log.');
			$o->Set('state', 'failed');
		}
		$o->Set('output', mb_substr($sOutput, 0, 60000));
		$o->Set('ended_at', date('Y-m-d H:i:s'));
		$o->DBWrite();
		Automation::Log($o, Ui::EnumLabel($o, 'state').'. '.mb_substr($sOutput, 0, 2000));
	}

	public static function CallSsh(array $aOrder): array
	{
		$sOut = tempnam(sys_get_temp_dir(), 'ssh');
		$r = proc_open(['timeout', '300', 'python3', '-I', __DIR__.'/../bin/ssh.py'], [['pipe', 'r'], ['file', $sOut, 'w'], ['file', '/dev/null', 'w']], $aPipes);
		try {
			is_resource($r) || throw new UserError('python3 indisponible');
			fwrite($aPipes[0], json_encode($aOrder));
			fclose($aPipes[0]);
			proc_close($r);
			$a = json_decode((string) file_get_contents($sOut), true);
		} finally {
			@unlink($sOut);
		}

		return is_array($a) ? $a : ['ok' => false, 'error' => Ui::T('Délai dépassé.', 'Timed out.')];
	}

	private static function Ssh(array $a, array $aValues): string
	{
		$r = self::CallSsh(['op' => 'run', 'command' => Automation::Command($a, $aValues)] + array_intersect_key($a, array_flip(['host', 'port', 'username', 'password', 'key', 'hostkey'])));
		$r['ok'] || throw new UserError($r['error'].(($r['output'] ?? '') !== '' ? "\n".$r['output'] : ''));
		$r['code'] === 0 || throw new UserError(Ui::T("La commande a répondu {$r['code']}.", "The command returned {$r['code']}.")."\n".$r['output']);

		return trim($r['output']) ?: Ui::T('Commande exécutée, sans message.', 'Command executed, no message.');
	}

	/** Pour Rundeck, AWX, n8n, Power Automate… Le corps est signé quand un secret est donné */
	private static function Webhook(array $a, array $aValues, DBObject $o): string
	{
		$oPerson = (int) $o->Get('person_id') > 0 ? MetaModel::GetObject('Person', $o->Get('person_id'), false, true) : null;
		$sBody = json_encode(['run' => (int) $o->GetKey(), 'action' => $a['label'], 'parameters' => (object) $aValues, 'person' => $oPerson === null ? null : ['name' => $oPerson->GetRawName(), 'email' => $oPerson->Get('email')], 'requested_by' => $o->Get('requester'), 'approved_by' => $o->Get('approved_by')], JSON_UNESCAPED_UNICODE);
		$r = curl_init($a['url']);
		curl_setopt_array($r, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS_STR => 'https,http', CURLOPT_POSTFIELDS => $sBody, CURLOPT_HTTPHEADER => ['Content-Type: application/json', ...($a['secret'] !== '' ? ['X-Signature: sha256='.hash_hmac('sha256', $sBody, $a['secret'])] : [])]]);
		$s = curl_exec($r);
		$iCode = (int) curl_getinfo($r, CURLINFO_RESPONSE_CODE);
		$s !== false || throw new UserError(curl_error($r));
		$iCode >= 200 && $iCode < 300 || throw new UserError("HTTP $iCode\n".mb_substr((string) $s, 0, 2000));

		return "HTTP $iCode\n".mb_substr(trim((string) $s), 0, 5000);
	}

	private static function Directory(array $a, DBObject $o): string
	{
		$aServer = DirectoryStore::Get($a['directory']);
		$aServer['security'] === 'none' || LdapClient::TlsAvailable(LdapClient::Options($aServer)) || throw new UserError(Ui::T('Annuaire occupé, redemandez l\'action.', 'Directory busy, request the action again.'));
		$oPerson = MetaModel::GetObject('Person', $o->Get('person_id'), true, true);
		$oUser = Db::One('SELECT UserLDAP WHERE contactid = :p AND ldap_server = :s', ['p' => $oPerson->GetKey(), 's' => $a['directory']]);
		// L'identifiant du compte relié, sinon l'adresse e-mail : jamais un nom, qui peut en désigner deux
		[$sAtt, $sValue] = $oUser !== null ? [$aServer['login_attr'], $oUser->Get('login')] : [$aServer['map']['email'] ?? 'mail', (string) $oPerson->Get('email')];
		$sAtt !== '' && $sValue !== '' || throw new UserError(Ui::T('Cette personne n\'a ni compte d\'annuaire relié ni adresse e-mail.', 'This person has neither a linked directory account nor an email address.'));
		$oClient = new LdapClient($aServer);
		$oClient->Bind($a['username'], $a['password']);
		$aFound = $oClient->Search($aServer['base_dn'], "(&{$aServer['user_filter']}($sAtt=".ldap_escape($sValue, '', LDAP_ESCAPE_FILTER).'))', ['userAccountControl', 'adminCount', $sAtt, $aServer['login_attr']], 2);
		count($aFound) === 1 || throw new UserError(count($aFound) === 0 ? Ui::T("Aucun compte d'annuaire pour $sValue.", "No directory account for $sValue.") : Ui::T("Plusieurs comptes d'annuaire pour $sValue : rien n'a été modifié.", "Several directory accounts for $sValue: nothing was changed."));
		$e = $aFound[0];
		// Les comptes à privilèges ne se gèrent pas en libre-service, quel que soit l'approbateur
		($e['admincount'][0] ?? '0') !== '1' || throw new UserError(Ui::T('Compte d\'administration du domaine : à traiter à la main.', 'Domain administration account: handle it manually.'));
		!Db::IsAdmin((int) $oPerson->GetKey(), (string) ($e[strtolower($aServer['login_attr'])][0] ?? '')) || throw new UserError(Ui::T('Ce compte administre l\'application : à traiter à la main.', 'This account administers the application: handle it manually.'));
		$iControl = (int) ($e['useraccountcontrol'][0] ?? 512);
		switch ($a['kind']) {
			case 'directory_unlock':
				$oClient->Replace($e['dn'], ['lockoutTime' => ['0']]);

				return Ui::T("Compte $sValue déverrouillé.", "Account $sValue unlocked.");
			case 'directory_disable':
				$oClient->Replace($e['dn'], ['userAccountControl' => [(string) ($iControl | 2)]]);

				return Ui::T("Compte $sValue désactivé.", "Account $sValue disabled.");
			case 'directory_enable':
				$oClient->Replace($e['dn'], ['userAccountControl' => [(string) ($iControl & ~2)]]);

				return Ui::T("Compte $sValue réactivé.", "Account $sValue enabled.");
		}
		$sPassword = self::Password();
		$oClient->SetPassword($e['dn'], $sPassword);
		$o->Set('secret', $sPassword);

		return Ui::T("Mot de passe de $sValue réinitialisé. Le mot de passe provisoire est à lire une seule fois, dans les 24 heures.", "Password of $sValue reset. The temporary password can be read once, within 24 hours.");
	}

	/** Facile à dicter : ni 0 ni O, ni 1 ni l */
	private static function Password(): string
	{
		$fnPick = static fn (string $s, int $i) => implode('', array_map(static fn () => $s[random_int(0, strlen($s) - 1)], range(1, $i)));

		return $fnPick('ABCDEFGHJKMNPQRSTUVWXYZ', 2).$fnPick('abcdefghijkmnpqrstuvwxyz', 5).'-'.$fnPick('23456789', 4).'-'.$fnPick('abcdefghijkmnpqrstuvwxyz', 4);
	}
}
