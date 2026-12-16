<?php

namespace ItilSuite\Request;

use CMDBObject;
use DBObject;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use ormDocument;

/** Enregistre une demande. Tout est contrôlé ici : la page n'est qu'une aide à la saisie */
class Submission
{
	public const MAX_FILES = 8;
	public const MAX_SIZE = 20 * 1024 * 1024;
	public const MAX_TOTAL = 60 * 1024 * 1024; // sous la limite de PHP (post_max_size)
	/** Formats qu'un navigateur ou un poste exécuterait : refusés même renommés dans une archive visible */
	private const BLOCKED = ['exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'ps1', 'vbs', 'js', 'jse', 'wsf', 'hta', 'jar', 'lnk', 'php', 'phtml', 'phar', 'html', 'htm', 'xhtml', 'svg', 'swf'];
	private const PER_HOUR = 30;

	public static function Create(array $a, DBObject $oCaller, array $aFiles): DBObject
	{
		$sDescription = trim((string) ($a['description'] ?? ''));
		mb_strlen($sDescription) >= 10 || throw new UserError(Ui::T('Décrivez votre besoin en quelques mots de plus.', 'Describe your need in a few more words.'));
		mb_strlen($sDescription) <= 20000 || throw new UserError(Ui::T('Description trop longue.', 'Description too long.'));
		foreach (['UserRequest', 'Incident'] as $sClass) {
			if (\UserRights::IsPortalUser() && Ui::Count("SELECT $sClass WHERE caller_id = :c AND start_date > :d", ['c' => $oCaller->GetKey(), 'd' => date('Y-m-d H:i:s', time() - 3600)]) >= self::PER_HOUR) {
				throw new UserError(Ui::T('Vous avez déjà envoyé beaucoup de demandes cette heure-ci. Appelez le support si c\'est urgent.', 'You already sent many requests this hour. Call support if this is urgent.'));
			}
		}
		$sTitle = trim((string) ($a['title'] ?? '')) ?: (preg_split('/(?<=[.!?])\s|\R/u', $sDescription)[0] ?? $sDescription);
		$aCatalog = Catalog::ForOrg((int) $oCaller->Get('org_id'));
		$iSub = (int) ($a['category'] ?? 0);
		$aSub = $iSub > 0 ? ($aCatalog[$iSub] ?? throw new UserError(Ui::T('Cette catégorie n\'est pas ouverte à votre organisation.', 'This category is not open to your organization.'))) : null;
		$sClass = $aSub['class'] ?? 'UserRequest';
		$sImpact = ['me' => '3', 'team' => '2', 'all' => '1'][(string) ($a['who'] ?? 'me')] ?? '3';
		$sUrgency = ['no' => '4', 'slow' => '3', 'blocked' => '2'][(string) ($a['blocked'] ?? 'no')] ?? '4';
		$sHtml = '<p>'.nl2br(Ui::E($sDescription)).'</p>'.self::Answers($aSub === null ? [] : Catalog::Questions($iSub), (array) ($a['answers'] ?? []));
		$oTicket = MetaModel::NewObject($sClass, ['org_id' => $oCaller->Get('org_id'), 'caller_id' => $oCaller->GetKey(), 'title' => mb_substr($sTitle, 0, 200), 'description' => $sHtml, 'impact' => $sImpact, 'urgency' => $sUrgency]);
		MetaModel::IsValidAttCode($sClass, 'origin') && isset((MetaModel::GetAllowedValues_att($sClass, 'origin') ?? [])['portal']) && $oTicket->Set('origin', 'portal');
		if ($aSub !== null) {
			$sClass === 'UserRequest' && $oTicket->Set('request_type', $aSub['incident'] ? 'incident' : 'service_request');
			$oTicket->Set('service_id', $aSub['service_id']);
			$oTicket->Set('servicesubcategory_id', $iSub);
		}
		$aAllowed = array_column(Catalog::Equipment((int) $oCaller->GetKey()), 'id');
		$aCis = array_values(array_intersect($aAllowed, array_map('intval', (array) ($a['equipment'] ?? []))));
		$aDocuments = self::Documents($aFiles); // contrôlés avant de créer quoi que ce soit
		CMDBObject::SetTrackInfo(\UserRights::GetUserFriendlyName().' ('.Ui::T('page de demande', 'request page').')');
		$oTicket->DBInsert();
		foreach ($aCis as $iCi) {
			MetaModel::NewObject('lnkFunctionalCIToTicket', ['functionalci_id' => $iCi, 'ticket_id' => $oTicket->GetKey()])->DBInsert();
		}
		foreach ($aDocuments as $oDocument) {
			self::Attach($oTicket, $oDocument, (int) $oCaller->GetKey());
		}

		return $oTicket;
	}

	private static function Answers(array $aQuestions, array $aAnswers): string
	{
		$sRows = '';
		foreach ($aQuestions as $q) {
			$s = mb_substr(trim((string) ($aAnswers[$q['id']] ?? '')), 0, 4000);
			if ($s === '') {
				!$q['required'] || throw new UserError(Ui::T("Répondez à la question : {$q['label']}", "Answer the question: {$q['label']}"));
				continue;
			}
			$bOk = match ($q['type']) {
				'choice' => in_array($s, $q['choices'], true), 'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1, 'number' => is_numeric($s), 'yesno' => in_array($s, ['yes', 'no'], true), default => true,
			};
			$bOk || throw new UserError(Ui::T("Réponse invalide : {$q['label']}", "Invalid answer: {$q['label']}"));
			$s = $q['type'] === 'yesno' ? ($s === 'yes' ? Ui::T('Oui', 'Yes') : Ui::T('Non', 'No')) : ($q['type'] === 'date' ? date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($s)) : $s);
			$sRows .= '<tr><td><strong>'.Ui::E($q['label']).'</strong></td><td>'.nl2br(Ui::E($s)).'</td></tr>';
		}

		return $sRows === '' ? '' : "<table><tbody>$sRows</tbody></table>";
	}

	/** @return ormDocument|null null si ce genre de fichier n'est pas admis */
	public static function Document(string $sName, string $sContent): ?ormDocument
	{
		if (in_array(strtolower(pathinfo($sName, PATHINFO_EXTENSION)), self::BLOCKED, true)) {
			return null;
		}
		$sType = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($sContent);
		// Le type vient du contenu : une page web renommée en image serait servie comme du texte
		$sType = in_array($sType, ['text/html', 'image/svg+xml', 'application/xhtml+xml', 'text/xml'], true) ? 'text/plain' : $sType;

		return new ormDocument($sContent, $sType, $sName);
	}

	public static function Attach(DBObject $oTicket, ormDocument $oDocument, int $iContact): void
	{
		$oAttachment = MetaModel::NewObject('Attachment', ['user_id' => \UserRights::GetUserId(), 'contact_id' => $iContact, 'creation_date' => time()]);
		$oAttachment->Set('contents', $oDocument);
		$oAttachment->SetItem($oTicket);
		$oAttachment->DBInsert();
	}

	/** @param array<int, array{name: string, tmp_name: string, error: int, size: int}> $aFiles @return ormDocument[] */
	private static function Documents(array $aFiles): array
	{
		count($aFiles) <= self::MAX_FILES || throw new UserError(Ui::T('Huit fichiers au plus.', 'Eight files at most.'));
		$aOut = [];
		foreach ($aFiles as $f) {
			$sName = mb_substr(preg_replace('/[\x00-\x1f\/\\\\]/u', '_', (string) $f['name']), 0, 200);
			$f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) || throw new UserError(Ui::T("Fichier non reçu : $sName", "File not received: $sName"));
			$f['size'] <= self::MAX_SIZE || throw new UserError(Ui::T("Fichier trop lourd (20 Mo au plus) : $sName", "File too large (20 MB at most): $sName"));
			$aOut[] = self::Document($sName, (string) file_get_contents($f['tmp_name'])) ?? throw new UserError(Ui::T("Type de fichier refusé : $sName", "File type rejected: $sName"));
		}

		return $aOut;
	}
}
