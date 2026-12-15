<?php

/** Crée, supprime ou vérifie une organisation témoin. Usage : php fixture.php create|delete|check <nom> */

declare(strict_types=1);

require_once '/opt/itil/deploy/php/account.php';

[, $sAction, $sName] = $argv;
$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT Organization WHERE name = :name'), [], ['name' => $sName]);
$oOrg = $oSet->Fetch();
CMDBObject::SetTrackInfo('Test de bout en bout');
switch ($sAction) {
	case 'create':
		$iId = MetaModel::NewObject('Organization', ['name' => $sName])->DBInsert();
		// Pièce jointe de 20 Mo : dépasse la limite par défaut des outils d'export
		MetaModel::NewObject('Attachment', [
			'item_class' => 'Organization', 'item_id' => $iId, 'contents' => new ormDocument(random_bytes(20 << 20), 'application/octet-stream', 'temoin.bin'),
		])->DBInsert();
		break;
	case 'delete':
		$oOrg->DBDelete();
		break;
	case 'check':
		if ($oOrg === null) {
			echo "absent\n";
			break;
		}
		$oFiles = new DBObjectSet(DBObjectSearch::FromOQL('SELECT Attachment WHERE item_class = "Organization" AND item_id = :id'), [], ['id' => $oOrg->GetKey()]);
		echo strlen((string) $oFiles->Fetch()?->Get('contents')->GetData()) === 20 << 20 ? "present\n" : "incomplet\n";
		break;
	default:
		exit(2);
}
