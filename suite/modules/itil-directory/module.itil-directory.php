<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-directory/1.0.0',
	[
		'label' => 'Suite : annuaire LDAP et Active Directory',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'authent-ldap/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/LdapClient.php', 'src/DirectoryStore.php', 'src/DirectorySync.php', 'src/DirectoryLogin.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [
			'servers' => [],
		],
	]
);
