<?php

use ItilSuite\Db;
use ItilSuite\Sso\Sso;
use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
Ui::HandleActions([
	'save' => static function (array $a): array {
		$b = Sso::Check((array) ($a['provider'] ?? []));
		Sso::Discover($b['issuer'], true); // refuse d'enregistrer une adresse qui ne répond pas
		Sso::Store()->Save($b);

		return Sso::Store()->ForUi();
	},
	'delete' => static function (array $a): array {
		Sso::Store()->Delete((string) ($a['id'] ?? ''));

		return Sso::Store()->ForUi();
	},
]);
Ui::Page(
	Ui::T('Connexion unique', 'Single sign-on'),
	Ui::T('Vos utilisateurs entrent avec leur compte d\'entreprise, double authentification comprise.', 'Your users sign in with their company account, multi-factor authentication included.'),
	'<div id="its-app"></div>',
	'itil-sso',
	'assets/sso.js',
	['providers' => Sso::Store()->ForUi(), 'redirect' => Sso::RedirectUri(), 'orgs' => Db::Options("SELECT Organization WHERE status = 'active'"), 'profiles' => array_column(Db::Rows('SELECT URP_Profiles', ['name'], ['name' => true], 100), 'name')]
);
