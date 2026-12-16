<?php

namespace ItilSuite\Discovery;

use ItilSuite\Ui;
use MetaModel;

/**
 * Déduit d'un relevé ce qu'est une machine et dans quelle classe de la CMDB elle va.
 * Chaque indice apporte des points à une catégorie ; la confiance vient du total et de l'écart avec la suivante.
 */
class Classifier
{
	/** Catégorie => classe de la CMDB */
	public const CLASSES = ['server' => 'Server', 'pc' => 'PC', 'network' => 'NetworkDevice', 'printer' => 'Printer', 'phone' => 'IPPhone', 'hypervisor' => 'Hypervisor', 'vm' => 'VirtualMachine', 'nas' => 'NAS', 'storage' => 'StorageSystem', 'peripheral' => 'Peripheral'];
	/** Préfixes MAC des machines virtuelles */
	private const VIRTUAL = ['00:0c:29' => 'VMware', '00:50:56' => 'VMware', '00:05:69' => 'VMware', '00:15:5d' => 'Hyper-V', '52:54:00' => 'KVM', 'bc:24:11' => 'Proxmox', '00:16:3e' => 'Xen', '08:00:27' => 'VirtualBox'];
	/** Numéros d'entreprise SNMP => [marque, catégorie, points] */
	private const ENTERPRISES = [
		9 => ['Cisco', 'network', 70], 2636 => ['Juniper', 'network', 70], 14988 => ['MikroTik', 'network', 80], 41112 => ['Ubiquiti', 'network', 80], 12356 => ['Fortinet', 'network', 85], 25461 => ['Palo Alto Networks', 'network', 85],
		2620 => ['Check Point', 'network', 80], 25506 => ['HPE Comware', 'network', 80], 47196 => ['Aruba', 'network', 80], 14823 => ['Aruba', 'network', 80], 1916 => ['Extreme Networks', 'network', 80], 6527 => ['Nokia', 'network', 80],
		30065 => ['Arista', 'network', 80], 4526 => ['NETGEAR', 'network', 60], 171 => ['D-Link', 'network', 70], 11863 => ['TP-Link', 'network', 70], 2011 => ['Huawei', 'network', 60], 8741 => ['SonicWall', 'network', 85], 21067 => ['Sophos', 'network', 80], 11256 => ['Stormshield', 'network', 85],
		6876 => ['VMware', 'hypervisor', 95], 6574 => ['Synology', 'nas', 95], 24681 => ['QNAP', 'nas', 95], 55062 => ['QNAP', 'nas', 95], 789 => ['NetApp', 'storage', 95], 1139 => ['Dell EMC', 'storage', 90], 12740 => ['Dell EqualLogic', 'storage', 95],
		318 => ['APC', 'peripheral', 80], 534 => ['Eaton', 'peripheral', 80], 2435 => ['Brother', 'printer', 90], 1602 => ['Canon', 'printer', 85], 1347 => ['Kyocera', 'printer', 90], 367 => ['Ricoh', 'printer', 90], 641 => ['Lexmark', 'printer', 90], 253 => ['Xerox', 'printer', 90], 18334 => ['Konica Minolta', 'printer', 90], 1248 => ['Epson', 'printer', 90],
	];

	private array $aPoints = [];
	private array $aWhy = [];

	private function Add(string $sCategory, int $iPoints, string $sWhy): void
	{
		$this->aPoints[$sCategory] = ($this->aPoints[$sCategory] ?? 0) + $iPoints;
		$this->aWhy[$sCategory][] = $sWhy;
	}

	/** @param array $h relevé du collecteur @return array faits retenus : nom, matériel, système, catégorie… */
	public static function Facts(array $h): array
	{
		$oSelf = new self();
		$aPorts = array_flip(array_map('intval', $h['ports'] ?? []));
		$aSnmp = $h['snmp'] ?? [];
		$aSystem = $aSnmp['system'] ?? [];
		$aSsh = $h['ssh'] ?? [];
		$aSmb = $h['smb'] ?? [];
		$sWeb = implode(' ', array_map(static fn ($w) => implode(' ', (array) $w), (array) ($h['web'] ?? [])));
		$sDescr = (string) ($aSystem['descr'] ?? '');
		$f = ['ip' => (string) $h['ip'], 'serial' => self::Serial($aSsh['serial'] ?? $aSnmp['hardware']['serial'] ?? ''), 'vendor' => (string) ($aSsh['vendor'] ?? $aSnmp['hardware']['vendor'] ?? ''), 'model' => (string) ($aSsh['model'] ?? $aSnmp['hardware']['model'] ?? ''),
			'os' => '', 'os_version' => '', 'cpu' => '', 'ram_mb' => (int) ($aSsh['ram_mb'] ?? $aSnmp['ram_mb'] ?? 0), 'type' => '', 'virtual' => ''];
		$f['cpu'] = trim((string) ($aSsh['cpu'] ?? '')).(($aSsh['cpu_count'] ?? 0) > 0 ? ' x '.$aSsh['cpu_count'] : '');

		// --- Nom : celui que la machine se donne, puis le DNS
		$sName = (string) ($aSsh['name'] ?? '') ?: (string) ($aSystem['name'] ?? '') ?: (string) ($aSmb['netbios'] ?? '') ?: (string) ($h['dns'] ?? '');
		$f['fqdn'] = str_contains($sName, '.') ? $sName : (string) ($aSmb['dns'] ?? $h['dns'] ?? '');
		$f['name'] = mb_substr(trim(preg_match('/^\d+\.\d+\.\d+\.\d+$/', $sName) ? $sName : explode('.', $sName)[0]), 0, 120);

		// --- Interfaces
		$aMacs = [];
		$f['interfaces'] = [];
		foreach (array_slice(($aSsh['interfaces'] ?? []) ?: ($aSnmp['interfaces'] ?? []), 0, 600) as $i) {
			$sMac = (string) ($i['mac'] ?? '');
			$sMac !== '' && $aMacs[$sMac] = true;
			$f['interfaces'][] = ['name' => trim((string) ($i['name'] ?? '')) ?: 'if'.($i['index'] ?? count($f['interfaces']) + 1), 'mac' => $sMac, 'ips' => (array) ($i['ips'] ?? []), 'mbps' => (int) ($i['mbps'] ?? 0), 'vlan' => (int) ($i['vlan'] ?? 0), 'comment' => (string) ($i['alias'] ?? ''), 'type' => (int) ($i['type'] ?? 6)];
		}
		$f['mac'] = (string) ($h['mac'] ?? '') ?: (string) (array_key_first($aMacs) ?? '');
		$f['mac'] !== '' && $aMacs[$f['mac']] = true;
		$f['macs'] = array_keys($aMacs);
		$f['mac_vendor'] = self::Vendor($f['mac']);

		$f['hostkey'] = (string) ($h['hostkey'] ?? '');
		$f['hostkey_changed'] = !empty($h['hostkey_changed']);

		// --- Virtualisation
		$sVirt = (string) ($aSsh['virt'] ?? '');
		if ($sVirt !== '' && !in_array($sVirt, ['none', 'lxc-libvirt'], true)) {
			$f['virtual'] = $sVirt;
			$oSelf->Add('vm', 95, Ui::T("machine virtuelle annoncée par le système ($sVirt)", "virtual machine reported by the system ($sVirt)"));
		} elseif (isset(self::VIRTUAL[substr($f['mac'], 0, 8)]) && ($sVirt === '' )) {
			$f['virtual'] = self::VIRTUAL[substr($f['mac'], 0, 8)];
			$oSelf->Add('vm', 75, Ui::T("carte réseau virtuelle {$f['virtual']}", "{$f['virtual']} virtual network card"));
		}

		// --- SNMP
		if ($aSystem !== []) {
			if (preg_match('/^1\.3\.6\.1\.4\.1\.(\d+)/', (string) $aSystem['oid'], $m) && isset(self::ENTERPRISES[(int) $m[1]])) {
				[$sBrand, $sCategory, $iPoints] = self::ENTERPRISES[(int) $m[1]];
				$f['vendor'] = $f['vendor'] ?: $sBrand;
				$oSelf->Add($sCategory, $iPoints, Ui::T("équipement $sBrand (SNMP)", "$sBrand device (SNMP)"));
			}
			$iServices = (int) ($aSystem['services'] ?? 0);
			$bForwards = count($aSnmp['vlans'] ?? []) > 0 || count($aSnmp['fdb'] ?? []) > 0;
			if ($bForwards) {
				$oSelf->Add('network', 60, Ui::T('commute ou porte des VLAN', 'switches or carries VLANs'));
			} elseif (($iServices & 4) !== 0 && ($iServices & 64) === 0) {
				$oSelf->Add('network', 35, Ui::T('route des paquets', 'routes packets'));
			}
			!empty($aSnmp['printer']) && $oSelf->Add('printer', 95, Ui::T('compteurs d\'impression SNMP', 'SNMP print counters'));
			!empty($aSnmp['vms']) && $oSelf->Add('hypervisor', 60, Ui::T('héberge des machines virtuelles', 'hosts virtual machines'));
			foreach (['/switch|router|firewall|access point|wireless|routeros|ios software|junos|fortigate|edgeos/i' => ['network', 40], '/laserjet|printer|imprimante|multifunction|jetdirect/i' => ['printer', 60], '/phone|voip|polycom|yealink|grandstream/i' => ['phone', 70], '/esxi|hyper-v|proxmox/i' => ['hypervisor', 70], '/camera|axis|hikvision|ups|onduleur/i' => ['peripheral', 60], '/synology|qnap|diskstation/i' => ['nas', 70], '/^Linux/' => ['server', 35], '/Windows/i' => ['server', 15]] as $sPattern => [$sCategory, $iPoints]) {
				if (preg_match($sPattern, $sDescr)) {
					$oSelf->Add($sCategory, $iPoints, Ui::T('description SNMP : ', 'SNMP description: ').mb_substr(preg_replace('/\s+/', ' ', $sDescr), 0, 70));
					break;
				}
			}
			if ($f['os'] === '' && preg_match('/^Linux \S+ (\S+)/', $sDescr, $m)) {
				$f['os'] = 'Linux';
			}
		}

		// --- Annuaire
		if (($sOs = (string) ($h['directory']['os'] ?? '')) !== '') {
			$bServer = stripos($sOs, 'server') !== false;
			$f['os'] = $bServer ? 'Windows Server' : trim(preg_replace('/\s+(pro|professional|enterprise|entreprise|education|home|famille|professionnel).*$/i', '', $sOs));
			$f['os_version'] = $bServer && preg_match('/(\d{4}( R2)?)/', $sOs, $m) ? $m[1] : (string) ($h['directory']['version'] ?? '');
			$oSelf->Add($bServer ? 'server' : 'pc', 90, Ui::T("ordinateur de l'annuaire : $sOs", "directory computer: $sOs"));
		}

		// --- Windows
		if (($aSmb['build'] ?? '') !== '' && !str_starts_with($aSmb['build'], '6.1.0') && !isset($aSsh['os']) && !isset($h['directory'])) {
			$iBuild = (int) (explode('.', $aSmb['build'])[2] ?? 0);
			$bDomainController = isset($aPorts[88], $aPorts[389]);
			$aServer = [14393 => '2016', 17763 => '2019', 20348 => '2022', 26100 => '2025', 9600 => '2012 R2', 9200 => '2012', 7601 => '2008 R2'];
			$bServerBuild = $iBuild === 20348;
			$bServerName = preg_match('/^(srv|serv|dc|ad|sql|exch|web|app|file|fs|db|bdd)/i', $f['name']) === 1;
			$iServerPorts = count(array_intersect_key($aPorts, array_flip([25, 53, 88, 389, 1433, 1521, 3306, 5432])));
			if ($bDomainController || $bServerBuild || $bServerName || $iServerPorts > 0) {
				$f['os'] = 'Windows Server';
				$f['os_version'] = $aServer[$iBuild] ?? '';
				$oSelf->Add('server', $bDomainController || $bServerBuild ? 90 : 65, $bDomainController ? Ui::T('contrôleur de domaine Windows', 'Windows domain controller') : ($bServerBuild ? Ui::T('Windows Server (SMB)', 'Windows Server (SMB)') : Ui::T('Windows avec services ou nom de serveur', 'Windows with server services or name')));
			} else {
				$f['os'] = $iBuild >= 22000 ? 'Windows 11' : ($iBuild >= 10240 ? 'Windows 10' : 'Windows');
				$f['os_version'] = $iBuild > 0 ? (string) $iBuild : '';
				$oSelf->Add('pc', 72, Ui::T("poste Windows, version $iBuild (SMB)", "Windows workstation, build $iBuild (SMB)"));
			}
		}

		// --- SSH
		if ($aSsh !== []) {
			if (!isset($h['directory'])) {
				$f['os'] = (string) ($aSsh['os'] ?? '') ?: 'Linux';
				$f['os_version'] = (string) ($aSsh['os_version'] ?? '');
			}
			if (in_array((int) ($aSsh['chassis'] ?? 0), [8, 9, 10, 14, 31, 32], true)) {
				$oSelf->Add('pc', 90, Ui::T('châssis de portable', 'laptop chassis'));
				$f['type'] = 'laptop';
			} elseif ($f['virtual'] === '' && !isset($h['directory'])) {
				$oSelf->Add('server', 85, Ui::T('serveur ', 'server ').($aSsh['os_pretty'] ?? 'Linux'));
			}
			!empty($aSsh['vms']) && $oSelf->Add('hypervisor', 100, Ui::T('héberge des machines virtuelles', 'hosts virtual machines'));
		}

		// --- Page d'administration
		foreach (['/VMware ESXi|vSphere|Proxmox Virtual Environment|XCP-ng/i' => ['hypervisor', 90], '/Synology|DiskStation|QNAP|TrueNAS/i' => ['nas', 85], '/LaserJet|OfficeJet|Brother|Kyocera|RICOH|Lexmark|Xerox|EPSON|imageRUNNER|printer|imprimante/i' => ['printer', 70], '/FortiGate|pfSense|OPNsense|MikroTik|RouterOS|UniFi|EdgeSwitch|Cisco|ArubaOS|ProCurve|Stormshield|SonicWall/i' => ['network', 75], '/Yealink|Polycom|Grandstream|Snom|Cisco IP Phone/i' => ['phone', 85], '/AXIS|Hikvision|Dahua|IP ?Camera|webcam/i' => ['peripheral', 75], '/iDRAC|iLO|Integrated Lights-Out|IPMI|Supermicro/i' => ['server', 70]] as $sPattern => [$sCategory, $iPoints]) {
			if (preg_match($sPattern, $sWeb, $m)) {
				$oSelf->Add($sCategory, $iPoints, Ui::T("page d'administration « {$m[0]} »", "administration page \"{$m[0]}\""));
				break;
			}
		}

		// --- Ports et fabricant, plus faibles
		(isset($aPorts[9100]) || isset($aPorts[515])) && $oSelf->Add('printer', isset($aPorts[9100]) ? 60 : 40, Ui::T('port d\'impression ouvert', 'print port open'));
		(isset($aPorts[5060]) || isset($aPorts[5061])) && $oSelf->Add('phone', 45, Ui::T('téléphonie SIP', 'SIP telephony'));
		isset($aPorts[554]) && $oSelf->Add('peripheral', 50, Ui::T('flux vidéo', 'video stream'));
		isset($aPorts[902]) && isset($aPorts[443]) && $oSelf->Add('hypervisor', 50, Ui::T('port de gestion ESXi', 'ESXi management port'));
		isset($aPorts[8006]) && $oSelf->Add('hypervisor', 45, Ui::T('port Proxmox', 'Proxmox port'));
		if ($aSsh === [] && $aSystem === [] && isset($aPorts[22]) && $aSmb === []) {
			$bServes = count(array_intersect_key($aPorts, array_flip([25, 53, 80, 389, 443, 1433, 3306, 5432, 6443, 27017]))) > 0;
			$sBanner = (string) ($h['ssh_banner'] ?? '');
			$oSelf->Add('server', $bServes ? 62 : 45, Ui::T('SSH ouvert', 'SSH open').($sBanner !== '' ? " ($sBanner)" : ''));
			if (preg_match('/(Ubuntu|Debian|FreeBSD|Raspbian)/i', $sBanner, $m)) {
				$f['os'] = $m[1];
			}
		}
		foreach (['/Cisco|Juniper|Aruba|Ubiquiti|MikroTik|Routerboard|Fortinet|NETGEAR|TP-LINK|D-Link|Extreme Networks|Ruckus/i' => ['network', 35], '/Brother|Kyocera|Ricoh|Lexmark|Xerox|Seiko Epson|Canon|Konica|Zebra/i' => ['printer', 40], '/Polycom|Yealink|Grandstream|snom|Avaya|Mitel/i' => ['phone', 60], '/Axis Comm|Hikvision|Dahua/i' => ['peripheral', 60], '/Synology|QNAP/i' => ['nas', 60], '/Dell|Lenovo|LCFC|Hewlett|HP Inc|ASUSTek|Micro-Star|Intel Corporate|Apple|Fujitsu|Acer/i' => ['pc', 25], '/Super Micro/i' => ['server', 45]] as $sPattern => [$sCategory, $iPoints]) {
			if (preg_match($sPattern, $f['mac_vendor'])) {
				$oSelf->Add($sCategory, $iPoints, Ui::T("fabricant de la carte réseau : {$f['mac_vendor']}", "network card vendor: {$f['mac_vendor']}"));
				break;
			}
		}

		return $f + $oSelf->Decide($f) + ['vms' => array_slice((array) ($aSsh['vms'] ?? $aSnmp['vms'] ?? []), 0, 300), 'location' => (string) ($aSystem['location'] ?? ''), 'vlans' => (array) ($aSnmp['vlans'] ?? []), 'network_type' => self::NetworkType($sDescr.' '.$sWeb, $aSnmp), 'ephemeral' => self::IsRandom($f['mac']) && $f['name'] === '' && $f['serial'] === ''];
	}

	private function Decide(array $f): array
	{
		// Une machine virtuelle peut être un serveur Linux : le côté matériel l'emporte sur le rôle
		if (isset($this->aPoints['vm']) && !isset($this->aPoints['network'])) {
			$this->aPoints['vm'] += (int) (($this->aPoints['server'] ?? 0) / 4);
			unset($this->aPoints['server'], $this->aPoints['pc']);
		}
		$aKnown = array_filter($this->aPoints, static fn ($s) => MetaModel::IsValidClass(self::CLASSES[$s]), ARRAY_FILTER_USE_KEY);
		if ($aKnown === []) {
			return ['category' => '', 'confidence' => 0, 'evidence' => [Ui::T('aucun indice suffisant', 'no sufficient evidence')]];
		}
		arsort($aKnown);
		$sBest = array_key_first($aKnown);
		$iNext = (int) (array_values($aKnown)[1] ?? 0);
		$iConfidence = (int) max(5, min(99, min(99, $aKnown[$sBest]) - $iNext * 0.45));

		return ['category' => $sBest, 'confidence' => $iConfidence, 'evidence' => array_values(array_unique($this->aWhy[$sBest]))];
	}

	private static function NetworkType(string $sText, array $aSnmp): string
	{
		return match (true) {
			preg_match('/firewall|fortigate|pfsense|opnsense|palo alto|stormshield|sonicwall|asa /i', $sText) === 1 => Ui::T('Pare-feu', 'Firewall'),
			preg_match('/access point|wireless|wlan|unifi ap/i', $sText) === 1 => Ui::T('Point d\'accès Wi-Fi', 'Wi-Fi access point'),
			count($aSnmp['fdb'] ?? []) > 0 || count($aSnmp['vlans'] ?? []) > 1 || preg_match('/switch|catalyst/i', $sText) === 1 => Ui::T('Commutateur', 'Switch'),
			default => Ui::T('Routeur', 'Router'),
		};
	}

	private static function Serial(string $s): string
	{
		$s = trim($s);

		return preg_match('/^(none|n\/a|unknown|not (specified|available)|default.*|to be filled.*|not applicable|na|null|invalid|empty|oem|serial.*|[0-9]?1234567890?|0123456789.*|(.)\2{3,}|0+|x+|system serial.*|vmware-.*|\W*)$/i', $s) ? '' : mb_substr($s, 0, 100);
	}

	/** Adresse tirée au hasard par un téléphone ou un portable : elle change, et n'identifie personne */
	public static function IsRandom(string $sMac): bool
	{
		return $sMac !== '' && (hexdec(substr($sMac, 0, 2)) & 2) !== 0 && !isset(self::VIRTUAL[substr($sMac, 0, 8)]);
	}

	public static function Vendor(string $sMac): string
	{
		static $aVendors = null;
		if ($sMac === '' || self::IsRandom($sMac)) {
			return '';
		}
		if ($aVendors === null) {
			$aVendors = [];
			$r = @fopen('/usr/share/ieee-data/oui.txt', 'r');
			while ($r !== false && ($sLine = fgets($r)) !== false) {
				if (preg_match('/^([0-9A-F]{6})\s+\(base 16\)\s+(.+?)\s*$/', $sLine, $m)) {
					$aVendors[$m[1]] = $m[2];
				}
			}
			$r !== false && fclose($r);
		}

		return $aVendors[strtoupper(str_replace(':', '', substr($sMac, 0, 8)))] ?? '';
	}
}
