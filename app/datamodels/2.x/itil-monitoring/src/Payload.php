<?php

namespace ItilSuite\Monitoring;

/** Traduit ce qu'envoie chaque outil en alertes d'une même forme */
class Payload
{
	private const SEVERITIES = ['info' => 'info', 'information' => 'info', 'none' => 'info', 'ok' => 'info', 'up' => 'info', '0' => 'info', '1' => 'info', 'warning' => 'warning', 'warn' => 'warning', 'unknown' => 'warning', 'minor' => 'warning', '2' => 'warning', '3' => 'warning',
		'average' => 'warning', 'major' => 'major', 'high' => 'major', 'error' => 'major', '4' => 'major', 'critical' => 'critical', 'disaster' => 'critical', 'down' => 'critical', 'unreachable' => 'critical', 'page' => 'critical', 'emergency' => 'critical', '5' => 'critical'];

	/** @return array<int, array{key: string, title: string, host: string, ip: string, severity: string, open: bool, message: string, link: string}> */
	public static function Read(array $a): array
	{
		$fnText = static fn (mixed $value, int $iMax = 250): string => mb_substr(trim(is_scalar($value) ? (string) $value : ''), 0, $iMax);
		$aOut = [];
		if (is_array($a['alerts'] ?? null)) {
			// Alertmanager (Prometheus), Grafana
			foreach (array_slice($a['alerts'], 0, 500) as $x) {
				$l = (array) ($x['labels'] ?? []);
				$n = (array) ($x['annotations'] ?? []);
				// « machine:port » ou adresse ; un pod ou un service n'est pas une machine
				$sHost = $fnText($l['host'] ?? $l['hostname'] ?? $l['nodename'] ?? $l['node'] ?? $l['instance'] ?? '');
				$sHost = preg_replace(['#^\w+://#', '#[:/].*$#'], '', $sHost);
				ksort($l);
				$aOut[] = ['key' => $fnText($x['fingerprint'] ?? '') ?: hash('sha256', json_encode($l)), 'title' => $fnText($n['summary'] ?? $n['title'] ?? $l['alertname'] ?? ''), 'host' => $sHost, 'ip' => '', 'severity' => $fnText($l['severity'] ?? 'warning'), 'open' => ($x['status'] ?? 'firing') !== 'resolved',
					'message' => $fnText($n['description'] ?? $n['message'] ?? '', 4000), 'link' => $fnText($x['generatorURL'] ?? '', 2000)];
			}
		} elseif (isset($a['state']) && isset($a['host'])) {
			// Centreon, Nagios, Icinga
			$sState = strtoupper($fnText($a['state']));
			$sService = $fnText($a['service'] ?? '');
			$aOut[] = ['key' => $fnText($a['host']).'/'.$sService, 'title' => $sService !== '' ? "$sService : $sState" : "{$fnText($a['host'])} : $sState", 'host' => $fnText($a['host']), 'ip' => $fnText($a['ip'] ?? ''), 'severity' => $sState, 'open' => !in_array($sState, ['OK', 'UP'], true) && strtoupper($fnText($a['type'] ?? '')) !== 'RECOVERY',
				'message' => $fnText($a['output'] ?? '', 4000), 'link' => $fnText($a['url'] ?? '')];
		} else {
			// Zabbix (type de média fourni) et forme générique
			$sStatus = strtoupper($fnText($a['status'] ?? 'PROBLEM'));
			$aOut[] = ['key' => $fnText($a['key'] ?? $a['event_id'] ?? ''), 'title' => $fnText($a['title'] ?? $a['name'] ?? ''), 'host' => $fnText($a['host'] ?? ''), 'ip' => $fnText($a['ip'] ?? ''), 'severity' => $fnText($a['severity'] ?? 'warning'), 'open' => !in_array($sStatus, ['OK', 'RESOLVED', 'RECOVERY', 'UP', '0'], true), 'message' => $fnText($a['message'] ?? $a['details'] ?? '', 4000), 'link' => $fnText($a['url'] ?? $a['link'] ?? '')];
		}
		foreach ($aOut as $i => $x) {
			$aOut[$i]['severity'] = self::SEVERITIES[strtolower($x['severity'])] ?? 'warning';
			$aOut[$i]['key'] = $x['key'] !== '' ? $x['key'] : hash('sha256', $x['host'].'|'.$x['title']);
			$aOut[$i]['link'] = preg_match('#^https?://#i', $x['link']) ? $x['link'] : '';
			$aOut[$i]['ip'] = filter_var($x['ip'], FILTER_VALIDATE_IP) !== false ? $x['ip'] : (filter_var($x['host'], FILTER_VALIDATE_IP) !== false ? $x['host'] : '');
		}

		return array_values(array_filter($aOut, static fn ($x) => $x['title'] !== ''));
	}
}
