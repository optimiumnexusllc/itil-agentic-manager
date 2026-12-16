<?php

namespace ItilSuite\Services;

use ItilSuite\Config;
use ItilSuite\Request\Catalog;
use ItilSuite\Ui;

/**
 * Assistant dans Microsoft Teams, par un « webhook sortant » d'équipe : on le mentionne, il répond.
 * Teams signe chaque message ; il ne dit pas de façon sûre qui écrit, donc l'assistant ne donne que des informations
 * ouvertes à tous (état des services, FAQ) et un lien vers le formulaire prérempli.
 */
class Teams
{
	public static function Secret(): string
	{
		return (string) Config::Get(Notices::MODULE, 'teams_secret', '');
	}

	public static function Verify(string $sBody, string $sAuthorization): bool
	{
		$sKey = base64_decode(self::Secret(), true);

		return $sKey !== false && strlen($sKey) >= 16 && preg_match('/^HMAC\s+(\S+)$/', trim($sAuthorization), $m) === 1 && hash_equals(base64_encode(hash_hmac('sha256', $sBody, $sKey, true)), $m[1]);
	}

	public static function Reply(array $a): array
	{
		$sText = trim(html_entity_decode(strip_tags((string) preg_replace('#<at>.*?</at>#is', ' ', (string) ($a['text'] ?? ''))), ENT_QUOTES, 'UTF-8'));
		$sText = mb_substr(trim(preg_replace('/\s+/u', ' ', $sText) ?? ''), 0, 1000);
		$aOut = [];
		foreach (Notices::Current(0) as $n) {
			$aOut[] = ($n['kind'] === 'maintenance' ? Ui::T('**Maintenance** : ', '**Maintenance**: ') : Ui::T('**Panne connue** : ', '**Known outage**: ')).self::Plain($n['title']).($n['message'] !== '' ? '. '.self::Plain($n['message']) : '');
		}
		if (mb_strlen($sText) < 4) {
			$aOut[] = Ui::T('Décrivez votre problème en quelques mots : je cherche une réponse, et je prépare la demande si besoin.', 'Describe your problem in a few words: I look for an answer, and prepare the request if needed.');

			return ['type' => 'message', 'text' => implode("\n\n", $aOut)];
		}
		foreach (Catalog::PublicAnswers($sText) as $f) {
			$aOut[] = '**'.self::Plain($f['title']).'**  '."\n".self::Plain($f['text']);
		}
		$sUrl = Ui::PageUrl('itil-request', 'index.php').'&text='.rawurlencode($sText);
		$aOut[] = (count($aOut) > 0 ? Ui::T('Cela ne suffit pas ? ', 'Not enough? ') : Ui::T('Je n\'ai pas de réponse toute faite. ', 'I have no ready answer. ')).'['.Ui::T('Ouvrir une demande avec ce texte', 'Open a request with this text')."]($sUrl)";

		return ['type' => 'message', 'text' => implode("\n\n", $aOut)];
	}

	private static function Plain(string $s): string
	{
		return addcslashes(mb_substr(trim($s), 0, 900), '\\`*_[]<>#|');
	}
}
