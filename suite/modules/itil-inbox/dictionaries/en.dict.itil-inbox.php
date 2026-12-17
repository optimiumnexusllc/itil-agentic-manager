<?php

Dict::Add('EN US', 'English', 'English', [
	'Menu:ItilInbox' => 'Email to ticket',
	'Menu:ItilInbox+' => 'Collected mailboxes and processed messages',
	'InboxMessage:main' => 'Message',
	'Class:InboxMessage' => 'Received message',
	'Class:InboxMessage/Attribute:mailbox' => 'Mailbox',
	'Class:InboxMessage/Attribute:message_id' => 'Identifier',
	'Class:InboxMessage/Attribute:sender' => 'Sender',
	'Class:InboxMessage/Attribute:subject' => 'Subject',
	'Class:InboxMessage/Attribute:received_at' => 'Received',
	'Class:InboxMessage/Attribute:processed_at' => 'Processed',
	'Class:InboxMessage/Attribute:outcome' => 'Outcome',
	'Class:InboxMessage/Attribute:outcome/Value:created' => 'Ticket created',
	'Class:InboxMessage/Attribute:outcome/Value:updated' => 'Reply added',
	'Class:InboxMessage/Attribute:outcome/Value:refused' => 'Refused',
	'Class:InboxMessage/Attribute:outcome/Value:ignored' => 'Ignored',
	'Class:InboxMessage/Attribute:outcome/Value:failed' => 'Failed',
	'Class:InboxMessage/Attribute:reason' => 'Reason',
	'Class:InboxMessage/Attribute:ticket_id' => 'Ticket',
	'Class:InboxMessage/Attribute:ticket_ref' => 'Reference',
	'Class:InboxMessage/Attribute:notified_at' => 'Sender informed on',
]);
