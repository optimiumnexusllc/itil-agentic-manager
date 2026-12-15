<?php

namespace ItilSuite;

use MetaModel;
use utils;

/** Lecture et écriture atomique des réglages de module dans config-itop.php */
class Config
{
	public static function Get(string $sModule, string $sKey, mixed $default): mixed
	{
		return self::Current()->GetModuleSetting($sModule, $sKey, $default);
	}

	/** Le planificateur garde sa configuration en mémoire pendant des minutes : un arrêt demandé dans l'interface doit agir aussitôt */
	private static function Current(): \Config
	{
		static $oFresh = null;
		static $sStamp = null;
		if (PHP_SAPI !== 'cli') {
			return MetaModel::GetConfig();
		}
		$sFile = utils::GetConfigFilePath();
		clearstatcache(true, $sFile);
		$sNow = @filemtime($sFile).'-'.@fileinode($sFile);
		if ($oFresh === null || $sNow !== $sStamp) {
			$oFresh = new \Config($sFile);
			$sStamp = $sNow;
		}

		return $oFresh;
	}

	/** @param array<string, array<string, mixed>> $aModules module => réglages */
	public static function Save(array $aModules): void
	{
		self::Update(static function (\Config $oConfig) use ($aModules): void {
			foreach ($aModules as $sModule => $aSettings) {
				foreach ($aSettings as $sKey => $value) {
					$oConfig->SetModuleSetting($sModule, $sKey, $value);
					MetaModel::GetConfig()->SetModuleSetting($sModule, $sKey, $value);
				}
			}
		});
	}

	/** Modifie le fichier sous verrou */
	public static function Update(callable $fnChange): void
	{
		$sFile = utils::GetConfigFilePath();
		$hLock = fopen(utils::GetDataPath().'itil-suite-config.lock', 'c');
		if ($hLock === false || !flock($hLock, LOCK_EX)) {
			throw new UserError(Ui::T('Configuration verrouillée, réessayez.', 'Configuration is locked, try again.'));
		}
		try {
			$oConfig = new \Config($sFile);
			$fnChange($oConfig);
			$sTmp = $sFile.'.new';
			$oConfig->WriteToFile($sTmp);
			chmod($sTmp, 0440);
			rename($sTmp, $sFile);
			if (function_exists('opcache_invalidate')) {
				opcache_invalidate($sFile, true);
			}
		} finally {
			flock($hLock, LOCK_UN);
			fclose($hLock);
		}
	}
}
