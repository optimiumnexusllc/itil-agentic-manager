<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-suite-base/1.0.0',
	[
		'label' => 'Suite : socle et interface',
		'category' => 'business',
		'dependencies' => ['itop-config-mgmt/3.3.0', 'itop-tickets/3.3.0', 'itop-portal-base/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Ui.php', 'src/ListStore.php', 'src/Config.php', 'src/Mail.php', 'src/Pdf.php', 'src/Extensions.php', 'src/PortalExtension.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => ['app.php'], // manifeste et page hors ligne, sans donnée
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
