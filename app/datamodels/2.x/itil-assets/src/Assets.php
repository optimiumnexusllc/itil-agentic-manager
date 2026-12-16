<?php

namespace ItilSuite\Assets;

use DBObject;
use DBObjectSearch;
use DBObjectSet;
use iBackgroundProcess;
use ItilSuite\Db;
use ItilSuite\Mail;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;
use UserRights;

/** Matériel suivi de la main à la main. Les fiches de la CMDB sont lues et écrites avec les droits de la personne. */
class Assets
{
	/** Classes qu'on peut étiqueter, prêter ou pointer */
	private const CLASSES = ['PhysicalDevice'];

	public static function RequireStaff(): void
	{
		\LoginWebPage::DoLogin();
		if (UserRights::IsPortalUser() || UserRights::IsActionAllowed('PhysicalDevice', UR_ACTION_MODIFY) === UR_ALLOWED_NO) {
			http_response_code(403);
			die(Ui::T('Page réservée à la gestion du matériel.', 'Equipment management only.'));
		}
	}

	public static function Ci(int $i): DBObject
	{
		$o = MetaModel::GetObject('PhysicalDevice', $i, false);

		return $o ?? throw new UserError(Ui::T('Matériel introuvable, ou hors de votre périmètre.', 'Equipment not found, or outside your scope.'));
	}

	public static function Describe(DBObject $o): array
	{
		$fnGet = static fn (string $s) => MetaModel::IsValidAttCode(get_class($o), $s) ? (string) $o->Get($s) : '';
		$oLoan = self::Loan((int) $o->GetKey());

		return ['id' => (int) $o->GetKey(), 'name' => $o->GetRawName(), 'class' => MetaModel::GetName(get_class($o)), 'url' => Ui::ObjectUrl(get_class($o), $o->GetKey()), 'serial' => $fnGet('serialnumber'), 'tag' => $fnGet('asset_number'), 'model' => trim($fnGet('brand_name').' '.$fnGet('model_name')), 'status' => MetaModel::IsValidAttCode(get_class($o), 'status') ? Ui::EnumLabel($o, 'status') : '',
			'org_id' => (int) $o->Get('org_id'), 'location_id' => (int) $fnGet('location_id'), 'location' => $fnGet('location_name'), 'loan' => $oLoan === null ? null : ['id' => (int) $oLoan->GetKey(), 'person' => $oLoan->Get('person_id_friendlyname'), 'due' => $oLoan->Get('due_date'), 'late' => $oLoan->Get('due_date') < date('Y-m-d')]];
	}

	public static function Search(string $sText, int $iLimit = 60): array
	{
		$oSearch = new DBObjectSearch('PhysicalDevice');
		foreach (array_slice(preg_split('/\s+/', trim($sText), -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $sWord) {
			$oAny = null;
			foreach (['friendlyname', 'serialnumber', 'asset_number'] as $sAtt) {
				$oOne = new \BinaryExpression(new \FieldExpression($sAtt, 'PhysicalDevice'), 'LIKE', new \ScalarExpression('%'.addcslashes($sWord, '%_\\').'%'));
				$oAny = $oAny === null ? $oOne : new \BinaryExpression($oAny, 'OR', $oOne);
			}
			$oSearch->AddConditionExpression($oAny);
		}
		$oSet = new DBObjectSet($oSearch, ['friendlyname' => true]);
		$oSet->SetLimit($iLimit);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = self::Describe($o);
		}

		return $aOut;
	}

	// --- Étiquettes ---------------------------------------------------------------------------------------------

	/** Carrés noirs du QR code, lus par n'importe quel téléphone : l'adresse ouvre la fiche mobile */
	public static function Labels(array $aIds): array
	{
		require_once APPROOT.'lib/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';
		$aOut = [];
		foreach (array_slice(array_unique(array_map('intval', $aIds)), 0, 300) as $i) {
			$o = self::Ci($i);
			$a = (new \TCPDF2DBarcode(Ui::PageUrl('itil-assets', 'scan.php').'&ci='.$i, 'QRCODE,M'))->getBarcodeArray();
			$sPath = '';
			foreach ($a['bcode'] as $iRow => $aRow) {
				foreach ($aRow as $iCol => $bDark) {
					$sPath .= $bDark ? "M$iCol {$iRow}h1v1h-1z" : '';
				}
			}
			$aOut[] = self::Describe($o) + ['size' => (int) $a['num_cols'], 'path' => $sPath];
		}

		return $aOut;
	}

	// --- Prêts --------------------------------------------------------------------------------------------------

	private static function Loan(int $iCi): ?DBObject
	{
		return Db::One('SELECT AssetLoan WHERE ci_id = :c AND ISNULL(returned_at)', ['c' => $iCi]);
	}

	public static function Lend(int $iCi, int $iPerson, string $sDue, string $sNote): void
	{
		$oCi = self::Ci($iCi);
		$oPerson = MetaModel::GetObject('Person', $iPerson, false) ?? throw new UserError(Ui::T('Choisissez l\'emprunteur.', 'Choose the borrower.'));
		preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDue) && $sDue >= date('Y-m-d') || throw new UserError(Ui::T('La date de retour doit être à venir.', 'The return date must be in the future.'));
		$oMutex = new \iTopMutex('itil-loan-'.$iCi);
		$oMutex->Lock();
		try {
			self::Loan($iCi) === null || throw new UserError(Ui::T('Ce matériel est déjà prêté.', 'This equipment is already on loan.'));
			$oLink = Db::One('SELECT lnkContactToFunctionalCI WHERE contact_id = :p AND functionalci_id = :c', ['p' => $iPerson, 'c' => $iCi]);
			MetaModel::NewObject('AssetLoan', ['linked' => $oLink === null ? 'yes' : 'no', 'ci_id' => $iCi, 'person_id' => $iPerson, 'start_date' => date('Y-m-d'), 'due_date' => $sDue, 'note' => mb_substr(trim($sNote), 0, 250)])->DBInsert();
		} finally {
			$oMutex->Unlock();
		}
		// L'emprunteur voit aussitôt le matériel dans ses demandes
		if ($oLink === null) {
			MetaModel::NewObject('lnkContactToFunctionalCI', ['contact_id' => $iPerson, 'functionalci_id' => $iCi])->DBInsert();
		}
		if ($oPerson->Get('email') !== '') {
			$sDay = date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($sDue));
			Mail::Send([$oPerson->Get('email')], Ui::T('Prêt de matériel : ', 'Equipment loan: ').$oCi->GetRawName(), Mail::Layout(Ui::T('Matériel prêté', 'Equipment on loan'), '<p>'.Ui::E(Ui::T("{$oCi->GetRawName()} vous est prêté jusqu'au $sDay.", "{$oCi->GetRawName()} is lent to you until $sDay.")).'</p>'));
		}
	}

	public static function GiveBack(int $iLoan): void
	{
		$o = MetaModel::GetObject('AssetLoan', $iLoan, false, true) ?? throw new UserError(Ui::T('Prêt introuvable.', 'Loan not found.'));
		self::Ci((int) $o->Get('ci_id'));
		if ($o->Get('returned_at') !== null && $o->Get('returned_at') !== '') {
			return;
		}
		$o->Set('returned_at', date('Y-m-d H:i:s'));
		$o->DBWrite();
		if ($o->Get('linked') === 'yes') { // un lien antérieur au prêt n'est pas le sien
			Db::One('SELECT lnkContactToFunctionalCI WHERE contact_id = :p AND functionalci_id = :c', ['p' => $o->Get('person_id'), 'c' => $o->Get('ci_id')])?->DBDelete();
		}
	}

	// --- Stock --------------------------------------------------------------------------------------------------

	public static function SaveItem(array $a): void
	{
		$o = (int) ($a['id'] ?? 0) > 0 ? self::Item((int) $a['id']) : MetaModel::NewObject('StockItem', ['quantity' => 0]);
		$sName = mb_substr(trim((string) ($a['name'] ?? '')), 0, 200);
		$sName !== '' || throw new UserError(Ui::T('Nommez l\'article.', 'Name the item.'));
		MetaModel::GetObject('Organization', (int) ($a['org_id'] ?? 0), false) !== null || throw new UserError(Ui::T('Choisissez une organisation.', 'Choose an organization.'));
		foreach (['name' => $sName, 'org_id' => (int) $a['org_id'], 'location_id' => (int) ($a['location_id'] ?? 0), 'minimum' => max(0, (int) ($a['minimum'] ?? 0)), 'unit' => mb_substr(trim((string) ($a['unit'] ?? '')), 0, 30)] as $sKey => $value) {
			$o->Set($sKey, $value);
		}
		$bNew = $o->IsNew();
		$o->DBWrite();
		$bNew && (int) ($a['quantity'] ?? 0) > 0 && self::Move((int) $o->GetKey(), (int) $a['quantity'], Ui::T('stock de départ', 'initial stock'));
		self::Threshold(self::Item((int) $o->GetKey()));
	}

	/** Article, si la personne peut voir son organisation */
	public static function Item(int $i): DBObject
	{
		$o = MetaModel::GetObject('StockItem', $i, false, true);
		$o !== null && MetaModel::GetObject('Organization', $o->Get('org_id'), false) !== null || throw new UserError(Ui::T('Article introuvable.', 'Item not found.'));

		return $o;
	}

	/** Une demande est ouverte quand le seuil est atteint, oubliée dès que le stock remonte */
	private static function Threshold(DBObject $o): void
	{
		$iLeft = (int) $o->Get('quantity');
		if ($iLeft > (int) $o->Get('minimum')) {
			$o->Set('ticket_id', 0);
		} elseif ((int) $o->Get('minimum') > 0 && (int) $o->Get('ticket_id') === 0) {
			$o->Set('ticket_id', self::Restock($o, $iLeft));
		}
		$o->IsModified() && $o->DBWrite();
	}

	public static function Move(int $iItem, int $iDelta, string $sReason): void
	{
		$iDelta !== 0 && abs($iDelta) <= 100000 || throw new UserError(Ui::T('Indiquez une quantité.', 'Give a quantity.'));
		$oMutex = new \iTopMutex('itil-stock-'.$iItem);
		$oMutex->Lock();
		try {
			$o = self::Item($iItem);
			$iNew = (int) $o->Get('quantity') + $iDelta;
			$iNew >= 0 || throw new UserError(Ui::T('Il n\'en reste que '.$o->Get('quantity').'.', 'Only '.$o->Get('quantity').' left.'));
			$o->Set('quantity', $iNew);
			$o->DBWrite();
			self::Threshold($o);
			MetaModel::NewObject('StockMove', ['item_id' => $iItem, 'delta' => $iDelta, 'moved_at' => date('Y-m-d H:i:s'), 'who' => UserRights::GetUserFriendlyName(), 'reason' => mb_substr(trim($sReason), 0, 250)])->DBInsert();
		} finally {
			$oMutex->Unlock();
		}
	}

	private static function Restock(DBObject $oItem, int $iLeft): int
	{
		$oMe = UserRights::GetContactObject();
		$iOrg = (int) $oItem->Get('org_id');
		$iCaller = $oMe instanceof \Person && (int) $oMe->Get('org_id') === $iOrg ? (int) $oMe->GetKey() : 0;
		if ($iCaller === 0) {
			$oCaller = Db::One("SELECT Person WHERE name = 'Stock' AND first_name = '-' AND org_id = :o", ['o' => $iOrg]) ?? MetaModel::NewObject('Person', ['name' => 'Stock', 'first_name' => '-', 'org_id' => $iOrg]);
			$oCaller->IsNew() && $oCaller->DBInsert();
			$iCaller = (int) $oCaller->GetKey();
		}
		$o = MetaModel::NewObject('UserRequest', ['org_id' => $iOrg, 'caller_id' => $iCaller, 'request_type' => 'service_request', 'impact' => '3', 'urgency' => '3', 'title' => Ui::T('Réapprovisionner : ', 'Restock: ').$oItem->Get('name'), 'description' => '<p>'.Ui::E(Ui::T("Il reste $iLeft, pour un seuil de {$oItem->Get('minimum')}.", "$iLeft left, for a minimum of {$oItem->Get('minimum')}.")).'</p>']);

		return (int) $o->DBInsert();
	}

	// --- Inventaire physique --------------------------------------------------------------------------------------

	public static function Campaigns(): array
	{
		$aOut = [];
		foreach (Db::Set('SELECT InventoryCampaign', [], ['started_at' => false], 50)->ToArray() as $o) {
			if (MetaModel::GetObject('Organization', $o->Get('org_id'), false) === null) {
				continue;
			}
			$aExpected = self::Expected($o);
			$aSeen = Db::Set('SELECT InventoryScan WHERE campaign_id = :c', ['c' => $o->GetKey()])->GetColumnAsArray('ci_id', false);
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->Get('name'), 'org' => $o->Get('org_id_friendlyname'), 'location' => $o->Get('location_id_friendlyname'), 'started_at' => $o->Get('started_at'), 'ended_at' => $o->Get('ended_at') ?: null, 'expected' => count($aExpected), 'seen' => count(array_intersect($aExpected, $aSeen)), 'extra' => count(array_diff($aSeen, $aExpected))];
		}

		return $aOut;
	}

	/** @return int[] matériel que la CMDB place dans le périmètre */
	private static function Expected(DBObject $oCampaign): array
	{
		$oSearch = DBObjectSearch::FromOQL("SELECT PhysicalDevice WHERE org_id = :o AND status != 'obsolete'".((int) $oCampaign->Get('location_id') > 0 ? ' AND location_id = :l' : ''));

		return array_map('intval', (new DBObjectSet($oSearch, [], ['o' => $oCampaign->Get('org_id'), 'l' => $oCampaign->Get('location_id')]))->GetColumnAsArray('id', false));
	}

	public static function CampaignDetail(int $i): array
	{
		$o = MetaModel::GetObject('InventoryCampaign', $i, true, true);
		MetaModel::GetObject('Organization', $o->Get('org_id'));
		$aExpected = self::Expected($o);
		$aScans = [];
		foreach (Db::Set('SELECT InventoryScan WHERE campaign_id = :c', ['c' => $i])->ToArray() as $s) {
			$aScans[(int) $s->Get('ci_id')] = $s;
		}
		$aOut = ['missing' => [], 'moved' => [], 'extra' => []];
		foreach (array_unique([...$aExpected, ...array_keys($aScans)]) as $iCi) {
			$oCi = MetaModel::GetObject('PhysicalDevice', $iCi, false);
			if ($oCi === null) {
				continue;
			}
			$s = $aScans[$iCi] ?? null;
			$sKey = $s === null ? 'missing' : (!in_array($iCi, $aExpected, true) ? 'extra' : ((int) $s->Get('location_id') > 0 && (int) $s->Get('location_id') !== (int) $oCi->Get('location_id') ? 'moved' : ''));
			if ($sKey !== '') {
				$aOut[$sKey][] = self::Describe($oCi) + ['seen' => $s === null ? '' : $s->Get('location_id_friendlyname')];
			}
		}

		return $aOut;
	}

	public static function StartCampaign(array $a): void
	{
		$sName = mb_substr(trim((string) ($a['name'] ?? '')), 0, 200);
		$sName !== '' || throw new UserError(Ui::T('Nommez cet inventaire.', 'Name this inventory.'));
		MetaModel::GetObject('Organization', (int) ($a['org_id'] ?? 0), false) !== null || throw new UserError(Ui::T('Choisissez une organisation.', 'Choose an organization.'));
		MetaModel::NewObject('InventoryCampaign', ['name' => $sName, 'org_id' => (int) $a['org_id'], 'location_id' => (int) ($a['location_id'] ?? 0), 'started_at' => date('Y-m-d H:i:s')])->DBInsert();
	}

	public static function Scan(int $iCi, int $iCampaign, int $iLocation): void
	{
		$oCi = self::Ci($iCi);
		$oCampaign = MetaModel::GetObject('InventoryCampaign', $iCampaign, false, true);
		$oCampaign !== null && MetaModel::GetObject('Organization', $oCampaign->Get('org_id'), false) !== null && !$oCampaign->Get('ended_at') || throw new UserError(Ui::T('Cet inventaire est terminé.', 'This inventory is over.'));
		$o = Db::One('SELECT InventoryScan WHERE campaign_id = :c AND ci_id = :i', ['c' => $iCampaign, 'i' => $iCi]) ?? MetaModel::NewObject('InventoryScan', ['campaign_id' => $iCampaign, 'ci_id' => $oCi->GetKey()]);
		$o->Set('location_id', $iLocation);
		$o->Set('seen_at', date('Y-m-d H:i:s'));
		$o->Set('who', UserRights::GetUserFriendlyName());
		$o->DBWrite();
	}

	/** Clôture ; sur demande, les lieux constatés remplacent ceux de la CMDB */
	public static function EndCampaign(int $i, bool $bApply): void
	{
		$o = MetaModel::GetObject('InventoryCampaign', $i, true, true);
		MetaModel::GetObject('Organization', $o->Get('org_id'));
		if ($bApply) {
			foreach (Db::Set('SELECT InventoryScan WHERE campaign_id = :c AND location_id > 0', ['c' => $i])->ToArray() as $s) {
				$oCi = MetaModel::GetObject('PhysicalDevice', $s->Get('ci_id'), false);
				if ($oCi !== null && (int) $oCi->Get('location_id') !== (int) $s->Get('location_id')) {
					$oCi->Set('location_id', $s->Get('location_id'));
					$oCi->DBWrite();
				}
			}
		}
		$o->Set('ended_at', date('Y-m-d H:i:s'));
		$o->DBWrite();
	}
}

/** Rappelle les prêts arrivés à échéance : la veille, puis chaque semaine de retard */
class LoanProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 3600;
	}

	public function Process($iUnixTimeLimit)
	{
		if ((int) date('G') < 8) {
			return 'trop tôt';
		}
		$i = 0;
		foreach (Db::Set('SELECT AssetLoan WHERE ISNULL(returned_at) AND due_date <= :d', ['d' => date('Y-m-d', time() + 86400)])->ToArray() as $o) {
			$iLast = $o->Get('reminded_at') ? strtotime((string) $o->Get('reminded_at')) : 0;
			$bLate = $o->Get('due_date') < date('Y-m-d');
			$bFirstLate = $bLate && date('Y-m-d', $iLast) <= $o->Get('due_date');
			if ($iLast > 0 && !$bFirstLate && $iLast > time() - 7 * 86400) {
				continue;
			}
			$oPerson = MetaModel::GetObject('Person', $o->Get('person_id'), false, true);
			$sDay = date(Ui::T('d/m/Y', 'Y-m-d'), strtotime($o->Get('due_date')));
			$sName = $o->Get('ci_id_friendlyname');
			$bMail = $oPerson !== null && $oPerson->Get('email') !== '';
			if ($bMail && Mail::Send([$oPerson->Get('email')], ($bLate ? Ui::T('Retour en retard : ', 'Overdue: ') : ($o->Get('due_date') === date('Y-m-d') ? Ui::T('À rendre aujourd\'hui : ', 'Due today: ') : Ui::T('À rendre demain : ', 'Due tomorrow: '))).$sName, Mail::Layout(Ui::T('Matériel à rendre', 'Equipment to return'), '<p>'.Ui::E(Ui::T("$sName est à rendre le $sDay. S'il vous est encore utile, demandez une prolongation au support.", "$sName is due on $sDay. If you still need it, ask support for an extension.")).'</p>')) === null) {
				$i++;
			} elseif ($bMail) {
				continue; // envoi manqué : nouvel essai dans une heure
			}
			$o->Set('reminded_at', date('Y-m-d H:i:s'));
			$o->DBWrite();
		}

		return "$i rappel(s)";
	}
}
