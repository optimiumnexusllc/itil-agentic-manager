<?php

/** Réponse à la question de satisfaction : le lien signé suffit. Ouvrir le lien n'enregistre rien, un antivirus de messagerie l'ouvre aussi */

use ItilSuite\Services\Satisfaction;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$sError = '';
$bDone = false;
$iScore = max(0, min(5, (int) ($_POST['s'] ?? $_GET['s'] ?? 0)));
$iAnswer = (int) ($_GET['a'] ?? 0);
$sKey = (string) ($_GET['k'] ?? '');
try {
	$o = Satisfaction::Open($iAnswer, $sKey);
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		UserRights::Login('svc-scheduler');
		CMDBObject::SetTrackInfo('Satisfaction');
		Satisfaction::Answer($o, $iScore, (string) ($_POST['comment'] ?? ''));
		$bDone = true;
	}
	$oTicket = MetaModel::GetObject('Ticket', $o->Get('ticket_id'), false, true);
} catch (UserError $e) {
	$sError = $e->getMessage();
	http_response_code(400);
}
$aLabels = [1 => Ui::T('Très mal', 'Very badly'), 2 => Ui::T('Mal', 'Badly'), 3 => Ui::T('Moyen', 'So-so'), 4 => Ui::T('Bien', 'Well'), 5 => Ui::T('Très bien', 'Very well')];
?>
<!DOCTYPE html>
<html lang="<?= Ui::T('fr', 'en') ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title><?= Ui::T('Votre avis', 'Your feedback') ?></title>
<link rel="stylesheet" href="<?= Ui::E(Ui::ModuleUrl('itil-suite-base', 'assets/suite.css')) ?>"></head>
<body class="req-standalone"><main class="its-page sat-page">
<?php if ($sError !== '') { ?><h1><?= Ui::E($sError) ?></h1>
<?php } elseif ($bDone) { ?><h1><?= Ui::T('Merci, c\'est noté.', 'Thank you, noted.') ?></h1><p><?= $iScore <= Satisfaction::Settings()['alert'] ? Ui::T('Votre note est jointe à la demande, pour que l\'équipe la voie.', 'Your score is attached to the request, so the team sees it.') : Ui::T('Vous pouvez fermer cette page.', 'You can close this page.') ?></p>
<?php } else { ?><h1><?= Ui::T('Comment cela s\'est-il passé ?', 'How did it go?') ?></h1><p><?= Ui::E($oTicket?->Get('ref').' '.$oTicket?->Get('title')) ?></p>
<form method="post" action="<?= Ui::E(Ui::PageUrl('itil-services', 'answer.php')."&a=$iAnswer&k=$sKey") ?>">
<fieldset class="sat-scores"><legend class="its-sr"><?= Ui::T('Note', 'Score') ?></legend><?php foreach ($aLabels as $i => $sLabel) { ?><label><input type="radio" name="s" value="<?= $i ?>" required<?= $i === $iScore ? ' checked' : '' ?>><span><strong><?= $i ?></strong><?= Ui::E($sLabel) ?></span></label><?php } ?></fieldset>
<label for="c"><?= Ui::T('Quelque chose à ajouter ? (facultatif)', 'Anything to add? (optional)') ?></label><textarea id="c" name="comment" rows="4" maxlength="3000"></textarea>
<p><button class="its-btn its-btn-primary" type="submit"><?= Ui::T('Envoyer mon avis', 'Send my feedback') ?></button></p></form><?php } ?>
</main></body></html>
