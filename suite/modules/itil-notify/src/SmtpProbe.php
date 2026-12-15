<?php

namespace ItilSuite\Notify;

use ItilSuite\Ui;
use ItilSuite\UserError;

/** Essai d'un serveur de messagerie, étape par étape : la première qui échoue est expliquée */
class SmtpProbe
{
	private const TIMEOUT = 10;
	/** @var resource */
	private $rSocket;
	private array $aSteps = [];
	private array $aExtensions = [];
	private string $sWarnings = '';

	public function __construct(private readonly array $aServer)
	{
	}

	/** @return array{steps: array, ok: bool} */
	public function Run(string $sRecipient): array
	{
		$s = $this->aServer;
		$bOk = $this->Step(Ui::T('Serveur joignable', 'Server reachable'), fn () => $this->Connect())
			&& ($s['security'] === 'none' || $s['security'] === 'ssl' || $this->Step(Ui::T('Chiffrement STARTTLS', 'STARTTLS encryption'), fn () => $this->StartTls()))
			&& ($s['username'] === '' || $this->Step(Ui::T('Compte accepté', 'Account accepted'), fn () => $this->Authenticate()))
			&& $this->Step(Ui::T('Expéditeur et destinataire acceptés', 'Sender and recipient accepted'), fn () => $this->Envelope($sRecipient))
			&& $this->Step(Ui::T('Message remis au serveur', 'Message handed to the server'), fn () => $this->Message($sRecipient));
		if (is_resource($this->rSocket)) {
			@fwrite($this->rSocket, "QUIT\r\n");
			fclose($this->rSocket);
		}

		return ['steps' => $this->aSteps, 'ok' => $bOk];
	}

	private function Step(string $sLabel, callable $fn): bool
	{
		try {
			$this->aSteps[] = ['label' => $sLabel, 'ok' => true, 'detail' => (string) $fn()];

			return true;
		} catch (UserError $e) {
			$this->aSteps[] = ['label' => $sLabel, 'ok' => false, 'detail' => $e->getMessage()];

			return false;
		}
	}

	private function Connect(): string
	{
		$s = $this->aServer;
		$rContext = stream_context_create(['ssl' => ['verify_peer' => $s['verify'], 'verify_peer_name' => $s['verify'], 'peer_name' => $s['host'], 'SNI_enabled' => true, 'capture_peer_cert' => true]]);
		$r = $this->Watch(static function () use ($s, $rContext, &$iError, &$sError) {
			return stream_socket_client(($s['security'] === 'ssl' ? 'ssl' : 'tcp')."://{$s['host']}:{$s['port']}", $iError, $sError, self::TIMEOUT, STREAM_CLIENT_CONNECT, $rContext);
		});
		if ($r === false) {
			$sReason = $sError !== '' ? $sError : $this->TlsError();
			throw new UserError($sReason.($s['security'] === 'ssl' ? '. '.Ui::T('Port 465 : SMTPS. Port 587 ou 25 : choisissez STARTTLS.', 'Port 465: SMTPS. Port 587 or 25: choose STARTTLS.') : ''));
		}
		$this->rSocket = $r;
		stream_set_timeout($r, self::TIMEOUT);
		$sBanner = $this->Expect(220);
		$this->Hello();

		return mb_substr($sBanner, 0, 120).($s['security'] === 'ssl' ? ' ; '.$this->Certificate() : '');
	}

	private function Hello(): void
	{
		$sHost = preg_replace('/[^A-Za-z0-9.-]/', '', (string) parse_url(\utils::GetAbsoluteUrlAppRoot(), PHP_URL_HOST)) ?: 'localhost';
		$this->aExtensions = array_map(static fn ($s) => strtoupper(trim(substr($s, 4))), explode("\n", $this->Command("EHLO $sHost", 250)));
	}

	private function StartTls(): string
	{
		if (!in_array('STARTTLS', $this->aExtensions, true)) {
			throw new UserError(Ui::T('Ce serveur ne propose pas STARTTLS : le mot de passe circulerait en clair.', 'This server does not offer STARTTLS: the password would travel in clear text.'));
		}
		$this->Command('STARTTLS', 220);
		if ($this->Watch(fn () => stream_socket_enable_crypto($this->rSocket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) !== true) {
			throw new UserError($this->TlsError());
		}
		$this->Hello();

		return $this->Certificate();
	}

	private function Certificate(): string
	{
		$a = @openssl_x509_parse(stream_context_get_params($this->rSocket)['options']['ssl']['peer_certificate'] ?? '');
		$sName = $a['subject']['CN'] ?? '';
		$sEnd = isset($a['validTo_time_t']) ? date(Ui::T('d/m/Y', 'Y-m-d'), $a['validTo_time_t']) : '?';

		return Ui::T("certificat $sName valable jusqu'au $sEnd", "certificate $sName valid until $sEnd").($this->aServer['verify'] ? '' : Ui::T(' (identité NON vérifiée)', ' (identity NOT verified)'));
	}

	/** Les raisons d'un refus TLS n'arrivent que dans les avertissements de PHP, en plusieurs fois */
	private function Watch(callable $fn): mixed
	{
		$this->sWarnings = '';
		set_error_handler(function (int $i, string $s): bool {
			$this->sWarnings .= $s."\n";

			return true;
		});
		try {
			return $fn();
		} finally {
			restore_error_handler();
		}
	}

	private function TlsError(): string
	{
		$s = $this->sWarnings;
		$sReason = match (true) {
			str_contains($s, 'did not match expected') => Ui::T('le certificat du serveur porte un autre nom', 'the server certificate has another name'),
			str_contains($s, 'certificate') => Ui::T('le certificat du serveur n\'est pas reconnu (autorité inconnue, expiré ou auto-signé)', 'the server certificate is not trusted (unknown authority, expired or self-signed)'),
			default => trim((string) preg_replace('/^.*?: /', '', strtok($s, "\n") ?: '')),
		};

		return Ui::T('Chiffrement refusé : ', 'Encryption failed: ').$sReason;
	}

	private function Authenticate(): string
	{
		$s = $this->aServer;
		$sMethods = implode(' ', preg_grep('/^AUTH[ =]/', $this->aExtensions) ?: []);
		if (str_contains($sMethods, 'PLAIN')) {
			$this->Command('AUTH PLAIN '.base64_encode("\0{$s['username']}\0{$s['password']}"), 235);
		} elseif (str_contains($sMethods, 'LOGIN')) {
			$this->Command('AUTH LOGIN', 334);
			$this->Command(base64_encode($s['username']), 334);
			$this->Command(base64_encode($s['password']), 235);
		} else {
			throw new UserError($sMethods === '' ? Ui::T('Ce serveur n\'accepte pas de compte sur ce port.', 'This server accepts no account on this port.') : Ui::T('Méthodes non prises en charge : ', 'Unsupported methods: ').$sMethods);
		}

		return $s['username'];
	}

	private function Envelope(string $sRecipient): string
	{
		$this->Command("MAIL FROM:<{$this->aServer['from']}>", 250);
		$this->Command("RCPT TO:<$sRecipient>", 250);

		return "{$this->aServer['from']} > $sRecipient";
	}

	private function Message(string $sRecipient): string
	{
		$this->Command('DATA', 354);
		$sSubject = Ui::T('Essai de messagerie', 'Mail server test');
		$sHtml = \ItilSuite\Mail::Layout($sSubject, '<p>'.Ui::E(Ui::T('Ce message confirme que les notifications partent bien.', 'This message confirms that notifications are sent.')).'</p>');
		$sName = $this->aServer['from_label'] !== '' ? $this->aServer['from_label'] : \ItilBrand::Name();
		fwrite($this->rSocket, implode("\r\n", [
			'From: '.mb_encode_mimeheader($sName, 'UTF-8')." <{$this->aServer['from']}>", "To: <$sRecipient>", 'Subject: '.mb_encode_mimeheader($sSubject, 'UTF-8'), 'Date: '.date('r'),
			'Message-ID: <'.bin2hex(random_bytes(12)).'@'.(explode('@', $this->aServer['from'])[1] ?? 'localhost').'>', 'MIME-Version: 1.0', 'Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($sHtml)), '.', '',
		]));

		return mb_substr($this->Expect(250), 0, 160);
	}

	private function Command(string $sCommand, int $iExpected): string
	{
		if (preg_match('/[\r\n]/', $sCommand)) {
			throw new UserError(Ui::T('Valeur invalide.', 'Invalid value.'));
		}
		fwrite($this->rSocket, $sCommand."\r\n");

		return $this->Expect($iExpected);
	}

	private function Expect(int $iCode): string
	{
		$sAnswer = '';
		do {
			$sLine = fgets($this->rSocket, 2048);
			if ($sLine === false) {
				throw new UserError(Ui::T('Le serveur a coupé la connexion ou ne répond plus.', 'The server closed the connection or stopped answering.'));
			}
			$sAnswer .= $sLine;
		} while (($sLine[3] ?? ' ') === '-' && strlen($sAnswer) < 20000);
		if ((int) $sLine !== $iCode) {
			throw new UserError(mb_substr(trim($sAnswer), 0, 300));
		}

		return trim($sAnswer);
	}
}
