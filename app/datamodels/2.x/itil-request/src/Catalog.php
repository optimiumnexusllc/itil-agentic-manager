<?php

namespace ItilSuite\Request;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Ce qu'un demandeur peut demander, et les réponses déjà disponibles */
class Catalog
{
	private const ICONS = [
		'mail|messag|courri|outlook|e-mail' => 'fa-envelope', 'impri|print|scan' => 'fa-print', 'télé|phone|mobile' => 'fa-phone', 'passe|compte|accès|acces|droit|login|password|account' => 'fa-key',
		'réseau|wifi|wi-fi|vpn|internet|network' => 'fa-wifi', 'poste|ordinateur|pc|portable|laptop|workstation|computer' => 'fa-laptop', 'logiciel|application|software|erp|progiciel' => 'fa-window-restore',
		'sauvegarde|fichier|partage|stockage|backup|storage|file' => 'fa-folder-open', 'serveur|server|infra|cloud' => 'fa-server', 'sécurit|virus|phishing|security' => 'fa-shield-alt', 'arrivée|départ|rh|personnel|onboarding' => 'fa-user-plus',
		'achat|matériel|equipement|équipement|hardware|purchase' => 'fa-shopping-cart', 'bâtiment|salle|local|building|room' => 'fa-building',
	];

	public static function Icon(string $sText): string
	{
		foreach (self::ICONS as $sPattern => $sIcon) {
			if (preg_match("/$sPattern/iu", $sText)) {
				return "fas $sIcon";
			}
		}

		return 'fas fa-life-ring';
	}

	/** @return array<int, array> sous-catégories ouvertes à l'organisation, par service */
	public static function ForOrg(int $iOrg): array
	{
		$oSearch = DBObjectSearch::FromOQL("SELECT ServiceSubcategory AS sc JOIN Service AS s ON sc.service_id = s.id JOIN lnkCustomerContractToService AS l ON l.service_id = s.id JOIN CustomerContract AS cc ON l.customercontract_id = cc.id WHERE cc.org_id = :org AND s.status = 'production' AND sc.status = 'production'");
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['service_name' => true, 'name' => true], ['org' => $iOrg]);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$sClass = self::TicketClass($o);
			if ($sClass === null) {
				continue;
			}
			$sDescription = trim(html_entity_decode(strip_tags((string) $o->Get('description')), ENT_QUOTES));
			$aOut[(int) $o->GetKey()] = [
				'id' => (int) $o->GetKey(), 'name' => $o->Get('name'), 'service' => $o->Get('service_name'), 'service_id' => (int) $o->Get('service_id'), 'description' => mb_substr($sDescription, 0, 220),
				'incident' => $o->Get('request_type') === 'incident', 'icon' => self::Icon($o->Get('name').' '.$o->Get('service_name')), 'class' => $sClass,
			];
		}

		return $aOut;
	}

	/** Un incident va dans sa propre classe quand l'installation la sépare des demandes */
	public static function TicketClass(DBObject $oSub): ?string
	{
		$sType = (string) $oSub->Get('request_type');
		if (isset((MetaModel::GetAllowedValues_att('UserRequest', 'request_type') ?? [])[$sType])) {
			return 'UserRequest';
		}

		return $sType === 'incident' && MetaModel::IsValidClass('Incident') ? 'Incident' : null;
	}

	/** Questions propres à une catégorie */
	public static function Questions(int $iSub): array
	{
		$oSearch = DBObjectSearch::FromOQL('SELECT RequestQuestion WHERE servicesubcategory_id = :s');
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['position' => true], ['s' => $iSub]);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'label' => $o->Get('label'), 'type' => $o->Get('type'), 'choices' => array_values(array_filter(array_map('trim', explode("\n", (string) $o->Get('choices'))))), 'help' => $o->Get('help'), 'required' => $o->Get('required') === 'yes'];
		}

		return $aOut;
	}

	/** @return string[] débuts de mots significatifs, sans accents */
	private static function Stems(string $s): array
	{
		// Les lettres accentuées sont ramenées à leur base sans dépendre de la langue du serveur
		$s = html_entity_decode((string) preg_replace('/&([a-z])(?:acute|grave|circ|uml|cedil|tilde|ring);/', '$1', htmlentities(mb_strtolower($s), ENT_NOQUOTES, 'UTF-8')), ENT_QUOTES, 'UTF-8');
		$aStop = ['avec', 'dans', 'pour', 'plus', 'mais', 'cette', 'mon', 'mes', 'est', 'les', 'des', 'une', 'que', 'qui', 'pas', 'sur', 'depuis', 'bonjour', 'merci', 'the', 'and', 'with', 'have', 'this', 'that', 'not', 'from', 'hello', 'please', 'besoin', 'need'];

		return array_values(array_unique(array_map(static fn ($w) => substr($w, 0, 6), array_filter(preg_split('/[^a-z0-9]+/', $s) ?: [], static fn ($w) => strlen($w) > 2 && !in_array($w, $aStop, true)))));
	}

	private static function Score(array $aStems, string $sText): float
	{
		return $aStems === [] ? 0.0 : count(array_intersect($aStems, self::Stems($sText))) / count($aStems);
	}

	/** Suggestions pendant la saisie : catégorie probable, réponses de la FAQ, demandes déjà ouvertes */
	public static function Suggest(string $sText, array $aCatalog, int $iContact): array
	{
		$aStems = self::Stems($sText);
		if ($aStems === []) {
			return ['categories' => [], 'faq' => [], 'open' => []];
		}
		$aScores = [];
		foreach ($aCatalog as $iId => $a) {
			$f = self::Score($aStems, $a['name'].' '.$a['name'].' '.$a['service'].' '.$a['description']) + 0.3 * self::Score(self::Stems($a['name']), $sText);
			$f > 0 && $aScores[$iId] = $f;
		}
		arsort($aScores);
		$aFaq = self::Faq($sText, $aStems);
		$aOpen = [];
		foreach (array_filter(['UserRequest', 'Incident'], MetaModel::IsValidClass(...)) as $sClass) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE caller_id = :c AND status NOT IN ('closed', 'resolved', 'rejected')"), ['start_date' => false], ['c' => $iContact]);
			$oSet->SetLimit(30);
			while ($o = $oSet->Fetch()) {
				$f = self::Score($aStems, $o->Get('title').' '.strip_tags((string) $o->Get('description')));
				$f >= 0.5 && $aOpen[] = self::Ticket($o) + ['score' => $f];
			}
		}
		usort($aOpen, static fn ($x, $y) => $y['score'] <=> $x['score']);

		return ['categories' => array_slice(array_keys($aScores), 0, 3), 'faq' => $aFaq, 'open' => array_slice($aOpen, 0, 3)];
	}

	/** Réponses de la FAQ pour l'assistant de messagerie, en texte seul */
	public static function PublicAnswers(string $sText): array
	{
		return array_map(static fn ($o) => ['title' => (string) $o->Get('title'), 'text' => trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '</li>'], "\n", (string) $o->Get('description'))), ENT_QUOTES, 'UTF-8'))], array_slice(self::FaqObjects($sText, self::Stems($sText)), 0, 2));
	}

	private static function Faq(string $sText, array $aStems): array
	{
		$aOut = self::FaqObjects($sText, $aStems);

		return array_map(static fn ($o) => ['id' => (int) $o->GetKey(), 'title' => $o->Get('title'), 'summary' => (string) $o->Get('summary'), 'html' => (string) $o->Get('description')], $aOut);
	}

	private static function FaqObjects(string $sText, array $aStems): array
	{
		if (!MetaModel::IsValidClass('FAQ')) {
			return [];
		}
		$aOut = [];
		// Avec l'IA locale, le rapprochement se fait sur le sens ; sans elle, sur les mots
		if (class_exists('ItilSuite\AI\AgentRunner') && \ItilSuite\AI\AgentRunner::Enabled()) {
			try {
				foreach (\ItilSuite\AI\Knowledge::Load(\ItilSuite\AI\Knowledge::Nearest(\ItilSuite\AI\Llm::Embed(mb_substr($sText, 0, 1000)), ['faq'], null, 3, 0.5), true) as $a) {
					$aOut[] = $a['object'];
				}
			} catch (\Throwable $e) {
				$aOut = [];
			}
		}
		if ($aOut === []) {
			$aRated = [];
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT FAQ'));
			$oSet->SetLimit(500);
			while ($o = $oSet->Fetch()) {
				// Une longue description dilue ses mots utiles : le titre de la réponse est aussi cherché dans le texte
				$f = max(self::Score($aStems, $o->Get('title').' '.$o->Get('summary').' '.$o->Get('key_words')), 0.8 * self::Score(self::Stems((string) $o->Get('title')), $sText));
				$f >= 0.3 && $aRated[] = [$f, $o];
			}
			usort($aRated, static fn ($x, $y) => $y[0] <=> $x[0]);
			$aOut = array_column(array_slice($aRated, 0, 3), 1);
		}

		return $aOut;
	}

	public static function Ticket(DBObject $o): array
	{
		$sPortal = \utils::GetAbsoluteUrlModulesRoot().'itop-portal/index.php/object/view/'.get_class($o).'/'.$o->GetKey();

		return [
			'ref' => $o->Get('ref'), 'title' => $o->Get('title'), 'status' => $o->Get('status'), 'status_label' => Ui::EnumLabel($o, 'status'), 'at' => (string) $o->Get('start_date'), 'updated' => (string) $o->Get('last_update'),
			'agent' => (string) $o->Get('agent_id_friendlyname'), 'url' => \UserRights::IsPortalUser() ? \utils::GetAbsoluteUrlAppRoot().'pages/exec.php/object/view/'.get_class($o).'/'.$o->GetKey().'?exec_module=itop-portal&exec_page=index.php&portal_id=itop-portal&exec_env='.\utils::GetCurrentEnvironment() : Ui::ObjectUrl(get_class($o), $o->GetKey()),
			'step' => match (true) {
				in_array($o->Get('status'), ['resolved', 'closed'], true) => 3, in_array($o->Get('status'), ['assigned', 'pending', 'escalated_ttr', 'redispatched', 'dispatched'], true) => 2, default => 1,
			},
		];
	}

	/** Dernières demandes d'une personne */
	public static function Recent(int $iContact): array
	{
		$aOut = [];
		foreach (array_filter(['UserRequest', 'Incident'], MetaModel::IsValidClass(...)) as $sClass) {
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass WHERE caller_id = :c AND status != 'closed'"), ['last_update' => false], ['c' => $iContact]);
			$oSet->SetLimit(6);
			while ($o = $oSet->Fetch()) {
				$aOut[] = self::Ticket($o);
			}
		}
		usort($aOut, static fn ($a, $b) => strcmp($b['updated'], $a['updated']));

		return array_slice($aOut, 0, 6);
	}

	/** Équipements rattachés à la personne */
	public static function Equipment(int $iContact): array
	{
		$oSearch = DBObjectSearch::FromOQL("SELECT FunctionalCI AS c JOIN lnkContactToFunctionalCI AS l ON l.functionalci_id = c.id WHERE l.contact_id = :c");
		$oSearch->AllowAllData();
		$oSet = new DBObjectSet($oSearch, ['name' => true], ['c' => $iContact]);
		$oSet->SetLimit(40);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'type' => MetaModel::GetName(get_class($o))];
		}

		return $aOut;
	}

	/** Catalogue minimal, pour qu'une installation neuve soit utilisable : une famille, cinq services, un contrat par organisation */
	public static function CreateStarter(): int
	{
		if (Ui::Count('SELECT Service') > 0) {
			throw new UserError(Ui::T('Un catalogue existe déjà.', 'A catalog already exists.'));
		}
		$oOrgs = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"));
		$iProvider = (int) ($oOrgs->Fetch()?->GetKey() ?? throw new UserError(Ui::T('Créez d\'abord une organisation.', 'Create an organization first.')));
		$fnNew = static fn (string $sClass, array $a): int => (int) MetaModel::NewObject($sClass, $a)->DBInsert();
		$iFamily = $fnNew('ServiceFamily', ['name' => Ui::T('Informatique', 'IT')]);
		$aServices = [
			[Ui::T('Poste de travail', 'Workstation'), [[Ui::T('Mon ordinateur ne fonctionne pas', 'My computer does not work'), 'incident'], [Ui::T('Installer un logiciel', 'Install software'), 'service_request'], [Ui::T('Demander du matériel', 'Request hardware'), 'service_request']]],
			[Ui::T('Comptes et accès', 'Accounts and access'), [[Ui::T('Mot de passe oublié ou compte bloqué', 'Forgotten password or locked account'), 'incident'], [Ui::T('Accès à un dossier ou une application', 'Access to a folder or application'), 'service_request'], [Ui::T('Arrivée ou départ d\'un collègue', 'Colleague arriving or leaving'), 'service_request']]],
			[Ui::T('Messagerie', 'E-mail'), [[Ui::T('Problème de réception ou d\'envoi', 'Trouble receiving or sending'), 'incident'], [Ui::T('Créer une adresse ou une liste de diffusion', 'Create an address or mailing list'), 'service_request']]],
			[Ui::T('Réseau et impression', 'Network and printing'), [[Ui::T('Pas d\'Internet, de Wi-Fi ou de VPN', 'No Internet, Wi-Fi or VPN'), 'incident'], [Ui::T('Imprimante en panne', 'Printer out of order'), 'incident']]],
			[Ui::T('Sécurité', 'Security'), [[Ui::T('Message suspect ou virus', 'Suspicious message or virus'), 'incident'], [Ui::T('Appareil perdu ou volé', 'Lost or stolen device'), 'incident']]],
		];
		$aIds = [];
		$i = 0;
		foreach ($aServices as [$sName, $aSubs]) {
			$aIds[] = $iService = $fnNew('Service', ['name' => $sName, 'org_id' => $iProvider, 'servicefamily_id' => $iFamily, 'status' => 'production']);
			foreach ($aSubs as [$sSub, $sType]) {
				$fnNew('ServiceSubcategory', ['name' => $sSub, 'service_id' => $iService, 'request_type' => $sType, 'status' => 'production']);
				$i++;
			}
		}
		self::OpenTo($aIds, $iProvider);

		return $i;
	}

	/** @return string[] organisations dont les membres ne voient aucune catégorie */
	public static function Closed(): array
	{
		$aOut = [];
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"), ['name' => true]);
		while ($o = $oSet->Fetch()) {
			if (self::ForOrg((int) $o->GetKey()) === []) {
				$aOut[(int) $o->GetKey()] = $o->GetRawName();
			}
		}

		return $aOut;
	}

	/** Ouvre le catalogue existant aux organisations choisies, par un contrat de support */
	public static function Open(array $aOrgs): int
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Service WHERE status = 'production'"), ['id' => true]);
		$aServices = $oSet->GetColumnAsArray('id', false);
		$aServices !== [] || throw new UserError(Ui::T('Aucun service en production.', 'No service in production.'));
		$oSet->Rewind();
		self::OpenTo($aServices, (int) $oSet->Fetch()->Get('org_id'), array_intersect(array_keys(self::Closed()), array_map('intval', $aOrgs)));

		return count($aOrgs);
	}

	/** Ouvre des services aux organisations qui n'en ont aucun */
	private static function OpenTo(array $aServices, int $iProvider, ?array $aOnly = null): void
	{
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"));
		while ($oOrg = $oSet->Fetch()) {
			if ($aOnly === null ? Ui::Count('SELECT CustomerContract WHERE org_id = :o', ['o' => $oOrg->GetKey()]) > 0 : !in_array((int) $oOrg->GetKey(), $aOnly, true)) {
				continue;
			}
			$oContract = MetaModel::NewObject('CustomerContract', ['name' => Ui::T('Support informatique, ', 'IT support, ').$oOrg->GetRawName(), 'org_id' => $oOrg->GetKey(), 'provider_id' => $iProvider]);
			$oContract->DBInsert();
			foreach ($aServices as $iService) {
				MetaModel::NewObject('lnkCustomerContractToService', ['customercontract_id' => $oContract->GetKey(), 'service_id' => $iService])->DBInsert();
			}
		}
	}
}
