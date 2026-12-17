<?php

/** Jeu de données et actions internes des tests de la suite. Usage : php suite-fixture.php <action> [arguments] ; répond en JSON. */

declare(strict_types=1);

require_once '/opt/itil/deploy/php/account.php';

$oAdmin = (new DBObjectSet(DBObjectSearch::FromOQL("SELECT UserLocal WHERE login = 'svc-scheduler'")))->Fetch();
UserRights::Login($oAdmin->Get('login'));
CMDBObject::SetTrackInfo('Tests de la suite');
$fnNew = static function (string $sClass, array $aValues): int {
	$o = MetaModel::NewObject($sClass, $aValues);

	return (int) $o->DBInsert();
};
$fnOne = static fn (string $sOql, array $a = []) => (new DBObjectSet(DBObjectSearch::FromOQL($sOql), [], $a))->Fetch();
$fnTicket = static function (string $sTitle, string $sDescription, string $sClass = 'UserRequest', string $sCaller = 'ana@suite.test') use ($fnNew, $fnOne): int {
	$oCaller = $fnOne('SELECT Person WHERE email = :e', ['e' => $sCaller]);

	return $fnNew($sClass, ['org_id' => $oCaller->Get('org_id'), 'caller_id' => $oCaller->GetKey(), 'title' => $sTitle, 'description' => $sDescription]);
};
[, $sAction] = $argv;
$a = array_slice($argv, 2);
$out = null;
switch ($sAction) {
	case 'ids':
		$oOrg = $fnOne("SELECT Organization WHERE code = 'SUITE'");
		$out = $oOrg === null ? null : ['org' => (int) $oOrg->GetKey(), 'contract' => (int) $fnOne("SELECT CustomerContract WHERE name = 'Contrat suite'")->GetKey(), 'service' => (int) $fnOne("SELECT Service WHERE name = 'Courriel'")->GetKey()];
		break;
	case 'cvss':
		$out = ItilSuite\Inventory\Vulnerabilities::Score($a[0]);
		break;
	case 'hour':
		$out = (int) date('G');
		break;
	case 'envid':
		$out = MetaModel::GetEnvironmentId();
		break;
	case 'stimulus':
		$o = MetaModel::GetObject($a[0], (int) $a[1]);
		$out = $o->ApplyStimulus($a[2]);
		break;
	case 'change':
		$o = MetaModel::GetObject('Change', (int) $a[0]);
		$o->Set('start_date', date('Y-m-d H:i:s', time() - 600));
		$o->Set('end_date', date('Y-m-d H:i:s', time() + 3600));
		$o->Set('status', 'implemented');
		$o->DBWrite();
		$out = $o->Get('status');
		break;
	case 'setup':
		$iModel = $fnNew('DeliveryModel', ['name' => 'Support suite', 'org_id' => 1]);
		$iOrg = $fnNew('Organization', ['name' => 'Suite SA', 'code' => 'SUITE', 'deliverymodel_id' => $iModel]);
		$fnNew('Person', ['name' => 'Diaz', 'first_name' => 'Ana', 'email' => 'ana@suite.test', 'org_id' => $iOrg]);
		$iTeam = $fnNew('Team', ['name' => 'Messagerie', 'org_id' => $iOrg]);
		$iTech = $fnNew('Person', ['name' => 'Roy', 'first_name' => 'Tom', 'email' => 'tom@suite.test', 'org_id' => $iOrg]);
		$fnNew('lnkPersonToTeam', ['team_id' => $iTeam, 'person_id' => $iTech]);
		$fnNew('lnkDeliveryModelToContact', ['deliverymodel_id' => $iModel, 'contact_id' => $iTeam]);
		$oProfile = $fnOne("SELECT URP_Profiles WHERE name = 'Support Agent'");
		$oUser = MetaModel::NewObject('UserLocal', ['login' => 'tom', 'password' => 'Tom-Pass-2026!', 'language' => 'FR FR', 'contactid' => $iTech]);
		$oLinks = new ormLinkSet('UserLocal', 'profile_list', DBObjectSet::FromScratch('URP_UserProfile'));
		$oLinks->AddItem(MetaModel::NewObject('URP_UserProfile', ['profileid' => $oProfile->GetKey(), 'reason' => 'test']));
		$oUser->Set('profile_list', $oLinks);
		$oUser->DBInsert();
		$iFamily = $fnNew('ServiceFamily', ['name' => 'Bureautique']);
		$iService = $fnNew('Service', ['name' => 'Courriel', 'org_id' => $iOrg, 'servicefamily_id' => $iFamily, 'status' => 'production']);
		foreach (['Boîte de messagerie pleine' => 'service_request', 'Panne du serveur de messagerie' => 'incident', 'Création de liste de diffusion' => 'service_request'] as $sName => $sType) {
			$fnNew('ServiceSubcategory', ['name' => $sName, 'service_id' => $iService, 'request_type' => $sType, 'status' => 'production']);
		}
		$iContract = $fnNew('CustomerContract', ['name' => 'Contrat suite', 'org_id' => $iOrg, 'provider_id' => $iOrg, 'end_date' => date('Y-m-d', strtotime('+28 days'))]);
		$fnNew('lnkCustomerContractToService', ['customercontract_id' => $iContract, 'service_id' => $iService]);
		$fnNew('lnkContactToContract', ['contract_id' => $iContract, 'contact_id' => $iTech]);
		$fnNew('FAQ', ['title' => 'Boîte de messagerie pleine', 'summary' => 'Ma boîte de messagerie est pleine', 'description' => '<p>Boîte pleine, je ne reçois plus rien : archiver la messagerie.</p>', 'category_id' => $fnNew('FAQCategory', ['name' => 'Courriel'])]);
		$out = ['org' => $iOrg, 'contract' => $iContract, 'service' => $iService];
		break;
	case 'tracked':
		$out = $fnNew('TrackedExpiry', ['name' => $a[0], 'org_id' => (int) $a[1], 'type' => $a[2], 'end_date' => $a[3] !== '' ? date('Y-m-d', strtotime($a[3])) : null, 'endpoint' => $a[4] ?? '', 'owner_id' => $fnOne("SELECT Person WHERE email = 'tom@suite.test'")->GetKey()]);
		break;
	case 'ticket':
		$out = $fnTicket(...$a);
		break;
	case 'set':
		$o = MetaModel::GetObject($a[0], (int) $a[1]);
		$o->Set($a[2], str_starts_with($a[3], '@') ? date(MetaModel::GetAttributeDef($a[0], $a[2]) instanceof AttributeDateTime && !MetaModel::GetAttributeDef($a[0], $a[2]) instanceof AttributeDate ? 'Y-m-d H:i:s' : 'Y-m-d', strtotime(substr($a[3], 1))) : $a[3]);
		$o->DBWrite();
		break;
	case 'get':
		$o = MetaModel::GetObject($a[0], (int) $a[1]);
		foreach (array_slice($a, 2) as $sAtt) {
			$value = $o->Get($sAtt);
			$out[$sAtt] = $value instanceof ormCaseLog ? $value->GetText() : $value;
		}
		break;
	case 'portaluser':
		if (($o = $fnOne('SELECT User WHERE login = :l', ['l' => $a[0]])) !== null) {
			$out = (int) $o->GetKey();
			break;
		}
		$oUser = MetaModel::NewObject('UserLocal', ['login' => $a[0], 'password' => $a[1], 'language' => 'FR FR', 'contactid' => (int) $a[2]]);
		$oLinks = new ormLinkSet('UserLocal', 'profile_list', DBObjectSet::FromScratch('URP_UserProfile'));
		$oLinks->AddItem(MetaModel::NewObject('URP_UserProfile', ['profileid' => $fnOne("SELECT URP_Profiles WHERE name = :n", ['n' => $a[3] ?? 'Portal user'])->GetKey(), 'reason' => 'test']));
		$oUser->Set('profile_list', $oLinks);
		$out = (int) $oUser->DBInsert();
		break;
	case 'age_inbox':
		foreach (ItilSuite\Db::Set('SELECT InboxMessage')->ToArray() as $o) {
			$o->Set('processed_at', date('Y-m-d H:i:s', time() - 7200));
			$o->DBUpdate();
		}
		break;
	case 'log_as':
		UserRights::Login($a[1]);
		$o = MetaModel::GetObject('UserRequest', (int) $a[0], true, true);
		$oLog = $o->Get('public_log');
		$oLog->AddLogEntry('<p>'.$a[2].'</p>');
		$o->Set('public_log', $oLog);
		$o->DBUpdate();
		break;
	case 'find':
		$o = $fnOne($a[0]);
		$out = $o === null ? null : ['id' => (int) $o->GetKey(), 'class' => get_class($o)];
		break;
	case 'document':
		$oDoc = MetaModel::NewObject($a[0] === '' ? 'DocumentNote' : 'DocumentFile', ['name' => $a[1], 'org_id' => (int) $a[2], 'status' => $a[4] ?? 'published']);
		$a[0] === '' ? $oDoc->Set('text', $a[3]) : $oDoc->Set('file', new ormDocument(base64_decode($a[3]), 'application/octet-stream', $a[0]));
		$out = (int) $oDoc->DBInsert();
		break;
	case 'forget_documents':
		$sFile = ItilBrand::Dir().'/ai-index.json';
		file_put_contents($sFile, json_encode(['documents' => 0] + (array) json_decode((string) @file_get_contents($sFile), true)));
		break;
	case 'history':
		// Tickets résolus répartis dans le passé : [classe, jours, durée en heures, nombre]
		for ($i = 0; $i < (int) $a[3]; $i++) {
			$iTicket = $fnTicket('Historique '.$i, 'x', $a[0]);
			$iStart = time() - (int) (($a[1] + $i * 7 % 60) * 86400);
			CMDBSource::Query("UPDATE `ticket` SET `start_date` = '".date('Y-m-d H:i:s', $iStart)."' WHERE id = $iTicket");
			CMDBSource::Query('UPDATE `'.($a[0] === 'Incident' ? 'ticket_incident' : 'ticket_request')."` SET `status` = 'resolved', `resolution_date` = '".date('Y-m-d H:i:s', $iStart + (int) ($a[2] * 3600))."' WHERE id = $iTicket");
		}
		break;
	case 'start_at':
		CMDBSource::Query("UPDATE `ticket` SET `start_date` = '".date('Y-m-d H:i:s', strtotime($a[1]))."' WHERE id = ".(int) $a[0]);
		break;
	case 'last_month':
		$out = date('Y-m', strtotime('first day of last month'));
		break;
	case 'ago':
		$out = date('Y-m-d\\TH:i', time() - (int) ($a[0] * 3600));
		break;
	case 'monthly':
		$out = ItilSuite\Reports\Report::Monthly($a[0], $a[1]);
		break;
	case 'deadline_past':
		CMDBSource::Query("UPDATE `ticket_incident` SET `ttr_100_deadline` = '".date('Y-m-d H:i:s', time() - 1800)."' WHERE id = ".(int) $a[0]);
		break;
	case 'schedule_since':
		ItilSuite\Reports\Report::Store()->Save(['since' => $a[1]] + ItilSuite\Reports\Report::Store()->Get($a[0]));
		break;
	case 'since':
		ItilSuite\Config::Save(['itil-ai-agents' => ['since' => date('Y-m-d H:i:s', strtotime(substr($a[0], 1)))]]);
		break;
	case 'excerpts':
		$out = (new DBObjectSet(DBObjectSearch::FromOQL("SELECT AIVector WHERE kind = 'document'")))->GetColumnAsArray('excerpt', false);
		break;
	case 'sla':
		// Engagement de résolution en quatre heures, toutes priorités
		$iSla = $fnNew('SLA', ['name' => 'SLA suite', 'org_id' => (int) $a[0]]);
		foreach (['1', '2', '3', '4'] as $sPriority) {
			$iSlt = $fnNew('SLT', ['name' => "Résolution $sPriority", 'priority' => $sPriority, 'request_type' => 'incident', 'metric' => 'ttr', 'value' => 4, 'unit' => 'hours']);
			$fnNew('lnkSLAToSLT', ['sla_id' => $iSla, 'slt_id' => $iSlt]);
		}
		$oLink = $fnOne('SELECT lnkCustomerContractToService WHERE service_id = :s AND customercontract_id = :c', ['s' => (int) $a[1], 'c' => (int) $a[2]]);
		$oLink->Set('sla_id', $iSla);
		$oLink->DBWrite();
		break;
	case 'sources':
		$out = json_encode(array_intersect_key(ItilSuite\Inventory\Inventory::DEFAULTS, array_flip(['osv_url', 'nvd_url', 'kev_url'])));
		break;
	case 'plain_mail':
		// Serveur factice sans compte, quel que soit le réglage laissé par une autre série
		ItilSuite\Config::Update(static function (Config $oConfig): void {
			foreach (['email_transport' => 'SMTP', 'email_transport_smtp.host' => 'host.docker.internal', 'email_transport_smtp.port' => 2525, 'email_transport_smtp.encryption' => '', 'email_transport_smtp.username' => '', 'email_transport_smtp.password' => ''] as $sKey => $value) {
				$oConfig->Set($sKey, $value, 'tests');
			}
		});
		break;
	case 'ids_of':
		$out = (new DBObjectSet(DBObjectSearch::FromOQL($a[0])))->GetColumnAsArray('id', false);
		break;
	case 'resolved_at':
		CMDBSource::Query("UPDATE `ticket_request` SET `resolution_date` = '".date('Y-m-d H:i:s', strtotime($a[1]))."' WHERE id = ".(int) $a[0]);
		break;
	case 'config':
		ItilSuite\Config::Save([$a[0] => [$a[1] => str_starts_with($a[2], '@') ? date('Y-m-d H:i:s', strtotime(substr($a[2], 1))) : $a[2]]]);
		break;
	case 'count':
		$out = (new DBObjectSet(DBObjectSearch::FromOQL($a[0])))->Count();
		break;
	case 'new':
		$out = $fnNew($a[0], json_decode($a[1], true));
		break;
	case 'deadline':
		// Attribut calculé d'après les engagements de service : on force sa valeur en base
		CMDBSource::Query("UPDATE `ticket_incident` SET `ttr_100_deadline` = '".date('Y-m-d H:i:s', time() + 1800)."' WHERE id = ".(int) $a[0]);
		break;
	case 'user':
		$o = $fnOne('SELECT User WHERE login = :l', ['l' => $a[0]]);
		$out = $o === null ? null : ['id' => (int) $o->GetKey(), 'contact' => (int) $o->Get('contactid'), 'class' => get_class($o), 'status' => $o->Get('status'), 'email' => $o->Get('email'), 'profiles' => $o->Get('profile_list')->GetColumnAsArray('profile', false)];
		break;
	case 'credentials':
		$out = UserRights::CheckCredentials($a[0], $a[1]);
		break;
	case 'process':
		$out = (new $a[0]())->Process(time() + (int) ($a[1] ?? 120));
		break;
	case 'ask':
		$out = ItilSuite\AI\AgentRunner::Answer($a[0]);
		break;
	case 'actions':
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT AIAction WHERE object_key = :k AND object_class = :c'), ['id' => true], ['k' => (int) $a[0], 'c' => $a[1] ?? 'UserRequest']);
		$out = [];
		while ($o = $oSet->Fetch()) {
			$out[$o->Get('agent')] = ['id' => (int) $o->GetKey(), 'status' => $o->Get('status'), 'confidence' => (int) $o->Get('confidence'), 'reason' => $o->Get('reason'), 'proposal' => json_decode((string) $o->Get('proposal'), true)];
		}
		break;
	default:
		fwrite(STDERR, "Action inconnue\n");
		exit(2);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE), "\n";
