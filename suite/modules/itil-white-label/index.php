<?php

use ItilSuite\Ui;
use ItilSuite\WhiteLabel\BrandStore;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
Ui::HandleActions([
	'save' => static fn (array $a) => BrandStore::Save($a['profiles'] ?? null, (int) ($a['revision'] ?? -1), Ui::T('Enregistrement', 'Saved')),
	'upload' => static fn (array $a) => BrandStore::AddAsset((string) ($a['name'] ?? ''), (string) ($a['data'] ?? '')),
	'export' => static fn () => BrandStore::Export(),
	'import' => static fn (array $a) => BrandStore::Import($a['bundle'] ?? null),
	'history' => static fn () => BrandStore::History(),
	'restore' => static fn (array $a) => BrandStore::Restore((string) ($a['file'] ?? '')),
	'palette' => static fn (array $a) => BrandStore::Preview((string) ($a['primary'] ?? ''), (string) ($a['nav_bg'] ?? ''), (string) ($a['nav_text'] ?? ''), (string) ($a['login_bg'] ?? ''), (string) ($a['accent'] ?? '')),
]);
Ui::Page(
	Ui::T('Marque blanche', 'White label'),
	Ui::T('Nom, couleurs, images, textes et styles de la console, du portail, de la connexion et des e-mails. Les changements sont visibles dès l\'enregistrement.', 'Name, colors, images, texts and styles of the console, portal, sign-in page and e-mails. Changes show as soon as you save.'),
	'<div id="its-app"></div>',
	'itil-white-label',
	'assets/white-label.js',
	['store' => BrandStore::State()]
);
