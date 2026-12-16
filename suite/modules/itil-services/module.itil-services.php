<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-services/1.0.0',
	[
		'label' => 'Suite : état des services, satisfaction, Teams',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-request/1.0.0', 'itop-request-mgmt-itil/3.3.0', 'itop-incident-mgmt-itil/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Notices.php', 'src/Satisfaction.php', 'src/Teams.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => ['status.php', 'answer.php', 'teams.php'], // page d'état si publique, lien signé, message signé
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
