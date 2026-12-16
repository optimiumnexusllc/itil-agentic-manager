<?php

/**
 * Applique des réglages métier lus en JSON sur l'entrée standard. Rejouable : chaque élément est retrouvé par son nom,
 * donc une seconde application met à jour sans créer de doublon, et ce que le fichier ne cite pas n'est pas touché.
 * Une valeur « env:SECRET_… » est lue dans secrets.env : les secrets restent hors du fichier.
 * Modèle commenté : deploy/industrialisation/reglages.exemple.json
 */

declare(strict_types=1);

require_once '/opt/itil/deploy/php/account.php';

use ItilSuite\Config as SuiteConfig;
use ItilSuite\Db;
use ItilSuite\UserError;

UserRights::Login('svc-scheduler');
CMDBObject::SetTrackInfo('itilctl apply');
Dict::SetUserLanguage('FR FR');

$sJson = (string) stream_get_contents(STDIN);
$aIn = json_decode($sJson, true);
if (!is_array($aIn)) {
	fwrite(STDERR, 'JSON illisible : '.json_last_error_msg()."\n");
	exit(2);
}
$aMissing = [];
array_walk_recursive($aIn, static function (mixed &$v) use (&$aMissing): void {
	if (is_string($v) && preg_match('/^env:(SECRET_[A-Z0-9_]+)$/', $v, $m)) {
		$v = getenv($m[1]);
		if ($v === false || $v === '') {
			$aMissing[] = $m[1];
			$v = '';
		}
	}
});
if ($aMissing !== []) {
	fwrite(STDERR, 'Secrets absents de secrets.env : '.implode(', ', array_unique($aMissing)).". Ajoutez-les avec « itilctl set NOM », puis relancez.\n");
	exit(2);
}

/** Organisation, équipe ou service retrouvé par son nom, créé au besoin */
$fnNamed = static function (string $sClass, string $sName, array $aValues = []): int {
	$sName = trim($sName);
	$sName !== '' || throw new UserError("Nom vide ($sClass).");
	$o = Db::One("SELECT $sClass WHERE name = :n", ['n' => $sName]);
	if ($o === null) {
		$o = MetaModel::NewObject($sClass, ['name' => $sName] + $aValues);
		$o->DBInsert();
	}

	return (int) $o->GetKey();
};
$iOrg = 0;
$fnOrg = static function (?string $sName) use (&$iOrg, $fnNamed): int {
	if ($sName !== null && $sName !== '') {
		return $fnNamed('Organization', $sName);
	}
	if ($iOrg === 0) {
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT Organization WHERE status = 'active'"), ['id' => true]);
		$iOrg = (int) ($oSet->Fetch()?->GetKey() ?? throw new UserError('Aucune organisation : renseignez « organisation ».'));
	}

	return $iOrg;
};
/** Remplace les noms d'organisation et d'équipe par leurs identifiants, et retrouve l'élément déjà enregistré */
$fnReady = static function (array $a, array $aKnown) use ($fnOrg, $fnNamed): array {
	$a['org_id'] = $fnOrg($a['organisation'] ?? null);
	if (($a['equipe'] ?? '') !== '') {
		$a['team_id'] = $fnNamed('Team', $a['equipe'], ['org_id' => $a['org_id']]);
	}
	foreach ($aKnown as $sId => $b) {
		if (($b['label'] ?? null) === ($a['label'] ?? null)) {
			$a['id'] = (string) $sId;
		}
	}

	return $a;
};
$fnNew = static fn (string $sWhat, string $sToken) => print("    jeton de « $sWhat », montré une seule fois : $sToken\n");

// L'ordre compte : organisation et équipes d'abord, les autres réglages les citent
$aSteps = [
	'organisation' => static function (array|string $a) use (&$iOrg): string {
		$a = is_string($a) ? ['nom' => $a] : $a;
		$sName = trim((string) ($a['nom'] ?? ''));
		$sName !== '' || throw new UserError('Indiquez « nom ».');
		$o = Db::One('SELECT Organization WHERE name = :n', ['n' => $sName]);
		// L'organisation livrée d'origine prend le nom de l'entreprise, au lieu de rester vide à côté d'elle
		$o ??= ItilSuite\Ui::Count('SELECT Organization') === 1 && ItilSuite\Ui::Count('SELECT Ticket') === 0 ? Db::One('SELECT Organization') : null;
		$o ??= MetaModel::NewObject('Organization');
		$o->Set('name', $sName);
		isset($a['code']) && $o->Set('code', (string) $a['code']);
		$o->DBWrite();
		$iOrg = (int) $o->GetKey();

		return $sName;
	},
	'equipes' => static function (array $aTeams) use ($fnOrg, $fnNamed): string {
		foreach ($aTeams as $t) {
			$t = is_string($t) ? ['nom' => $t] : $t;
			$iTeam = $fnNamed('Team', (string) ($t['nom'] ?? ''), ['org_id' => $fnOrg($t['organisation'] ?? null)]);
			if (($t['email'] ?? '') !== '') {
				$o = MetaModel::GetObject('Team', $iTeam, true, true);
				$o->Set('email', (string) $t['email']);
				$o->DBWrite();
			}
		}

		return count($aTeams).' équipe(s)';
	},
	'marque' => static function (array $a): string {
		$aStore = ItilBrand::Store();
		$aStore['profiles']['default']['values'] = $a + $aStore['profiles']['default']['values'];
		ItilSuite\WhiteLabel\BrandStore::Save($aStore['profiles'], (int) $aStore['revision'], 'itilctl apply');

		return (string) ($a['name'] ?? 'couleurs et textes');
	},
	'messagerie' => static function (array $a): string {
		ItilSuite\Notify\MailStore::Save($a + ['port' => 587, 'security' => 'tls', 'from_label' => ItilBrand::Name()]);

		return $a['host'].', expéditeur '.$a['from'];
	},
	'annuaires' => static function (array $aList) use ($fnReady): string {
		foreach ($aList as $a) {
			$aKnown = ItilSuite\Directory\DirectoryStore::All();
			$a = $fnReady($a, $aKnown);
			ItilSuite\Directory\DirectoryStore::Save($a + ($aKnown[$a['id'] ?? ''] ?? []), $a['id'] ?? '');
		}

		return count($aList).' annuaire(s)';
	},
	'connexion_unique' => static function (array $aList) use ($fnReady): string {
		foreach ($aList as $a) {
			$b = ItilSuite\Sso\Sso::Check($fnReady($a, ItilSuite\Sso\Sso::Store()->All()));
			ItilSuite\Sso\Sso::Discover($b['issuer'], true);
			ItilSuite\Sso\Sso::Store()->Save($b);
		}

		return count($aList).' fournisseur(s)';
	},
	'boites_mail' => static function (array $aList) use ($fnReady): string {
		foreach ($aList as $a) {
			ItilSuite\Inbox\Inbox::Store()->Save(ItilSuite\Inbox\Inbox::Check($fnReady($a, ItilSuite\Inbox\Inbox::Store()->All())));
		}

		return count($aList).' boîte(s)';
	},
	'supervision' => static function (array $aList) use ($fnReady, $fnNew): string {
		foreach ($aList as $a) {
			$sToken = ItilSuite\Monitoring\Monitoring::SaveSource($fnReady($a, ItilSuite\Monitoring\Monitoring::Store()->All()))['token'];
			$sToken === null || $fnNew($a['label'], $sToken);
		}

		return count($aList).' source(s)';
	},
	'agents' => static function (array $aList) use ($fnReady, $fnNew): string {
		foreach ($aList as $a) {
			$a = $fnReady(is_string($a) ? ['label' => $a] : $a, ItilSuite\Inventory\Inventory::Keys()->All());
			isset($a['id']) || $fnNew($a['label'], ItilSuite\Inventory\Inventory::CreateKey($a['label'], $a['org_id'])['token']);
		}

		return count($aList).' clé(s) d\'installation';
	},
	'failles' => static function (array|bool $a) use ($fnReady): string {
		$a = is_array($a) ? $a : ['flaws' => $a];
		ItilSuite\Inventory\Inventory::SaveSettings($fnReady($a, []) + ['flaws' => true] + ItilSuite\Inventory\Inventory::Settings());

		return ($a['flaws'] ?? true) ? 'recherche chaque jour' : 'arrêtée';
	},
	'decouverte' => static function (array $a): string {
		ItilSuite\Discovery\Settings::Save($a + ItilSuite\Discovery\Settings::All());

		return 'réglée';
	},
	'etat_des_services' => static function (array $a): string {
		ItilSuite\Services\Notices::SaveSettings(['components' => $a['services'] ?? ItilSuite\Services\Notices::Settings()['components'], 'public' => $a['public'] ?? ItilSuite\Services\Notices::Settings()['public']]);

		return count($a['services'] ?? []).' service(s)';
	},
	'satisfaction' => static function (array|bool $a): string {
		ItilSuite\Services\Satisfaction::SaveSettings((is_array($a) ? $a + ['ask' => true] : ['ask' => $a]) + ItilSuite\Services\Satisfaction::Settings());

		return 'réglée';
	},
	'rapports' => static function (array $aList) use ($fnReady): string {
		foreach ($aList as $a) {
			$a = $fnReady($a, ItilSuite\Reports\Report::Store()->All());
			$a['org_id'] = ($a['organisation'] ?? '') === '' ? 0 : $a['org_id'];
			ItilSuite\Reports\Report::Store()->Save(ItilSuite\Reports\Report::Check($a));
		}

		return count($aList).' envoi(s)';
	},
];

$aUnknown = array_filter(array_keys($aIn), static fn ($k) => !isset($aSteps[$k]) && !str_starts_with((string) $k, '_'));
if ($aUnknown !== []) {
	fwrite(STDERR, 'Rubriques inconnues : '.implode(', ', $aUnknown).'. Admises : '.implode(', ', array_keys($aSteps)).".\n");
	exit(2);
}
$iFailed = 0;
foreach ($aSteps as $sKey => $fnStep) {
	if (!array_key_exists($sKey, $aIn)) {
		continue;
	}
	try {
		$sText = $fnStep($aIn[$sKey]);
		echo "  ✓ $sKey : $sText\n";
	} catch (Throwable $e) {
		// Un serveur injoignable ne doit pas empêcher d'appliquer le reste
		$iFailed++;
		echo "  ✗ $sKey : ".$e->getMessage()."\n";
		$e instanceof UserError || IssueLog::Error("itilctl apply, $sKey : ".$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
	}
}
exit($iFailed === 0 ? 0 : 1);
