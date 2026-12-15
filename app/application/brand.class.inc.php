<?php

/**
 * Marque blanche : lecture des réglages de marque, sans aucune dépendance (utilisable avant le démarrage de l'application).
 *
 * Les réglages sont dans data/itil-suite/brand.json. Plusieurs profils peuvent coexister ; le nom d'hôte
 * de la requête choisit le profil, et tout réglage absent d'un profil est hérité du profil par défaut.
 *
 * @copyright Copyright (C) 2026 Optimium Nexus LLC
 * @license   https://opensource.org/licenses/AGPL-3.0
 */
class ItilBrand
{
	public const DEFAULT_NAME = 'ITIL-AGENTIC-MANAGER';
	private const DIR = __DIR__.'/../data/itil-suite';

	/** Valeurs livrées ; une chaîne vide signifie « garder l'apparence d'origine » */
	public const DEFAULTS = [
		'name' => self::DEFAULT_NAME, 'tagline' => '', 'company' => '', 'website' => '', 'help_url' => '',
		'support_email' => '', 'support_phone' => '', 'footer' => '',
		'primary' => '#0F7F7F', 'accent' => '#F4A63A', 'nav_bg' => '#0D4046', 'nav_text' => '#FFFFFF', 'page_bg' => '#F3F6F6',
		'font' => 'instrument', 'font_scale' => 100, 'radius' => 10, 'density' => 'normal', 'motion' => true,
		'login_layout' => 'split', 'login_title' => '', 'login_message' => '', 'login_bg' => '#0D4046',
		'banner_text' => '', 'banner_level' => 'info', 'banner_from' => '', 'banner_to' => '', 'banner_scope' => 'all',
		'mail_footer' => '', 'mail_bg' => '#F3F6F6',
		'css_console' => '', 'css_portal' => '', 'css_login' => '',
		'asset_main_logo_full' => '', 'asset_main_logo_compact' => '', 'asset_portal_logo' => '', 'asset_login_logo' => '',
		'asset_main_favicon' => '', 'asset_login_background' => '', 'asset_mail_logo' => '',
	];
	public const FONTS = [
		'instrument' => "'Instrument Sans', system-ui, sans-serif",
		'hanken' => "'Hanken Grotesk', system-ui, sans-serif",
		'raleway' => "Raleway, system-ui, sans-serif",
		'system' => "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif",
	];
	private const SHADES = ['100' => 94, '200' => 80, '300' => 62, '400' => 36, '500' => 14, '600' => 0, '700' => -16, '800' => -32, '900' => -47, '950' => -64];
	private const NATIVE = ['100' => '#EFFAF9', '200' => '#CDEFEC', '300' => '#9EDDD8', '400' => '#5CC0BA', '500' => '#1FA29C', '600' => '#0F7F7F', '700' => '#0E686B', '800' => '#0D5257', '900' => '#0D4046', '950' => '#0A2C32'];

	private static ?array $aStore = null;
	private static array $aResolved = [];

	public static function Dir(): string
	{
		return self::DIR;
	}

	public static function Store(): array
	{
		if (self::$aStore === null) {
			$aData = json_decode((string) @file_get_contents(self::DIR.'/brand.json'), true);
			self::$aStore = is_array($aData) && isset($aData['profiles']['default']) ? $aData : ['revision' => 0, 'profiles' => ['default' => ['label' => 'Défaut', 'hosts' => [], 'values' => []]]];
		}

		return self::$aStore;
	}

	public static function Reset(): void
	{
		self::$aStore = null;
		self::$aResolved = [];
	}

	public static function CurrentProfile(): string
	{
		$sHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
		foreach (self::Store()['profiles'] as $sId => $aProfile) {
			if ($sHost !== '' && in_array($sHost, $aProfile['hosts'] ?? [], true)) {
				return (string) $sId;
			}
		}

		return 'default';
	}

	public static function Values(?string $sProfile = null): array
	{
		$sProfile ??= self::CurrentProfile();
		if (!isset(self::$aResolved[$sProfile])) {
			$aProfiles = self::Store()['profiles'];
			self::$aResolved[$sProfile] = array_merge(self::DEFAULTS, $aProfiles['default']['values'] ?? [], $aProfiles[$sProfile]['values'] ?? []);
		}

		return self::$aResolved[$sProfile];
	}

	public static function Get(string $sKey, ?string $sProfile = null): mixed
	{
		return self::Values($sProfile)[$sKey] ?? null;
	}

	/** Nom affiché : jamais de caractère significatif en HTML, SQL ou en-tête HTTP */
	public static function Name(): string
	{
		$sName = trim(preg_replace('/[<>"\'`\\\\\x00-\x1F%]/u', '', (string) self::Get('name')) ?? '');

		return $sName === '' ? self::DEFAULT_NAME : $sName;
	}

	/** Les textes livrés citent le nom d'origine du produit : il est remplacé à l'affichage. */
	public static function Text(string $sText): string
	{
		$sName = self::Name();

		return $sName === self::DEFAULT_NAME ? $sText : str_replace(self::DEFAULT_NAME, $sName, $sText);
	}

	/** Chemin relatif (URL) d'une image personnalisée, ou null pour garder l'image livrée */
	public static function AssetUrl(string $sSlot, ?string $sProfile = null): ?string
	{
		$sFile = (string) self::Get('asset_'.$sSlot, $sProfile);

		return $sFile === '' || self::AssetPath($sFile) === null ? null : 'pages/brand.php?a=asset&f='.rawurlencode($sFile);
	}

	public static function AssetPath(string $sFile): ?string
	{
		if (!preg_match('/^[a-f0-9]{16}\.(png|jpg|webp|svg|ico|gif)$/', $sFile)) {
			return null;
		}
		$sPath = self::DIR.'/assets/'.$sFile;

		return is_file($sPath) ? $sPath : null;
	}

	/** Dix nuances déduites de la couleur principale */
	public static function Palette(string $sPrimary): array
	{
		if (strcasecmp($sPrimary, self::NATIVE['600']) === 0) {
			return self::NATIVE;
		}
		[$r, $g, $b] = sscanf($sPrimary, '#%02x%02x%02x');
		$aPalette = [];
		foreach (self::SHADES as $iShade => $iMix) {
			$iTarget = $iMix >= 0 ? 255 : 0;
			$f = abs($iMix) / 100;
			$aPalette[$iShade] = sprintf('#%02X%02X%02X', (int) round($r + ($iTarget - $r) * $f), (int) round($g + ($iTarget - $g) * $f), (int) round($b + ($iTarget - $b) * $f));
		}

		return $aPalette;
	}

	/** Remplace les nuances d'origine d'une feuille de style par des variables */
	public static function Themable(string $sCss): string
	{
		foreach (self::NATIVE as $iShade => $sHex) {
			$sCss = preg_replace('/(?<![\w-])'.$sHex.'\b/i', "var(--its-p-$iShade,$sHex)", $sCss);
		}

		return preg_replace('/font-family:\s*"Raleway",/', 'font-family:var(--its-font,system-ui),', $sCss);
	}

	/** Texte lisible (noir ou blanc) sur une couleur */
	public static function Ink(string $sColor): string
	{
		return self::Contrast($sColor, '#FFFFFF') >= 4.5 || self::Contrast($sColor, '#FFFFFF') >= self::Contrast($sColor, '#102A30') ? '#FFFFFF' : '#102A30';
	}

	public static function Contrast(string $sA, string $sB): float
	{
		$fnLum = static function (string $s): float {
			$a = array_map(static fn ($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, sscanf($s, '#%02x%02x%02x'));

			return 0.2126 * $a[0] + 0.7152 * $a[1] + 0.0722 * $a[2];
		};
		$a = [$fnLum($sA), $fnLum($sB)];

		return (max($a) + 0.05) / (min($a) + 0.05);
	}

	/** Feuille de style du profil courant, pour console, portal ou login */
	public static function Css(string $sScope): string
	{
		$v = self::Values();
		$sCss = ':root{';
		foreach (self::Palette($v['primary']) as $iShade => $sHex) {
			$sCss .= "--its-p-$iShade:$sHex;--ibo-color-primary-$iShade:$sHex;";
		}
		$iRadius = (int) $v['radius'];
		$sCss .= "--its-on-primary:".self::Ink($v['primary']).";--its-accent:{$v['accent']};--its-on-accent:".self::Ink($v['accent']).';'
			."--its-nav-bg:{$v['nav_bg']};--its-nav-text:{$v['nav_text']};--its-page-bg:{$v['page_bg']};--its-login-bg:{$v['login_bg']};--its-login-ink:".self::Ink($v['login_bg']).';'
			.'--its-font:'.(self::FONTS[$v['font']] ?? self::FONTS['system']).';--its-scale:'.((int) $v['font_scale'] / 100).';'
			."--its-radius:{$iRadius}px;--its-radius-s:".(int) round($iRadius * 0.6).'px;'
			.'--its-pad:'.['compact' => '6px', 'normal' => '9px', 'airy' => '13px'][$v['density']].';}';
		if (!$v['motion']) {
			$sCss .= '*,*::before,*::after{animation:none!important;transition:none!important}';
		}
		if ($sScope === 'login' && ($sBg = self::AssetUrl('login_background')) !== null) {
			$sCss .= "#its-login-art{background-image:url('brand.php?".substr($sBg, strlen('pages/brand.php?'))."')}";
		}

		return $sCss."\n".(string) ($v['css_'.$sScope] ?? '');
	}

	public static function Revision(): string
	{
		return substr(md5(json_encode(self::Store())), 0, 10);
	}

	public static function Banner(string $sScope): ?array
	{
		$v = self::Values();
		$sToday = date('Y-m-d');
		if (trim($v['banner_text']) === '' || !in_array($v['banner_scope'], ['all', $sScope], true)
			|| ($v['banner_from'] !== '' && $sToday < $v['banner_from']) || ($v['banner_to'] !== '' && $sToday > $v['banner_to'])) {
			return null;
		}

		return ['text' => $v['banner_text'], 'level' => $v['banner_level']];
	}
}
