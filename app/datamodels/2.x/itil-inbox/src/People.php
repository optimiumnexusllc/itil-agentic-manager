<?php

namespace ItilSuite\Inbox;

use DBObject;
use ItilSuite\Db;
use ItilSuite\Ui;
use ItilSuite\UserError;
use MetaModel;

/** À qui appartient une adresse : personne connue, autre adresse d'une personne connue, ou nouvelle personne */
class People
{
	/** @return string[] adresses secondaires d'une personne */
	public static function Aliases(DBObject $oPerson): array
	{
		return array_values(array_filter(array_map(static fn ($s) => strtolower(trim($s)), preg_split('/[\s,;]+/', (string) $oPerson->Get('other_emails')))));
	}

	/** @return array{0: ?DBObject, 1: bool} personne active, et l'adresse est-elle connue (même d'une personne désactivée) */
	public static function Find(string $sEmail): array
	{
		$aMain = Db::Set('SELECT Person WHERE email = :e', ['e' => $sEmail], ['id' => true])->ToArray();
		foreach ($aMain as $o) {
			if ($o->Get('status') === 'active') {
				return [$o, true];
			}
		}
		// LIKE ne sert qu'à présélectionner : « _ » y vaut n'importe quel caractère
		$aAlias = array_filter(Db::Set('SELECT Person WHERE other_emails LIKE :e', ['e' => "%$sEmail%"], ['id' => true])->ToArray(), static fn ($o) => in_array($sEmail, self::Aliases($o), true));
		$aActive = array_filter($aAlias, static fn ($o) => $o->Get('status') === 'active');

		// Une adresse revendiquée par deux personnes ne désigne personne
		return [count($aActive) === 1 ? reset($aActive) : null, $aMain !== [] || $aAlias !== []];
	}

	/** Organisation d'une adresse selon les règles de la boîte, 0 sans règle. Un sous-domaine suit son domaine. */
	private static function RuleOrg(array $aBox, string $sEmail): int
	{
		$sDomain = substr((string) strrchr($sEmail, '@'), 1);
		for (; $sDomain !== ''; $sDomain = str_contains($sDomain, '.') ? substr(strstr($sDomain, '.'), 1) : '') {
			if (isset($aBox['orgs'][$sDomain])) {
				return (int) $aBox['orgs'][$sDomain];
			}
		}

		return 0;
	}

	/** La boîte accepte-t-elle de créer cette personne ? $bStrict : domaine déclaré exigé, même si la boîte accepte tout le monde */
	private static function Accepted(array $aBox, string $sEmail, bool $bStrict): bool
	{
		return $aBox['unknown'] !== 'refuse' && (self::RuleOrg($aBox, $sEmail) > 0 || in_array(substr((string) strrchr($sEmail, '@'), 1), $aBox['domains'], true) || (!$bStrict && $aBox['unknown'] === 'create'));
	}

	public static function FindOrCreate(array $aBox, string $sEmail, string $sName, bool $bStrict = false): ?DBObject
	{
		[$o, $bKnown] = self::Find($sEmail);
		if ($o !== null || $bKnown || !self::Accepted($aBox, $sEmail, $bStrict)) {
			return $o; // une personne désactivée n'est pas recréée
		}
		$sName = trim((string) preg_replace('/["<>]/', '', $sName));
		if (str_contains($sName, ',')) {
			[$sLast, $sFirst] = array_map('trim', explode(',', $sName, 2));
		} elseif (str_contains($sName, ' ')) {
			[$sFirst, $sLast] = explode(' ', $sName, 2);
		} else {
			[$sFirst, $sLast] = ['-', $sName !== '' ? $sName : strstr($sEmail, '@', true)];
		}
		$o = MetaModel::NewObject('Person', ['first_name' => mb_substr($sFirst ?: '-', 0, 100), 'name' => mb_substr($sLast ?: '-', 0, 100), 'email' => $sEmail, 'org_id' => self::RuleOrg($aBox, $sEmail) ?: $aBox['org_id']]);
		$o->DBInsert();

		return $o;
	}

	/** Compte actif de cette personne */
	public static function User(DBObject $oPerson): ?DBObject
	{
		return Db::One("SELECT User WHERE contactid = :p AND status = 'enabled'", ['p' => $oPerson->GetKey()]);
	}

	/** Technicien : a un compte qui ouvre la console, pas seulement le portail */
	public static function IsAgent(DBObject $oPerson): bool
	{
		$oUser = self::User($oPerson);

		return $oUser !== null && !\UserRights::IsPortalUser($oUser);
	}

	/**
	 * Rattache une adresse à une personne. Une fiche créée par erreur pour cette adresse rend ses tickets et se ferme.
	 *
	 * @return int tickets repris
	 */
	public static function Link(string $sEmail, int $iPerson): int
	{
		$oPerson = MetaModel::GetObject('Person', $iPerson, false, true) ?? throw new UserError(Ui::T('Choisissez une personne.', 'Choose a person.'));
		filter_var($sEmail, FILTER_VALIDATE_EMAIL) !== false || throw new UserError(Ui::T('Adresse illisible.', 'Unreadable address.'));
		$aOthers = array_filter(Db::Set('SELECT Person WHERE email = :e', ['e' => $sEmail])->ToArray(), static fn ($o) => (int) $o->GetKey() !== $iPerson);
		foreach ($aOthers as $o) {
			Db::One('SELECT User WHERE contactid = :p', ['p' => $o->GetKey()]) === null || throw new UserError(Ui::T('Cette adresse est celle de ', 'This address belongs to ').$o->GetRawName().Ui::T(', qui a son propre compte.', ', who has their own account.'));
		}
		$iMoved = 0;
		foreach ($aOthers as $o) {
			foreach (['UserRequest', 'Incident'] as $sClass) {
				if (!MetaModel::IsValidClass($sClass)) {
					continue;
				}
				foreach (Db::Set("SELECT $sClass WHERE caller_id = :p", ['p' => $o->GetKey()])->ToArray() as $oTicket) {
					// Le demandeur doit appartenir à l'organisation de son ticket
					$oTicket->Set('org_id', $oPerson->Get('org_id'));
					$oTicket->Set('caller_id', $iPerson);
					$oTicket->DBWrite();
					$iMoved++;
				}
			}
			$o->Set('email', '');
			$o->Set('status', 'inactive');
			$o->DBWrite();
		}
		if (strtolower((string) $oPerson->Get('email')) !== $sEmail && !in_array($sEmail, self::Aliases($oPerson), true)) {
			$oPerson->Set('other_emails', trim($oPerson->Get('other_emails')."\n".$sEmail));
			$oPerson->DBWrite();
		}

		return $iMoved;
	}
}
