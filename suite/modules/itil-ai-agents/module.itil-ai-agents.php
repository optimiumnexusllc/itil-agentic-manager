<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-ai-agents/1.0.0',
	[
		'label' => 'Suite : agents IA',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itop-service-mgmt/3.3.0||itop-service-mgmt-provider/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Llm.php', 'src/DocumentText.php', 'src/Knowledge.php', 'src/Agents.php', 'src/AgentProcess.php', 'src/TicketPanel.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [
			'enabled' => false,
			'provider' => 'ollama',
			'url' => 'http://ollama:11434',
			'model' => 'qwen3:4b',
			'embed_model' => 'bge-m3',
		],
	]
);
