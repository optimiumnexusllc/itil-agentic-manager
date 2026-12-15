<?php

namespace ItilSuite\AI;

use CMDBSource;
use DBObject;
use DBObjectSearch;
use DBObjectSet;
use MetaModel;

/** Index sémantique local : tickets, FAQ et erreurs connues */
class Knowledge
{
	private const SOURCES = [
		// classe => [usage, filtre OQL, champs]
		'FAQ' => ['faq', '', ['title', 'summary', 'description', 'key_words']],
		'KnownError' => ['known_error', '', ['name', 'symptom', 'root_cause', 'workaround', 'solution']],
		'UserRequest' => ['ticket', "WHERE start_date > :since", ['title', 'description', 'solution']],
		'Incident' => ['ticket', "WHERE start_date > :since", ['title', 'description', 'solution']],
	];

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
		$sSql = implode(' UNION ALL ', array_map(static fn ($sKind) => "(SELECT object_class, object_key, vector FROM `$sTable` WHERE model = ".CMDBSource::Quote((string) Llm::Setting('embed_model'))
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
				$aOut[] = ['class' => $aRow['object_class'], 'key' => (int) $aRow['object_key'], 'score' => $fScore];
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
					$iDone += self::IsCurrent($oObj) ? 0 : 1;
					self::VectorOf($oObj);
					if ($bTicket) {
						$aCursors[$sClass] = $oObj->Get('last_update') ?: $sCursor;
					}
				}
			} finally {
				file_put_contents($sFile, json_encode($aCursors), LOCK_EX);
			}
		}

		return $iDone;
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
