<?php

namespace ItilSuite\Services;

use DBObject;
use iBackgroundProcess;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Une question après la résolution, une réponse en un geste, sans mot de passe */
class Satisfaction
{
	public static function Settings(): array
	{
		return ['ask' => (bool) Config::Get(Notices::MODULE, 'ask', false), 'rest_days' => (int) Config::Get(Notices::MODULE, 'rest_days', 7), 'since' => (string) Config::Get(Notices::MODULE, 'since', ''), 'alert' => (int) Config::Get(Notices::MODULE, 'alert', 2)];
	}

	public static function SaveSettings(array $a): void
	{
		$s = self::Settings();
		$bAsk = (bool) ($a['ask'] ?? false);
		// Les tickets résolus avant l'activation ne déclenchent pas une salve de questions
		Config::Save([Notices::MODULE => ['ask' => $bAsk, 'rest_days' => max(0, min(90, (int) ($a['rest_days'] ?? 7))), 'alert' => max(0, min(5, (int) ($a['alert'] ?? 2))), 'since' => $bAsk && !$s['ask'] ? date('Y-m-d H:i:s') : $s['since']]]);
	}

	private static function Sign(int $iAnswer): string
	{
		$sKey = (string) Config::Get(Notices::MODULE, 'key', '');
		if ($sKey === '') {
			$sKey = bin2hex(random_bytes(32));
			Config::Save([Notices::MODULE => ['key' => $sKey]]);
		}

		return substr(hash_hmac('sha256', "satisfaction-$iAnswer", $sKey), 0, 40);
	}

	public static function Link(int $iAnswer): string
	{
		return Ui::PageUrl(Notices::MODULE, 'answer.php')."&a=$iAnswer&k=".self::Sign($iAnswer);
	}

	public static function Open(int $iAnswer, string $sKey): DBObject
	{
		$o = hash_equals(self::Sign($iAnswer), $sKey) ? MetaModel::GetObject('SatisfactionAnswer', $iAnswer, false, true) : null;
		$o !== null && strtotime((string) $o->Get('asked_at')) > time() - 60 * 86400 || throw new UserError(Ui::T('Ce lien n\'est plus valable.', 'This link is no longer valid.'));

		return $o;
	}

	public static function Answer(DBObject $o, int $iScore, string $sComment): void
	{
		$iScore >= 1 && $iScore <= 5 || throw new UserError(Ui::T('Choisissez une note.', 'Choose a score.'));
		$iBefore = (int) $o->Get('score');
		$o->Set('score', $iScore);
		$o->Set('comment', mb_substr(trim($sComment), 0, 3000));
		$o->Set('answered_at', date('Y-m-d H:i:s'));
		$o->DBWrite();
		$oTicket = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true);
		$iAlert = self::Settings()['alert'];
		if ($oTicket !== null && $iScore <= $iAlert && ($iBefore === 0 || $iBefore > $iAlert) && MetaModel::IsValidAttCode(get_class($oTicket), 'private_log')) {
			// Une personne mécontente mérite un appel, pas une statistique
			$oLog = $oTicket->Get('private_log');
			$oLog->AddLogEntry('<p>'.Ui::E(Ui::T("Note de satisfaction : $iScore sur 5. À rappeler.", "Satisfaction score: $iScore out of 5. Call back.")).'</p>', Ui::T('Satisfaction', 'Satisfaction'));
			$oTicket->Set('private_log', $oLog);
			$oTicket->DBWrite();
			$oAgent = (int) $o->Get('agent_id') > 0 ? MetaModel::GetObject('Person', $o->Get('agent_id'), false, true) : null;
			if ($oAgent !== null && $oAgent->Get('email') !== '') {
				Mail::Send([$oAgent->Get('email')], Ui::T('À rappeler : ', 'Call back: ').$oTicket->Get('ref'), Mail::Layout(Ui::T('Un demandeur n\'est pas satisfait', 'A requester is not satisfied'), '<p>'.Ui::E($oTicket->Get('title')).'</p>'.($o->Get('comment') !== '' ? '<p>'.nl2br(Ui::E($o->Get('comment'))).'</p>' : ''), Ui::T('Ouvrir le ticket', 'Open the ticket'), Ui::ObjectUrl(get_class($oTicket), $oTicket->GetKey())));
			}
		}
	}

	public static function Report(int $iDays): array
	{
		$a = ['d' => date('Y-m-d H:i:s', time() - $iDays * 86400)];
		$aScores = array_fill(1, 5, 0);
		$aTeams = [];
		$aMonths = [];
		$aComments = [];
		$aOrgs = Db::AllowedOrgs();
		$sOrgs = $aOrgs === null ? '' : ' AND org_id IN ('.implode(',', $aOrgs).')';
		foreach (Db::Set("SELECT SatisfactionAnswer WHERE score > 0 AND answered_at > :d$sOrgs", $a, ['answered_at' => false], 20000)->ToArray() as $o) {
			$iScore = (int) $o->Get('score');
			$aScores[$iScore]++;
			$sTeam = $o->Get('team_id_friendlyname') ?: Ui::T('Sans équipe', 'No team');
			$aTeams[$sTeam][] = $iScore;
			$aMonths[substr((string) $o->Get('answered_at'), 0, 7)][] = $iScore;
			if (count($aComments) < 60 && ($o->Get('comment') !== '' || $iScore <= 2)) {
				$aComments[] = ['score' => $iScore, 'comment' => $o->Get('comment'), 'who' => $o->Get('person_id_friendlyname'), 'at' => $o->Get('answered_at'), 'ref' => MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true)?->Get('ref'), 'url' => Ui::ObjectUrl('Ticket', $o->Get('ticket_id'))];
			}
		}
		$fnAverage = static fn (array $l) => round(array_sum($l) / max(1, count($l)), 2);
		ksort($aMonths);
		$iAnswers = array_sum($aScores);

		return ['scores' => $aScores, 'answers' => $iAnswers, 'asked' => Ui::Count("SELECT SatisfactionAnswer WHERE asked_at > :d$sOrgs", $a), 'average' => $iAnswers === 0 ? null : round(array_sum(array_map(static fn ($k, $n) => $k * $n, array_keys($aScores), $aScores)) / $iAnswers, 2),
			'teams' => array_map(static fn ($k, $l) => ['name' => $k, 'average' => $fnAverage($l), 'answers' => count($l)], array_keys($aTeams), $aTeams), 'months' => array_map(static fn ($k, $l) => ['month' => $k, 'average' => $fnAverage($l), 'answers' => count($l)], array_keys($aMonths), $aMonths), 'comments' => $aComments];
	}
}

/** Envoie les questions une heure après la résolution : le temps que le demandeur constate */
class SatisfactionProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 600;
	}

	public function Process($iUnixTimeLimit)
	{
		$s = Satisfaction::Settings();
		if (!$s['ask'] || $s['since'] === '') {
			return 'désactivée';
		}
		$i = 0;
		// Lus une fois : des milliers de résolutions par semaine ne doivent ni ralentir le passage, ni cacher les dernières
		$aAsked = array_flip(Db::Set('SELECT SatisfactionAnswer WHERE asked_at > :d', ['d' => date('Y-m-d H:i:s', time() - 8 * 86400)])->GetColumnAsArray('ticket_id', false));
		$aResting = array_flip(Db::Set('SELECT SatisfactionAnswer WHERE asked_at > :d', ['d' => date('Y-m-d H:i:s', time() - $s['rest_days'] * 86400)])->GetColumnAsArray('person_id', false));
		foreach (['UserRequest', 'Incident'] as $sClass) {
			foreach (Db::Set("SELECT $sClass WHERE status IN ('resolved', 'closed') AND resolution_date > :s AND resolution_date > :w AND resolution_date < :h AND agent_id > 0", ['s' => $s['since'], 'w' => date('Y-m-d H:i:s', time() - 7 * 86400), 'h' => date('Y-m-d H:i:s', time() - 3600)], ['id' => false])->ToArray() as $oTicket) {
				if (time() > $iUnixTimeLimit) {
					break 2;
				}
				if (isset($aAsked[$oTicket->GetKey()]) || isset($aResting[$oTicket->Get('caller_id')])) {
					continue;
				}
				$oPerson = MetaModel::GetObject('Person', $oTicket->Get('caller_id'), false, true);
				if ($oPerson === null || $oPerson->Get('email') === '' || $oPerson->Get('status') !== 'active') {
					continue;
				}
				$o = MetaModel::NewObject('SatisfactionAnswer', ['ticket_id' => $oTicket->GetKey(), 'org_id' => (int) $oTicket->Get('org_id'), 'person_id' => $oPerson->GetKey(), 'team_id' => (int) $oTicket->Get('team_id'), 'agent_id' => (int) $oTicket->Get('agent_id'), 'asked_at' => date('Y-m-d H:i:s')]);
				$o->DBInsert();
				$sLink = Satisfaction::Link((int) $o->GetKey());
				$sFaces = '';
				foreach ([1 => Ui::T('Très mal', 'Very badly'), 2 => Ui::T('Mal', 'Badly'), 3 => Ui::T('Moyen', 'So-so'), 4 => Ui::T('Bien', 'Well'), 5 => Ui::T('Très bien', 'Very well')] as $iScore => $sLabel) {
					$sFaces .= '<td style="padding:4px"><a href="'.Ui::E("$sLink&s=$iScore").'" style="display:block;padding:12px 6px;width:74px;text-align:center;border:1px solid #8FA4A8;border-radius:8px;color:#12292d;text-decoration:none"><strong style="font-size:20px">'.$iScore.'</strong><br>'.Ui::E($sLabel).'</a></td>';
				}
				if (Mail::Send([$oPerson->Get('email')], Ui::T('Votre demande ', 'Your request ').$oTicket->Get('ref').Ui::T(' est-elle bien réglée ?', ': was it handled well?'), Mail::Layout(Ui::T('Comment cela s\'est-il passé ?', 'How did it go?'), '<p>'.Ui::E($oTicket->Get('title'))."</p><table role=\"presentation\"><tr>$sFaces</tr></table>")) === null) {
					$s['rest_days'] > 0 && $aResting[$oPerson->GetKey()] = true;
					$i++;
				} else {
					$o->DBDelete(); // rien n'est parti : la question sera reposée au prochain passage
				}
			}
		}

		return "$i question(s)";
	}
}
