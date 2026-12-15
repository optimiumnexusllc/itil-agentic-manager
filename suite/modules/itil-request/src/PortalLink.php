<?php

namespace ItilSuite\Request;

use AbstractPortalUIExtension;
use ItilSuite\Ui;
use Symfony\Component\DependencyInjection\Container;

/** Le bouton « Nouvelle demande » du portail mène à la page de la suite */
class PortalLink extends AbstractPortalUIExtension
{
	public function GetJSInline(Container $oContainer)
	{
		if (!\ItilSuite\Config::Get('itil-request', 'portal', true)) {
			return null;
		}
		$sUrl = json_encode(Ui::PageUrl('itil-request', 'index.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES);

		return <<<JS
document.addEventListener('click', function (event) {
	// Capture : le portail ouvre sinon sa propre page, ou une fenêtre
	var link = event.target.closest('a[href*="/browse/services"], [data-brick-id="services"] a');
	if (!link || event.ctrlKey || event.metaKey || location.search.indexOf('classic=1') !== -1) return;
	event.preventDefault();
	event.stopPropagation();
	location.href = $sUrl;
}, true);
JS;
	}
}
