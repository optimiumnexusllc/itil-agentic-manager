<?php

namespace ItilSuite;

use AbstractPageUIBlockExtension;
use Combodo\iTop\Application\UI\Base\Component\Html\Html;
use iBackofficeLinkedStylesheetsExtension;
use iBackupExtraFilesExtension;
use iLoginUIExtension;
use ItilBrand;
use LoginBlockExtension;
use LoginTwigContext;
use utils;

/** Habillage de la console */
class ConsoleTheme extends AbstractPageUIBlockExtension implements iBackofficeLinkedStylesheetsExtension
{
	public function GetLinkedStylesheetsAbsUrls(): array
	{
		return [Ui::ModuleUrl('itil-suite-base', 'assets/suite.css'), utils::GetAbsoluteUrlAppRoot().'pages/brand.php?a=css&s=console&v='.ItilBrand::Revision()];
	}

	public function GetBannerBlock()
	{
		$aBanner = ItilBrand::Banner('console');

		return $aBanner === null ? null : new Html('<div class="its-banner its-'.Ui::E($aBanner['level']).'" role="status">'.nl2br(Ui::E($aBanner['text'])).'</div>');
	}
}

/** Page de connexion : panneau illustré et feuille de style de la marque */
class LoginTheme implements iLoginUIExtension
{
	public function ListSupportedLoginModes()
	{
		return ['before'];
	}

	public function GetTwigContext()
	{
		$v = ItilBrand::Values();
		$oContext = new LoginTwigContext();
		$oContext->SetLoaderPath(APPROOT.'env-'.utils::GetCurrentEnvironment().'/itil-suite-base/templates');
		$oContext->AddBlockExtension('login_header', new LoginBlockExtension('its-login-art.html.twig', [
			'layout' => $v['login_layout'],
			'image' => ItilBrand::AssetUrl('login_background') !== null,
			'title' => $v['login_title'] !== '' ? $v['login_title'] : Ui::T('Le service avance, même quand personne ne regarde.', 'Service keeps moving, even when nobody is watching.'),
			'message' => $v['login_message'] !== '' ? $v['login_message'] : ($v['tagline'] !== '' ? $v['tagline'] : Ui::T('Demandes, incidents, changements et actifs, suivis par vos équipes et leurs agents.', 'Requests, incidents, changes and assets, handled by your teams and their agents.')),
			'banner' => ItilBrand::Banner('login'),
			'support' => array_values(array_filter([$v['support_email'], $v['support_phone']])),
			'footer' => $v['footer'],
		]));
		$oContext->AddCSSFile(Ui::ModuleUrl('itil-suite-base', 'assets/login.css'));
		$oContext->AddCSSFile(utils::GetAbsoluteUrlAppRoot().'pages/brand.php?a=css&s=login&v='.ItilBrand::Revision());

		return $oContext;
	}
}

/** Les réglages et images de la suite font partie des sauvegardes */
class SuiteBackup implements iBackupExtraFilesExtension
{
	public function GetExtraFilesRelPaths(): array
	{
		return is_dir(ItilBrand::Dir()) ? ['data/itil-suite'] : [];
	}
}
