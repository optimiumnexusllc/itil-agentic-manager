<?php

namespace ItilSuite\Inbox;

use DBObject;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\ListStore;
use ItilSuite\Request\Submission;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use utils;

/** Boîtes aux lettres et transformation d'un message en ticket ou en réponse */
class Inbox
{
	public const MODULE = 'itil-inbox';
	private const PER_HOUR = 12;

	public static function Store(): ListStore
	{
		return new ListStore(self::MODULE, 'mailboxes', ['password', 'client_secret', 'service_key'], ['host', 'port', 'security', 'verify', 'username', 'auth', 'tenant']);
	}

	public static function Check(array $a): array
	{
		$b = ['id' => (string) ($a['id'] ?? '')];
		foreach (['label' => 100, 'host' => 250, 'username' => 250, 'password' => 500, 'tenant' => 100, 'client_id' => 200, 'client_secret' => 500, 'service_key' => 8000, 'folder' => 200, 'done_folder' => 200] as $sKey => $iMax) {
			$b[$sKey] = mb_substr(trim((string) ($a[$sKey] ?? '')), 0, $iMax);
		}
		$fnIn = static fn (string $sKey, array $aAllowed) => in_array($a[$sKey] ?? '', $aAllowed, true) ? $a[$sKey] : $aAllowed[0];
		$b += ['enabled' => (bool) ($a['enabled'] ?? false), 'verify' => (bool) ($a['verify'] ?? true), 'port' => max(1, min(65535, (int) ($a['port'] ?? 993))), 'security' => $fnIn('security', ['ssl', 'tls']), 'auth' => $fnIn('auth', ['password', 'oauth_ms', 'oauth_google']),
			'class' => $fnIn('class', ['UserRequest', 'Incident']), 'unknown' => $fnIn('unknown', ['domains', 'create', 'refuse']), 'org_id' => (int) ($a['org_id'] ?? 0), 'team_id' => (int) ($a['team_id'] ?? 0), 'dmarc' => (bool) ($a['dmarc'] ?? true)];
		$b['domains'] = array_values(array_unique(array_filter(array_map(static fn ($s) => strtolower(trim((string) $s, " @\t")), (array) ($a['domains'] ?? [])))));
		$b['label'] !== '' || $b['label'] = $b['username'];
		$b['folder'] = $b['folder'] ?: 'INBOX';
		preg_match('/^[A-Za-z0-9.\-:_]+$/', $b['host']) && filter_var($b['username'], FILTER_VALIDATE_EMAIL) !== false || $b['auth'] === 'password' && $b['host'] !== '' && $b['username'] !== '' || throw new UserError(Ui::T('Indiquez le serveur et l\'adresse de la boîte.', 'Give the server and the mailbox address.'));
		MetaModel::GetObject('Organization', $b['org_id'], false, true) !== null || throw new UserError(Ui::T('Choisissez l\'organisation des expéditeurs inconnus.', 'Choose the organization of unknown senders.'));
		$b['unknown'] !== 'domains' || $b['domains'] !== [] || throw new UserError(Ui::T('Indiquez au moins un domaine accepté, par exemple exemple.fr.', 'Give at least one accepted domain, for example example.com.'));

		return $b;
	}

	/** Lance le lecteur IMAP, secrets sur l'entrée standard */
	public static function Call(string $sOp, array $aBox, array $aMore = []): array
	{
		$r = proc_open(['timeout', '240', 'python3', '-I', __DIR__.'/../bin/mailbox.py'], [['pipe', 'r'], ['file', $sOut = tempnam(sys_get_temp_dir(), 'box'), 'w'], ['file', '/dev/null', 'w']], $aPipes);
		try {
			is_resource($r) || throw new UserError('python3 indisponible');
			fwrite($aPipes[0], json_encode(['op' => $sOp, 'box' => $aBox] + $aMore));
			fclose($aPipes[0]);
			proc_close($r);
			$a = json_decode((string) file_get_contents($sOut), true);
		} finally {
			@unlink($sOut);
		}
		is_array($a) || throw new UserError(Ui::T('Le lecteur de messagerie n\'a pas répondu.', 'The mail reader did not answer.'));
		$a['ok'] || throw new UserError((string) $a['error']);

		return $a;
	}

	/** @return int nombre de messages traités */
	public static function Collect(array $aBox): int
	{
		$oMutex = new \iTopMutex('itil-inbox-'.$aBox['id']);
		if (!$oMutex->TryLock()) {
			return 0; // un autre passage relève déjà cette boîte
		}
		try {
			$aMessages = self::Call('fetch', $aBox, ['limit' => 10])['messages'];
			foreach ($aMessages as $m) {
				try {
					self::One($aBox, $m);
				} finally {
					// Même après un échec : un message piégé ne doit ni bloquer la boîte, ni revenir à chaque passage
					self::Call('done', $aBox, ['uids' => [$m['uid']]]);
				}
			}
		} finally {
			$oMutex->Unlock();
		}

		return count($aMessages);
	}

	/** Le message est inscrit au journal avant d'être traité : il ne peut produire qu'un seul ticket */
	private static function One(array $aBox, array $m): void
	{
		$sId = $m['message_id'] ?? '';
		$sId = $sId !== '' ? $sId : '<uid-'.$m['uid'].'-'.hash('crc32b', json_encode([$m['from'] ?? '', $m['subject'] ?? '', $m['date'] ?? 0])).'>';
		if (Db::One('SELECT InboxMessage WHERE message_id = :m AND mailbox = :b', ['m' => $sId, 'b' => $aBox['label']]) !== null) {
			return; // le marquage « lu » avait échoué la fois précédente
		}
		$oEntry = MetaModel::NewObject('InboxMessage', ['mailbox' => $aBox['label'], 'message_id' => $sId, 'sender' => mb_substr((string) ($m['from'] ?? ''), 0, 250), 'subject' => ($m['subject'] ?? '') ?: '-', 'received_at' => date('Y-m-d H:i:s', max(0, min(time() + 86400, (int) ($m['date'] ?? time())))), 'processed_at' => date('Y-m-d H:i:s'), 'outcome' => 'failed', 'reason' => Ui::T('traitement interrompu', 'processing interrupted')]);
		$oEntry->DBInsert();
		$sOutcome = 'failed';
		$oTicket = null;
		try {
			isset($m['error']) && throw new UserError($m['error']);
			[$sOutcome, $sReason, $oTicket] = self::Handle($aBox, $m);
			if ($aBox['dmarc'] && $m['dmarc'] !== 'pass' && in_array($sOutcome, ['created', 'updated'], true)) {
				$sReason = trim(Ui::T('adresse non vérifiée par le serveur', 'address not verified by the server').($sReason !== '' ? ', '.$sReason : ''));
			}
		} catch (UserError $e) {
			$sReason = $e->getMessage();
		} catch (\Throwable $e) {
			\IssueLog::Error('Messagerie entrante : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
			$sReason = mb_substr($e->getMessage(), 0, 200);
		}
		$oEntry->Set('outcome', $sOutcome);
		$oEntry->Set('reason', mb_substr($sReason, 0, 250));
		$oTicket === null || $oEntry->Set('ticket_id', $oTicket->GetKey());
		$oEntry->DBWrite();
	}

	/** @return array{0: string, 1: string, 2: ?DBObject} */
	private static function Handle(array $aBox, array $m): array
	{
		$sFrom = $m['from'];
		if (filter_var($sFrom, FILTER_VALIDATE_EMAIL) === false) {
			return ['refused', Ui::T('expéditeur illisible', 'unreadable sender'), null];
		}
		// Réponses d'absence, listes, accusés : y répondre ferait tourner deux robots en rond
		if ($m['auto'] || in_array($sFrom, self::OwnAddresses(), true)) {
			return ['ignored', Ui::T('message automatique', 'automatic message'), null];
		}
		if ($aBox['dmarc'] && $m['dmarc'] === 'fail') {
			return ['refused', Ui::T('adresse d\'expéditeur usurpée selon le serveur de messagerie (DMARC)', 'sender address forged according to the mail server (DMARC)'), null];
		}
		if (Ui::Count("SELECT InboxMessage WHERE sender = :s AND processed_at > :d AND outcome IN ('created', 'updated')", ['s' => $sFrom, 'd' => date('Y-m-d H:i:s', time() - 3600)]) >= self::PER_HOUR) {
			return ['refused', Ui::T('trop de messages de cet expéditeur en une heure', 'too many messages from this sender in one hour'), null];
		}
		$oPerson = self::Person($aBox, $m);
		if ($oPerson === null) {
			return ['refused', Ui::T('expéditeur inconnu', 'unknown sender'), null];
		}
		\CMDBObject::SetTrackInfo($oPerson->GetRawName().' ('.Ui::T('e-mail', 'email').')');
		$oTicket = self::Find($m, $oPerson);
		// Le serveur juge les adresses et ne garantit pas celle-ci : elle peut parler pour elle-même, pas au nom du support
		if ($oTicket !== null && $aBox['dmarc'] && !in_array($m['dmarc'], ['pass', ''], true) && (int) $oTicket->Get('caller_id') !== (int) $oPerson->GetKey()) {
			return ['refused', Ui::T('adresse non vérifiée : elle ne peut pas écrire dans le ticket d\'une autre personne', 'unverified address: it cannot write in someone else\'s ticket'), null];
		}
		$sRef = '';
		if ($oTicket !== null && $oTicket->Get('status') === 'closed') {
			$sRef = $oTicket->Get('ref');
			$oTicket = null;
		}
		if ($oTicket !== null) {
			self::Reply($oTicket, $oPerson, $m);

			return ['updated', self::Files($oTicket, $oPerson, $m), $oTicket];
		}
		$sText = $m['text'] !== '' ? $m['text'] : Ui::T('(message sans texte)', '(message without text)');
		$sTitle = trim(preg_replace('/^((re|fw|fwd|tr|rép)\s*:\s*)+/iu', '', $m['subject']));
		$oTicket = MetaModel::NewObject($aBox['class'], ['org_id' => $oPerson->Get('org_id'), 'caller_id' => $oPerson->GetKey(), 'title' => mb_substr($sTitle !== '' ? $sTitle : strtok($sText, "\n"), 0, 200), 'impact' => '3', 'urgency' => '4', 'origin' => 'mail',
			'description' => '<p>'.nl2br(Ui::E($sText)).'</p>'.($sRef !== '' ? '<p>'.Ui::T('Fait suite au ticket clos ', 'Follows closed ticket ').Ui::E($sRef).'</p>' : '')]);
		$aBox['class'] === 'UserRequest' && $oTicket->Set('request_type', 'service_request');
		$aBox['team_id'] > 0 && $oTicket->Set('team_id', $aBox['team_id']);
		$oTicket->DBInsert();

		return ['created', self::Files($oTicket, $oPerson, $m), $oTicket];
	}

	/** Adresses d'où l'application écrit, et boîtes relevées */
	private static function OwnAddresses(): array
	{
		return array_filter(array_map('strtolower', [(string) MetaModel::GetConfig()->Get('email_default_sender_address'), ...array_column(self::Store()->All(), 'username')]));
	}

	private static function Person(array $aBox, array $m): ?DBObject
	{
		$o = Db::One("SELECT Person WHERE email = :e AND status = 'active'", ['e' => $m['from']]);
		if ($o !== null || Db::One('SELECT Person WHERE email = :e', ['e' => $m['from']]) !== null) {
			return $o; // une personne désactivée n'est pas recréée
		}
		$sDomain = substr(strrchr($m['from'], '@'), 1);
		if ($aBox['unknown'] === 'refuse' || ($aBox['unknown'] === 'domains' && !in_array($sDomain, $aBox['domains'], true))) {
			return null;
		}
		$sName = trim((string) preg_replace('/["<>]/', '', $m['from_name']));
		if (str_contains($sName, ',')) {
			[$sLast, $sFirst] = array_map('trim', explode(',', $sName, 2));
		} elseif (str_contains($sName, ' ')) {
			[$sFirst, $sLast] = explode(' ', $sName, 2);
		} else {
			[$sFirst, $sLast] = ['-', $sName !== '' ? $sName : strstr($m['from'], '@', true)];
		}
		$o = MetaModel::NewObject('Person', ['first_name' => mb_substr($sFirst ?: '-', 0, 100), 'name' => mb_substr($sLast ?: '-', 0, 100), 'email' => $m['from'], 'org_id' => $aBox['org_id']]);
		$o->DBInsert();

		return $o;
	}

	/**
	 * Ticket auquel le message répond. Connaître une référence ne suffit pas :
	 * seuls le demandeur, l'agent, l'équipe et les contacts liés peuvent écrire dans un ticket.
	 */
	private static function Find(array $m, DBObject $oPerson): ?DBObject
	{
		$aFound = [];
		foreach (array_reverse($m['references']) as $sReference) {
			if (preg_match('/^<iTop_(UserRequest|Incident)_(\d+)(?:_[\d.]+)?@'.preg_quote((string) MetaModel::GetEnvironmentId(), '/').'\./', $sReference, $a)) {
				$aFound[] = MetaModel::GetObject($a[1], (int) $a[2], false, true);
			} elseif (($o = Db::One('SELECT InboxMessage WHERE message_id = :m AND ticket_id > 0', ['m' => $sReference])) !== null) {
				$aFound[] = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true);
			}
		}
		if (preg_match('/\b([RI]-\d{6,})\b/', $m['subject'], $a)) {
			$aFound[] = Db::One('SELECT Ticket WHERE ref = :r', ['r' => $a[1]]);
		}
		foreach (array_filter($aFound) as $oTicket) {
			if (in_array(get_class($oTicket), ['UserRequest', 'Incident'], true) && self::MayWrite($oTicket, (int) $oPerson->GetKey())) {
				return $oTicket;
			}
		}

		return null;
	}

	private static function MayWrite(DBObject $oTicket, int $iPerson): bool
	{
		return in_array($iPerson, [(int) $oTicket->Get('caller_id'), (int) $oTicket->Get('agent_id')], true)
			|| ((int) $oTicket->Get('team_id') > 0 && Db::One('SELECT lnkPersonToTeam WHERE team_id = :t AND person_id = :p', ['t' => $oTicket->Get('team_id'), 'p' => $iPerson]) !== null)
			|| Db::One('SELECT lnkContactToTicket WHERE ticket_id = :t AND contact_id = :p', ['t' => $oTicket->GetKey(), 'p' => $iPerson]) !== null;
	}

	private static function Reply(DBObject $oTicket, DBObject $oPerson, array $m): void
	{
		$sText = $m['reply'] !== '' ? $m['reply'] : $m['text'];
		if ($sText !== '') {
			$oLog = $oTicket->Get('public_log');
			$oLog->AddLogEntry('<p>'.nl2br(Ui::E($sText)).'</p>', $oPerson->GetRawName());
			$oTicket->Set('public_log', $oLog);
		}
		// Le demandeur répond à un ticket résolu : pour lui, ce n'est pas fini
		if ($oTicket->Get('status') === 'resolved' && (int) $oTicket->Get('caller_id') === (int) $oPerson->GetKey()) {
			$oTicket->DBWrite();
			$oTicket->ApplyStimulus('ev_reopen');
		}
		$oTicket->DBWrite();
	}

	/** @return string fichiers écartés, pour le journal */
	private static function Files(DBObject $oTicket, DBObject $oPerson, array $m): string
	{
		$aRefused = [];
		foreach ($m['files'] as $f) {
			$sName = mb_substr(preg_replace('/[\x00-\x1f\/\\\\]/u', '_', (string) $f['name']), 0, 200);
			$oDocument = Submission::Document($sName, (string) base64_decode($f['data']));
			$oDocument === null ? $aRefused[] = $sName : Submission::Attach($oTicket, $oDocument, (int) $oPerson->GetKey());
		}

		return $aRefused === [] ? '' : Ui::T('fichiers écartés : ', 'files discarded: ').implode(', ', $aRefused);
	}
}
