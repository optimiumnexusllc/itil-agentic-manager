<?php

namespace ItilSuite\Automation;

use DBObject;
use ItilSuite\Db;
use ItilSuite\Directory\DirectoryStore;
use ItilSuite\ListStore;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use UserRights;

/** Actions préparées par un administrateur, demandées par un utilisateur, approuvées par un autre, exécutées par le serveur */
class Automation
{
	public const MODULE = 'itil-automation';
	private const DIRECTORY = ['directory_reset', 'directory_unlock', 'directory_disable', 'directory_enable'];
	private const KEEP_DAYS = 7;

	public static function Store(): ListStore
	{
		return new ListStore(self::MODULE, 'actions', ['password', 'key', 'secret'], ['host', 'port', 'username', 'url', 'directory', 'hostkey']);
	}

	public static function Check(array $a): array
	{
		$b = ['id' => (string) ($a['id'] ?? '')];
		foreach (['label' => 120, 'help' => 500, 'host' => 250, 'username' => 250, 'password' => 500, 'key' => 8000, 'hostkey' => 100, 'command' => 2000, 'url' => 1000, 'secret' => 500, 'directory' => 100] as $sKey => $iMax) {
			$b[$sKey] = mb_substr(trim((string) ($a[$sKey] ?? '')), 0, $iMax);
		}
		$fnIn = static fn (string $sKey, array $aAllowed) => in_array($a[$sKey] ?? '', $aAllowed, true) ? $a[$sKey] : $aAllowed[0];
		$b += ['enabled' => (bool) ($a['enabled'] ?? true), 'kind' => $fnIn('kind', [...self::DIRECTORY, 'ssh', 'webhook']), 'who' => $fnIn('who', ['admins', 'agents', 'everyone']), 'approval' => $fnIn('approval', ['team', 'manager', 'none']), 'team_id' => (int) ($a['team_id'] ?? 0), 'port' => max(1, min(65535, (int) ($a['port'] ?? 22)))];
		$b['label'] !== '' || throw new UserError(Ui::T('Nommez l\'action.', 'Name the action.'));
		$b['approval'] !== 'team' || MetaModel::GetObject('Team', $b['team_id'], false, true) !== null || throw new UserError(Ui::T('Choisissez l\'équipe qui approuve.', 'Choose the approving team.'));
		$bDirectory = in_array($b['kind'], self::DIRECTORY, true);
		if ($b['who'] === 'everyone') {
			$b['approval'] !== 'none' || throw new UserError(Ui::T('Une action ouverte à tous doit être approuvée.', 'An action open to everyone must be approved.'));
			!in_array($b['kind'], ['directory_disable', 'directory_enable'], true) || throw new UserError(Ui::T('Ouvrir ou fermer un compte reste réservé au support.', 'Enabling or disabling an account is for support only.'));
		}
		$b['kind'] !== 'directory_reset' || $b['approval'] !== 'none' || $b['who'] === 'admins' || throw new UserError(Ui::T('Réinitialiser un mot de passe donne accès au compte : cette action doit être approuvée.', 'Resetting a password gives access to the account: this action must be approved.'));
		$b['params'] = [];
		foreach ($bDirectory ? [] : array_slice((array) ($a['params'] ?? []), 0, 12) as $p) {
			$sKey = (string) ($p['key'] ?? '');
			preg_match('/^[a-z][a-z0-9_]{0,30}$/', $sKey) || throw new UserError(Ui::T("Nom de paramètre invalide : « $sKey » (minuscules, chiffres et _).", "Invalid parameter name: \"$sKey\" (lowercase, digits and _)."));
			$sType = in_array($p['type'] ?? '', ['text', 'choice', 'person', 'ci'], true) ? $p['type'] : 'text';
			$aChoices = array_values(array_filter(array_map(static fn ($s) => mb_substr(trim((string) $s), 0, 200), array_slice((array) ($p['choices'] ?? []), 0, 100)), static fn ($s) => $s !== ''));
			$sType !== 'choice' || $aChoices !== [] || throw new UserError(Ui::T("Donnez les choix de « $sKey ».", "Give the choices of \"$sKey\"."));
			$b['params'][] = ['key' => $sKey, 'label' => mb_substr(trim((string) ($p['label'] ?? '')), 0, 120) ?: $sKey, 'type' => $sType, 'choices' => $aChoices];
		}
		if ($bDirectory) {
			$aServer = DirectoryStore::Get($b['directory']);
			$b['kind'] !== 'directory_reset' || $aServer['security'] !== 'none' || throw new UserError(Ui::T('Réinitialiser un mot de passe exige un annuaire joint en LDAPS ou StartTLS.', 'Resetting a password requires a directory reached over LDAPS or StartTLS.'));
			$aServer['type'] === 'ad' || $b['kind'] === 'directory_reset' || throw new UserError(Ui::T('Cette action n\'existe que pour Active Directory.', 'This action only exists for Active Directory.'));
			$b['username'] !== '' || throw new UserError(Ui::T('Indiquez le compte autorisé à modifier l\'annuaire.', 'Give the account allowed to change the directory.'));
		} elseif ($b['kind'] === 'ssh') {
			$b['command'] !== '' && $b['username'] !== '' && preg_match('/^[A-Za-z0-9.\-:_]+$/', $b['host']) || throw new UserError(Ui::T('Indiquez la machine, le compte et la commande.', 'Give the machine, the account and the command.'));
			str_starts_with($b['hostkey'], 'SHA256:') || throw new UserError(Ui::T('Lisez et acceptez d\'abord la clé de la machine.', 'First read and accept the machine key.'));
			self::Command($b, array_fill_keys(array_column($b['params'], 'key'), 'x'));
		} else {
			preg_match('#^https?://[^\s]+$#', $b['url']) || throw new UserError(Ui::T('Adresse du webhook invalide.', 'Invalid webhook address.'));
		}

		return $b;
	}

	/** Chaque valeur est protégée pour le shell : elle ne peut être qu'un argument */
	public static function Command(array $aAction, array $aValues): string
	{
		// Entre guillemets, la protection serait inopérante : on suit les guillemets ouverts jusqu'à chaque paramètre
		$sQuote = '';
		foreach (str_split($aAction['command']) as $i => $c) {
			if ($c === '\\' && $sQuote !== "'") {
				str_starts_with(substr($aAction['command'], $i + 1), '{') && throw new UserError(Ui::T('Pas de barre oblique inverse devant un paramètre.', 'No backslash before a parameter.'));
			} elseif ($sQuote === '' && ($c === '"' || $c === "'")) {
				$sQuote = $c;
			} elseif ($c === $sQuote) {
				$sQuote = '';
			} elseif ($c === '{' && $sQuote !== '' && preg_match('/^\{[a-z][a-z0-9_]*\}/', substr($aAction['command'], $i))) {
				throw new UserError(Ui::T('N\'entourez pas les paramètres de guillemets : ils sont protégés d\'office.', 'Do not quote parameters: they are protected automatically.'));
			}
		}

		return preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/', static function (array $m) use ($aValues): string {
			isset($aValues[$m[1]]) || throw new UserError(Ui::T("Paramètre inconnu dans la commande : {{$m[1]}}", "Unknown parameter in the command: {{$m[1]}}"));
			str_starts_with((string) $aValues[$m[1]], '-') && throw new UserError(Ui::T('Une valeur ne peut pas commencer par un tiret.', 'A value cannot start with a dash.'));

			return "'".str_replace("'", "'\\''", (string) $aValues[$m[1]])."'";
		}, $aAction['command']);
	}

	/** Actions que la personne connectée peut demander */
	public static function Allowed(): array
	{
		$bAgent = !UserRights::IsPortalUser() && UserRights::IsActionAllowed('UserRequest', UR_ACTION_MODIFY) !== UR_ALLOWED_NO;

		return array_filter(self::Store()->All(), static fn ($a) => $a['enabled'] && match ($a['who']) {
			'everyone' => true, 'agents' => $bAgent, default => UserRights::IsAdministrator(),
		});
	}

	public static function Request(array $aIn): DBObject
	{
		$a = self::Allowed()[(string) ($aIn['id'] ?? '')] ?? throw new UserError(Ui::T('Cette action ne vous est pas ouverte.', 'This action is not open to you.'));
		$oMe = UserRights::GetContactObject();
		$iMe = $oMe instanceof \Person ? (int) $oMe->GetKey() : 0;
		$bAgent = !UserRights::IsPortalUser() && UserRights::IsActionAllowed('UserRequest', UR_ACTION_MODIFY) !== UR_ALLOWED_NO;
		// Un utilisateur du portail n'agit que pour lui
		$iPerson = $bAgent ? (int) ($aIn['person'] ?? 0) : $iMe;
		$oPerson = $iPerson > 0 ? MetaModel::GetObject('Person', $iPerson, false, $iPerson === $iMe) : null;
		$aValues = [];
		$aShown = [];
		if (in_array($a['kind'], self::DIRECTORY, true)) {
			$oPerson !== null || throw new UserError(Ui::T('Choisissez la personne concernée.', 'Choose the person concerned.'));
			!Db::IsAdmin((int) $oPerson->GetKey(), (string) $oPerson->Get('email')) || throw new UserError(Ui::T('Cette personne administre l\'application : à traiter à la main.', 'This person administers the application: handle it manually.'));
			$aShown[] = $oPerson->GetRawName();
		}
		foreach ($a['params'] as $p) {
			$s = trim((string) ($aIn['values'][$p['key']] ?? ''));
			$s !== '' && mb_strlen($s) <= 500 && !preg_match('/[\x00-\x1f]/', $s) || throw new UserError(Ui::T("Renseignez « {$p['label']} ».", "Fill in \"{$p['label']}\"."));
			if ($p['type'] === 'choice') {
				in_array($s, $p['choices'], true) || throw new UserError(Ui::T("Choix invalide pour « {$p['label']} ».", "Invalid choice for \"{$p['label']}\"."));
			} elseif ($p['type'] !== 'text') {
				$o = MetaModel::GetObject($p['type'] === 'person' ? 'Person' : 'FunctionalCI', (int) $s, false) ?? throw new UserError(Ui::T("Choix invalide pour « {$p['label']} ».", "Invalid choice for \"{$p['label']}\"."));
				$s = $p['type'] === 'person' ? (string) $o->Get('email') : $o->Get('name');
				$s !== '' || throw new UserError(Ui::T('Cette personne n\'a pas d\'adresse e-mail.', 'This person has no email address.'));
			}
			$aValues[$p['key']] = $s;
			$aShown[] = $s;
		}
		$a['kind'] === 'ssh' && self::Command($a, $aValues);
		$iTicket = (int) ($aIn['ticket'] ?? 0);
		if ($iTicket > 0) {
			$bAgent && MetaModel::GetObject('Ticket', $iTicket, false) !== null || throw new UserError(Ui::T('Ticket introuvable.', 'Ticket not found.'));
		}
		$o = self::NewRun($a, $aValues, $oPerson, $iTicket, UserRights::GetUserFriendlyName(), (int) UserRights::GetUserId(), implode(', ', $aShown));
		$o->Get('state') === 'waiting' && self::Notify($o, $a);

		return $o;
	}

	/** Aussi utilisé par les parcours d'arrivée et de départ */
	public static function NewRun(array $a, array $aValues, ?DBObject $oPerson, int $iTicket, string $sRequester, int $iUser, string $sSummary): DBObject
	{
		$iApprover = 0;
		if ($a['approval'] === 'manager') {
			$iApprover = $oPerson === null ? 0 : (int) $oPerson->Get('manager_id');
			$iApprover > 0 || throw new UserError(Ui::T('Aucun responsable n\'est indiqué sur la fiche de cette personne : il doit approuver cette action.', 'No manager is set on this person\'s record: they must approve this action.'));
		}
		$o = MetaModel::NewObject('AutomationRun', ['action_id' => $a['id'], 'action_label' => $a['label'], 'params' => json_encode($aValues, JSON_UNESCAPED_UNICODE), 'summary' => mb_substr($sSummary, 0, 250), 'state' => $a['approval'] === 'none' ? 'approved' : 'waiting', 'requester' => $sRequester, 'requester_user' => $iUser, 'person_id' => $oPerson === null ? 0 : $oPerson->GetKey(), 'approval' => $a['approval'], 'approver_id' => $iApprover, 'ticket_id' => $iTicket, 'requested_at' => date('Y-m-d H:i:s')]);
		$o->DBInsert();

		return $o;
	}

	public static function Notify(DBObject $o, array $a): void
	{
		$aTo = [];
		if ((int) $o->Get('approver_id') > 0) {
			$aTo[] = MetaModel::GetObject('Person', $o->Get('approver_id'), false, true)?->Get('email');
		} else {
			foreach (Db::Set("SELECT Person AS p JOIN lnkPersonToTeam AS l ON l.person_id = p.id WHERE l.team_id = :t AND p.status = 'active'", ['t' => $a['team_id']], [], 30)->ToArray() as $p) {
				$aTo[] = $p->Get('email');
			}
		}
		$aTo = array_values(array_unique(array_filter($aTo)));
		if ($aTo !== []) {
			$sText = Ui::T("{$o->Get('requester')} demande : {$a['label']}", "{$o->Get('requester')} requests: {$a['label']}").($o->Get('summary') !== '' ? ' ('.$o->Get('summary').')' : '');
			Mail::Send($aTo, Ui::T('À approuver : ', 'To approve: ').$a['label'], Mail::Layout(Ui::T('Une action attend votre accord', 'An action awaits your approval'), '<p>'.Ui::E($sText).'.</p><p>'.Ui::T('Rien n\'est exécuté sans votre décision.', 'Nothing runs without your decision.').'</p>', Ui::T('Examiner', 'Review'), Ui::PageUrl(self::MODULE, 'index.php').'#approbations'));
		}
	}

	/** La personne connectée peut-elle décider ? Jamais pour sa propre demande, même administratrice. */
	public static function MayDecide(DBObject $o): bool
	{
		$oMe = UserRights::GetContactObject();
		if ($o->Get('state') !== 'waiting' || !$oMe instanceof \Person || (int) $o->Get('requester_user') === (int) UserRights::GetUserId()) {
			return false;
		}
		if ((int) $o->Get('approver_id') > 0) {
			return (int) $o->Get('approver_id') === (int) $oMe->GetKey();
		}
		$a = self::Store()->All()[$o->Get('action_id')] ?? null;

		return $a !== null && Db::One('SELECT lnkPersonToTeam WHERE team_id = :t AND person_id = :p', ['t' => $a['team_id'], 'p' => $oMe->GetKey()]) !== null;
	}

	public static function Decide(int $i, bool $bYes, string $sWhy): void
	{
		$oMutex = new \iTopMutex('itil-run-'.$i);
		$oMutex->Lock();
		try {
			$o = MetaModel::GetObject('AutomationRun', $i, false, true);
			$o !== null && self::MayDecide($o) || throw new UserError(Ui::T('Cette demande n\'attend pas votre décision.', 'This request is not waiting for your decision.'));
			$bYes || mb_strlen(trim($sWhy)) >= 3 || throw new UserError(Ui::T('Dites pourquoi vous refusez.', 'Say why you refuse.'));
			$o->Set('state', $bYes ? 'approved' : 'refused');
			$o->Set('approved_by', UserRights::GetUserFriendlyName());
			$o->Set('decided_at', date('Y-m-d H:i:s'));
			$bYes || $o->Set('output', mb_substr(trim($sWhy), 0, 1000));
			$o->DBWrite();
		} finally {
			$oMutex->Unlock();
		}
		self::Log($o, $bYes ? Ui::T('approuvée par ', 'approved by ').$o->Get('approved_by') : Ui::T('refusée : ', 'refused: ').trim($sWhy));
	}

	public static function Log(DBObject $o, string $sText): void
	{
		$oTicket = (int) $o->Get('ticket_id') > 0 ? MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true) : null;
		if ($oTicket !== null && MetaModel::IsValidAttCode(get_class($oTicket), 'private_log')) {
			$oLog = $oTicket->Get('private_log');
			$oLog->AddLogEntry('<p>'.Ui::E($o->Get('action_label').' ('.$o->Get('summary').') : '.$sText).'</p>', Ui::T('Automatisation', 'Automation'));
			$oTicket->Set('private_log', $oLog);
			$oTicket->DBWrite();
		}
	}

	/** Le mot de passe provisoire n'est montré qu'une fois, à la personne qui l'a demandé */
	public static function TakeSecret(int $i): string
	{
		$oMutex = new \iTopMutex('itil-run-'.$i);
		$oMutex->Lock();
		try {
			$o = MetaModel::GetObject('AutomationRun', $i, false, true);
			$o !== null && (int) $o->Get('requester_user') === (int) UserRights::GetUserId() && (string) $o->Get('secret') !== '' || throw new UserError(Ui::T('Rien à remettre : déjà lu, ou expiré.', 'Nothing to hand over: already read, or expired.'));
			$s = (string) $o->Get('secret');
			$o->Set('secret', '');
			$o->DBWrite();

			return $s;
		} finally {
			$oMutex->Unlock();
		}
	}

	public static function Describe(DBObject $o): array
	{
		$a = ['id' => (int) $o->GetKey(), 'state_label' => Ui::EnumLabel($o, 'state'), 'may_decide' => self::MayDecide($o), 'mine' => (int) $o->Get('requester_user') === (int) UserRights::GetUserId()];
		foreach (['action_label', 'summary', 'state', 'requester', 'approved_by', 'requested_at', 'ended_at', 'output'] as $sAtt) {
			$a[$sAtt] = (string) $o->Get($sAtt);
		}
		$a['has_secret'] = $a['mine'] && (string) $o->Get('secret') !== '';
		$a['ticket'] = (int) $o->Get('ticket_id') > 0 && !UserRights::IsPortalUser() ? ['ref' => MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false)?->Get('ref'), 'url' => Ui::ObjectUrl('Ticket', $o->Get('ticket_id'))] : null;

		return $a;
	}

	/** Vu par chacun : ses demandes et celles qu'il doit décider ; tout pour un administrateur */
	public static function Runs(): array
	{
		$aOut = [];
		foreach (Db::Set('SELECT AutomationRun', [], ['id' => false], 1000)->ToArray() as $o) {
			$a = self::Describe($o);
			if ($a['mine'] || $a['may_decide'] || UserRights::IsAdministrator()) {
				$aOut[] = $a;
			}
		}

		return array_slice($aOut, 0, 300);
	}

	public static function Expire(): void
	{
		foreach (Db::Set("SELECT AutomationRun WHERE state = 'waiting' AND requested_at < :d", ['d' => date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)])->ToArray() as $o) {
			$o->Set('state', 'expired');
			$o->DBWrite();
		}
		foreach (Db::Set("SELECT AutomationRun WHERE state = 'done' AND ended_at < :d AND ended_at > :e", ['d' => date('Y-m-d H:i:s', time() - 86400), 'e' => date('Y-m-d H:i:s', time() - 5 * 86400)])->ToArray() as $o) {
			if ((string) $o->Get('secret') !== '') {
				$o->Set('secret', '');
				$o->DBWrite();
			}
		}
		// Serveur arrêté en pleine exécution : on ne sait pas si l'action a abouti, donc on ne la rejoue pas
		foreach (Db::Set("SELECT AutomationRun WHERE state = 'running' AND decided_at < :d", ['d' => date('Y-m-d H:i:s', time() - 1800)])->ToArray() as $o) {
			$o->Set('state', 'failed');
			$o->Set('output', Ui::T('Interrompue : vérifiez le résultat avant de recommencer.', 'Interrupted: check the result before trying again.'));
			$o->DBWrite();
		}
	}
}
