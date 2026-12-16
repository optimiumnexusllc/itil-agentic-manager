<?php

/** Inscription des agents et réception de leurs relevés */

use ItilSuite\Endpoint;
use ItilSuite\Inventory\Inventory;

require_once APPROOT.'application/startup.inc.php';
Endpoint::Run(Inventory::Authenticate(...), Inventory::Handle(...), 'Agent d\'inventaire', 8388608);
