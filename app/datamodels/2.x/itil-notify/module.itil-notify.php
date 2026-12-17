<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-notify/1.0.0',
	[
		'label' => 'Suite : messagerie, alertes et notifications',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'combodo-webhook-integration/1.4.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/SmtpProbe.php', 'src/MailStore.php', 'src/AlertCatalog.php', 'src/AlertBuilder.php', 'src/DelayProcess.php', 'src/AgentReply.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
