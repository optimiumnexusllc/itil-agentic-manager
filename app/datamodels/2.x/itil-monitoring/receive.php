<?php

/** Réception des alertes : un jeton par source, pas de session */

use ItilSuite\Endpoint;
use ItilSuite\Monitoring\Monitoring;

require_once APPROOT.'application/startup.inc.php';
Endpoint::Run(Monitoring::Authenticate(...), Monitoring::Receive(...), 'Supervision', 4194304);
