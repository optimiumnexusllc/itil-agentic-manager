<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-automation/1.0.0',
	[
		'label' => 'Suite : actions automatisées avec approbation',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-directory/1.0.0', 'itop-tickets/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Automation.php', 'src/Runner.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
