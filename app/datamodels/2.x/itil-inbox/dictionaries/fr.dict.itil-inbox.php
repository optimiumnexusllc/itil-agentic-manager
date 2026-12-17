<?php

Dict::Add('FR FR', 'French', 'Français', [
	'Menu:ItilInbox' => 'E-mails vers tickets',
	'Menu:ItilInbox+' => 'Boîtes aux lettres relevées et messages traités',
	'InboxMessage:main' => 'Message',
	'Class:InboxMessage' => 'Message reçu',
	'Class:InboxMessage/Attribute:mailbox' => 'Boîte',
	'Class:InboxMessage/Attribute:message_id' => 'Identifiant',
	'Class:InboxMessage/Attribute:sender' => 'Expéditeur',
	'Class:InboxMessage/Attribute:subject' => 'Objet',
	'Class:InboxMessage/Attribute:received_at' => 'Reçu le',
	'Class:InboxMessage/Attribute:processed_at' => 'Traité le',
	'Class:InboxMessage/Attribute:outcome' => 'Résultat',
	'Class:InboxMessage/Attribute:outcome/Value:created' => 'Ticket créé',
	'Class:InboxMessage/Attribute:outcome/Value:updated' => 'Réponse ajoutée',
	'Class:InboxMessage/Attribute:outcome/Value:refused' => 'Refusé',
	'Class:InboxMessage/Attribute:outcome/Value:ignored' => 'Ignoré',
	'Class:InboxMessage/Attribute:outcome/Value:failed' => 'Échec',
	'Class:InboxMessage/Attribute:reason' => 'Motif',
	'Class:InboxMessage/Attribute:ticket_id' => 'Ticket',
	'Class:InboxMessage/Attribute:ticket_ref' => 'Référence',
	'Class:InboxMessage/Attribute:notified_at' => 'Expéditeur prévenu le',
]);
