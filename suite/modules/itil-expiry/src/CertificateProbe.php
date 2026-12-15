<?php

namespace ItilSuite\Expiry;

use DBObjectSearch;
use DBObjectSet;

/** Relève la date d'expiration des certificats TLS présentés par les serveurs suivis */
class CertificateProbe
{
	/** @return array{end: int, issuer: string} */
	public static function Read(string $sEndpoint): array
	{
		if (!preg_match('/^([A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\])(?::(\d{1,5}))?$/', trim($sEndpoint), $m)) {
			throw new \RuntimeException('adresse attendue : hote:port');
		}
		$sHost = $m[1];
		$iPort = (int) ($m[2] ?? 443);
		// Aucune donnée n'est échangée : seule la date est lue, y compris sur un certificat déjà expiré ou auto-signé
		$rContext = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => trim($sHost, '[]')]]);
		$rSocket = @stream_socket_client('ssl://'.self::Resolve($sHost).":$iPort", $iError, $sError, 8, STREAM_CLIENT_CONNECT, $rContext);
		if ($rSocket === false) {
			\IssueLog::Info("Certificat de $sEndpoint : $sError");
			throw new \RuntimeException('serveur injoignable ou sans TLS');
		}
		$aCert = openssl_x509_parse(stream_context_get_params($rSocket)['options']['ssl']['peer_certificate']);
		fclose($rSocket);

		return ['end' => $aCert['validTo_time_t'], 'issuer' => $aCert['issuer']['O'] ?? $aCert['issuer']['CN'] ?? ''];
	}

	/** Adresse IP à joindre. Le serveur lui-même et les adresses de lien local (métadonnées d'hébergeur) sont exclus */
	private static function Resolve(string $sHost): string
	{
		$sIp = trim($sHost, '[]');
		if (filter_var($sIp, FILTER_VALIDATE_IP) === false) {
			$sIp = (gethostbynamel($sHost) ?: [])[0] ?? (@dns_get_record($sHost, DNS_AAAA) ?: [])[0]['ipv6'] ?? '';
		}
		$sBin = (string) @inet_pton($sIp);
		if (strlen($sBin) === 16 && str_starts_with($sBin, str_repeat("\0", 10)."\xff\xff")) {
			$sBin = substr($sBin, 12); // IPv4 écrite en IPv6
		}
		$bRefused = strlen($sBin) === 4 ? in_array(ord($sBin[0]), [0, 127], true) || str_starts_with($sBin, "\xa9\xfe")
			: $sBin === '' || str_starts_with($sBin, str_repeat("\0", 15)) || (ord($sBin[0]) === 0xfe && (ord($sBin[1]) & 0xc0) === 0x80);
		if ($bRefused) {
			throw new \RuntimeException('serveur injoignable ou sans TLS');
		}

		return strlen((string) inet_pton($sIp)) === 16 ? "[$sIp]" : $sIp;
	}

	/** Contrôle les certificats non vérifiés depuis 20 heures */
	public static function Refresh(int $iTimeLimit): int
	{
		$oSearch = DBObjectSearch::FromOQL("SELECT TrackedExpiry WHERE type = 'certificate' AND endpoint != '' AND (ISNULL(last_check) OR last_check < :limit)");
		$oSet = new DBObjectSet($oSearch, [], ['limit' => date('Y-m-d H:i:s', time() - 72000)]);
		$i = 0;
		while (time() < $iTimeLimit && ($oItem = $oSet->Fetch())) {
			self::Check($oItem);
			$i++;
		}

		return $i;
	}

	public static function Check(\DBObject $oItem): void
	{
		try {
			$a = self::Read($oItem->Get('endpoint'));
			$oItem->Set('end_date', date('Y-m-d', $a['end']));
			$oItem->Set('issuer', mb_substr($a['issuer'], 0, 250));
			$oItem->Set('check_status', 'OK');
		} catch (\Throwable $e) {
			$oItem->Set('check_status', mb_substr('Échec : '.$e->getMessage(), 0, 250));
		}
		$oItem->Set('last_check', date('Y-m-d H:i:s'));
		$oItem->DBWrite();
	}
}
