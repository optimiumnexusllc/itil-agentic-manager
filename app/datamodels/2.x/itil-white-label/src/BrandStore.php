<?php

namespace ItilSuite\WhiteLabel;

use ItilBrand;
use ItilSuite\Config;
use ItilSuite\Ui;
use ItilSuite\UserError;

/** Validation, écriture, historique et échange des réglages de marque */
class BrandStore
{
	private const MAX_ASSET = 4 << 20;
	private const HISTORY = 20;
	private const CHOICES = [
		'density' => ['compact', 'normal', 'airy'], 'login_layout' => ['split', 'reverse', 'centered'],
		'banner_level' => ['info', 'warning', 'error'], 'banner_scope' => ['all', 'console', 'portal', 'login'],
	];
	private const URLS = ['website', 'help_url'];
	private const COLORS = ['primary', 'accent', 'nav_bg', 'nav_text', 'page_bg', 'login_bg', 'mail_bg'];
	private const RANGES = ['font_scale' => [85, 125], 'radius' => [0, 24]];

	public static function State(): array
	{
		return ['data' => ItilBrand::Store(), 'defaults' => ItilBrand::DEFAULTS, 'fonts' => array_keys(ItilBrand::FONTS), 'assetUrl' => \utils::GetAbsoluteUrlAppRoot().'pages/brand.php?a=asset&f='];
	}

	public static function Save(mixed $profiles, int $iRevision, string $sNote): array
	{
		self::EnsureDirs();
		$hLock = fopen(ItilBrand::Dir().'/.lock', 'c');
		flock($hLock, LOCK_EX);
		try {
			ItilBrand::Reset();
			$aOld = ItilBrand::Store();
			if ($iRevision !== (int) $aOld['revision']) {
				throw new UserError(Ui::T('Un autre administrateur a modifié la marque entre-temps. Rechargez la page.', 'Another administrator changed the brand meanwhile. Reload the page.'));
			}
			$aNew = ['revision' => $iRevision + 1, 'note' => $sNote, 'by' => \UserRights::GetUser(), 'at' => date('Y-m-d H:i:s'), 'profiles' => self::Validate($profiles)];
			// La marque d'origine (version 0) est archivée aussi : on peut toujours y revenir
			self::Write(sprintf('history/%06d.json', $iRevision), json_encode($aOld, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
			self::Write('brand.json', json_encode($aNew, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
			foreach (array_slice(array_reverse(glob(ItilBrand::Dir().'/history/*.json') ?: []), self::HISTORY) as $sOld) {
				unlink($sOld);
			}
			self::PurgeAssets();
		} finally {
			flock($hLock, LOCK_UN);
			fclose($hLock);
		}
		ItilBrand::Reset();
		self::ApplyLinks();
		// Les e-mails d'alerte portent la marque au moment où ils sont enregistrés
		class_exists('ItilSuite\Notify\AlertBuilder') && \ItilSuite\Notify\AlertBuilder::RebuildAll();

		return self::State();
	}

	/** Les liens d'aide et du logo sont des réglages natifs de l'application */
	private static function ApplyLinks(): void
	{
		$v = ItilBrand::Values('default');
		$oDefaults = new \Config();
		$aWanted = array_map(static fn ($sKey, $sValue) => [$sKey, $sValue !== '' ? $sValue : $oDefaults->Get($sKey)], ['app_icon_url', 'online_help'], [$v['website'], $v['help_url']]);
		if (array_filter($aWanted, static fn ($a) => \MetaModel::GetConfig()->Get($a[0]) !== $a[1]) === []) {
			return;
		}
		Config::Update(static function (\Config $oConfig) use ($aWanted): void {
			foreach ($aWanted as [$sKey, $sValue]) {
				$oConfig->Set($sKey, $sValue, 'itil-white-label');
			}
		});
	}

	/** @return array profils nettoyés ; toute valeur invalide est refusée avec son nom */
	public static function Validate(mixed $profiles): array
	{
		if (!is_array($profiles) || !isset($profiles['default'])) {
			throw new UserError(Ui::T('Profil par défaut absent.', 'Default profile missing.'));
		}
		$aOut = [];
		$aHosts = [];
		foreach ($profiles as $sId => $aProfile) {
			$sId = (string) $sId;
			if (!preg_match('/^[a-z0-9-]{1,40}$/', $sId)) {
				throw new UserError("Identifiant de profil invalide : $sId");
			}
			$aOwn = [];
			foreach ($sId === 'default' ? [] : ($aProfile['hosts'] ?? []) as $sHost) {
				$sHost = strtolower(trim((string) $sHost));
				if (!preg_match('/^[a-z0-9]([a-z0-9.-]{0,250}[a-z0-9])?$/', $sHost)) {
					throw new UserError(Ui::T("Nom d'hôte invalide : $sHost", "Invalid host name: $sHost"));
				}
				if (isset($aHosts[$sHost])) {
					throw new UserError(Ui::T("L'hôte $sHost est dans deux profils.", "Host $sHost is in two profiles."));
				}
				$aHosts[$sHost] = true;
				$aOwn[] = $sHost;
			}
			$aValues = [];
			foreach ($aProfile['values'] ?? [] as $sKey => $value) {
				$aValues[$sKey] = self::Check((string) $sKey, $value);
			}
			$aOut[$sId] = ['label' => mb_substr(trim(strip_tags((string) ($aProfile['label'] ?? $sId))), 0, 60), 'hosts' => $aOwn, 'values' => $aValues];
		}

		return $aOut;
	}

	private static function Check(string $sKey, mixed $value): mixed
	{
		if (!array_key_exists($sKey, ItilBrand::DEFAULTS)) {
			throw new UserError(Ui::T("Réglage inconnu : $sKey", "Unknown setting: $sKey"));
		}
		$fnBad = static fn () => new UserError(Ui::T("Valeur invalide pour « $sKey ».", "Invalid value for \"$sKey\"."));
		if (is_bool(ItilBrand::DEFAULTS[$sKey])) {
			return (bool) $value;
		}
		if (isset(self::RANGES[$sKey])) {
			return is_numeric($value) && $value >= self::RANGES[$sKey][0] && $value <= self::RANGES[$sKey][1] ? (int) $value : throw $fnBad();
		}
		$s = is_scalar($value) ? trim((string) $value) : throw $fnBad();
		if (in_array($sKey, self::COLORS, true)) {
			return preg_match('/^#[0-9A-Fa-f]{6}$/', $s) ? strtoupper($s) : throw $fnBad();
		}
		if ($sKey === 'font') {
			return isset(ItilBrand::FONTS[$s]) ? $s : throw $fnBad();
		}
		if (isset(self::CHOICES[$sKey])) {
			return in_array($s, self::CHOICES[$sKey], true) ? $s : throw $fnBad();
		}
		if (in_array($sKey, self::URLS, true)) {
			return $s === '' || (filter_var($s, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $s)) ? $s : throw $fnBad();
		}
		if ($sKey === 'support_email') {
			return $s === '' || filter_var($s, FILTER_VALIDATE_EMAIL) ? $s : throw $fnBad();
		}
		if (in_array($sKey, ['banner_from', 'banner_to'], true)) {
			return $s === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : throw $fnBad();
		}
		if (str_starts_with($sKey, 'asset_')) {
			return $s === '' || ItilBrand::AssetPath($s) !== null ? $s : throw $fnBad();
		}
		if (str_starts_with($sKey, 'css_')) {
			// Une feuille de style ne doit ni charger de ressource externe (fuite de données), ni sortir de son contexte
			if (strlen($s) > 50000 || preg_match('#@import|expression\s*\(|</|//|\\\\0*(?:2f|3a)#i', $s)) {
				throw new UserError(Ui::T('CSS refusé : 50 000 caractères au plus, sans @import ni ressource externe.', 'CSS rejected: 50,000 characters at most, no @import nor external resource.'));
			}

			return $s;
		}
		if ($sKey === 'name' && ($s === '' || mb_strlen($s) > 40 || preg_match('/[<>"\'`\\\\%\x00-\x1F]/u', $s))) {
			throw new UserError(Ui::T('Nom : 1 à 40 caractères, sans < > " \' ` \\ %.', 'Name: 1 to 40 characters, without < > " \' ` \\ %.'));
		}

		return mb_substr($s, 0, 1000);
	}

	public static function AddAsset(string $sName, string $sBase64): array
	{
		$sData = base64_decode($sBase64, true);
		if ($sData === false || $sData === '' || strlen($sData) > self::MAX_ASSET) {
			throw new UserError(Ui::T('Image illisible ou de plus de 4 Mo.', 'Unreadable image, or larger than 4 MB.'));
		}
		$sExt = self::Detect($sData);
		self::EnsureDirs();
		$sFile = substr(hash('sha256', $sData), 0, 16).'.'.$sExt;
		self::Write("assets/$sFile", $sData);

		return ['file' => $sFile];
	}

	/** Le contenu décide du type, jamais le nom envoyé */
	private static function Detect(string $sData): string
	{
		$sMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($sData);
		$aTypes = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/vnd.microsoft.icon' => 'ico', 'image/x-icon' => 'ico'];
		if (isset($aTypes[$sMime])) {
			return $aTypes[$sMime];
		}
		$oDoc = new \DOMDocument();
		if (!str_contains($sData, '<!ENTITY') && @$oDoc->loadXML($sData, LIBXML_NONET) && $oDoc->documentElement->localName === 'svg') {
			foreach ($oDoc->getElementsByTagName('*') as $oNode) {
				$bBad = in_array(strtolower($oNode->localName), ['script', 'foreignobject', 'iframe', 'object', 'embed'], true);
				foreach ($oNode->attributes as $oAttr) {
					$bBad = $bBad || stripos($oAttr->localName, 'on') === 0 || preg_match('#^\s*(javascript:|https?:|//)#i', $oAttr->value);
				}
				if ($bBad) {
					throw new UserError(Ui::T('SVG refusé : il contient un script ou un lien externe.', 'SVG rejected: it contains a script or an external link.'));
				}
			}

			return 'svg';
		}
		throw new UserError(Ui::T('Format non accepté. Utilisez PNG, JPEG, WebP, GIF, ICO ou SVG.', 'Unsupported format. Use PNG, JPEG, WebP, GIF, ICO or SVG.'));
	}

	public static function Export(): array
	{
		$aStore = ItilBrand::Store();
		$aAssets = [];
		foreach ($aStore['profiles'] as $aProfile) {
			foreach ($aProfile['values'] as $sKey => $value) {
				if (str_starts_with($sKey, 'asset_') && $value !== '' && ($sPath = ItilBrand::AssetPath($value)) !== null) {
					$aAssets[$value] = base64_encode(file_get_contents($sPath));
				}
			}
		}

		return ['format' => 'itil-white-label', 'version' => 1, 'profiles' => $aStore['profiles'], 'assets' => $aAssets];
	}

	public static function Import(mixed $bundle): array
	{
		if (!is_array($bundle) || ($bundle['format'] ?? '') !== 'itil-white-label' || !is_array($bundle['profiles'] ?? null)) {
			throw new UserError(Ui::T('Ce fichier n\'est pas un export de marque blanche.', 'This file is not a white label export.'));
		}
		foreach ((array) ($bundle['assets'] ?? []) as $sName => $sData) {
			$aAsset = self::AddAsset((string) $sName, (string) $sData);
			if ($aAsset['file'] !== $sName) {
				throw new UserError(Ui::T("Image altérée dans l'export : $sName", "Corrupted image in the export: $sName"));
			}
		}

		return self::Save($bundle['profiles'], (int) ItilBrand::Store()['revision'], Ui::T('Import', 'Import'));
	}

	public static function History(): array
	{
		$aOut = [];
		foreach (array_reverse(glob(ItilBrand::Dir().'/history/*.json') ?: []) as $sFile) {
			$a = json_decode(file_get_contents($sFile), true);
			$aOut[] = ['file' => basename($sFile), 'revision' => $a['revision'], 'at' => $a['at'] ?? '', 'by' => $a['by'] ?? '', 'name' => $a['profiles']['default']['values']['name'] ?? ItilBrand::DEFAULT_NAME];
		}

		return $aOut;
	}

	public static function Restore(string $sFile): array
	{
		$sPath = ItilBrand::Dir().'/history/'.$sFile;
		if (!preg_match('/^\d{6}\.json$/', $sFile) || !is_file($sPath)) {
			throw new UserError(Ui::T('Version introuvable.', 'Version not found.'));
		}

		return self::Save(json_decode(file_get_contents($sPath), true)['profiles'], (int) ItilBrand::Store()['revision'], Ui::T('Retour à la version ', 'Back to version ').(int) $sFile);
	}

	public static function Preview(string $sPrimary, string $sNav, string $sNavText, string $sLogin, string $sAccent): array
	{
		foreach ([$sPrimary, $sNav, $sNavText, $sLogin, $sAccent] as $s) {
			if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $s)) {
				throw new UserError(Ui::T('Couleur invalide.', 'Invalid color.'));
			}
		}

		return [
			'palette' => ItilBrand::Palette($sPrimary), 'ink' => ItilBrand::Ink($sPrimary), 'login_ink' => ItilBrand::Ink($sLogin),
			'contrast' => ['primary' => round(ItilBrand::Contrast($sPrimary, '#FFFFFF'), 2), 'nav' => round(ItilBrand::Contrast($sNav, $sNavText), 2)],
		];
	}

	private static function EnsureDirs(): void
	{
		foreach (['', '/assets', '/history'] as $sDir) {
			if (!is_dir(ItilBrand::Dir().$sDir) && !mkdir(ItilBrand::Dir().$sDir, 0750, true)) {
				throw new UserError(Ui::T('Répertoire data non inscriptible.', 'Data directory is not writable.'));
			}
		}
	}

	private static function Write(string $sFile, string $sData): void
	{
		$sPath = ItilBrand::Dir().'/'.$sFile;
		if (file_put_contents("$sPath.tmp", $sData) !== strlen($sData) || !rename("$sPath.tmp", $sPath)) {
			throw new UserError(Ui::T('Écriture impossible (disque plein ?).', 'Write failed (disk full?).'));
		}
	}

	/** Supprime les images absentes des réglages et de l'historique, après un délai qui protège les envois en cours */
	private static function PurgeAssets(): void
	{
		$sUsed = file_get_contents(ItilBrand::Dir().'/brand.json').implode('', array_map('file_get_contents', glob(ItilBrand::Dir().'/history/*.json') ?: []));
		foreach (glob(ItilBrand::Dir().'/assets/*') ?: [] as $sPath) {
			if (!str_contains($sUsed, basename($sPath)) && filemtime($sPath) < time() - 86400) {
				unlink($sPath);
			}
		}
	}
}
