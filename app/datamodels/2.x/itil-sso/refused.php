<?php

/** Incluse par start.php et callback.php : $e porte un message destiné à la personne */

use ItilSuite\Ui;

defined('APPROOT') && isset($e) || exit;
http_response_code(403);
?>
<!DOCTYPE html>
<html lang="<?= Ui::T('fr', 'en') ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title><?= Ui::T('Connexion refusée', 'Sign-in refused') ?></title>
<style>body{font:16px/1.5 system-ui,sans-serif;max-width:34em;margin:18vh auto;padding:0 24px;color:#12292d}a{color:#0b7a75}</style></head>
<body><h1><?= Ui::T('Connexion refusée', 'Sign-in refused') ?></h1><p><?= Ui::E($e->getMessage()) ?></p><p><a href="<?= Ui::E(utils::GetAbsoluteUrlAppRoot()) ?>"><?= Ui::T('Retour à la page de connexion', 'Back to the login page') ?></a></p></body></html>
