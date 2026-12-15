<?php

namespace ItilSuite;

use AbstractPortalUIExtension;
use ItilBrand;
use Symfony\Component\DependencyInjection\Container;
use utils;

/** Habillage du portail utilisateur */
class PortalTheme extends AbstractPortalUIExtension
{
	public function GetCSSFiles(Container $oContainer)
	{
		return [Ui::ModuleUrl('itil-suite-base', 'assets/portal.css'), utils::GetAbsoluteUrlAppRoot().'pages/brand.php?a=css&s=portal&v='.ItilBrand::Revision()];
	}

	public function GetMainContentHTML(Container $oContainer)
	{
		$aBanner = ItilBrand::Banner('portal');

		return $aBanner === null ? null : '<div class="its-banner its-'.Ui::E($aBanner['level']).'" role="status">'.nl2br(Ui::E($aBanner['text'])).'</div>';
	}
}
