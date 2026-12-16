<?php

namespace ItilSuite\Inventory;

use ItilSuite\Db;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** Compare les licences achetées aux machines où le logiciel est installé */
class Licences
{
	/** « Microsoft Office* » ; plusieurs motifs séparés par des points-virgules */
	private static function Matches(string $sPatterns, string $sName): bool
	{
		foreach (array_filter(array_map('trim', explode(';', $sPatterns))) as $sPattern) {
			if (fnmatch(mb_strtolower($sPattern), mb_strtolower($sName))) {
				return true;
			}
		}

		return false;
	}

	public static function Report(): array
	{
		$aTitles = Db::Rows('SELECT SoftwareTitle WHERE machines > 0', ['name', 'publisher', 'ecosystem'], [], 20000);
		$aOut = [];
		foreach (Db::Set('SELECT LicencePool', [], ['name' => true])->ToArray() as $o) {
			$aMachines = [];
			$aNames = [];
			foreach ($aTitles as $t) {
				if (self::Matches($o->Get('pattern'), $t['name']) && !self::Matches((string) $o->Get('exclude'), $t['name'])) {
					$aNames[] = $t['name'];
					$oSet = (int) $o->Get('org_id') > 0 ? Db::Set('SELECT InstalledSoftware AS i JOIN InventoryAgent AS a ON i.agent_id = a.id WHERE i.title_id = :t AND a.org_id = :o', ['t' => $t['id'], 'o' => $o->Get('org_id')]) : Db::Set('SELECT InstalledSoftware WHERE title_id = :t', ['t' => $t['id']]);
					foreach ($oSet->GetColumnAsArray('agent_id', false) as $iAgent) {
						$aMachines[$iAgent] = true;
					}
				}
			}
			$iUsed = count($aMachines);
			$iBought = (int) $o->Get('purchased');
			$fCost = (float) str_replace(',', '.', (string) $o->Get('unit_cost'));
			$aOut[] = ['id' => (int) $o->GetKey(), 'name' => $o->Get('name'), 'pattern' => $o->Get('pattern'), 'exclude' => $o->Get('exclude'), 'org_id' => (int) $o->Get('org_id'), 'purchased' => $iBought, 'unit_cost' => $fCost, 'end_date' => $o->Get('end_date'), 'note' => $o->Get('note'), 'titles' => array_values(array_unique($aNames)),
				'used' => $iUsed, 'gap' => $iBought - $iUsed, 'missing_cost' => max(0, $iUsed - $iBought) * $fCost, 'unused_cost' => max(0, $iBought - $iUsed) * $fCost];
		}

		return $aOut;
	}

	public static function Save(array $a): void
	{
		$o = (int) ($a['id'] ?? 0) > 0 ? MetaModel::GetObject('LicencePool', (int) $a['id'], true, true) : MetaModel::NewObject('LicencePool');
		$sName = mb_substr(trim((string) ($a['name'] ?? '')), 0, 200);
		$sPattern = mb_substr(trim((string) ($a['pattern'] ?? '')), 0, 250);
		$sName !== '' && trim($sPattern, '*; ') !== '' || throw new UserError(Ui::T('Indiquez un nom et au moins un logiciel, par exemple « Adobe Photoshop* ».', 'Give a name and at least one software, for example "Adobe Photoshop*".'));
		foreach (['name' => $sName, 'pattern' => $sPattern, 'exclude' => mb_substr(trim((string) ($a['exclude'] ?? '')), 0, 250), 'org_id' => (int) ($a['org_id'] ?? 0), 'purchased' => max(0, (int) ($a['purchased'] ?? 0)), 'unit_cost' => (string) round(max(0, (float) ($a['unit_cost'] ?? 0)), 2), 'end_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($a['end_date'] ?? '')) ? $a['end_date'] : null, 'note' => mb_substr((string) ($a['note'] ?? ''), 0, 2000)] as $sKey => $value) {
			$o->Set($sKey, $value);
		}
		$o->DBWrite();
	}
}
