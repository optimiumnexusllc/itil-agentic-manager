<?php

use ItilSuite\Request\Catalog;
use ItilSuite\Request\Submission;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
LoginWebPage::DoLoginEx(); // portail et console
$bPortal = UserRights::IsPortalUser();
$oMe = UserRights::GetContactObject();
$oMe = $oMe instanceof Person ? $oMe : null;

/** Demandeur : soi-même, ou une autre personne pour un agent qui a le droit de créer des demandes */
$fnCaller = static function (array $a) use ($oMe, $bPortal): Person {
	$iFor = (int) ($a['caller'] ?? 0);
	if ($iFor > 0 && ($oMe === null || $iFor !== (int) $oMe->GetKey())) {
		if ($bPortal || UserRights::IsActionAllowed('UserRequest', UR_ACTION_MODIFY) === UR_ALLOWED_NO) {
			throw new UserError(Ui::T('Vous ne pouvez demander que pour vous-même.', 'You can only request for yourself.'));
		}

		return MetaModel::GetObject('Person', $iFor, false) ?? throw new UserError(Ui::T('Personne introuvable.', 'Person not found.'));
	}

	return $oMe ?? throw new UserError(Ui::T('Votre compte n\'est relié à aucune fiche de personne : demandez à un administrateur de le faire.', 'Your account is not linked to a person: ask an administrator to do it.'));
};
$fnState = static function (Person $oCaller): array {
	return ['caller' => ['id' => (int) $oCaller->GetKey(), 'name' => $oCaller->GetRawName(), 'org' => $oCaller->Get('org_name')], 'catalog' => array_values(Catalog::ForOrg((int) $oCaller->Get('org_id'))), 'equipment' => Catalog::Equipment((int) $oCaller->GetKey()), 'recent' => Catalog::Recent((int) $oCaller->GetKey())];
};
// Les fichiers arrivent en formulaire classique : même jeton, même réponse que les autres actions
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['payload'])) {
	$aPayload = json_decode((string) $_POST['payload'], true);
	$aFiles = [];
	foreach ((array) ($_FILES['files']['name'] ?? []) as $i => $sName) {
		$aFiles[] = ['name' => (string) $sName, 'tmp_name' => (string) $_FILES['files']['tmp_name'][$i], 'error' => (int) $_FILES['files']['error'][$i], 'size' => (int) $_FILES['files']['size'][$i]];
	}
	Ui::HandleActions(['create' => static fn () => Catalog::Ticket(Submission::Create(is_array($aPayload) ? $aPayload : [], $fnCaller(is_array($aPayload) ? $aPayload : []), $aFiles))], 'create');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === [] && str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/')) {
	// PHP vide le formulaire quand il dépasse la taille admise
	http_response_code(413);
	exit;
}
Ui::HandleActions([
	'state' => static fn (array $a) => $fnState($fnCaller($a)),
	'suggest' => static function (array $a) use ($fnCaller): array {
		$oCaller = $fnCaller($a);

		return Catalog::Suggest(mb_substr((string) ($a['text'] ?? ''), 0, 2000), Catalog::ForOrg((int) $oCaller->Get('org_id')), (int) $oCaller->GetKey());
	},
	'questions' => static fn (array $a) => isset(Catalog::ForOrg((int) $fnCaller($a)->Get('org_id'))[(int) ($a['category'] ?? 0)]) ? Catalog::Questions((int) $a['category']) : [],
	'people' => static function (array $a) use ($bPortal): array {
		if ($bPortal) {
			throw new UserError(Ui::T('Action réservée aux agents.', 'Agents only.'));
		}
		$oSearch = DBObjectSearch::FromOQL("SELECT Person WHERE status = 'active'");
		$oSearch->AddCondition('friendlyname', mb_substr(trim((string) ($a['text'] ?? '')), 0, 80), 'Contains');
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit(12);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'detail' => trim($o->Get('org_name').' '.$o->Get('email'))];
		}

		return $aOut;
	},
	'starter' => static function (): int {
		return UserRights::IsAdministrator() ? Catalog::CreateStarter() : throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
	},
	'open' => static function (array $a): int {
		return UserRights::IsAdministrator() ? Catalog::Open((array) ($a['orgs'] ?? [])) : throw new UserError(Ui::T('Action réservée aux administrateurs.', 'Administrators only.'));
	},
]);
$aBoot = ['me' => $oMe === null ? null : $fnState($oMe), 'portal' => $bPortal, 'admin' => UserRights::IsAdministrator(), 'empty' => Ui::Count('SELECT Service') === 0, 'closed' => !$bPortal && UserRights::IsAdministrator() && Ui::Count('SELECT Service') > 0 ? (object) Catalog::Closed() : null, 'max_files' => Submission::MAX_FILES, 'max_size' => Submission::MAX_SIZE, 'max_total' => Submission::MAX_TOTAL, 'url' => Ui::PageUrl('itil-request', 'index.php'),
	'home' => $bPortal ? utils::GetAbsoluteUrlModulePage('itop-portal', 'index.php', ['portal_id' => 'itop-portal']) : utils::GetAbsoluteUrlAppRoot().'pages/UI.php'];
if (!$bPortal) {
	Ui::Page(Ui::T('Nouvelle demande', 'New request'), Ui::T('Décrivez le besoin avec vos mots, pour vous ou pour quelqu\'un.', 'Describe the need in your own words, for yourself or someone.'), '<div id="its-request"></div>', 'itil-request', 'assets/request.js', $aBoot);
	exit;
}
// Les utilisateurs du portail n'ont pas accès à la console : la page a son propre cadre, aux couleurs de la marque
$aBoot += ['token' => Ui::Token(), 'fr' => str_starts_with(Dict::GetUserLanguage(), 'FR'), 'root' => utils::GetAbsoluteUrlAppRoot()];
$e = Ui::E(...);
$sRoot = utils::GetAbsoluteUrlAppRoot();
$sLogo = ItilBrand::AssetUrl('login_logo') !== null ? $sRoot.ItilBrand::AssetUrl('login_logo') : Combodo\iTop\Application\Branding::GetLoginLogoAbsoluteUrl();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: SAMEORIGIN');
?>
<!DOCTYPE html>
<html lang="<?= $aBoot['fr'] ? 'fr' : 'en' ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= $e(Ui::T('Nouvelle demande', 'New request').' - '.ItilBrand::Name()) ?></title>
	<link rel="icon" href="<?= $e(Combodo\iTop\Application\Branding::GetMainFavIconAbsoluteUrl()) ?>">
	<link rel="stylesheet" href="<?= $e($sRoot) ?>css/font-awesome/css/all.min.css">
	<link rel="stylesheet" href="<?= $e(Ui::ModuleUrl('itil-suite-base', 'assets/suite.css')) ?>">
	<link rel="stylesheet" href="<?= $e($sRoot.'pages/brand.php?a=css&s=portal&v='.ItilBrand::Revision()) ?>">
</head>
<body class="req-standalone">
	<header class="req-top"><a href="<?= $e($aBoot['home']) ?>"><img src="<?= $e($sLogo) ?>" alt="<?= $e(ItilBrand::Name()) ?>"></a><nav><a href="<?= $e($aBoot['home']) ?>"><?= $e(Ui::T('Mes demandes', 'My requests')) ?></a><a href="<?= $e($sRoot) ?>pages/logoff.php?portal=1"><?= $e(Ui::T('Se déconnecter', 'Log off')) ?></a></nav></header>
	<main class="its-page"><div id="its-request"></div></main>
	<script>window.ITS=<?= json_encode($aBoot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
	<script src="<?= $e(Ui::ModuleUrl('itil-suite-base', 'assets/suite.js')) ?>"></script>
	<script src="<?= $e(Ui::ModuleUrl('itil-request', 'assets/request.js')) ?>"></script>
</body>
</html>
