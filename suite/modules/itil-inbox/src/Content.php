<?php

namespace ItilSuite\Inbox;

use DBObject;
use ItilSuite\Request\Submission;
use ItilSuite\Ui;
use MetaModel;
use utils;

/** Contenu d'un message prêt pour un ticket : mise en forme, images à leur place, autres fichiers en pièces jointes */
class Content
{
	/** @var DBObject[] */
	private array $aImages = [];
	/** @var int[] fichiers montrés dans le texte */
	private array $aShown = [];
	public readonly string $sHtml;

	/** @param string $sRich HTML déjà réduit par mailbox.py, vide pour un message en texte simple */
	public function __construct(string $sRich, string $sText, private readonly array $aFiles, string $sClass, private readonly bool $bReply = false)
	{
		$aById = array_column($aFiles, null, 'id');
		$sHtml = $sRich === '' ? ($sText === '' ? '' : '<p>'.nl2br(Ui::E($sText)).'</p>') : preg_replace_callback('/<img src="cid:(\d+)" alt="">/', function (array $m) use ($aById, $sClass): string {
			$f = $aById[(int) $m[1]] ?? null;
			$oDocument = $f === null ? null : Submission::Document(self::Name($f), (string) base64_decode($f['data']));
			if ($oDocument === null || !in_array($oDocument->GetMimeType(), ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
				return '';
			}
			$this->aShown[] = $f['id'];
			if (!isset($this->aImages[$f['id']])) {
				$o = MetaModel::NewObject('InlineImage', ['item_class' => $sClass, 'temp_id' => '', 'secret' => bin2hex(random_bytes(16)), 'expire' => time() + 86400]);
				$o->Set('contents', $oDocument);
				$o->DBInsert();
				$this->aImages[$f['id']] = $o;
			}
			$o = $this->aImages[$f['id']];

			return '<img src="'.utils::EscapeHtml(utils::GetAbsoluteUrlAppRoot().INLINEIMAGE_DOWNLOAD_URL.$o->GetKey().'&s='.$o->Get('secret')).'" alt="">';
		}, $sRich);
		$this->sHtml = (string) $sHtml;
	}

	private static function Name(array $f): string
	{
		return mb_substr((string) preg_replace('/[\x00-\x1f\/\\\\]/u', '_', (string) $f['name']), 0, 200);
	}

	/** @return string[] fichiers écartés */
	public function AttachTo(DBObject $oTicket, int $iPerson): array
	{
		foreach ($this->aImages as $o) {
			$o->SetItem($oTicket);
			$o->DBWrite();
		}
		$aRefused = [];
		foreach ($this->aFiles as $f) {
			// Une image du texte cité est déjà dans le ticket
			if (in_array($f['id'], $this->aShown, true) || ($f['embedded'] && $this->bReply)) {
				continue;
			}
			$oDocument = Submission::Document(self::Name($f), (string) base64_decode($f['data']));
			$oDocument === null ? $aRefused[] = self::Name($f) : Submission::Attach($oTicket, $oDocument, $iPerson);
		}

		return $aRefused;
	}

	/** Le ticket n'a pas pu être écrit : ses images ne restent pas orphelines */
	public function Discard(): void
	{
		foreach ($this->aImages as $o) {
			$o->DBDelete();
		}
	}
}
