<?php

/** Contrôle interne pour « itilctl check » : une ligne par sujet, état, sujet et texte séparés par des tabulations. */

declare(strict_types=1);

require_once '/opt/itil/deploy/php/account.php';

use ItilSuite\Db;
use ItilSuite\Ui;

$fnLine = static fn (string $sState, string $sTopic, string $s) => print("$sState\t$sTopic\t".strtr($s, "\t\r\n", '   ')."\n");
$fnAge = static fn (string $sDate) => time() - (int) strtotime($sDate);

$a = CMDBSource::QueryToArray('SELECT MAX(latest_run_date) AS d FROM '.MetaModel::DBGetTable('BackgroundTask'));
$iAge = $fnAge((string) ($a[0]['d'] ?? ''));
$iAge < 1800 ? $fnLine('ok', 'Automatismes', 'dernier passage il y a '.intdiv($iAge, 60).' min') : $fnLine('defaut', 'Automatismes', 'le planificateur ne passe plus : itilctl restart');

$aMail = ItilSuite\Notify\MailStore::ForUi();
$aMail['ready'] ? $fnLine('ok', 'E-mails', $aMail['host'].', expéditeur '.$aMail['from']) : $fnLine('avis', 'E-mails', 'serveur non réglé : Configuration > Notifications et alertes');

$iAlive = Ui::Count("SELECT DiscoveryCollector WHERE status = 'active' AND last_seen > :d", ['d' => date('Y-m-d H:i:s', time() - 900)]);
$iAll = Ui::Count("SELECT DiscoveryCollector WHERE status = 'active' AND host != 'itil-inventory'");
if (ItilSuite\Discovery\Settings::All()['enabled']) {
	// Le premier rapport d'un collecteur tout juste lancé peut prendre une minute
	$iAll === 0 || $iAlive >= 1 ? $fnLine('ok', 'Découverte', $iAll.' collecteur(s), '.Ui::Count('SELECT DiscoveredAsset').' actif(s)') : $fnLine('avis', 'Découverte', 'aucun collecteur ne répond : itilctl discovery logs');
}
$iFailed = Ui::Count("SELECT InboxMessage WHERE outcome = 'failed' AND processed_at > :d", ['d' => date('Y-m-d H:i:s', time() - 86400)]);
$iFailed === 0 || $fnLine('avis', 'Messages reçus', "$iFailed en échec depuis hier : Configuration > E-mails vers tickets");
