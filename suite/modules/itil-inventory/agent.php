<?php

/** Téléchargement des agents : scripts publics, sans secret */

$sFile = ($_GET['platform'] ?? '') === 'windows' ? 'agent.ps1' : 'agent.sh';
header('Content-Type: text/plain; charset=utf-8');
header("Content-Disposition: attachment; filename=\"itil-$sFile\"");
header('X-Content-Type-Options: nosniff');
readfile(__DIR__."/agents/$sFile");
