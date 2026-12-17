<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-inbox/1.0.0',
	[
		'label' => 'Suite : tickets depuis la messagerie',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-request/1.0.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/People.php', 'src/Content.php', 'src/Inbox.php', 'src/InboxProcess.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
