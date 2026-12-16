<?php

namespace ItilSuite\Compliance;

use DBObject;
use ItilSuite\Config;
use ItilSuite\Db;
use ItilSuite\Pdf;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use UserRights;

class Compliance
{
	public const MODULE = 'itil-compliance';
	public const STATES = ['todo', 'partial', 'done', 'excluded'];

	public static function Settings(): array
	{
		return ['team_id' => (int) Config::Get(self::MODULE, 'team_id', 0), 'iso27001' => (bool) Config::Get(self::MODULE, 'iso27001', true), 'nis2' => (bool) Config::Get(self::MODULE, 'nis2', true), 'emails' => (string) Config::Get(self::MODULE, 'emails', '')];
	}

	public static function MayUse(): bool
	{
		$oMe = UserRights::GetContactObject();

		return !UserRights::IsPortalUser() && (UserRights::IsAdministrator() || ($oMe instanceof \Person && self::Settings()['team_id'] > 0 && Db::One('SELECT lnkPersonToTeam WHERE team_id = :t AND person_id = :p', ['t' => self::Settings()['team_id'], 'p' => $oMe->GetKey()]) !== null));
	}

	public static function SaveSettings(array $a): void
	{
		$aMails = array_filter(preg_split('/[\s,;]+/', (string) ($a['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn ($s) => filter_var($s, FILTER_VALIDATE_EMAIL) !== false);
		Config::Save([self::MODULE => ['team_id' => (int) ($a['team_id'] ?? 0), 'iso27001' => (bool) ($a['iso27001'] ?? false), 'nis2' => (bool) ($a['nis2'] ?? false), 'emails' => implode(', ', $aMails)]]);
	}

	/** Relevés faits dans l'application. Ce sont des constats chiffrés : ils ne disent pas qu'une mesure est conforme */
	public static function Measures(): array
	{
		static $aOut = null;
		if ($aOut !== null) {
			return $aOut;
		}
		$fnDays = static fn (int $i) => date('Y-m-d H:i:s', time() - $i * 86400);
		$n = static fn (string $sOql, array $a = []) => Ui::Count($sOql, $a);
		$y = $fnDays(365);
		$sBackup = trim((string) @file_get_contents(\ItilBrand::Dir().'/last-backup'));
		$iAgents = $n('SELECT InventoryAgent');
		$iSeen = $n('SELECT InventoryAgent WHERE last_seen > :d', ['d' => $fnDays(7)]);
		$iLeft = $n("SELECT Journey WHERE kind = 'departure' AND state != 'cancelled' AND day < :d AND day > :y", ['d' => date('Y-m-d'), 'y' => substr($y, 0, 10)]);
		$iClosed = $n("SELECT Journey WHERE kind = 'departure' AND state != 'cancelled' AND day < :d AND day > :y AND closed_access = 'yes'", ['d' => date('Y-m-d'), 'y' => substr($y, 0, 10)]);
		$iSso = class_exists('ItilSuite\Sso\Sso') ? count(array_filter(\ItilSuite\Sso\Sso::Store()->All(), static fn ($a) => $a['enabled'])) : 0;
		$iGaps = class_exists('ItilSuite\Inventory\Licences') ? count(array_filter(\ItilSuite\Inventory\Licences::Report(), static fn ($a) => $a['gap'] < 0)) : 0;
		$aOut = [
			'assets' => [Ui::T('Inventaire', 'Inventory'), Ui::T($n('SELECT PhysicalDevice')." équipements dans la CMDB ; $iSeen agent(s) sur $iAgents vus depuis sept jours.", $n('SELECT PhysicalDevice')." items in the CMDB; $iSeen of $iAgents agent(s) seen within seven days.")],
			'flaws' => [Ui::T('Failles', 'Flaws'), Ui::T($n("SELECT FlawExposure WHERE state = 'open'").' expositions ouvertes, dont '.$n("SELECT FlawExposure AS e JOIN SoftwareFlaw AS f ON e.flaw_id = f.id WHERE e.state = 'open' AND f.exploited = 'yes'").' à une faille exploitée ; '.$n("SELECT FlawExposure WHERE state = 'fixed'").' corrigées.', $n("SELECT FlawExposure WHERE state = 'open'").' open exposures, including '.$n("SELECT FlawExposure AS e JOIN SoftwareFlaw AS f ON e.flaw_id = f.id WHERE e.state = 'open' AND f.exploited = 'yes'").' to an exploited flaw; '.$n("SELECT FlawExposure WHERE state = 'fixed'").' fixed.')],
			'software' => [Ui::T('Logiciels', 'Software'), Ui::T($n('SELECT SoftwareTitle').' logiciels différents relevés.', $n('SELECT SoftwareTitle').' distinct software titles recorded.')],
			'licences' => [Ui::T('Licences', 'Licences'), Ui::T($n('SELECT LicencePool')." licence(s) suivie(s), $iGaps en dépassement.", $n('SELECT LicencePool')." licence(s) followed, $iGaps exceeded.")],
			'suppliers' => [Ui::T('Fournisseurs', 'Suppliers'), Ui::T($n('SELECT ProviderContract').' contrats de fournisseurs, dont '.$n('SELECT ProviderContract WHERE end_date < NOW()').' échus.', $n('SELECT ProviderContract').' supplier contracts, '.$n('SELECT ProviderContract WHERE end_date < NOW()').' of them expired.')],
			'incidents' => [Ui::T('Incidents', 'Incidents'), Ui::T($n('SELECT Incident WHERE start_date > :y', ['y' => $y]).' incidents en douze mois, '.$n("SELECT Incident WHERE status NOT IN ('resolved', 'closed')").' encore ouverts.', $n('SELECT Incident WHERE start_date > :y', ['y' => $y]).' incidents in twelve months, '.$n("SELECT Incident WHERE status NOT IN ('resolved', 'closed')").' still open.')],
			'problems' => [Ui::T('Problèmes', 'Problems'), Ui::T($n('SELECT Problem WHERE start_date > :y', ['y' => $y]).' analyses de cause ouvertes en douze mois.', $n('SELECT Problem WHERE start_date > :y', ['y' => $y]).' cause analyses opened in twelve months.')],
			'changes' => [Ui::T('Changements', 'Changes'), Ui::T($n('SELECT Change WHERE creation_date > :y', ['y' => $y]).' changements en douze mois, dont '.$n('SELECT EmergencyChange WHERE creation_date > :y', ['y' => $y]).' en urgence.', $n('SELECT Change WHERE creation_date > :y', ['y' => $y]).' changes in twelve months, '.$n('SELECT EmergencyChange WHERE creation_date > :y', ['y' => $y]).' of them emergencies.')],
			'leavers' => [Ui::T('Départs', 'Leavers'), Ui::T("$iLeft départ(s) en douze mois, accès fermés pour $iClosed.", "$iLeft departure(s) in twelve months, access closed for $iClosed.")],
			'backups' => [Ui::T('Sauvegardes', 'Backups'), $sBackup !== '' ? Ui::T("Dernière sauvegarde de cette application : $sBackup.", "Last backup of this application: $sBackup.") : Ui::T('Aucune sauvegarde de cette application n\'a été constatée.', 'No backup of this application was seen.')],
			'monitoring' => [Ui::T('Supervision', 'Monitoring'), Ui::T($n('SELECT MonitoringAlert WHERE first_seen > :d', ['d' => $fnDays(30)]).' alertes reçues en trente jours.', $n('SELECT MonitoringAlert WHERE first_seen > :d', ['d' => $fnDays(30)]).' alerts received in thirty days.')],
			'signin' => [Ui::T('Connexion', 'Sign-in'), $iSso > 0 ? Ui::T("Connexion unique active ($iSso fournisseur). Les facteurs exigés se règlent chez ce fournisseur.", "Single sign-on active ($iSso provider). Required factors are set at that provider.") : Ui::T('Connexion unique non configurée.', 'Single sign-on not configured.')],
			'risks' => [Ui::T('Risques', 'Risks'), Ui::T($n("SELECT SecurityRisk WHERE state != 'closed'").' risques suivis, '.$n("SELECT SecurityRisk WHERE state != 'closed' AND review_date < :d", ['d' => date('Y-m-d')]).' à revoir.', $n("SELECT SecurityRisk WHERE state != 'closed'").' risks followed, '.$n("SELECT SecurityRisk WHERE state != 'closed' AND review_date < :d", ['d' => date('Y-m-d')]).' to review.')],
			'reviews' => [Ui::T('Revues', 'Reviews'), Ui::T($n('SELECT ComplianceControl WHERE updated_at > :y', ['y' => $y]).' mesures revues en douze mois.', $n('SELECT ComplianceControl WHERE updated_at > :y', ['y' => $y]).' controls reviewed in twelve months.')],
			'reporting' => [Ui::T('Signalements', 'Reports'), Ui::T($n('SELECT SignificantIncident').' incident(s) important(s) suivi(s).', $n('SELECT SignificantIncident').' significant incident(s) followed.')],
			'networks' => [Ui::T('Réseaux', 'Networks'), Ui::T($n('SELECT DiscoverySubnet').' sous-réseaux recensés.', $n('SELECT DiscoverySubnet').' subnets recorded.')],
		];

		return $aOut;
	}

	public static function Controls(string $sFramework): array
	{
		self::Known($sFramework);
		$aStored = [];
		foreach (Db::Set('SELECT ComplianceControl WHERE framework = :f', ['f' => $sFramework])->ToArray() as $o) {
			$aStored[$o->Get('reference')] = ['state' => $o->Get('state'), 'justification' => $o->Get('justification'), 'owner_id' => (int) $o->Get('owner_id'), 'owner' => $o->Get('owner_id_friendlyname'), 'review' => $o->Get('review_date') ?: '', 'by' => $o->Get('updated_by'), 'at' => $o->Get('updated_at')];
		}
		$aEvidence = [];
		foreach (Db::Set('SELECT ComplianceEvidence WHERE framework = :f', ['f' => $sFramework], ['collected_at' => false], 5000)->ToArray() as $o) {
			$iDocument = (int) $o->Get('document_id');
			$aEvidence[$o->Get('reference')][] = ['id' => (int) $o->GetKey(), 'label' => $o->Get('label'), 'kind' => $o->Get('kind'), 'detail' => $o->Get('detail'), 'url' => $iDocument > 0 ? Ui::ObjectUrl('Document', $iDocument) : $o->Get('url'), 'at' => $o->Get('collected_at'), 'by' => $o->Get('collected_by')];
		}
		$aMeasures = self::Measures();
		$aOut = [];
		foreach (Controls::Of($sFramework) as $sReference => $sLabel) {
			$sReference = (string) $sReference;
			$aOut[] = ['reference' => $sReference, 'label' => $sLabel, 'evidence' => $aEvidence[$sReference] ?? [], 'measures' => array_map(static fn ($k) => $aMeasures[$k], Controls::MeasuresFor($sFramework, $sReference))] + ($aStored[$sReference] ?? ['state' => 'todo', 'justification' => '', 'owner_id' => 0, 'owner' => '', 'review' => '', 'by' => '', 'at' => '']);
		}

		return $aOut;
	}

	private static function Known(string $sFramework, ?string $sReference = null): void
	{
		in_array($sFramework, ['iso27001', 'nis2'], true) && ($sReference === null || Controls::Exists($sFramework, $sReference)) || throw new UserError(Ui::T('Mesure inconnue.', 'Unknown control.'));
	}

	private static function Date(mixed $s): ?string
	{
		return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false ? $s : null;
	}

	public static function SaveControl(array $a): void
	{
		$sFramework = (string) ($a['framework'] ?? '');
		$sReference = (string) ($a['reference'] ?? '');
		self::Known($sFramework, $sReference);
		$sState = in_array($a['state'] ?? '', self::STATES, true) ? $a['state'] : 'todo';
		$sJustification = mb_substr(trim((string) ($a['justification'] ?? '')), 0, 5000);
		$sState !== 'excluded' || mb_strlen($sJustification) >= 5 || throw new UserError(Ui::T('Dites pourquoi cette mesure ne s\'applique pas.', 'Say why this control does not apply.'));
		$o = Db::One('SELECT ComplianceControl WHERE framework = :f AND reference = :r', ['f' => $sFramework, 'r' => $sReference]) ?? MetaModel::NewObject('ComplianceControl', ['framework' => $sFramework, 'reference' => $sReference]);
		foreach (['state' => $sState, 'justification' => $sJustification, 'owner_id' => (int) ($a['owner_id'] ?? 0), 'review_date' => self::Date($a['review'] ?? null), 'updated_by' => UserRights::GetUserFriendlyName(), 'updated_at' => date('Y-m-d H:i:s')] as $k => $v) {
			$o->Set($k, $v);
		}
		$o->DBWrite();
	}

	public static function AddEvidence(array $a): void
	{
		$sFramework = (string) ($a['framework'] ?? '');
		$sReference = (string) ($a['reference'] ?? '');
		self::Known($sFramework, $sReference);
		$sLabel = mb_substr(trim((string) ($a['label'] ?? '')), 0, 250);
		$sLabel !== '' || throw new UserError(Ui::T('Nommez cette preuve.', 'Name this evidence.'));
		$sUrl = trim((string) ($a['url'] ?? ''));
		$iDocument = (int) ($a['document_id'] ?? 0);
		if ($iDocument > 0) {
			MetaModel::GetObject('Document', $iDocument, false) ?? throw new UserError(Ui::T('Document introuvable.', 'Document not found.'));
		} elseif (!preg_match('#^https?://\S{3,1000}$#i', $sUrl)) {
			throw new UserError(Ui::T('Donnez une adresse en http ou https, ou choisissez un document.', 'Give an http or https address, or choose a document.'));
		}
		MetaModel::NewObject('ComplianceEvidence', ['framework' => $sFramework, 'reference' => $sReference, 'label' => $sLabel, 'kind' => $iDocument > 0 ? 'document' : 'link', 'url' => $iDocument > 0 ? '' : mb_substr($sUrl, 0, 250), 'document_id' => $iDocument, 'detail' => mb_substr(trim((string) ($a['detail'] ?? '')), 0, 2000), 'collected_at' => date('Y-m-d H:i:s'), 'collected_by' => UserRights::GetUserFriendlyName()])->DBInsert();
	}

	/** Un relevé daté ne se retire pas : il dit ce qui était vrai ce jour-là */
	public static function DeleteEvidence(int $i): void
	{
		$o = MetaModel::GetObject('ComplianceEvidence', $i, false, true);
		$o !== null && $o->Get('kind') !== 'measure' || throw new UserError(Ui::T('Un relevé daté ne se retire pas.', 'A dated reading cannot be removed.'));
		$o->DBDelete();
	}

	/** Conserve les relevés du jour comme preuves datées ; fait aussi chaque mois par le planificateur */
	public static function Snapshot(string $sBy): int
	{
		$i = 0;
		$s = self::Settings();
		foreach (Controls::MEASURES as $sKey => $aTargets) {
			foreach ($aTargets as $sFramework => $aReferences) {
				foreach ($s[$sFramework] ? $aReferences : [] as $sReference) {
					[$sLabel, $sText] = self::Measures()[$sKey];
					MetaModel::NewObject('ComplianceEvidence', ['framework' => $sFramework, 'reference' => $sReference, 'label' => $sLabel, 'kind' => 'measure', 'detail' => $sText, 'collected_at' => date('Y-m-d H:i:s'), 'collected_by' => $sBy])->DBInsert();
					$i++;
				}
			}
		}

		return $i;
	}

	public static function Risks(): array
	{
		return array_values(array_map(static fn ($o) => ['id' => (int) $o->GetKey(), 'name' => $o->Get('name'), 'org_id' => (int) $o->Get('org_id'), 'org' => $o->Get('org_id_friendlyname'), 'description' => $o->Get('description'), 'ci_id' => (int) $o->Get('functionalci_id'), 'ci' => $o->Get('functionalci_id_friendlyname'), 'likelihood' => (int) $o->Get('likelihood'), 'impact' => (int) $o->Get('impact'), 'treatment' => $o->Get('treatment'), 'plan' => $o->Get('plan'), 'owner_id' => (int) $o->Get('owner_id'), 'owner' => $o->Get('owner_id_friendlyname'), 'residual_likelihood' => (int) $o->Get('residual_likelihood'), 'residual_impact' => (int) $o->Get('residual_impact'), 'review' => $o->Get('review_date') ?: '', 'state' => $o->Get('state')], Db::Set('SELECT SecurityRisk', [], ['id' => false], 2000)->ToArray()));
	}

	public static function SaveRisk(array $a): void
	{
		$fnText = static fn (string $k, int $i) => mb_substr(trim((string) ($a[$k] ?? '')), 0, $i);
		$fnIn = static fn (string $k, array $aAllowed) => in_array($a[$k] ?? '', $aAllowed, true) ? $a[$k] : $aAllowed[0];
		$fnText('name', 250) !== '' || throw new UserError(Ui::T('Nommez le risque.', 'Name the risk.'));
		MetaModel::GetObject('Organization', (int) ($a['org_id'] ?? 0), false, true) ?? throw new UserError(Ui::T('Choisissez l\'organisation.', 'Choose the organization.'));
		$sTreatment = $fnIn('treatment', ['reduce', 'accept', 'transfer', 'avoid']);
		$sState = $fnIn('state', ['open', 'treated', 'closed']);
		$sTreatment !== 'accept' || (int) ($a['owner_id'] ?? 0) > 0 || throw new UserError(Ui::T('Un risque accepté l\'est par quelqu\'un : choisissez son responsable.', 'An accepted risk is accepted by someone: choose its owner.'));
		$iId = (int) ($a['id'] ?? 0);
		$o = $iId > 0 ? MetaModel::GetObject('SecurityRisk', $iId, true, true) : MetaModel::NewObject('SecurityRisk');
		$aValues = ['name' => $fnText('name', 250), 'org_id' => (int) $a['org_id'], 'description' => $fnText('description', 5000), 'functionalci_id' => (int) ($a['ci_id'] ?? 0), 'treatment' => $sTreatment, 'plan' => $fnText('plan', 5000), 'owner_id' => (int) ($a['owner_id'] ?? 0), 'review_date' => self::Date($a['review'] ?? null), 'state' => $sState];
		foreach (['likelihood', 'impact', 'residual_likelihood', 'residual_impact'] as $k) {
			$aValues[$k] = max(1, min(5, (int) ($a[$k] ?? 3)));
		}
		$aValues['residual_likelihood'] * $aValues['residual_impact'] <= $aValues['likelihood'] * $aValues['impact'] || throw new UserError(Ui::T('Le risque résiduel ne peut pas dépasser le risque de départ.', 'The residual risk cannot exceed the initial risk.'));
		foreach ($aValues as $k => $v) {
			$o->Set($k, $v);
		}
		$o->DBWrite();
	}

	/** Échéances de l'article 23 : 24 heures, 72 heures, puis un mois après la notification */
	public static function Clock(DBObject $o): array
	{
		$iAware = strtotime((string) $o->Get('aware_at'));
		$fnDone = static fn (string $k) => ($s = (string) $o->Get($k)) !== '' ? $s : null;
		$sNotified = $fnDone('notified_at');

		return ['early_at' => ['due' => date('Y-m-d H:i:s', $iAware + 86400), 'done' => $fnDone('early_at')], 'notified_at' => ['due' => date('Y-m-d H:i:s', $iAware + 3 * 86400), 'done' => $sNotified], 'final_at' => ['due' => $sNotified === null ? null : date('Y-m-d H:i:s', min(strtotime("$sNotified +1 month"), strtotime(date('Y-m-t 23:59:59', strtotime(substr($sNotified, 0, 7).'-01 +1 month'))))), 'done' => $fnDone('final_at')]];
	}

	public static function Significant(): array
	{
		return array_values(array_map(static function ($o) {
			$oTicket = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true);

			return ['id' => (int) $o->GetKey(), 'ref' => $oTicket?->Get('ref'), 'title' => $oTicket?->Get('title'), 'url' => Ui::ObjectUrl('Ticket', $o->Get('ticket_id')), 'aware' => $o->Get('aware_at'), 'notes' => $o->Get('notes'), 'clock' => self::Clock($o)];
		}, Db::Set('SELECT SignificantIncident', [], ['aware_at' => false], 200)->ToArray()));
	}

	private static function Moment(mixed $s): string
	{
		$i = is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $s) ? strtotime($s) : false;
		$i !== false && $i <= time() + 60 || throw new UserError(Ui::T('Indiquez une date et une heure passées.', 'Give a past date and time.'));

		return date('Y-m-d H:i:s', $i);
	}

	public static function Declare(array $a): void
	{
		$oTicket = Db::One('SELECT Incident WHERE ref = :r', ['r' => trim((string) ($a['ref'] ?? ''))]) ?? throw new UserError(Ui::T('Aucun incident ne porte cette référence.', 'No incident has this reference.'));
		Db::One('SELECT SignificantIncident WHERE ticket_id = :t', ['t' => $oTicket->GetKey()]) === null || throw new UserError(Ui::T('Cet incident est déjà suivi.', 'This incident is already followed.'));
		MetaModel::NewObject('SignificantIncident', ['ticket_id' => $oTicket->GetKey(), 'aware_at' => self::Moment($a['aware'] ?? ''), 'notes' => mb_substr(trim((string) ($a['notes'] ?? '')), 0, 5000)])->DBInsert();
	}

	public static function Step(int $i, string $sStep, mixed $when): void
	{
		in_array($sStep, ['early_at', 'notified_at', 'final_at'], true) || throw new UserError('?');
		$o = MetaModel::GetObject('SignificantIncident', $i, true, true);
		$sStep !== 'final_at' || (string) $o->Get('notified_at') !== '' || throw new UserError(Ui::T('Notifiez d\'abord l\'incident : le rapport final se compte à partir de là.', 'Notify the incident first: the final report is counted from there.'));
		$s = self::Moment($when);
		$s >= $o->Get('aware_at') || throw new UserError(Ui::T('Cette date précède le moment où l\'incident a été connu.', 'This date is before the incident was known.'));
		$o->Set($sStep, $s);
		$o->DBWrite();
	}

	/** Déclaration d'applicabilité et état des mesures, avec le registre des risques */
	public static function Pdf(string $sFramework): string
	{
		$aControls = self::Controls($sFramework);
		$aState = ['todo' => Ui::T('À faire', 'To do'), 'partial' => Ui::T('Partielle', 'Partial'), 'done' => Ui::T('En place', 'In place'), 'excluded' => Ui::T('Non applicable', 'Not applicable')];
		$o = new Pdf($sFramework === 'iso27001' ? Ui::T('Déclaration d\'applicabilité', 'Statement of applicability') : Ui::T('État des mesures', 'State of controls'), Controls::Name($sFramework).', '.date(Ui::T('d/m/Y', 'Y-m-d')));
		$o->Figures(array_map(static fn ($k, $s) => [mb_strtolower($s), (string) count(array_filter($aControls, static fn ($c) => $c['state'] === $k))], array_keys($aState), $aState));
		$o->Paragraph(Ui::T('Les libellés résument chaque mesure pour s\'y retrouver ; le texte de référence fait foi.', 'Labels summarize each control for orientation; the reference text prevails.'));
		$o->Table([[Ui::T('Réf.', 'Ref.'), 0.8], [Ui::T('Mesure', 'Control'), 3], [Ui::T('État', 'State'), 1.2], [Ui::T('Justification', 'Justification'), 3], [Ui::T('Responsable', 'Owner'), 1.4], [Ui::T('Preuves', 'Evidence'), 0.8, 'R']], array_map(static fn ($c) => [$c['reference'], $c['label'], $aState[$c['state']], $c['justification'], $c['owner'], count($c['evidence'])], $aControls));
		$aRisks = array_filter(self::Risks(), static fn ($r) => $r['state'] !== 'closed');
		if ($aRisks !== []) {
			$o->Heading(Ui::T('Registre des risques', 'Risk register'));
			$o->Table([[Ui::T('Risque', 'Risk'), 3], [Ui::T('Départ', 'Initial'), 0.8, 'R'], [Ui::T('Résiduel', 'Residual'), 0.9, 'R'], [Ui::T('Plan', 'Plan'), 3], [Ui::T('Responsable', 'Owner'), 1.4]], array_map(static fn ($r) => [$r['name'], $r['likelihood'] * $r['impact'], $r['residual_likelihood'] * $r['residual_impact'], $r['plan'], $r['owner']], $aRisks));
		}

		return $o->Bytes();
	}
}
