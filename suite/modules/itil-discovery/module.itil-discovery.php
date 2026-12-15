<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-discovery/1.0.0',
	[
		'label' => 'Suite : découverte du réseau et des actifs',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itop-config-mgmt/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Settings.php', 'src/Classifier.php', 'src/Reconciler.php', 'src/Planner.php', 'src/DiscoveryProcess.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => ['collector.php'], // protégé par le jeton du collecteur
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [
			'enabled' => false,
		],
	]
);
