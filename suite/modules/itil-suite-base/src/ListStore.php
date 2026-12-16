<?php

namespace ItilSuite;

/**
 * Liste d'éléments de configuration (boîtes aux lettres, sources, fournisseurs…) gardée dans config-itop.php.
 * Les secrets ne repartent jamais vers le navigateur : l'interface sait seulement s'ils existent.
 */
class ListStore
{
	/**
	 * @param string[] $aSecrets champs masqués
	 * @param string[] $aBound champs qui disent à qui un secret est envoyé : les changer oblige à le ressaisir
	 */
	public function __construct(private readonly string $sModule, private readonly string $sKey, private readonly array $aSecrets = [], private readonly array $aBound = [])
	{
	}

	/** @return array<string, array> */
	public function All(): array
	{
		return (array) Config::Get($this->sModule, $this->sKey, []);
	}

	public function Get(string $sId): array
	{
		return $this->All()[$sId] ?? throw new UserError(Ui::T('Élément introuvable.', 'Item not found.'));
	}

	public function ForUi(): array
	{
		return array_values(array_map(fn (array $a) => $this->Mask($a), $this->All()));
	}

	public function Mask(array $a): array
	{
		foreach ($this->aSecrets as $sSecret) {
			$a["has_$sSecret"] = ($a[$sSecret] ?? '') !== '';
			$a[$sSecret] = '';
		}

		return $a;
	}

	/** Reprend les secrets déjà enregistrés quand le formulaire les laisse vides */
	public function Merge(array $a, string $sId): array
	{
		$aOld = $this->All()[$sId] ?? [];
		foreach ($this->aSecrets as $sSecret) {
			if (($a[$sSecret] ?? '') !== '' || ($aOld[$sSecret] ?? '') === '') {
				continue;
			}
			foreach ($this->aBound as $sBound) {
				($a[$sBound] ?? null) == ($aOld[$sBound] ?? null) || throw new UserError(Ui::T('La destination a changé : saisissez de nouveau le secret.', 'The destination changed: enter the secret again.'));
			}
			$a[$sSecret] = $aOld[$sSecret];
		}

		return $a;
	}

	/** @param array $a élément déjà contrôlé ; 'id' vide pour en créer un */
	public function Save(array $a): string
	{
		$sId = (string) ($a['id'] ?? '');
		if ($sId === '' || !isset($this->All()[$sId])) {
			$sId = bin2hex(random_bytes(5));
		}
		$a = $this->Merge($a, $sId);
		$a['id'] = $sId;
		$this->Change(static function (array $aAll) use ($a, $sId): array {
			$aAll[$sId] = $a;

			return $aAll;
		});

		return $sId;
	}

	public function Delete(string $sId): void
	{
		$this->Change(static function (array $aAll) use ($sId): array {
			unset($aAll[$sId]);

			return $aAll;
		});
	}

	/** La liste est relue sous verrou : deux administrateurs qui enregistrent ensemble ne s'effacent pas */
	private function Change(callable $fnChange): void
	{
		Config::Update(function (\Config $oConfig) use ($fnChange): void {
			$aAll = $fnChange((array) $oConfig->GetModuleSetting($this->sModule, $this->sKey, []));
			$oConfig->SetModuleSetting($this->sModule, $this->sKey, $aAll);
			\MetaModel::GetConfig()->SetModuleSetting($this->sModule, $this->sKey, $aAll);
		});
	}
}

/** Points d'accès appelés par des machines : un jeton par appelant, réponses JSON */
class Endpoint
{
	/** En-tête X-Token ou Authorization: Bearer */
	public static function Token(): string
	{
		// Apache ne recopie pas Authorization dans $_SERVER : on lit les en-têtes eux-mêmes
		$aHeaders = array_change_key_case(function_exists('getallheaders') ? getallheaders() : []);
		$sAuth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $aHeaders['authorization'] ?? '');

		return trim((string) ($_SERVER['HTTP_X_TOKEN'] ?? '')) ?: (preg_match('/^Bearer\s+(\S+)$/i', $sAuth, $m) ? $m[1] : '');
	}

	public static function NewToken(): string
	{
		return bin2hex(random_bytes(24));
	}

	/** Traite l'appel au nom du compte de service, sans ouvrir de session */
	public static function Run(callable $fnAuth, callable $fnDo, string $sWho, int $iMaxBytes = 8388608): never
	{
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		$fnReply = static function (int $iCode, array $a): never {
			http_response_code($iCode);
			echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
			exit;
		};
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			$fnReply(405, ['ok' => false, 'error' => 'POST attendu']);
		}
		$sToken = self::Token();
		$caller = strlen($sToken) >= 32 ? $fnAuth($sToken) : null;
		if ($caller === null) {
			usleep(400000);
			$fnReply(401, ['ok' => false, 'error' => 'jeton refusé']);
		}
		$sBody = (string) file_get_contents('php://input', false, null, 0, $iMaxBytes + 1);
		if (strlen($sBody) > $iMaxBytes) {
			$fnReply(413, ['ok' => false, 'error' => 'message trop volumineux']);
		}
		if (str_contains((string) ($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''), 'gzip')) {
			$sBody = (string) @gzdecode($sBody, 8 * $iMaxBytes);
		}
		$a = json_decode($sBody, true);
		if (!is_array($a)) {
			$fnReply(400, ['ok' => false, 'error' => 'JSON attendu']);
		}
		\UserRights::Login('svc-scheduler');
		\CMDBObject::SetTrackInfo($sWho);
		try {
			$fnReply(200, ['ok' => true, 'data' => $fnDo($caller, $a)]);
		} catch (UserError $e) {
			$fnReply(400, ['ok' => false, 'error' => $e->getMessage()]);
		} catch (\Throwable $e) {
			\IssueLog::Error("$sWho : ".$e->getMessage(), null, ['trace' => $e->getTraceAsString()]);
			$fnReply(500, ['ok' => false, 'error' => 'erreur interne, voir le journal de l\'application']);
		}
	}
}

/** Lecture d'objets hors des droits de l'appelant, pour les traitements de la suite */
class Db
{
	public static function Set(string $sOql, array $aArgs = [], array $aOrder = [], int $iLimit = 0): \DBObjectSet
	{
		$oSearch = \DBObjectSearch::FromOQL($sOql);
		$oSearch->AllowAllData();
		$oSet = new \DBObjectSet($oSearch, $aOrder, $aArgs);
		$iLimit > 0 && $oSet->SetLimit($iLimit);

		return $oSet;
	}

	public static function One(string $sOql, array $aArgs = []): ?\DBObject
	{
		return self::Set($sOql, $aArgs, ['id' => true], 1)->Fetch();
	}

	/** @return array[] lignes simples pour l'interface */
	public static function Rows(string $sOql, array $aFields, array $aOrder = [], int $iLimit = 200, array $aArgs = []): array
	{
		$aOut = [];
		$oSet = self::Set($sOql, $aArgs, $aOrder, $iLimit);
		while ($o = $oSet->Fetch()) {
			$a = ['id' => (int) $o->GetKey()];
			foreach ($aFields as $sAtt) {
				$a[$sAtt] = $o->Get($sAtt);
			}
			$aOut[] = $a;
		}

		return $aOut;
	}

	/** Organisations actives, pour les listes de choix */
	/** Organisations que la personne connectée peut voir, 0 (« toutes ») compris ; null si aucune limite ne s'applique */
	public static function AllowedOrgs(): ?array
	{
		return \UserRights::IsAdministrator() ? null : [0, ...array_map('intval', (new \DBObjectSet(\DBObjectSearch::FromOQL('SELECT Organization')))->GetColumnAsArray('id', false))];
	}

	/** Cette personne, ou ce compte, administre-t-elle l'application ? */
	public static function IsAdmin(int $iPerson, string $sLogin = ''): bool
	{
		foreach (self::Set('SELECT User WHERE (contactid = :p AND contactid > 0) OR login = :l', ['p' => $iPerson, 'l' => $sLogin !== '' ? $sLogin : '?'])->ToArray() as $oUser) {
			if (\UserRights::IsAdministrator($oUser)) {
				return true;
			}
		}

		return false;
	}

	public static function Options(string $sOql): array
	{
		$aOut = [];
		$oSet = self::Set($sOql, [], ['friendlyname' => true], 5000);
		while ($o = $oSet->Fetch()) {
			$aOut[$o->GetKey()] = $o->GetRawName();
		}

		return $aOut;
	}
}
