<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-white-label/1.0.0',
	[
		'label' => 'Suite : marque blanche',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/BrandStore.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
