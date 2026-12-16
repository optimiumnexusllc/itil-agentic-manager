<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-sso/1.0.0',
	[
		'label' => 'Suite : connexion unique (OpenID Connect)',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'authent-external/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Sso.php', 'src/SsoLogin.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => ['start.php', 'callback.php'], // avant connexion, par nature
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
