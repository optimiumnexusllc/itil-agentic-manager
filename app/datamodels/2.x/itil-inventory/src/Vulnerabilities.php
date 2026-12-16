<?php

namespace ItilSuite\Inventory;

use DBObject;
use iBackgroundProcess;
use ItilSuite\Db;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/**
 * Rapproche les versions installées des failles publiées.
 * Linux : base OSV, par paquet source de la distribution. Windows et macOS : base NVD, par référence CPE.
 * Seuls un nom de logiciel et une version sortent du serveur, jamais un nom de machine.
 */
class Vulnerabilities
{
	public const LEVELS = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];
	/** Logiciels courants : nom affiché => éditeur:produit dans la base NVD */
	private const CPE = [
		'/^Mozilla Firefox|^Firefox$/i' => 'mozilla:firefox', '/^Mozilla Thunderbird|^Thunderbird$/i' => 'mozilla:thunderbird', '/^Google Chrome$/i' => 'google:chrome', '/^Microsoft Edge$/i' => 'microsoft:edge_chromium', '/^7-Zip/i' => '7-zip:7-zip', '/^VLC( media player)?$/i' => 'videolan:vlc_media_player', '/^Adobe Acrobat( Reader| \(64-bit\))?( DC)?/i' => 'adobe:acrobat_reader_dc',
		'/^Notepad\+\+/i' => 'notepad-plus-plus:notepad\+\+', '/^Python( 3[\d.]*)?( Core Interpreter)?$/i' => 'python:python', '/^Node\.js$/i' => 'nodejs:node.js', '/^Git$/i' => 'git-scm:git', '/^PuTTY/i' => 'putty:putty', '/^WinSCP/i' => 'winscp:winscp', '/^FileZilla( Client)?/i' => 'filezilla-project:filezilla_client', '/^KeePass Password Safe/i' => 'keepass:keepass', '/^KeePassXC/i' => 'keepassxc:keepassxc', '/^LibreOffice/i' => 'libreoffice:libreoffice', '/^TeamViewer/i' => 'teamviewer:teamviewer', '/^AnyDesk/i' => 'anydesk:anydesk',
		'/^Wireshark/i' => 'wireshark:wireshark', '/^OpenVPN/i' => 'openvpn:openvpn', '/^WinRAR/i' => 'rarlab:winrar', '/^GIMP/i' => 'gimp:gimp', '/^VMware Tools/i' => 'vmware:tools', '/^Oracle VM VirtualBox/i' => 'oracle:vm_virtualbox', '/^Docker Desktop/i' => 'docker:desktop', '/^Zoom( Workplace)?$|^zoom\.us$/i' => 'zoom:zoom', '/^Foxit (PDF )?Reader/i' => 'foxit:pdf_reader', '/^Citrix Workspace/i' => 'citrix:workspace', '/^MariaDB/i' => 'mariadb:mariadb', '/^PostgreSQL/i' => 'postgresql:postgresql', '/^Apache Tomcat/i' => 'apache:tomcat', '/^PHP$/i' => 'php:php', '/^OpenSSL/i' => 'openssl:openssl', '/^Grafana/i' => 'grafana:grafana', '/^Jenkins/i' => 'jenkins:jenkins',
	];

	public static function Cpe(string $sTitle): string
	{
		foreach (self::CPE as $sPattern => $sCpe) {
			if (preg_match($sPattern, $sTitle)) {
				return $sCpe;
			}
		}

		return '';
	}

	private static function Http(string $sUrl, ?array $aPost = null, array $aHeaders = []): array
	{
		$r = curl_init($sUrl);
		curl_setopt_array($r, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_PROTOCOLS_STR => 'https,http', CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'itil-inventory', CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', ...$aHeaders]]);
		$aPost !== null && curl_setopt($r, CURLOPT_POSTFIELDS, json_encode($aPost, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
		$s = curl_exec($r);
		$iCode = (int) curl_getinfo($r, CURLINFO_RESPONSE_CODE);
		$sHost = (string) parse_url($sUrl, PHP_URL_HOST);
		$s !== false || throw new UserError("$sHost : ".curl_error($r));
		$a = json_decode((string) $s, true);
		$iCode === 200 && is_array($a) || throw new UserError("$sHost : HTTP $iCode", $iCode);

		return $a;
	}

	/** Refus qui ne vise que cette demande : les suivantes peuvent réussir */
	private static function OnlyThis(UserError $e): bool
	{
		return $e->getCode() >= 400 && $e->getCode() < 500 && !in_array($e->getCode(), [401, 403, 407, 408, 429], true);
	}

	/** Score de base CVSS 3.x depuis son vecteur, selon la formule publiée par FIRST */
	public static function Score(string $sVector): float
	{
		if (!preg_match('#^CVSS:3\.[01]/#', $sVector)) {
			return 0.0;
		}
		$m = [];
		foreach (array_slice(explode('/', $sVector), 1) as $s) {
			[$k, $v] = array_pad(explode(':', $s, 2), 2, '');
			$m[$k] = $v;
		}
		$bScope = ($m['S'] ?? '') === 'C';
		$aW = ['AV' => ['N' => .85, 'A' => .62, 'L' => .55, 'P' => .2], 'AC' => ['L' => .77, 'H' => .44], 'PR' => ['N' => .85, 'L' => $bScope ? .68 : .62, 'H' => $bScope ? .5 : .27], 'UI' => ['N' => .85, 'R' => .62]];
		$aI = ['H' => .56, 'L' => .22, 'N' => 0.0];
		$fExploit = 8.22;
		foreach ($aW as $k => $aValues) {
			$fExploit *= $aValues[$m[$k] ?? ''] ?? 0;
		}
		$fIss = 1 - (1 - ($aI[$m['C'] ?? ''] ?? 0)) * (1 - ($aI[$m['I'] ?? ''] ?? 0)) * (1 - ($aI[$m['A'] ?? ''] ?? 0));
		$fImpact = $bScope ? 7.52 * ($fIss - .029) - 3.25 * ($fIss - .02) ** 15 : 6.42 * $fIss;
		if ($fImpact <= 0 || $fExploit <= 0) {
			return 0.0;
		}
		$i = (int) round(min($bScope ? 1.08 * ($fImpact + $fExploit) : $fImpact + $fExploit, 10) * 100000);

		return $i % 10000 === 0 ? $i / 100000 : (intdiv($i, 10000) + 1) / 10;
	}

	private static function Level(float $fScore): string
	{
		return $fScore >= 9 ? 'critical' : ($fScore >= 7 ? 'high' : ($fScore >= 4 ? 'medium' : 'low'));
	}

	// --- OSV ----------------------------------------------------------------------------------------------------

	/** @param array<int, array{0: string, 1: string, 2: string}> $aQueries [écosystème, paquet, version] @return array<int, string[]> */
	private static function OsvIds(string $sBase, array $aQueries): array
	{
		$aOut = array_fill(0, count($aQueries), []);
		$aTodo = [];
		foreach ($aQueries as $i => [$sEcosystem, $sPackage, $sVersion]) {
			$aTodo[$i] = ['package' => ['ecosystem' => $sEcosystem, 'name' => $sPackage], 'version' => $sVersion];
		}
		for ($iPage = 0; $aTodo !== [] && $iPage < 20; $iPage++) {
			$aKeys = array_keys($aTodo);
			$r = self::Http("$sBase/v1/querybatch", ['queries' => array_values($aTodo)]);
			$aNext = [];
			foreach ((array) ($r['results'] ?? []) as $j => $x) {
				foreach ((array) ($x['vulns'] ?? []) as $v) {
					$aOut[$aKeys[$j]][] = (string) $v['id'];
				}
				if (!empty($x['next_page_token'])) {
					$aNext[$aKeys[$j]] = ['page_token' => $x['next_page_token']] + $aTodo[$aKeys[$j]];
				}
			}
			$aTodo = $aNext;
		}

		return $aOut;
	}

	/** Détail d'une faille, gardé sur disque : une même faille concerne beaucoup de machines */
	private static function OsvDetail(string $sBase, string $sId): array
	{
		preg_match('/^[A-Za-z0-9._:\-]{3,80}$/', $sId) || throw new UserError("identifiant OSV inattendu : $sId");
		$sDir = \ItilBrand::Dir().'/osv';
		is_dir($sDir) || mkdir($sDir, 0750, true);
		$sFile = "$sDir/".str_replace(':', '_', $sId).'.json';
		if (@filemtime($sFile) > time() - 7 * 86400) {
			return (array) json_decode((string) file_get_contents($sFile), true);
		}
		$v = self::Http("$sBase/v1/vulns/".rawurlencode($sId));
		$a = ['reference' => $sId, 'summary' => mb_substr(trim((string) ($v['summary'] ?? '')) ?: trim((string) ($v['details'] ?? '')), 0, 600), 'published' => (string) ($v['published'] ?? ''), 'score' => 0.0, 'severity' => '', 'fixed' => []];
		foreach ([$sId, ...(array) ($v['aliases'] ?? []), ...(array) ($v['upstream'] ?? []), ...(array) ($v['related'] ?? [])] as $s) {
			if (preg_match('/(CVE-\d{4}-\d+)/', (string) $s, $m)) {
				$a['reference'] = $m[1];
				break;
			}
		}
		$aSeverities = (array) ($v['severity'] ?? []);
		foreach ((array) ($v['affected'] ?? []) as $x) {
			$aSeverities = array_merge($aSeverities, (array) ($x['severity'] ?? []));
			foreach ((array) ($x['ranges'] ?? []) as $r) {
				foreach ((array) ($r['events'] ?? []) as $e) {
					isset($e['fixed']) && $a['fixed'][($x['package']['ecosystem'] ?? '')."\t".($x['package']['name'] ?? '')] = (string) $e['fixed'];
				}
			}
		}
		$sText = strtolower((string) ($v['database_specific']['severity'] ?? ''));
		foreach ($aSeverities as $x) {
			$a['score'] = max($a['score'], self::Score((string) ($x['score'] ?? '')));
			!str_starts_with((string) ($x['type'] ?? ''), 'CVSS') && $sText = strtolower((string) ($x['score'] ?? ''));
		}
		// L'avis de la distribution prime : elle sait comment elle compile et configure le paquet
		$a['severity'] = ['negligible' => 'low', 'low' => 'low', 'medium' => 'medium', 'moderate' => 'medium', 'high' => 'high', 'important' => 'high', 'critical' => 'critical'][$sText] ?? self::Level($a['score']);
		file_put_contents($sFile, json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);

		return $a;
	}

	// --- NVD ----------------------------------------------------------------------------------------------------

	private static function Nvd(array $s, string $sCpe, string $sVersion): array
	{
		// Une version n'est utile que sous sa forme numérique : « 24.07 (x64) » ou « build 5 » ne correspondraient à rien
		if (!preg_match('/^\d+(\.\d+)*[a-z0-9]*/i', $sVersion, $m)) {
			return [];
		}
		$aOut = [];
		// Le nom complet donne les failles de cette version exacte. Une version absente du dictionnaire NVD se cherche par intervalle
		$sQuery = 'cpeName='.rawurlencode("cpe:2.3:a:$sCpe:{$m[0]}:*:*:*:*:*:*:*");
		$aKey = $s['nvd_key'] !== '' ? ['apiKey: '.$s['nvd_key']] : [];
		for ($iStart = 0, $iTotal = 1; $iStart < $iTotal && $iStart < 4000; $iStart += 500) {
			$iStart > 0 && self::Pause($s);
			$fnAsk = static fn (string $sQuery) => self::Http($s['nvd_url'].'/rest/json/cves/2.0?noRejected&resultsPerPage=500&startIndex='.$iStart.'&'.$sQuery, null, $aKey);
			try {
				$r = $fnAsk($sQuery);
			} catch (UserError $e) {
				$iStart === 0 && $e->getCode() === 404 || throw $e;
				$r = [];
			}
			if ($iStart === 0 && (int) ($r['totalResults'] ?? 0) === 0) {
				self::Pause($s);
				$sQuery = 'virtualMatchString='.rawurlencode("cpe:2.3:a:$sCpe")."&versionStart={$m[0]}&versionStartType=including&versionEnd={$m[0]}&versionEndType=including";
				$r = $fnAsk($sQuery);
			}
			$iTotal = (int) ($r['totalResults'] ?? 0);
			foreach ((array) ($r['vulnerabilities'] ?? []) as $v) {
				$c = $v['cve'] ?? [];
				$fScore = 0.0;
				foreach (['cvssMetricV31', 'cvssMetricV30', 'cvssMetricV40', 'cvssMetricV2'] as $sKey) {
					if (isset($c['metrics'][$sKey][0]['cvssData']['baseScore'])) {
						$fScore = (float) $c['metrics'][$sKey][0]['cvssData']['baseScore'];
						break;
					}
				}
				$sFixed = '';
				foreach ((array) ($c['configurations'] ?? []) as $x) {
					foreach ((array) ($x['nodes'] ?? []) as $n) {
						foreach ((array) ($n['cpeMatch'] ?? []) as $y) {
							if (($y['vulnerable'] ?? true) === true && str_contains((string) ($y['criteria'] ?? ''), ":$sCpe:") && isset($y['versionEndExcluding']) && version_compare($m[0], $y['versionEndExcluding'], '<') && ($sFixed === '' || version_compare($y['versionEndExcluding'], $sFixed, '<'))) {
								$sFixed = (string) $y['versionEndExcluding'];
							}
						}
					}
				}
				if ($sFixed === '') {
					continue; // logiciel cité sans être en cause, ou sans version corrigée : rien à installer
				}
				$sText = '';
				foreach ((array) ($c['descriptions'] ?? []) as $x) {
					($x['lang'] ?? '') === 'en' && $sText = (string) $x['value'];
				}
				$aOut[(string) $c['id']] = ['reference' => (string) $c['id'], 'summary' => mb_substr($sText, 0, 600), 'published' => (string) ($c['published'] ?? ''), 'score' => $fScore, 'severity' => self::Level($fScore), 'fixed_in' => $sFixed];
			}
		}

		return $aOut;
	}

	/** Sans clé, la base NVD accepte cinq demandes par demi-minute */
	private static function Pause(array $s): void
	{
		str_contains($s['nvd_url'], 'nvd.nist.gov') && sleep($s['nvd_key'] !== '' ? 1 : 6);
	}

	// --- Passage ------------------------------------------------------------------------------------------------

	public static function Run(int $iUntil): string
	{
		$s = Inventory::Settings();
		$sLimit = date('Y-m-d H:i:s', time() - 86400);
		$iPairs = 0;
		$aErrors = [];
		// Un même couple logiciel-version n'est demandé qu'une fois, quel que soit le nombre de machines
		$fnPairs = static function (string $sWhere, int $iMax) use ($sLimit): array {
			$aPairs = [];
			$oSet = Db::Set("SELECT InstalledSoftware AS i JOIN SoftwareTitle AS t ON i.title_id = t.id WHERE (ISNULL(i.checked_at) OR i.checked_at < :d) AND $sWhere", ['d' => $sLimit], ['checked_at' => true], 20000);
			while (count($aPairs) <= $iMax && ($o = $oSet->Fetch())) {
				$aPairs[$o->Get('title_id')."\t".$o->Get('version')][] = $o;
			}

			return array_slice($aPairs, 0, $iMax, true);
		};
		$aTitles = [];
		$fnTitle = static function (int $i) use (&$aTitles): DBObject {
			return $aTitles[$i] ??= MetaModel::GetObject('SoftwareTitle', $i, true, true);
		};
		// Les paquets Linux peuvent demander des centaines de fiches : ils laissent la moitié du temps aux autres logiciels
		$iHalf = $s['nvd'] && $fnPairs("t.cpe != ''", 1) !== [] ? time() + intdiv(max(0, $iUntil - time()), 2) : $iUntil;
		while ($s['osv'] && time() < $iHalf && ($aPairs = $fnPairs("t.ecosystem != ''", 400)) !== []) {
			try {
				$aQueries = array_map(static function (string $sKey) use ($fnTitle): array {
					[$iTitle, $sVersion] = explode("\t", $sKey);
					$o = $fnTitle((int) $iTitle);

					return [$o->Get('ecosystem'), $o->Get('name'), $sVersion];
				}, array_keys($aPairs));
				$aIds = self::OsvIds($s['osv_url'], $aQueries);
				foreach (array_values($aPairs) as $i => $aInstalled) {
					$aFlaws = [];
					foreach (array_unique($aIds[$i]) as $sId) {
						// Les avis (USN, DSA) regroupent des failles déjà listées une à une
						if (preg_match('/^(USN|DSA|DLA|DTSA)-/', $sId)) {
							continue;
						}
						if (time() >= $iHalf) {
							break 3; // les fiches déjà lues sont gardées : le prochain passage reprend ici
						}
						try {
							$f = self::OsvDetail($s['osv_url'], $sId);
						} catch (UserError $e) {
							self::OnlyThis($e) || throw $e;
							$aErrors[$sId] = "$sId : ".$e->getMessage();
							continue;
						}
						$sFixed = $f['fixed'][$aQueries[$i][0]."\t".$aQueries[$i][1]] ?? '';
						// Sans correctif publié, il n'y a rien à installer : la faille n'est pas une tâche
						$sFixed !== '' && $aFlaws[$f['reference']] = $f + ['fixed_in' => $sFixed];
					}
					self::Record($aInstalled, $aFlaws);
					$iPairs++;
				}
			} catch (UserError $e) {
				$aErrors[] = $e->getMessage();
				break;
			}
		}
		$iPause = $s['nvd_key'] !== '' ? 1 : 6;
		foreach ($s['nvd'] && time() < $iUntil ? $fnPairs("t.cpe != ''", 200) : [] as $sKey => $aInstalled) {
			if (time() + $iPause > $iUntil) {
				break;
			}
			[$iTitle, $sVersion] = explode("\t", $sKey);
			try {
				self::Record($aInstalled, self::Nvd($s, $fnTitle((int) $iTitle)->Get('cpe'), $sVersion));
				$iPairs++;
			} catch (UserError $e) {
				$aErrors[] = $fnTitle((int) $iTitle)->Get('name').' : '.$e->getMessage();
				if (!self::OnlyThis($e)) {
					break;
				}
				self::Checked($aInstalled); // identifiant refusé par la base : on y revient demain, les autres passent
			}
			self::Pause($s);
		}
		try {
			self::Exploited($s);
		} catch (UserError $e) {
			$aErrors[] = $e->getMessage();
		}
		$iTickets = $s['tickets'] ? self::Tickets($s, max($iUntil, time() + 60)) : 0;
		file_put_contents(\ItilBrand::Dir().'/flaws.json', json_encode(['at' => time(), 'pairs' => $iPairs, 'errors' => array_values(array_slice($aErrors, 0, 20))]), LOCK_EX);

		return "$iPairs version(s) vérifiée(s), $iTickets ticket(s)".($aErrors === [] ? '' : ' ; '.implode(' ; ', $aErrors));
	}

	/** @param DBObject[] $aInstalled même logiciel, même version, plusieurs machines */
	private static function Record(array $aInstalled, array $aFlaws): void
	{
		$sNow = date('Y-m-d H:i:s');
		$aKeys = [];
		foreach ($aFlaws as $f) {
			$o = Db::One('SELECT SoftwareFlaw WHERE reference = :r', ['r' => $f['reference']]) ?? MetaModel::NewObject('SoftwareFlaw', ['reference' => $f['reference']]);
			$o->Set('summary', $f['summary']);
			$o->Set('score', $f['score'] > 0 ? number_format($f['score'], 1, '.', '') : '');
			// La même faille peut être vue par plusieurs sources : la plus grave l'emporte
			if ($o->IsNew() || self::LEVELS[$f['severity']] > self::LEVELS[$o->Get('severity')]) {
				$o->Set('severity', $f['severity']);
			}
			$f['published'] !== '' && $o->Set('published_at', date('Y-m-d H:i:s', (int) strtotime($f['published'])));
			$o->Set('link', str_starts_with($f['reference'], 'CVE-') ? 'https://nvd.nist.gov/vuln/detail/'.$f['reference'] : 'https://osv.dev/vulnerability/'.$f['reference']);
			($o->IsNew() || $o->IsModified()) && $o->DBWrite();
			$aKeys[(int) $o->GetKey()] = $f['fixed_in'];
		}
		foreach ($aInstalled as $oSoft) {
			$a = ['a' => $oSoft->Get('agent_id'), 't' => $oSoft->Get('title_id')];
			$aOpen = $aKeys;
			foreach (Db::Set('SELECT FlawExposure WHERE agent_id = :a AND title_id = :t', $a)->ToArray() as $o) {
				$iFlaw = (int) $o->Get('flaw_id');
				if (isset($aOpen[$iFlaw])) {
					if ($o->Get('state') === 'fixed') {
						$o->Set('state', 'open');
						$o->Set('found_at', $sNow);
						$o->Set('fixed_at', null);
						$o->Set('ticket_id', 0);
					}
					$o->Set('installed', $oSoft->Get('version'));
					$o->Set('fixed_in', $aOpen[$iFlaw]);
					$o->IsModified() && $o->DBWrite();
					unset($aOpen[$iFlaw]);
				} elseif ($o->Get('state') !== 'fixed' && $o->Get('installed') === $oSoft->Get('version')) {
					self::Fixed($o); // retirée de la base, ou corrigée par la distribution
				}
			}
			foreach ($aOpen as $iFlaw => $sFixed) {
				MetaModel::NewObject('FlawExposure', ['flaw_id' => $iFlaw, 'title_id' => $a['t'], 'agent_id' => $a['a'], 'installed' => $oSoft->Get('version'), 'fixed_in' => $sFixed, 'found_at' => $sNow])->DBInsert();
			}
		}
		self::Checked($aInstalled);
	}

	private static function Checked(array $aInstalled): void
	{
		foreach ($aInstalled as $oSoft) {
			$oSoft->Set('checked_at', date('Y-m-d H:i:s'));
			$oSoft->DBWrite();
		}
	}

	/** Objet relu une seule fois par passage : une première vérification compte des dizaines de milliers d'expositions */
	private static function Cached(string $sClass, int $iKey): ?DBObject
	{
		static $aCache = [];
		if (count($aCache[$sClass] ?? []) > 5000) {
			$aCache[$sClass] = [];
		}
		$aCache[$sClass][$iKey] ??= [MetaModel::GetObject($sClass, $iKey, false, true)];

		return $aCache[$sClass][$iKey][0];
	}

	private static function Fixed(DBObject $o): void
	{
		$o->Set('state', 'fixed');
		$o->Set('fixed_at', date('Y-m-d H:i:s'));
		$o->DBWrite();
	}

	/** Clôt ce qui visait des versions que la machine n'a plus */
	public static function Close(int $iAgent, int $iTitle): void
	{
		$a = ['a' => $iAgent, 't' => $iTitle];
		$aVersions = Db::Set('SELECT InstalledSoftware WHERE agent_id = :a AND title_id = :t', $a)->GetColumnAsArray('version', false);
		foreach (Db::Set("SELECT FlawExposure WHERE agent_id = :a AND title_id = :t AND state != 'fixed'", $a)->ToArray() as $o) {
			in_array($o->Get('installed'), $aVersions, true) || self::Fixed($o);
		}
	}

	/** Failles dont l'exploitation est constatée, d'après la liste de la CISA */
	private static function Exploited(array $s): void
	{
		$sFile = \ItilBrand::Dir().'/kev.json';
		is_dir(\ItilBrand::Dir()) || mkdir(\ItilBrand::Dir(), 0750, true);
		if (@filemtime($sFile) < time() - 86400) {
			$a = array_column((array) (self::Http($s['kev_url'])['vulnerabilities'] ?? []), 'cveID');
			$a !== [] && file_put_contents($sFile, json_encode(array_values($a)), LOCK_EX);
		}
		$aKnown = array_flip((array) json_decode((string) @file_get_contents($sFile), true));
		foreach (Db::Set("SELECT SoftwareFlaw WHERE exploited = 'no'")->ToArray() as $o) {
			if (isset($aKnown[$o->Get('reference')])) {
				$o->Set('exploited', 'yes');
				$o->DBWrite();
			}
		}
	}

	/**
	 * Un ticket par logiciel à mettre à jour, ou par distribution pour Linux où tout se corrige d'une commande.
	 * Il liste les machines, s'enrichit tant qu'il est ouvert, et se résout quand plus aucune n'est exposée.
	 */
	private static function Tickets(array $s, int $iUntil): int
	{
		$aLevels = array_keys(array_filter(self::LEVELS, static fn ($i) => $i >= self::LEVELS[$s['threshold']]));
		$sWhere = "e.state = 'open' AND (f.severity IN ('".implode("','", $aLevels)."') OR f.exploited = 'yes')";
		$aGroups = [];
		foreach (Db::Set("SELECT FlawExposure AS e JOIN SoftwareFlaw AS f ON e.flaw_id = f.id WHERE $sWhere")->ToArray() as $o) {
			$oTitle = self::Cached('SoftwareTitle', (int) $o->Get('title_id'));
			$aGroups[$oTitle->Get('ecosystem') ?: $oTitle->Get('name')][] = $o;
		}
		$iCreated = 0;
		$aStatus = [];
		$aLinked = [];
		foreach ($aGroups as $sGroup => $aExposures) {
			if (time() > $iUntil) {
				break; // le reste au prochain passage
			}
			$oTicket = null;
			$aNew = [];
			foreach ($aExposures as $o) {
				$iOne = (int) $o->Get('ticket_id');
				if ($iOne > 0 && !array_key_exists($iOne, $aStatus)) {
					$oOne = MetaModel::GetObject('Ticket', $iOne, false, true);
					$aStatus[$iOne] = $oOne === null ? null : ['open' => !in_array($oOne->Get('status'), ['resolved', 'closed'], true), 'at' => (string) $oOne->Get('resolution_date'), 'ticket' => $oOne];
				}
				if (isset($aStatus[$iOne]) && $aStatus[$iOne]['open']) {
					$oTicket = $aStatus[$iOne]['ticket'];
				} elseif (isset($aStatus[$iOne]) && (string) self::Cached('InventoryAgent', (int) $o->Get('agent_id'))?->Get('last_seen') <= $aStatus[$iOne]['at']) {
					continue; // résolu depuis le dernier relevé : seul le prochain dira si c'est vraiment corrigé
				} elseif (count($aNew) < 3000) {
					$aNew[] = $o;
				}
			}
			if ($aNew === []) {
				continue;
			}
			$sTable = self::Table($aNew);
			if ($oTicket === null) {
				$iWorst = 0;
				$bExploited = false;
				foreach ($aNew as $o) {
					$oFlaw = self::Cached('SoftwareFlaw', (int) $o->Get('flaw_id'));
					$iWorst = max($iWorst, self::LEVELS[$oFlaw->Get('severity')]);
					$bExploited = $bExploited || $oFlaw->Get('exploited') === 'yes';
				}
				$iMachines = count(array_unique(array_map(static fn ($o) => $o->Get('agent_id'), $aNew)));
				$oCaller = Db::One("SELECT Person WHERE name = 'Parc logiciel' AND org_id = :o", ['o' => $s['org_id']]) ?? MetaModel::NewObject('Person', ['name' => 'Parc logiciel', 'first_name' => '-', 'org_id' => $s['org_id']]);
				$oCaller->IsNew() && $oCaller->DBInsert();
				$oTicket = MetaModel::NewObject('UserRequest', ['org_id' => $s['org_id'], 'caller_id' => $oCaller->GetKey(), 'request_type' => 'service_request', 'impact' => $iMachines > 20 ? '1' : ($iMachines > 3 ? '2' : '3'), 'urgency' => $bExploited ? '1' : ($iWorst === 3 ? '2' : '3'),
					'title' => mb_substr(Ui::T("Mettre à jour $sGroup sur $iMachines machine(s)", "Update $sGroup on $iMachines machine(s)").($bExploited ? Ui::T(', faille exploitée', ', exploited flaw') : ''), 0, 200), 'description' => '<p>'.Ui::T('Failles corrigées par une version disponible :', 'Flaws fixed by an available version:').'</p>'.$sTable]);
				$s['team_id'] > 0 && $oTicket->Set('team_id', $s['team_id']);
				$oTicket->DBInsert();
				$iCreated++;
			} else {
				$oLog = $oTicket->Get('private_log');
				$oLog->AddLogEntry('<p>'.Ui::T('S\'ajoutent :', 'Also:')."</p>$sTable", Ui::T('Parc logiciel', 'Software estate'));
				$oTicket->Set('private_log', $oLog);
				$oTicket->DBWrite();
			}
			foreach ($aNew as $o) {
				$o->Set('ticket_id', $oTicket->GetKey());
				$o->DBWrite();
				$iCi = (int) self::Cached('InventoryAgent', (int) $o->Get('agent_id'))?->Get('ci_id');
				$bSeen = isset($aLinked[$oTicket->GetKey()][$iCi]);
				$aLinked[$oTicket->GetKey()][$iCi] = true;
				if ($iCi > 0 && !$bSeen && Db::One('SELECT lnkFunctionalCIToTicket WHERE ticket_id = :t AND functionalci_id = :c', ['t' => $oTicket->GetKey(), 'c' => $iCi]) === null) {
					MetaModel::NewObject('lnkFunctionalCIToTicket', ['functionalci_id' => $iCi, 'ticket_id' => $oTicket->GetKey(), 'impact_code' => 'manual'])->DBInsert();
				}
			}
		}
		// Tout est corrigé : le ticket n'a plus d'objet
		foreach (array_unique(Db::Set("SELECT FlawExposure WHERE ticket_id > 0 AND fixed_at > :d", ['d' => date('Y-m-d H:i:s', time() - 2 * 86400)])->GetColumnAsArray('ticket_id', false)) as $iTicket) {
			$oTicket = MetaModel::GetObject('Ticket', $iTicket, false, true);
			if ($oTicket !== null && !in_array($oTicket->Get('status'), ['resolved', 'closed'], true) && Ui::Count("SELECT FlawExposure WHERE ticket_id = :t AND state = 'open'", ['t' => $iTicket]) === 0) {
				$oTicket->Set('solution', Ui::T('Le dernier relevé montre que toutes les machines sont à jour.', 'The last inventory shows that all machines are up to date.'));
				$oTicket->DBWrite();
				$oTicket->ApplyStimulus('ev_autoresolve');
			}
		}

		return $iCreated;
	}

	private static function Table(array $aExposures): string
	{
		$aRows = [];
		foreach ($aExposures as $o) {
			$oFlaw = self::Cached('SoftwareFlaw', (int) $o->Get('flaw_id'));
			$sKey = $o->Get('title_id')."\t".$o->Get('installed');
			$aRows[$sKey] ??= ['title' => self::Cached('SoftwareTitle', (int) $o->Get('title_id'))->Get('name'), 'from' => $o->Get('installed'), 'to' => '', 'flaws' => [], 'machines' => []];
			if ($aRows[$sKey]['to'] === '' || version_compare($o->Get('fixed_in'), $aRows[$sKey]['to'], '>')) {
				$aRows[$sKey]['to'] = $o->Get('fixed_in');
			}
			$aRows[$sKey]['flaws'][$oFlaw->Get('reference')] = true;
			$aRows[$sKey]['machines'][self::Cached('InventoryAgent', (int) $o->Get('agent_id'))->Get('name')] = true;
		}
		$fnList = static function (array $a, int $iMax): string {
			$a = array_keys($a);

			return Ui::E(implode(', ', array_slice($a, 0, $iMax))).(count($a) > $iMax ? Ui::T(' et '.(count($a) - $iMax).' autres', ' and '.(count($a) - $iMax).' more') : '');
		};
		$s = '';
		foreach (array_slice($aRows, 0, 80) as $r) {
			$s .= '<tr><td>'.Ui::E($r['title']).'</td><td>'.Ui::E($r['from']).'</td><td>'.Ui::E($r['to'] ?: '?').'</td><td>'.$fnList($r['flaws'], 6).'</td><td>'.$fnList($r['machines'], 12).'</td></tr>';
		}

		return '<table><thead><tr><th>'.Ui::T('Logiciel', 'Software').'</th><th>'.Ui::T('Installé', 'Installed').'</th><th>'.Ui::T('Corrigé dans', 'Fixed in').'</th><th>'.Ui::T('Failles', 'Flaws').'</th><th>'.Ui::T('Machines', 'Machines')."</th></tr></thead><tbody>$s</tbody></table>".(count($aRows) > 80 ? '<p>'.Ui::T('La liste complète est dans Parc logiciel > Failles.', 'The full list is in Software estate > Flaws.').'</p>' : '');
	}
}

/** Vérification continue des failles */
class FlawProcess implements iBackgroundProcess
{
	public function GetPeriodicity()
	{
		return 900;
	}

	public function Process($iUnixTimeLimit)
	{
		if (!Inventory::Settings()['flaws']) {
			return 'désactivée';
		}
		\CMDBObject::SetTrackInfo(Ui::T('Parc logiciel', 'Software estate'));

		return Vulnerabilities::Run(min($iUnixTimeLimit, time() + 240));
	}
}
