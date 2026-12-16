<?php

namespace ItilSuite\Services;

use DBObject;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use UserRights;

/** Annonces de panne et de maintenance : une page d'état, et un bandeau là où les gens s'apprêtent à ouvrir un ticket */
class Notices
{
	public const MODULE = 'itil-services';

	public static function Settings(): array
	{
		return ['public' => (bool) Config::Get(self::MODULE, 'public', false), 'components' => (array) Config::Get(self::MODULE, 'components', [])];
	}

	public static function SaveSettings(array $a): void
	{
		Config::Save([self::MODULE => ['public' => (bool) ($a['public'] ?? false), 'components' => array_values(array_unique(array_filter(array_map(static fn ($s) => mb_substr(trim((string) $s), 0, 100), array_slice((array) ($a['components'] ?? []), 0, 60)))))]]);
	}

	public static function MayPublish(): bool
	{
		return !UserRights::IsPortalUser() && UserRights::IsActionAllowed('Incident', UR_ACTION_MODIFY) !== UR_ALLOWED_NO;
	}

	private static function Describe(DBObject $o, bool $bStaff = false): array
	{
		$a = ['id' => (int) $o->GetKey(), 'title' => $o->Get('title'), 'kind' => $o->Get('kind'), 'services' => array_values(array_filter(explode("\n", (string) $o->Get('services')))), 'state' => $o->Get('state'), 'start' => $o->Get('start_at'), 'end' => $o->Get('end_at') ?: null, 'updates' => Db::Rows('SELECT NoticeUpdate WHERE notice_id = :n', ['posted_at', 'message'], ['id' => false], 50, ['n' => $o->GetKey()])];
		$a['message'] = $a['updates'][0]['message'] ?? '';
		if ($bStaff) {
			$a += ['org_id' => (int) $o->Get('org_id'), 'org' => $o->Get('org_id_friendlyname'), 'ticket' => (int) $o->Get('ticket_id') > 0 ? ['ref' => MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false)?->Get('ref'), 'url' => Ui::ObjectUrl('Ticket', $o->Get('ticket_id'))] : null];
		}

		return $a;
	}

	/** Ce qui touche une organisation maintenant, ou dans les deux jours pour une maintenance. 0 : annonces faites à tous */
	public static function Current(int $iOrg): array
	{
		$sNow = date('Y-m-d H:i:s');
		$oSet = Db::Set("SELECT ServiceNotice WHERE state = 'open' AND org_id IN (0, :o) AND start_at <= :d AND (ISNULL(end_at) OR end_at > :n OR kind != 'maintenance')", ['o' => $iOrg, 'd' => date('Y-m-d H:i:s', time() + 2 * 86400), 'n' => $sNow], ['start_at' => false], 10);

		return array_values(array_map(static fn ($o) => self::Describe($o), $oSet->ToArray()));
	}

	/** Page d'état : composants, annonces en cours et à venir, historique de trente jours */
	public static function Page(int $iOrg): array
	{
		$aNotices = array_values(array_map(static fn ($o) => self::Describe($o), Db::Set("SELECT ServiceNotice WHERE org_id IN (0, :o) AND (state = 'open' OR start_at > :d)", ['o' => $iOrg, 'd' => date('Y-m-d H:i:s', time() - 30 * 86400)], ['start_at' => false], 100)->ToArray()));
		$sNow = date('Y-m-d H:i:s');
		$aComponents = [];
		foreach (self::Settings()['components'] as $sName) {
			$sState = 'ok';
			foreach ($aNotices as $n) {
				if ($n['state'] === 'open' && $n['start'] <= $sNow && in_array($sName, $n['services'], true) && ($n['kind'] !== 'maintenance' || $n['end'] === null || $n['end'] > $sNow)) {
					$sState = $n['kind'] === 'outage' || $sState === 'ok' ? $n['kind'] : $sState;
				}
			}
			$aComponents[] = ['name' => $sName, 'state' => $sState];
		}

		return ['components' => $aComponents, 'notices' => $aNotices, 'at' => $sNow];
	}

	public static function Staff(): array
	{
		$aOrgs = Db::AllowedOrgs();

		return array_values(array_map(static fn ($o) => self::Describe($o, true), array_filter(Db::Set('SELECT ServiceNotice', [], ['state' => true, 'start_at' => false], 200)->ToArray(), static fn ($o) => $aOrgs === null || in_array((int) $o->Get('org_id'), $aOrgs, true))));
	}

	public static function Publish(array $a): void
	{
		self::MayPublish() || throw new UserError(Ui::T('Publication réservée au support.', 'Publishing is for support only.'));
		$sTitle = mb_substr(trim((string) ($a['title'] ?? '')), 0, 200);
		$sTitle !== '' || throw new UserError(Ui::T('Donnez un titre.', 'Give a title.'));
		$fnTime = static function (string $sKey) use ($a): ?string {
			$s = (string) ($a[$sKey] ?? '');

			return preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $s) ? str_replace('T', ' ', substr($s, 0, 16)).':00' : null;
		};
		$sKind = in_array($a['kind'] ?? '', ['outage', 'degraded', 'maintenance'], true) ? $a['kind'] : 'outage';
		$sStart = $fnTime('start') ?? date('Y-m-d H:i:s');
		$sEnd = $fnTime('end');
		$sKind !== 'maintenance' || ($sEnd !== null && $sEnd > $sStart) || throw new UserError(Ui::T('Une maintenance a un début et une fin.', 'A maintenance has a start and an end.'));
		$aOrgs = Db::AllowedOrgs();
		$aOrgs === null || in_array((int) ($a['org_id'] ?? 0), $aOrgs, true) || throw new UserError(Ui::T('Choisissez qui est concerné.', 'Choose who is affected.'));
		$iTicket = 0;
		if (trim((string) ($a['ref'] ?? '')) !== '') {
			$oTicket = Db::One('SELECT Ticket WHERE ref = :r', ['r' => trim((string) $a['ref'])]);
			$oTicket !== null && MetaModel::GetObject('Ticket', $oTicket->GetKey(), false) !== null || throw new UserError(Ui::T('Ticket introuvable.', 'Ticket not found.'));
			$iTicket = (int) $oTicket->GetKey();
		}
		$o = MetaModel::NewObject('ServiceNotice', ['title' => $sTitle, 'kind' => $sKind, 'services' => implode("\n", array_intersect(self::Settings()['components'], array_map('strval', (array) ($a['services'] ?? [])))), 'org_id' => (int) ($a['org_id'] ?? 0), 'start_at' => $sStart, 'end_at' => $sEnd, 'ticket_id' => $iTicket]);
		$o->DBInsert();
		self::Update((int) $o->GetKey(), (string) ($a['message'] ?? ''), false);
	}

	public static function Update(int $i, string $sMessage, bool $bEnd): void
	{
		self::MayPublish() || throw new UserError(Ui::T('Publication réservée au support.', 'Publishing is for support only.'));
		$o = MetaModel::GetObject('ServiceNotice', $i, true, true);
		$aOrgs = Db::AllowedOrgs();
		$aOrgs === null || in_array((int) $o->Get('org_id'), $aOrgs, true) || throw new UserError(Ui::T('Cette annonce concerne une autre organisation.', 'This notice is for another organization.'));
		$sMessage = mb_substr(trim($sMessage), 0, 2000);
		if ($sMessage !== '' || $bEnd) {
			MetaModel::NewObject('NoticeUpdate', ['notice_id' => $i, 'posted_at' => date('Y-m-d H:i:s'), 'message' => $sMessage ?: Ui::T('Retour à la normale.', 'Back to normal.'), 'who' => UserRights::GetUserFriendlyName()])->DBInsert();
		}
		if ($bEnd) {
			$o->Set('state', 'resolved');
			$o->Set('end_at', date('Y-m-d H:i:s'));
			$o->DBWrite();
		}
	}
}
