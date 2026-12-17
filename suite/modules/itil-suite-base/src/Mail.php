<?php

namespace ItilSuite;

use EMail;
use ItilBrand;
use MetaModel;
use utils;

/** E-mails de la suite, mis en forme aux couleurs de la marque */
class Mail
{
	public static function Layout(string $sTitle, string $sBodyHtml, ?string $sButtonLabel = null, ?string $sButtonUrl = null): string
	{
		$v = ItilBrand::Values('default');
		$e = Ui::E(...);
		$sRoot = utils::GetAbsoluteUrlAppRoot();
		$sLogo = $sRoot.(ItilBrand::AssetUrl('mail_logo', 'default') ?? ItilBrand::AssetUrl('login_logo', 'default') ?? 'images/itop-logo-external.png');
		$sInk = ItilBrand::Ink($v['primary']);
		$sButton = $sButtonUrl === null ? '' : '<p style="margin:28px 0 6px"><a href="'.$e($sButtonUrl).'" style="background:'.$v['primary'].';color:'.$sInk.';text-decoration:none;padding:12px 22px;border-radius:'.(int) $v['radius'].'px;font-weight:600;display:inline-block">'.$e($sButtonLabel).'</a></p>';
		$aFoot = array_filter([$v['mail_footer'], $v['company'], $v['support_email'], $v['support_phone']]);

		return '<!DOCTYPE html><html><body style="margin:0;background:'.$v['mail_bg'].'"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:'.$v['mail_bg'].'"><tr><td align="center" style="padding:28px 12px">'
			.'<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="max-width:640px;width:100%;background:#fff;border-top:5px solid '.$v['primary'].';font-family:Segoe UI,Helvetica,Arial,sans-serif;color:#102A30;font-size:15px;line-height:1.55">'
			.'<tr><td style="padding:22px 34px 0"><img src="'.$e($sLogo).'" alt="'.$e(ItilBrand::Name()).'" height="52" style="height:52px"></td></tr>'
			.'<tr><td style="padding:12px 34px 30px"><h1 style="font-size:21px;line-height:1.3;margin:14px 0 14px">'.$e($sTitle).'</h1>'.$sBodyHtml.$sButton.'</td></tr>'
			.'<tr><td style="padding:16px 34px 24px;border-top:1px solid #DCE5E6;font-size:13px;color:#51666B">'.nl2br($e(implode("\n", $aFoot) ?: ItilBrand::Name())).'</td></tr>'
			.'</table></td></tr></table></body></html>';
	}

	/**
	 * @param string[] $aTo adresses
	 * @return string|null message d'erreur, null si l'e-mail est parti (ou mis en file)
	 */
	public static function Send(array $aTo, string $sSubject, string $sHtml, ?string $sReplyTo = null, array $aFiles = [], array $aHeaders = []): ?string
	{
		$aTo = array_values(array_unique(array_filter(array_map('trim', $aTo), static fn ($s) => filter_var($s, FILTER_VALIDATE_EMAIL) !== false)));
		if ($aTo === []) {
			return Ui::T('aucun destinataire valide', 'no valid recipient');
		}
		$sFrom = (string) MetaModel::GetConfig()->Get('email_default_sender_address');
		if ($sFrom === '') {
			return Ui::T('adresse d\'expédition absente : renseignez MAIL_FROM', 'sender address missing: set MAIL_FROM');
		}
		try {
			$oMail = new EMail();
			$oMail->SetRecipientFrom($sFrom, (string) MetaModel::GetConfig()->Get('email_default_sender_label') ?: ItilBrand::Name());
			$oMail->SetRecipientTO(implode(', ', $aTo));
			if ($sReplyTo !== null) {
				$oMail->SetRecipientReplyTo($sReplyTo);
			}
			foreach ($aHeaders as $sName => $sValue) {
				$oMail->AddToHeader($sName, $sValue);
			}
			$oMail->SetSubject(str_replace(["\r", "\n"], ' ', $sSubject));
			$oMail->SetBody($sHtml);
			foreach ($aFiles as [$sName, $sType, $sData]) {
				$oMail->AddAttachment($sData, $sName, $sType);
			}
			$aIssues = [];
			$iResult = $oMail->Send($aIssues);

			return $iResult === EMAIL_SEND_ERROR ? implode(' ; ', $aIssues) : null;
		} catch (\Throwable $e) {
			return $e->getMessage();
		}
	}
}
