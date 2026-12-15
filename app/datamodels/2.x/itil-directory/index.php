<?php

use ItilSuite\Directory\DirectoryStore;
use ItilSuite\Directory\DirectorySynchronizer;
use ItilSuite\Directory\LdapClient;
use ItilSuite\Ui;
use ItilSuite\UserError;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
$fnServer = static fn (array $a): array => DirectoryStore::Validate((array) ($a['server'] ?? []), (string) ($a['id'] ?? ''));
Ui::HandleActions([
	'save' => static fn (array $a) => ['id' => DirectoryStore::Save((array) ($a['server'] ?? []), (string) ($a['id'] ?? '')), 'servers' => DirectoryStore::ForUi()],
	'delete' => static function (array $a): array {
		DirectoryStore::Delete((string) ($a['id'] ?? ''));

		return ['servers' => DirectoryStore::ForUi()];
	},
	// Contrôle étape par étape : on s'arrête à la première qui échoue, en disant laquelle
	'test' => static function (array $a) use ($fnServer): array {
		$aServer = $fnServer($a);
		$aSteps = [];
		$fnStep = static function (string $sLabel, callable $fn) use (&$aSteps): bool {
			try {
				$aSteps[] = ['label' => $sLabel, 'ok' => true, 'detail' => (string) $fn()];

				return true;
			} catch (UserError $e) {
				$aSteps[] = ['label' => $sLabel, 'ok' => false, 'detail' => $e->getMessage()];

				return false;
			}
		};
		$oClient = null;
		$aSample = [];
		$fnStep(Ui::T('Serveur joignable', 'Server reachable'), static function () use ($aServer) {
			$r = @stream_socket_client("tcp://{$aServer['host']}:{$aServer['port']}", $iError, $sError, 6);
			if ($r === false) {
				throw new UserError($sError !== '' ? $sError : Ui::T('aucune réponse', 'no answer'));
			}
			fclose($r);

			return "{$aServer['host']}:{$aServer['port']}";
		})
		&& $fnStep(Ui::T('Compte de service accepté', 'Service account accepted'), static function () use ($aServer, &$oClient) {
			$aCert = LdapClient::Certificate($aServer);
			try {
				$oClient = new LdapClient($aServer);
				$oClient->BindService();
			} catch (UserError $e) {
				throw new UserError($e->getMessage().($aCert === null ? '' : Ui::T(" Certificat présenté : {$aCert['subject']}, émis par {$aCert['issuer']}, valable jusqu'au {$aCert['end']}. Si l'autorité est interne, ajoutez son certificat.", " Certificate presented: {$aCert['subject']}, issued by {$aCert['issuer']}, valid until {$aCert['end']}. If the authority is internal, add its certificate.")));
			}

			return $aServer['security'] === 'none' ? Ui::T('connexion NON chiffrée', 'connection NOT encrypted') : ($aCert === null ? Ui::T('connexion chiffrée', 'encrypted connection') : Ui::T("connexion chiffrée, certificat {$aCert['subject']} valable jusqu'au {$aCert['end']}", "encrypted connection, certificate {$aCert['subject']} valid until {$aCert['end']}"));
		})
		&& $fnStep(Ui::T('Utilisateurs trouvés', 'Users found'), static function () use ($aServer, &$oClient, &$aSample) {
			$aEntries = $oClient->Search($aServer['base_dn'], $aServer['user_filter'], DirectorySynchronizer::Attributes($aServer), 8);
			if ($aEntries === []) {
				throw new UserError(Ui::T('aucun : vérifiez la base de recherche et le filtre', 'none: check the search base and filter'));
			}
			foreach ($aEntries as $aEntry) {
				$aSample[] = DirectorySynchronizer::Person($aServer, $aEntry) + ['dn' => $aEntry['dn'], 'disabled' => DirectorySynchronizer::IsDisabled($aServer, $aEntry)];
			}

			return count($aEntries) >= 8 ? Ui::T('8 premiers affichés', 'first 8 shown') : (string) count($aEntries);
		})
		&& $aServer['groups'] !== [] && $fnStep(Ui::T('Groupes lisibles', 'Groups readable'), static fn () => implode(' ; ', array_map(static fn ($g) => explode(',', $g['dn'])[0].' : '.count($oClient->GroupMembers($g['dn'])), $aServer['groups'])));

		return ['steps' => $aSteps, 'sample' => $aSample];
	},
	'login' => static function (array $a) use ($fnServer): string {
		$aServer = $fnServer($a);
		$oClient = new LdapClient($aServer);
		$oClient->BindService();
		$aFound = $oClient->Search($aServer['base_dn'], "(&{$aServer['user_filter']}({$aServer['login_attr']}=".ldap_escape((string) ($a['login'] ?? ''), '', LDAP_ESCAPE_FILTER).'))', ['dn'], 2);
		if (count($aFound) !== 1) {
			throw new UserError($aFound === [] ? Ui::T('Identifiant introuvable dans l\'annuaire.', 'Login not found in the directory.') : Ui::T('Plusieurs comptes ont cet identifiant.', 'Several accounts have this login.'));
		}
		(new LdapClient($aServer))->Bind($aFound[0]['dn'], (string) ($a['password'] ?? ''));

		return $aFound[0]['dn'];
	},
	'groups' => static function (array $a) use ($fnServer): array {
		$aServer = $fnServer($a);
		$oClient = new LdapClient($aServer);
		$oClient->BindService();
		$sText = ldap_escape((string) ($a['text'] ?? ''), '', LDAP_ESCAPE_FILTER);

		return array_column($oClient->Search($aServer['base_dn'], "(&(|(objectClass=group)(objectClass=groupOfNames)(objectClass=groupOfUniqueNames)(objectClass=posixGroup))(cn=*$sText*))", ['cn'], 50), 'dn');
	},
	'preview' => static fn (array $a) => (new DirectorySynchronizer((string) ($a['id'] ?? ''), true))->Run(),
	'sync' => static fn (array $a) => DirectorySynchronizer::RunLogged((string) ($a['id'] ?? '')),
	'history' => static function (array $a): array {
		$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT DirectorySync WHERE server = :s'), ['started_at' => false], ['s' => (string) ($a['id'] ?? '')]);
		$oSet->SetLimit(20);
		$aOut = [];
		while ($o = $oSet->Fetch()) {
			$aOut[] = ['at' => $o->Get('started_at'), 'status' => $o->Get('status'), 'label' => Ui::EnumLabel($o, 'status'), 'found' => $o->Get('found'), 'created' => $o->Get('created'), 'updated' => $o->Get('updated'), 'disabled' => $o->Get('disabled'), 'skipped' => $o->Get('skipped'), 'details' => $o->Get('details')];
		}

		return $aOut;
	},
]);
$aOrgs = [];
$oSet = new DBObjectSet(DBObjectSearch::FromOQL('SELECT Organization'), ['name' => true]);
while ($o = $oSet->Fetch()) {
	$aOrgs[$o->GetKey()] = $o->GetRawName();
}
Ui::Page(
	Ui::T('Annuaire LDAP / Active Directory', 'LDAP / Active Directory'),
	Ui::T('Vos utilisateurs se connectent avec leur mot de passe habituel. Leurs comptes, coordonnées et profils suivent l\'annuaire.', 'Your users sign in with their usual password. Their accounts, contact details and profiles follow the directory.'),
	'<div id="its-app"></div>',
	'itil-directory',
	'assets/directory.js',
	['servers' => DirectoryStore::ForUi(), 'defaults' => DirectoryStore::DEFAULTS, 'orgs' => $aOrgs, 'profiles' => DirectoryStore::Profiles(), 'languages' => array_map(static fn ($a) => $a['description'], Dict::GetLanguages())]
);
