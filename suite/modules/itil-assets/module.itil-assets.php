<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-assets/1.0.0',
	[
		'label' => 'Suite : étiquettes, prêts, stock et inventaire physique',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itop-config-mgmt/3.3.0', 'itop-request-mgmt-itil/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Assets.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
