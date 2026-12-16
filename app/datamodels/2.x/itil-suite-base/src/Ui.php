<?php

namespace ItilSuite;

use Combodo\iTop\Application\Helper\Session;
use Combodo\iTop\Application\WebPage\iTopWebPage;
use Dict;
use Exception;
use IssueLog;
use LoginWebPage;
use MetaModel;
use UserRights;
use utils;

/** Outils communs aux pages de la suite : mise en page, textes, appels JSON protégés. */
class Ui
{
	/** Texte français ou anglais selon la langue de l'utilisateur */
	public static function T(string $sFr, string $sEn): string
	{
		return \ItilBrand::Text(str_starts_with(Dict::GetUserLanguage(), 'FR') ? $sFr : $sEn);
	}

	public static function E(mixed $value): string
	{
		return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
	}

	public static function ModuleUrl(string $sModule, string $sPath): string
	{
		$sFile = APPROOT.'env-'.utils::GetCurrentEnvironment()."/$sModule/$sPath";

		return utils::GetAbsoluteUrlModulesRoot()."$sModule/$sPath?v=".(@filemtime($sFile) ?: 0);
	}

	public static function PageUrl(string $sModule, string $sPage): string
	{
		return utils::GetAbsoluteUrlModulePage($sModule, $sPage);
	}

	public static function Token(): string
	{
		$sToken = Session::Get('itil_suite_token');
		if (!is_string($sToken) || $sToken === '') {
			$sToken = bin2hex(random_bytes(24));
			Session::Set('itil_suite_token', $sToken);
		}

		return $sToken;
	}

	/**
	 * Répond à un appel JSON et termine, ou rend la main si la requête demande la page elle-même.
	 *
	 * @param array<string, callable(array): mixed> $aActions
	 * @param string|null $sForced action d'un envoi de fichiers, dont le corps n'est pas du JSON
	 */
	public static function HandleActions(array $aActions, ?string $sForced = null): void
	{
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			return;
		}
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		try {
			if (!hash_equals(self::Token(), (string) ($_SERVER['HTTP_X_ITS_TOKEN'] ?? ''))) {
				http_response_code(403);
				throw new UserError(self::T('Session expirée : rechargez la page.', 'Session expired: reload the page.'));
			}
			$aIn = $sForced === null ? json_decode(file_get_contents('php://input'), true) : ['action' => $sForced];
			$aIn = is_array($aIn) ? $aIn : [];
			$sAction = (string) ($aIn['action'] ?? '');
			if (!isset($aActions[$sAction])) {
				http_response_code(400);
				throw new UserError("Action inconnue : $sAction");
			}
			echo json_encode(['ok' => true, 'data' => $aActions[$sAction]($aIn)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
		} catch (UserError $e) {
			echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
		} catch (\Throwable $e) {
			http_response_code(500);
			IssueLog::Error('itil-suite : '.$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
			echo json_encode(['ok' => false, 'error' => self::T('Erreur interne, voir le journal de l\'application.', 'Internal error, see the application log.')], JSON_UNESCAPED_UNICODE);
		}
		exit;
	}

	public static function RequireAdmin(): void
	{
		LoginWebPage::DoLogin();
		if (!UserRights::IsAdministrator()) {
			http_response_code(403);
			die(self::T('Page réservée aux administrateurs.', 'Administrators only.'));
		}
	}

	/** Affiche une page de la console. $aBoot est transmis au script de la page dans window.ITS */
	public static function Page(string $sTitle, string $sIntro, string $sHtml, string $sModule, string $sScript, array $aBoot = []): void
	{
		$oPage = new iTopWebPage($sTitle);
		$oPage->LinkScriptFromURI(self::ModuleUrl('itil-suite-base', 'assets/suite.js'));
		$aBoot += ['token' => self::Token(), 'fr' => str_starts_with(Dict::GetUserLanguage(), 'FR'), 'root' => utils::GetAbsoluteUrlAppRoot()];
		$sJson = json_encode($aBoot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE);
		$oPage->add("<script>window.ITS=$sJson;</script>");
		$oPage->LinkScriptFromURI(self::ModuleUrl($sModule, $sScript));
		$oPage->add('<div class="its-page"><header class="its-head"><h1>'.self::E($sTitle).'</h1><p>'.self::E($sIntro).'</p></header>'.$sHtml.'</div>');
		$oPage->output();
	}

	/**
	 * Page hors console : portail, mobile, pages publiques. Elle a son propre cadre, aux couleurs de la marque, et s'installe sur un téléphone.
	 *
	 * @param array<string, string> $aNav adresse => libellé
	 */
	public static function Standalone(string $sTitle, string $sModule, string $sScript, array $aBoot, array $aNav = [], string $sHtml = '<div id="its-app"></div>', bool $bLogged = true): void
	{
		$sRoot = utils::GetAbsoluteUrlAppRoot();
		$bFr = str_starts_with(Dict::GetUserLanguage(), 'FR');
		$aBoot += ['token' => $bLogged ? self::Token() : '', 'fr' => $bFr, 'root' => $sRoot];
		$sLogo = \ItilBrand::AssetUrl('login_logo') !== null ? $sRoot.\ItilBrand::AssetUrl('login_logo') : \Combodo\iTop\Application\Branding::GetLoginLogoAbsoluteUrl();
		$sHome = (string) (array_key_first($aNav) ?? $sRoot);
		if ($bLogged) {
			$aNav[$sRoot.'pages/logoff.php'.(UserRights::IsPortalUser() ? '?portal=1' : '')] = self::T('Se déconnecter', 'Log off');
		}
		$sNav = implode('', array_map(static fn ($sUrl, $sLabel) => '<a href="'.self::E($sUrl).'">'.self::E($sLabel).'</a>', array_keys($aNav), $aNav));
		$sPwa = $bLogged ? '<link rel="manifest" href="'.self::E(self::PageUrl('itil-suite-base', 'app.php').'&f=manifest').'"><meta name="theme-color" content="#ffffff"><link rel="apple-touch-icon" href="'.self::E($sRoot).'images/app-icon-180.png">' : '';
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Frame-Options: SAMEORIGIN');
		echo '<!DOCTYPE html><html lang="'.($bFr ? 'fr' : 'en').'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.self::E($sTitle.' - '.\ItilBrand::Name()).'</title>'
			.'<link rel="icon" href="'.self::E(\Combodo\iTop\Application\Branding::GetMainFavIconAbsoluteUrl()).'"><link rel="stylesheet" href="'.self::E($sRoot).'css/font-awesome/css/all.min.css"><link rel="stylesheet" href="'.self::E(self::ModuleUrl('itil-suite-base', 'assets/suite.css')).'"><link rel="stylesheet" href="'.self::E($sRoot.'pages/brand.php?a=css&s=portal&v='.\ItilBrand::Revision()).'">'.$sPwa.'</head>'
			.'<body class="req-standalone"><header class="req-top"><a href="'.self::E($sHome).'"><img src="'.self::E($sLogo).'" alt="'.self::E(\ItilBrand::Name()).'"></a><nav>'.$sNav.'</nav></header><main class="its-page">'.$sHtml.'</main>'
			.'<script>window.ITS='.json_encode($aBoot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE).';'.($bLogged ? "if('serviceWorker' in navigator)navigator.serviceWorker.register(".json_encode(self::PageUrl('itil-suite-base', 'app.php').'&f=worker', JSON_UNESCAPED_SLASHES).").catch(()=>{});" : '').'</script>'
			.'<script src="'.self::E(self::ModuleUrl('itil-suite-base', 'assets/suite.js')).'"></script><script src="'.self::E(self::ModuleUrl($sModule, $sScript)).'"></script></body></html>';
	}

	public static function ObjectUrl(string $sClass, int|string $iKey): string
	{
		return utils::GetAbsoluteUrlAppRoot()."pages/UI.php?operation=details&class=$sClass&id=$iKey";
	}

	/** Les échéances calculées par iTop sont rendues en secondes, les autres dates en texte */
	public static function Timestamp(mixed $value): int
	{
		return is_numeric($value) ? (int) $value : (int) strtotime((string) $value);
	}

	/** Libellé de la valeur d'une énumération */
	public static function EnumLabel(\DBObject $oObj, string $sAttCode): string
	{
		return MetaModel::GetAttributeDef(get_class($oObj), $sAttCode)->GetValueLabel($oObj->Get($sAttCode));
	}

	/** Nombre de lignes d'une requête OQL, 0 si la classe n'est pas installée */
	public static function Count(string $sOql, array $aArgs = []): int
	{
		try {
			$oSearch = \DBObjectSearch::FromOQL($sOql);

			return (new \DBObjectSet($oSearch, [], $aArgs))->Count();
		} catch (Exception $e) {
			return 0;
		}
	}

	/** Champs liés à une date valide d'une classe */
	public static function IsDateAttribute(string $sClass, string $sAttCode): bool
	{
		return MetaModel::IsValidClass($sClass) && MetaModel::IsValidAttCode($sClass, $sAttCode)
			&& MetaModel::GetAttributeDef($sClass, $sAttCode) instanceof \AttributeDateTime;
	}
}

/** Erreur dont le message est destiné à l'utilisateur */
class UserError extends Exception
{
}
