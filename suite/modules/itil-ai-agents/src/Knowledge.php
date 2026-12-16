<?php

namespace ItilSuite\AI;

use CMDBSource;
use DBObject;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Index sémantique local : tickets, FAQ, erreurs connues et documents internes publiés */
class Knowledge
{
	private const SOURCES = [
		// classe => [usage, filtre OQL, champs]
		'FAQ' => ['faq', '', ['title', 'summary', 'description', 'key_words']],
		'KnownError' => ['known_error', '', ['name', 'symptom', 'root_cause', 'workaround', 'solution']],
		'UserRequest' => ['ticket', "WHERE start_date > :since", ['title', 'description', 'solution']],
		'Incident' => ['ticket', "WHERE start_date > :since", ['title', 'description', 'solution']],
	];

	private const DOCUMENTS = ['DocumentNote', 'DocumentFile'];
	private const DOCUMENTS_EVERY = 1800;
	private const PART = 1400;

	public static function PlainText(string $sHtml): string
	{
		return trim(preg_replace('/[ \t]*\R\s*/u', "\n", html_entity_decode(strip_tags(preg_replace('#<(br|/p|/li|/div)[^>]*>#i', "\n", $sHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
	}

	public static function Text(DBObject $oObj, ?array $aFields = null): string
	{
		$aOut = [];
		foreach ($aFields ?? self::SOURCES[get_class($oObj)][2] ?? ['friendlyname'] as $sAtt) {
			if (MetaModel::IsValidAttCode(get_class($oObj), $sAtt) && ($s = self::PlainText((string) $oObj->Get($sAtt))) !== '') {
				$aOut[] = mb_substr($s, 0, 2500);
			}
		}

		return implode("\n", $aOut);
	}

	/** Vecteur d'un objet, recalculé seulement si son texte a changé */
	public static function VectorOf(DBObject $oObj): array
	{
		$sText = self::Text($oObj);
		$sHash = md5(Llm::Setting('embed_model').$sText);
		$sClass = get_class($oObj);
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT AIVector WHERE object_class = :c AND object_key = :k'), [], ['c' => $sClass, 'k' => $oObj->GetKey()]);
		$oVector = $oSet->Fetch();
		if ($oVector !== null && $oVector->Get('content_hash') === $sHash) {
			return self::Unpack($oVector->Get('vector'));
		}
		$aVector = Llm::Embed($sText !== '' ? $sText : $oObj->GetRawName());
		$oVector ??= MetaModel::NewObject('AIVector', ['object_class' => $sClass, 'object_key' => $oObj->GetKey()]);
		$oVector->Set('kind', self::SOURCES[$sClass][0] ?? 'other');
		$oVector->Set('org_id', MetaModel::IsValidAttCode($sClass, 'org_id') ? (int) $oObj->Get('org_id') : 0);
		$oVector->Set('content_hash', $sHash);
		$oVector->Set('model', (string) Llm::Setting('embed_model'));
		$oVector->Set('vector', base64_encode(pack('g*', ...$aVector)));
		$oVector->Set('object_date', MetaModel::IsValidAttCode($sClass, 'start_date') ? $oObj->Get('start_date') : date('Y-m-d H:i:s'));
		$oVector->DBWrite();

		return $aVector;
	}

	private static function Unpack(string $sData): array
	{
		return array_values(unpack('g*', base64_decode($sData)) ?: []);
	}

	/** Organisations visibles par l'utilisateur courant, null pour toutes */
	public static function AllowedOrgs(): ?array
	{
		return \UserRights::IsAdministrator() ? null : array_map('intval', (new DBObjectSet(DBObjectSearch::FromOQL('SELECT Organization')))->GetColumnAsArray('id', false));
	}

	/**
	 * Objets les plus proches d'un vecteur.
	 *
	 * @param string[] $aKinds
	 * @param int|int[]|null $orgs organisations autorisées ; la FAQ est commune
	 * @return array<int, array{class: string, key: int, score: float}>
	 */
	public static function Nearest(array $aVector, array $aKinds, int|array|null $orgs, int $iMax, float $fMin, ?string $sSince = null, string $sExclude = ''): array
	{
		$sTable = MetaModel::DBGetTable('AIVector');
		$sOrgs = $orgs === null ? '' : " AND (kind = 'faq' OR org_id IN (".implode(',', array_map('intval', [0, ...(array) $orgs])).'))';
		// Limite par type : des milliers de tickets récents ne doivent pas évincer la FAQ
		$sSql = implode(' UNION ALL ', array_map(static fn ($sKind) => "(SELECT object_class, object_key, vector, excerpt FROM `$sTable` WHERE model = ".CMDBSource::Quote((string) Llm::Setting('embed_model'))
			.' AND kind = '.CMDBSource::Quote($sKind).$sOrgs.($sSince !== null ? ' AND object_date >= '.CMDBSource::Quote($sSince) : '')
			.' ORDER BY object_date DESC LIMIT 4000)', $aKinds));
		$aOut = [];
		$oResult = CMDBSource::Query($sSql);
		while ($aRow = CMDBSource::FetchArray($oResult)) {
			if ("{$aRow['object_class']}::{$aRow['object_key']}" === $sExclude) {
				continue;
			}
			$fScore = 0.0;
			foreach (self::Unpack($aRow['vector']) as $i => $v) {
				$fScore += $v * ($aVector[$i] ?? 0.0);
			}
			if ($fScore >= $fMin) {
				$aOut[] = ['class' => $aRow['object_class'], 'key' => (int) $aRow['object_key'], 'score' => $fScore, 'excerpt' => (string) $aRow['excerpt']];
			}
		}
		usort($aOut, static fn ($a, $b) => $b['score'] <=> $a['score']);

		return array_slice($aOut, 0, $iMax);
	}

	/** Indexe ce qui ne l'est pas encore et retire ce qui a disparu. Les tickets sont repris là où le passage précédent s'est arrêté */
	public static function Refresh(int $iTimeLimit): int
	{
		$iDone = 0;
		$sTable = MetaModel::DBGetTable('AIVector');
		$sModel = (string) Llm::Setting('embed_model');
		$sFile = \ItilBrand::Dir().'/ai-index.json';
		is_dir(dirname($sFile)) || mkdir(dirname($sFile), 0750, true);
		$aCursors = (array) json_decode((string) @file_get_contents($sFile), true);
		if (($aCursors['model'] ?? '') !== $sModel || (int) CMDBSource::QueryToScalar("SELECT COUNT(*) FROM `$sTable`") === 0) {
			$aCursors = ['model' => $sModel];
		}
		foreach (self::SOURCES as $sClass => [$sKind, $sWhere]) {
			if (!MetaModel::IsValidClass($sClass)) {
				continue;
			}
			$sSource = MetaModel::DBGetTable($sClass);
			$sKey = MetaModel::DBGetKey($sClass);
			CMDBSource::Query("DELETE v FROM `$sTable` v LEFT JOIN `$sSource` s ON s.`$sKey` = v.object_key WHERE v.object_class = ".CMDBSource::Quote($sClass)." AND s.`$sKey` IS NULL");
			$bTicket = $sKind === 'ticket';
			$sCursor = $aCursors[$sClass] ?? '2000-01-01 00:00:00';
			$oSet = new DBObjectSet(DBObjectSearch::FromOQL("SELECT $sClass $sWhere".($bTicket ? ' AND last_update >= :cursor' : '')), $bTicket ? ['last_update' => true] : [], ['since' => date('Y-m-d', time() - 730 * 86400), 'cursor' => $sCursor]);
			try {
				while (time() < $iTimeLimit && ($oObj = $oSet->Fetch())) {
					try {
						$iDone += self::IsCurrent($oObj) ? 0 : 1;
						self::VectorOf($oObj);
					} catch (EngineDown $e) {
						// Le moteur répond mais refuse ce texte : les autres ne doivent pas attendre
						Llm::Health()['ok'] || throw $e;
						\IssueLog::Warning('Index IA, '.$oObj->GetRawName().' : '.$e->getMessage());
					}
					if ($bTicket) {
						$aCursors[$sClass] = $oObj->Get('last_update') ?: $sCursor;
					}
				}
			} finally {
				file_put_contents($sFile, json_encode($aCursors), LOCK_EX);
			}
		}

		if (time() - (int) ($aCursors['documents'] ?? 0) > self::DOCUMENTS_EVERY && MetaModel::IsValidClass('Document')) {
			$iDone += self::RefreshDocuments($sTable, $iTimeLimit);
			if (time() < $iTimeLimit) {
				$aCursors['documents'] = time();
				file_put_contents($sFile, json_encode($aCursors), LOCK_EX);
			}
		}

		return $iDone;
	}

	/** Un document long est découpé : chaque passage a son vecteur, et c'est le passage qui est cité */
	private static function RefreshDocuments(string $sTable, int $iTimeLimit): int
	{
		$iDone = 0;
		$oSearch = DBObjectSearch::FromOQL("SELECT Document WHERE status = 'published'");
		$oSearch->AllowAllData();
		$aKeep = (new DBObjectSet($oSearch))->GetColumnAsArray('id', false);
		CMDBSource::Query("DELETE FROM `$sTable` WHERE kind = 'document'".($aKeep === [] ? '' : ' AND object_key NOT IN ('.implode(',', array_map('intval', $aKeep)).')'));
		foreach ($aKeep as $iDocument) {
			if (time() >= $iTimeLimit) {
				break;
			}
			$oDoc = MetaModel::GetObject('Document', $iDocument, false, true);
			if ($oDoc === null || !in_array(get_class($oDoc), self::DOCUMENTS, true)) {
				continue;
			}
			$oBlob = get_class($oDoc) === 'DocumentFile' ? $oDoc->Get('file') : null;
			$sHash = md5(Llm::Setting('embed_model').$oDoc->Get('name').$oDoc->Get('org_id').($oBlob !== null ? $oBlob->GetData() : $oDoc->Get('text')));
			if (\ItilSuite\Ui::Count('SELECT AIVector WHERE object_class = :c AND object_key = :k AND content_hash = :h', ['c' => get_class($oDoc), 'k' => $iDocument, 'h' => $sHash]) > 0) {
				continue;
			}
			$sText = $oBlob !== null ? DocumentText::Extract((string) $oBlob->GetData(), (string) $oBlob->GetFileName()) : self::PlainText((string) $oDoc->Get('text'));
			CMDBSource::Query("DELETE FROM `$sTable` WHERE kind = 'document' AND object_key = ".(int) $iDocument);
			$aParts = array_slice(self::Split($sText), 0, 400) ?: [''];
			$aRows = [];
			try {
				foreach ($aParts as $i => $sPart) {
					$aRows[$i] = Llm::Embed($oDoc->Get('name')."\n".$sPart);
				}
			} catch (EngineDown $e) {
				Llm::Health()['ok'] || throw $e;
				\IssueLog::Warning('Index IA, '.$oDoc->GetRawName().' : '.$e->getMessage());
				continue;
			}
			foreach ($aRows as $i => $aVector) {
				MetaModel::NewObject('AIVector', ['object_class' => get_class($oDoc), 'object_key' => $iDocument, 'part' => $i, 'excerpt' => $aParts[$i], 'kind' => 'document', 'org_id' => (int) $oDoc->Get('org_id'), 'content_hash' => $sHash, 'model' => (string) Llm::Setting('embed_model'), 'vector' => base64_encode(pack('g*', ...$aVector)), 'object_date' => date('Y-m-d H:i:s')])->DBInsert();
			}
			$iDone++;
		}

		return $iDone;
	}

	/** Passages d'environ une demi-page, coupés entre deux paragraphes quand c'est possible */
	private static function Split(string $sText): array
	{
		$aOut = [];
		$sCurrent = '';
		foreach (preg_split('/\R+/u', $sText, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sLine) {
			foreach (mb_str_split(trim($sLine), self::PART) as $sPiece) {
				if ($sCurrent !== '' && mb_strlen($sCurrent) + mb_strlen($sPiece) > self::PART) {
					$aOut[] = $sCurrent;
					$sCurrent = '';
				}
				$sCurrent .= ($sCurrent === '' ? '' : "\n").$sPiece;
			}
		}

		return $sCurrent === '' ? $aOut : [...$aOut, $sCurrent];
	}

	private static function IsCurrent(DBObject $oObj): bool
	{
		return \ItilSuite\Ui::Count('SELECT AIVector WHERE object_class = :c AND object_key = :k AND content_hash = :h', ['c' => get_class($oObj), 'k' => $oObj->GetKey(), 'h' => md5(Llm::Setting('embed_model').self::Text($oObj))]) > 0;
	}

	/** Charge les objets trouvés ; avec $bUserRights, ceux que l'utilisateur ne peut pas lire sont écartés */
	public static function Load(array $aHits, bool $bUserRights): array
	{
		$aOut = [];
		foreach ($aHits as $a) {
			$oObj = MetaModel::GetObject($a['class'], $a['key'], false, !$bUserRights);
			if ($oObj !== null) {
				$aOut[] = $a + ['object' => $oObj];
			}
		}

		return $aOut;
	}
}
