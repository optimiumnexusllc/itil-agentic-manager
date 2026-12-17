<?php

use ItilSuite\Db;
use ItilSuite\Inbox\Inbox;
use ItilSuite\Inbox\People;
use ItilSuite\Ui;

require_once APPROOT.'application/startup.inc.php';
Ui::RequireAdmin();
$fnState = static fn (): array => ['advice' => Inbox::Advice(), 'mailboxes' => array_map(static fn (array $a) => $a + ['org_rules' => array_map(static fn ($s, $i) => $s.' = '.(string) MetaModel::GetObject('Organization', $i, false, true)?->GetRawName(), array_keys($a['orgs'] ?? []), $a['orgs'] ?? []), 'state' => json_decode((string) @file_get_contents(ItilBrand::Dir().'/inbox-'.$a['id'].'.json'), true)], Inbox::Store()->ForUi())];
Ui::HandleActions([
	'state' => $fnState,
	'save' => static function (array $a) use ($fnState): array {
		Inbox::Store()->Save(Inbox::Check((array) ($a['mailbox'] ?? [])));

		return $fnState();
	},
	'delete' => static function (array $a) use ($fnState): array {
		Inbox::Store()->Delete((string) ($a['id'] ?? ''));

		return $fnState();
	},
	'test' => static function (array $a): array {
		$b = Inbox::Check((array) ($a['mailbox'] ?? []));

		return Inbox::Call('test', Inbox::Store()->Merge($b, $b['id']));
	},
	'collect' => static function (array $a): int {
		CMDBObject::SetTrackInfo(UserRights::GetUserFriendlyName());

		return Inbox::Collect(Inbox::Store()->Get((string) ($a['id'] ?? '')));
	},
	'journal' => static fn () => array_map(static fn (array $a) => $a + ['url' => (int) $a['ticket_id'] > 0 ? Ui::ObjectUrl('Ticket', $a['ticket_id']) : null], Db::Rows('SELECT InboxMessage', ['processed_at', 'mailbox', 'sender', 'subject', 'outcome', 'reason', 'ticket_id', 'ticket_ref'], ['id' => false], 200)),
	'persons' => static fn (array $a): array => Db::Rows("SELECT Person WHERE status = 'active' AND (friendlyname LIKE :q OR email LIKE :q)", ['friendlyname', 'email', 'org_name'], ['friendlyname' => true], 15, ['q' => '%'.mb_substr(trim((string) ($a['q'] ?? '')), 0, 100).'%']),
	'link' => static function (array $a): int {
		CMDBObject::SetTrackInfo(UserRights::GetUserFriendlyName());

		return People::Link((string) MetaModel::GetObject('InboxMessage', (int) ($a['id'] ?? 0))->Get('sender'), (int) ($a['person'] ?? 0));
	},
]);
Ui::Page(
	Ui::T('E-mails vers tickets', 'Email to ticket'),
	Ui::T('Un message envoyé au support devient un ticket ; une réponse rejoint le sien.', 'A message sent to support becomes a ticket; a reply joins its own.'),
	'<div id="its-app"></div>',
	'itil-inbox',
	'assets/inbox.js',
	['state' => $fnState(), 'orgs' => Db::Options("SELECT Organization WHERE status = 'active'"), 'teams' => Db::Options("SELECT Team WHERE status = 'active'")]
);
