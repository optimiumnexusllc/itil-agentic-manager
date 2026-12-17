<?php

namespace ItilSuite\Inbox;

use DBObject;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\ListStore;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Boîtes aux lettres et transformation d'un message en ticket ou en réponse */
class Inbox
{
	public const MODULE = 'itil-inbox';
	private const PER_HOUR = 12;
	private const MAX_COPIES = 10;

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
			'class' => $fnIn('class', ['UserRequest', 'Incident']), 'unknown' => $fnIn('unknown', ['domains', 'create', 'refuse']), 'org_id' => (int) ($a['org_id'] ?? 0), 'team_id' => (int) ($a['team_id'] ?? 0), 'dmarc' => (bool) ($a['dmarc'] ?? true), 'forward' => (bool) ($a['forward'] ?? true), 'copies' => (bool) ($a['copies'] ?? true), 'notice' => (bool) ($a['notice'] ?? true), 'orgs' => []];
		$b['domains'] = array_values(array_unique(array_filter(array_map(static fn ($s) => strtolower(trim((string) $s, " @\t")), (array) ($a['domains'] ?? [])))));
		$b['label'] !== '' || $b['label'] = $b['username'];
		$b['folder'] = $b['folder'] ?: 'INBOX';
		preg_match('/^[A-Za-z0-9.\-:_]+$/', $b['host']) && filter_var($b['username'], FILTER_VALIDATE_EMAIL) !== false || $b['auth'] === 'password' && $b['host'] !== '' && $b['username'] !== '' || throw new UserError(Ui::T('Indiquez le serveur et l\'adresse de la boîte.', 'Give the server and the mailbox address.'));
		MetaModel::GetObject('Organization', $b['org_id'], false, true) !== null || throw new UserError(Ui::T('Choisissez l\'organisation des expéditeurs inconnus.', 'Choose the organization of unknown senders.'));
		foreach ((array) ($a['org_rules'] ?? []) as $sRule) {
			$aRule = array_map('trim', explode('=', (string) $sRule, 2));
			$sDomain = strtolower(ltrim($aRule[0], '@'));
			preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $sDomain) && ($aRule[1] ?? '') !== '' || throw new UserError(Ui::T("Règle illisible : « $sRule ». Attendu : client.fr = Nom de l'organisation", "Unreadable rule: \"$sRule\". Expected: client.com = Organization name"));
			$oOrg = Db::One('SELECT Organization WHERE name = :n OR code = :n', ['n' => $aRule[1]]) ?? throw new UserError(Ui::T("Organisation introuvable : « {$aRule[1]} ».", "Organization not found: \"{$aRule[1]}\"."));
			$b['orgs'][$sDomain] = (int) $oOrg->GetKey();
		}
		$b['unknown'] !== 'domains' || $b['domains'] !== [] || $b['orgs'] !== [] || throw new UserError(Ui::T('Indiquez au moins un domaine accepté, par exemple exemple.fr.', 'Give at least one accepted domain, for example example.com.'));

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
		$sTell = '';
		try {
			if (isset($m['error'])) {
				$sTell = ($m['from'] ?? '') === '' ? '' : Ui::T('Votre message dépasse la taille acceptée (40 Mo). Envoyez-le sans ses pièces jointes les plus lourdes.', 'Your message exceeds the accepted size (40 MB). Send it without its largest attachments.');
				throw new UserError($m['error']);
			}
			[$sOutcome, $sReason, $oTicket, $sTell] = [...self::Handle($aBox, $m), ''];
			if (!self::Verified($aBox, $m) && in_array($sOutcome, ['created', 'updated'], true)) {
				$sReason = trim(Ui::T('adresse non vérifiée par le serveur', 'address not verified by the server').($sReason !== '' ? ', '.$sReason : ''));
			}
		} catch (UserError $e) {
			$sReason = $e->getMessage();
		} catch (\Throwable $e) {
			\IssueLog::Error('Messagerie entrante : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
			$sReason = mb_substr($e->getMessage(), 0, 200);
			$sTell = Ui::T('Une erreur nous a empêchés d\'enregistrer votre message. Merci de le renvoyer ou de nous joindre autrement.', 'An error prevented us from recording your message. Please send it again or reach us another way.');
		}
		$oEntry->Set('outcome', $sOutcome);
		$oTicket === null || $oEntry->Set('ticket_id', $oTicket->GetKey());
		if ($sTell !== '' && self::Tell($aBox, $m, $sTell, $oTicket)) {
			$oEntry->Set('notified_at', date('Y-m-d H:i:s'));
			$sReason .= Ui::T(' ; expéditeur prévenu', '; sender informed');
		}
		$oEntry->Set('reason', mb_substr($sReason, 0, 250));
		$oEntry->DBWrite();
	}

	/** Le serveur garantit-il l'adresse ? Sans contrôle demandé, ou sans verdict posé par le serveur, on lui fait confiance comme avant. */
	private static function Verified(array $aBox, array $m): bool
	{
		return !$aBox['dmarc'] || in_array($m['dmarc'] ?? '', ['pass', ''], true);
	}

	/**
	 * Dit à l'expéditeur ce que sa demande est devenue. Seulement à une adresse dont l'origine est prouvée : sinon chaque
	 * message usurpé ferait écrire à sa victime. Une fois par jour et par personne.
	 */
	private static function Tell(array $aBox, array $m, string $sText, ?DBObject $oTicket): bool
	{
		$sFrom = (string) ($m['from'] ?? '');
		if (!($aBox['notice'] ?? true) || ($m['auto'] ?? true) || ($m['dmarc'] ?? '') !== 'pass' && $aBox['dmarc'] || ($m['dmarc'] ?? '') === 'fail' || filter_var($sFrom, FILTER_VALIDATE_EMAIL) === false || in_array($sFrom, self::OwnAddresses(), true)
			|| Ui::Count('SELECT InboxMessage WHERE sender = :s AND notified_at > :d', ['s' => $sFrom, 'd' => date('Y-m-d H:i:s', time() - 86400)]) > 0) {
			return false;
		}
		$sTitle = $oTicket === null ? Ui::T('Votre message n\'a pas été enregistré', 'Your message was not recorded') : Ui::T('À propos de votre message, ', 'About your message, ').$oTicket->Get('ref');
		$sHtml = '<p>'.Ui::E($sText).'</p><p>'.Ui::T('Votre message : ', 'Your message: ').'« '.Ui::E($m['subject'] ?? '').' »</p>';
		$sError = Mail::Send([$sFrom], $sTitle, Mail::Layout($sTitle, $sHtml), null, [], ['Auto-Submitted' => 'auto-replied', 'X-Auto-Response-Suppress' => 'All']);
		$sError === null || \IssueLog::Warning("Messagerie entrante, avis à $sFrom : $sError");

		return $sError === null;
	}

	/** @return array{0: string, 1: string, 2: ?DBObject, 3?: string} résultat, motif, ticket, mot à l'expéditeur */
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
		$oWriter = People::FindOrCreate($aBox, $sFrom, $m['from_name']);
		if ($oWriter === null) {
			return ['refused', People::Find($sFrom)[1] ? Ui::T('personne désactivée, ou adresse revendiquée par deux personnes', 'disabled person, or address claimed by two people') : Ui::T('expéditeur inconnu', 'unknown sender'), null,
				Ui::T('Votre adresse n\'est pas connue de notre support : aucune demande n\'a été ouverte. Écrivez depuis votre adresse professionnelle habituelle, ou contactez-nous autrement.', 'Your address is not known to our support: no request was opened. Write from your usual work address, or contact us another way.')];
		}
		\CMDBObject::SetTrackInfo($oWriter->GetRawName().' ('.Ui::T('e-mail', 'email').')');
		$oTicket = self::Find($m, $oWriter);
		// Le serveur juge les adresses et ne garantit pas celle-ci : elle peut parler pour elle-même, pas au nom du support
		if ($oTicket !== null && !self::Verified($aBox, $m) && (int) $oTicket->Get('caller_id') !== (int) $oWriter->GetKey()) {
			return ['refused', Ui::T('adresse non vérifiée : elle ne peut pas écrire dans le ticket d\'une autre personne', 'unverified address: it cannot write in someone else\'s ticket'), null];
		}
		$sRef = '';
		if ($oTicket !== null && $oTicket->Get('status') === 'closed') {
			$sRef = $oTicket->Get('ref');
			$oTicket = null;
		}
		if ($oTicket !== null) {
			$aLost = self::Reply($oTicket, $oWriter, $m);
			// Un simple contact en copie n'invite pas d'autres personnes
			self::Writes($oTicket, (int) $oWriter->GetKey()) && self::Copies($aBox, $oTicket, $oWriter, $m);

			return ['updated', ...self::Lost($aLost, $oTicket)];
		}

		return self::Open($aBox, $m, $oWriter, $sRef);
	}

	/** @return array{0: string, 1: string, 2: DBObject, 3: string} */
	private static function Open(array $aBox, array $m, DBObject $oWriter, string $sRef): array
	{
		$oCaller = $oWriter;
		$sReason = '';
		$sText = $m['text'];
		$sRich = $m['html'];
		$f = self::Forwarded($aBox, $m, $oWriter);
		if ($f !== null) {
			$oAuthor = People::FindOrCreate($aBox, $f['from'], $f['name']);
			if ($oAuthor === null) {
				$sReason = Ui::T("auteur d'origine inconnu : {$f['from']}", "unknown original author: {$f['from']}");
			} else {
				[$oCaller, $sText, $sRich] = [$oAuthor, $f['text'], $f['html']];
				$sReason = Ui::T('transmis par ', 'forwarded by ').$oWriter->GetRawName();
			}
		}
		$oContent = new Content($sRich, $sText, $m['files'], $aBox['class']);
		$sTitle = trim((string) preg_replace('/^((re|fwd?|tr|rép|wg|aw|rv|enc|i)\s*:\s*)+/iu', '', $m['subject']));
		$oTicket = MetaModel::NewObject($aBox['class'], ['org_id' => $oCaller->Get('org_id'), 'caller_id' => $oCaller->GetKey(), 'title' => mb_substr($sTitle !== '' ? $sTitle : (strtok($sText, "\n") ?: Ui::T('(sans objet)', '(no subject)')), 0, 200), 'impact' => '3', 'urgency' => '4', 'origin' => 'mail',
			'description' => ($oContent->sHtml ?: '<p>'.Ui::T('(message sans texte)', '(message without text)').'</p>').($sRef !== '' ? '<p>'.Ui::T('Fait suite au ticket clos ', 'Follows closed ticket ').Ui::E($sRef).'</p>' : '')]);
		$aBox['class'] === 'UserRequest' && $oTicket->Set('request_type', 'service_request');
		$aBox['team_id'] > 0 && $oTicket->Set('team_id', $aBox['team_id']);
		if ($oCaller !== $oWriter) {
			// Le mot de l'agent s'adresse à ses collègues, pas au demandeur
			self::Log($oTicket, 'private_log', $oWriter, '<p>'.Ui::E(Ui::T('Message transmis par ', 'Message forwarded by ').$oWriter->GetRawName()).'</p>'.($m['note'] !== '' ? '<p>'.nl2br(Ui::E($m['note'])).'</p>' : ''));
		}
		try {
			$oTicket->DBInsert();
		} catch (\Throwable $e) {
			$oContent->Discard();
			throw $e;
		}
		$aLost = [...$m['lost'], ...$oContent->AttachTo($oTicket, (int) $oCaller->GetKey())];
		self::Copies($aBox, $oTicket, $oWriter, $m);
		[$sLost, , $sTell] = self::Lost($aLost, $oTicket);

		return ['created', implode(', ', array_filter([$sReason, $sLost])), $oTicket, $sTell];
	}

	/** Message d'un utilisateur transféré au support par un technicien : seul un compte de la console, à l'adresse garantie, est cru */
	private static function Forwarded(array $aBox, array $m, DBObject $oWriter): ?array
	{
		$f = $m['forwarded'];
		if ($f === null || !($aBox['forward'] ?? true) || !(($f['attached'] ?? false) || preg_match('/^\s*(fwd?|tr|wg|rv|enc|i)\s*:/i', $m['subject'])) || !self::Verified($aBox, $m)) {
			return null;
		}

		return filter_var($f['from'], FILTER_VALIDATE_EMAIL) !== false && $f['from'] !== $m['from'] && !in_array($f['from'], self::OwnAddresses(), true) && People::IsAgent($oWriter) ? $f : null;
	}

	/** Les personnes en copie deviennent des contacts du ticket : elles le suivent et peuvent y répondre */
	private static function Copies(array $aBox, DBObject $oTicket, DBObject $oWriter, array $m): void
	{
		if (!($aBox['copies'] ?? true) || !self::Verified($aBox, $m)) {
			return;
		}
		$aSkip = [(int) $oWriter->GetKey() => true, (int) $oTicket->Get('caller_id') => true, (int) $oTicket->Get('agent_id') => true];
		$i = 0;
		foreach ($m['to'] as [$sName, $sEmail]) {
			if ($i >= self::MAX_COPIES || filter_var($sEmail, FILTER_VALIDATE_EMAIL) === false || in_array($sEmail, self::OwnAddresses(), true) || Db::One('SELECT Team WHERE email = :e', ['e' => $sEmail]) !== null) {
				continue;
			}
			$o = People::FindOrCreate($aBox, $sEmail, $sName, true);
			if ($o === null || isset($aSkip[(int) $o->GetKey()])) {
				continue;
			}
			$aSkip[(int) $o->GetKey()] = true;
			$i++;
			if (Db::One('SELECT lnkContactToTicket WHERE ticket_id = :t AND contact_id = :p', ['t' => $oTicket->GetKey(), 'p' => $o->GetKey()]) === null) {
				MetaModel::NewObject('lnkContactToTicket', ['ticket_id' => $oTicket->GetKey(), 'contact_id' => $o->GetKey(), 'role_code' => 'manual'])->DBInsert();
			}
		}
	}

	/** @return array{0: string, 1: DBObject, 2: string} */
	private static function Lost(array $aLost, DBObject $oTicket): array
	{
		$sList = implode(', ', $aLost);

		return $aLost === [] ? ['', $oTicket, ''] : [Ui::T('fichiers écartés : ', 'files discarded: ').$sList, $oTicket,
			Ui::T("Votre message est enregistré sous la référence {$oTicket->Get('ref')}, mais ces fichiers n'ont pas pu être joints, à cause de leur type, de leur taille ou de leur nombre : $sList.", "Your message is registered as {$oTicket->Get('ref')}, but these files could not be attached, because of their type, size or number: $sList.")];
	}

	/** Adresses d'où l'application écrit, et boîtes relevées */
	private static function OwnAddresses(): array
	{
		return array_filter(array_map('strtolower', [(string) MetaModel::GetConfig()->Get('email_default_sender_address'), ...array_column(self::Store()->All(), 'username')]));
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
		return self::Writes($oTicket, $iPerson) || Db::One('SELECT lnkContactToTicket WHERE ticket_id = :t AND contact_id = :p', ['t' => $oTicket->GetKey(), 'p' => $iPerson]) !== null;
	}

	/** Demandeur, agent ou membre de l'équipe */
	private static function Writes(DBObject $oTicket, int $iPerson): bool
	{
		return (int) $oTicket->Get('caller_id') === $iPerson || self::Handles($oTicket, $iPerson);
	}

	private static function Handles(DBObject $oTicket, int $iPerson): bool
	{
		return (int) $oTicket->Get('agent_id') === $iPerson
			|| ((int) $oTicket->Get('team_id') > 0 && Db::One('SELECT lnkPersonToTeam WHERE team_id = :t AND person_id = :p', ['t' => $oTicket->Get('team_id'), 'p' => $iPerson]) !== null);
	}

	private static function Log(DBObject $oTicket, string $sAtt, DBObject $oPerson, string $sHtml): void
	{
		$oLog = $oTicket->Get($sAtt);
		// Signé du compte de la personne quand elle en a un : le journal distingue ainsi un agent d'un demandeur
		$oLog->AddLogEntry($sHtml, $oPerson->GetRawName(), People::User($oPerson)?->GetKey());
		$oTicket->Set($sAtt, $oLog);
	}

	/** @return string[] fichiers écartés */
	private static function Reply(DBObject $oTicket, DBObject $oPerson, array $m): array
	{
		$bOwn = $m['reply'] !== '' || $m['reply_html'] !== '';
		$oContent = new Content($bOwn ? $m['reply_html'] : $m['html'], $bOwn ? $m['reply'] : $m['text'], $m['files'], get_class($oTicket), $bOwn);
		$iPerson = (int) $oPerson->GetKey();
		$bCaller = (int) $oTicket->Get('caller_id') === $iPerson;
		$oContent->sHtml === '' || self::Log($oTicket, 'public_log', $oPerson, $oContent->sHtml);
		// Le demandeur répond à un ticket résolu : pour lui, ce n'est pas fini
		if ($oTicket->Get('status') === 'resolved' && $bCaller) {
			$oTicket->DBWrite();
			$oTicket->ApplyStimulus('ev_reopen');
		}
		$oTicket->DBWrite();
		$aLost = [...$m['lost'], ...$oContent->AttachTo($oTicket, $iPerson)];
		if ($oContent->sHtml !== '' && ($bCaller || !self::Handles($oTicket, $iPerson))) {
			self::Announce($oTicket);
		}

		return $aLost;
	}

	/** Mêmes alertes que pour une réponse écrite dans le portail : l'agent est prévenu, quel que soit le canal choisi */
	private static function Announce(DBObject $oTicket): void
	{
		$oTicket = MetaModel::GetObject(get_class($oTicket), $oTicket->GetKey(), true, true);
		$sClasses = implode("', '", MetaModel::EnumParentClasses(get_class($oTicket), ENUM_PARENT_CLASSES_ALL));
		foreach (Db::Set("SELECT TriggerOnPortalUpdate WHERE target_class IN ('$sClasses')")->ToArray() as $oTrigger) {
			try {
				$oTrigger->DoActivate($oTicket->ToArgs('this'));
			} catch (\Throwable $e) {
				\IssueLog::Error('Messagerie entrante, alerte : '.$e->getMessage());
			}
		}
	}

	/** Réglages voisins sans lesquels une boîte marche à moitié. @return string[] */
	public static function Advice(): array
	{
		$aBoxes = array_filter(self::Store()->All(), static fn ($a) => $a['enabled']);
		if ($aBoxes === []) {
			return [];
		}
		$a = [];
		$sSender = strtolower((string) MetaModel::GetConfig()->Get('email_default_sender_address'));
		if ($sSender === '' || !in_array($sSender, array_map('strtolower', array_column($aBoxes, 'username')), true)) {
			$a[] = Ui::T('Les notifications partent de '.($sSender ?: 'nulle part').', qui n\'est pas une boîte relevée : les réponses des utilisateurs n\'arriveront pas ici. Réglez l\'expéditeur dans Notifications et alertes > Messagerie.', 'Notifications are sent from '.($sSender ?: 'nowhere').', which is not a collected mailbox: user replies will not arrive here. Set the sender in Notifications and alerts > Mail server.');
		}
		foreach (array_unique(array_column($aBoxes, 'class')) as $sClass) {
			$aMissing = [];
			foreach (['TriggerOnObjectCreate' => Ui::T('accusé de réception au demandeur', 'acknowledgement to the caller'), 'TriggerOnPortalUpdate' => Ui::T('réponse du demandeur signalée à l\'agent', 'caller\'s reply reported to the agent'), 'TriggerOnAgentReply' => Ui::T('réponse de l\'agent envoyée au demandeur', 'agent\'s reply sent to the caller')] as $sTrigger => $sWhat) {
				if (!MetaModel::IsValidClass($sTrigger)) {
					continue;
				}
				$sClasses = implode("', '", MetaModel::EnumParentClasses($sClass, ENUM_PARENT_CLASSES_ALL));
				Ui::Count("SELECT ActionEmail AS a JOIN lnkTriggerAction AS l ON l.action_id = a.id JOIN $sTrigger AS t ON l.trigger_id = t.id WHERE t.target_class IN ('$sClasses') AND a.status = 'enabled'") > 0 || $aMissing[] = $sWhat;
			}
			$aMissing === [] || $a[] = MetaModel::GetName($sClass).Ui::T(', alertes par e-mail inactives : ', ', inactive email alerts: ').implode(', ', $aMissing).Ui::T('. « L\'essentiel en un clic », dans Notifications et alertes, les met en service.', '. "The essentials in one click", in Notifications and alerts, enables them.');
		}

		return $a;
	}
}
