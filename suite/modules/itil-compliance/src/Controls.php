<?php

namespace ItilSuite\Compliance;

use ItilSuite\Ui;

/**
 * Mesures suivies, désignées par leur référence. Les libellés sont les nôtres : ils aident à s'y retrouver et ne remplacent
 * ni la norme ISO/IEC 27001:2022, à acheter auprès de l'ISO, ni la directive (UE) 2022/2555 et sa transposition nationale.
 */
class Controls
{
	private const ALL = [
		'iso27001' => [
			'5.1' => ['Règles de sécurité écrites, validées et diffusées', 'Security rules written, approved and shared'],
			'5.2' => ['Rôles de sécurité attribués', 'Security roles assigned'],
			'5.3' => ['Tâches incompatibles séparées', 'Conflicting duties kept apart'],
			'5.4' => ['Exigences portées par l\'encadrement', 'Requirements upheld by managers'],
			'5.5' => ['Contacts avec les autorités tenus à jour', 'Contacts with authorities kept current'],
			'5.6' => ['Liens avec les communautés de sécurité', 'Links with security communities'],
			'5.7' => ['Veille sur les menaces', 'Watch on threats'],
			'5.8' => ['Sécurité prise en compte dans les projets', 'Security considered in projects'],
			'5.9' => ['Inventaire des informations et des équipements', 'Inventory of information and equipment'],
			'5.10' => ['Règles d\'usage des équipements', 'Rules for using equipment'],
			'5.11' => ['Matériel rendu au départ', 'Equipment returned on leaving'],
			'5.12' => ['Informations classées selon leur sensibilité', 'Information classified by sensitivity'],
			'5.13' => ['Informations marquées', 'Information labelled'],
			'5.14' => ['Échanges d\'informations encadrés', 'Information exchanges governed'],
			'5.15' => ['Règles d\'accès définies', 'Access rules defined'],
			'5.16' => ['Identités gérées de l\'arrivée au départ', 'Identities managed from arrival to departure'],
			'5.17' => ['Mots de passe et secrets protégés', 'Passwords and secrets protected'],
			'5.18' => ['Droits accordés, revus et retirés', 'Rights granted, reviewed and removed'],
			'5.19' => ['Risques liés aux fournisseurs suivis', 'Supplier risks followed'],
			'5.20' => ['Clauses de sécurité dans les contrats', 'Security clauses in contracts'],
			'5.21' => ['Chaîne d\'approvisionnement informatique maîtrisée', 'IT supply chain under control'],
			'5.22' => ['Prestations des fournisseurs surveillées', 'Supplier services monitored'],
			'5.23' => ['Usage des services cloud encadré', 'Use of cloud services governed'],
			'5.24' => ['Gestion des incidents préparée', 'Incident handling prepared'],
			'5.25' => ['Événements triés et qualifiés', 'Events sorted and assessed'],
			'5.26' => ['Incidents traités selon une procédure', 'Incidents handled by procedure'],
			'5.27' => ['Leçons tirées des incidents', 'Lessons drawn from incidents'],
			'5.28' => ['Preuves recueillies et conservées', 'Evidence collected and kept'],
			'5.29' => ['Sécurité maintenue pendant une crise', 'Security maintained during a crisis'],
			'5.30' => ['Informatique prête pour la continuité', 'IT ready for continuity'],
			'5.31' => ['Obligations légales et contractuelles connues', 'Legal and contractual duties known'],
			'5.32' => ['Licences et droits d\'auteur respectés', 'Licences and copyright respected'],
			'5.33' => ['Enregistrements protégés', 'Records protected'],
			'5.34' => ['Données personnelles protégées', 'Personal data protected'],
			'5.35' => ['Revue de sécurité indépendante', 'Independent security review'],
			'5.36' => ['Application des règles contrôlée', 'Compliance with rules checked'],
			'5.37' => ['Procédures d\'exploitation écrites', 'Operating procedures written'],
			'6.1' => ['Vérifications avant l\'embauche', 'Checks before hiring'],
			'6.2' => ['Sécurité dans les contrats de travail', 'Security in employment contracts'],
			'6.3' => ['Personnel formé et sensibilisé', 'Staff trained and made aware'],
			'6.4' => ['Suites prévues en cas de manquement', 'Consequences defined for breaches'],
			'6.5' => ['Obligations maintenues après le départ', 'Duties that outlast departure'],
			'6.6' => ['Engagements de confidentialité signés', 'Confidentiality commitments signed'],
			'6.7' => ['Travail à distance sécurisé', 'Remote work secured'],
			'6.8' => ['Signalement des événements par tous', 'Events reported by everyone'],
			'7.1' => ['Périmètre des locaux défini', 'Premises perimeter defined'],
			'7.2' => ['Entrées contrôlées', 'Entries controlled'],
			'7.3' => ['Bureaux et salles sécurisés', 'Offices and rooms secured'],
			'7.4' => ['Locaux surveillés', 'Premises watched'],
			'7.5' => ['Protection contre incendie, eau et intempéries', 'Protection from fire, water and weather'],
			'7.6' => ['Règles de travail en zone sensible', 'Rules for working in sensitive areas'],
			'7.7' => ['Bureau rangé, écran verrouillé', 'Clear desk, locked screen'],
			'7.8' => ['Matériel installé à l\'abri', 'Equipment placed safely'],
			'7.9' => ['Matériel protégé hors des locaux', 'Equipment protected off site'],
			'7.10' => ['Supports de stockage maîtrisés', 'Storage media under control'],
			'7.11' => ['Électricité et climatisation secourues', 'Power and cooling backed up'],
			'7.12' => ['Câbles protégés', 'Cables protected'],
			'7.13' => ['Matériel entretenu', 'Equipment maintained'],
			'7.14' => ['Données effacées avant réemploi ou rebut', 'Data wiped before reuse or disposal'],
			'8.1' => ['Postes et téléphones protégés', 'Workstations and phones protected'],
			'8.2' => ['Comptes à privilèges restreints', 'Privileged accounts restricted'],
			'8.3' => ['Accès aux informations limité au besoin', 'Information access limited to need'],
			'8.4' => ['Accès au code source limité', 'Source code access limited'],
			'8.5' => ['Connexion sûre, à plusieurs facteurs si besoin', 'Secure sign-in, multi-factor where needed'],
			'8.6' => ['Capacité suivie et anticipée', 'Capacity followed and anticipated'],
			'8.7' => ['Protection contre les logiciels malveillants', 'Protection from malware'],
			'8.8' => ['Failles techniques suivies et corrigées', 'Technical flaws followed and fixed'],
			'8.9' => ['Configurations définies et contrôlées', 'Configurations defined and checked'],
			'8.10' => ['Informations supprimées quand elles ne servent plus', 'Information deleted when no longer needed'],
			'8.11' => ['Données masquées quand c\'est nécessaire', 'Data masked when needed'],
			'8.12' => ['Fuites de données empêchées', 'Data leaks prevented'],
			'8.13' => ['Sauvegardes faites et testées', 'Backups made and tested'],
			'8.14' => ['Équipements essentiels doublés', 'Essential equipment duplicated'],
			'8.15' => ['Journaux conservés et protégés', 'Logs kept and protected'],
			'8.16' => ['Comportements anormaux détectés', 'Abnormal behaviour detected'],
			'8.17' => ['Horloges synchronisées', 'Clocks synchronized'],
			'8.18' => ['Outils à privilèges encadrés', 'Privileged tools governed'],
			'8.19' => ['Installation de logiciels maîtrisée', 'Software installation under control'],
			'8.20' => ['Réseaux protégés', 'Networks protected'],
			'8.21' => ['Services réseau sécurisés', 'Network services secured'],
			'8.22' => ['Réseaux cloisonnés', 'Networks segregated'],
			'8.23' => ['Accès au web filtré', 'Web access filtered'],
			'8.24' => ['Chiffrement encadré', 'Encryption governed'],
			'8.25' => ['Sécurité à chaque étape du développement', 'Security at each development stage'],
			'8.26' => ['Exigences de sécurité des applications', 'Application security requirements'],
			'8.27' => ['Principes d\'architecture sûre', 'Secure architecture principles'],
			'8.28' => ['Code écrit de façon sûre', 'Code written securely'],
			'8.29' => ['Tests de sécurité avant mise en service', 'Security tests before release'],
			'8.30' => ['Développement sous-traité contrôlé', 'Outsourced development checked'],
			'8.31' => ['Développement, test et production séparés', 'Development, test and production separated'],
			'8.32' => ['Changements maîtrisés', 'Changes under control'],
			'8.33' => ['Données de test protégées', 'Test data protected'],
			'8.34' => ['Audits sans danger pour la production', 'Audits harmless to production'],
		],
		'nis2' => [
			'20' => ['Dirigeants : approuver les mesures, en suivre l\'application, se former', 'Management: approve the measures, follow their application, get trained'],
			'21.2.a' => ['Analyse des risques et règles de sécurité', 'Risk analysis and security rules'],
			'21.2.b' => ['Traitement des incidents', 'Incident handling'],
			'21.2.c' => ['Continuité : sauvegardes, reprise, gestion de crise', 'Continuity: backups, recovery, crisis management'],
			'21.2.d' => ['Sécurité des fournisseurs', 'Supplier security'],
			'21.2.e' => ['Sécurité des achats, du développement et de la maintenance, failles comprises', 'Security of purchasing, development and maintenance, flaws included'],
			'21.2.f' => ['Évaluation de l\'efficacité des mesures', 'Assessment of how well the measures work'],
			'21.2.g' => ['Hygiène informatique et formation', 'Cyber hygiene and training'],
			'21.2.h' => ['Usage de la cryptographie', 'Use of cryptography'],
			'21.2.i' => ['Personnel, accès et inventaire des équipements', 'Staff, access and equipment inventory'],
			'21.2.j' => ['Authentification à plusieurs facteurs et communications sécurisées', 'Multi-factor authentication and secured communications'],
			'23' => ['Signalement des incidents importants', 'Reporting of significant incidents'],
		],
	];

	/** Ce que l'application sait mesurer, et pour quelles mesures */
	public const MEASURES = [
		'assets' => ['iso27001' => ['5.9'], 'nis2' => ['21.2.i']], 'flaws' => ['iso27001' => ['8.8'], 'nis2' => ['21.2.e']], 'software' => ['iso27001' => ['8.19']], 'licences' => ['iso27001' => ['5.32']],
		'suppliers' => ['iso27001' => ['5.19', '5.22'], 'nis2' => ['21.2.d']], 'incidents' => ['iso27001' => ['5.25', '5.26'], 'nis2' => ['21.2.b']], 'problems' => ['iso27001' => ['5.27']], 'changes' => ['iso27001' => ['8.32']],
		'leavers' => ['iso27001' => ['5.11', '5.16', '5.18'], 'nis2' => ['21.2.i']], 'backups' => ['iso27001' => ['8.13'], 'nis2' => ['21.2.c']], 'monitoring' => ['iso27001' => ['8.16']], 'signin' => ['iso27001' => ['8.5'], 'nis2' => ['21.2.j']],
		'risks' => ['iso27001' => ['5.35'], 'nis2' => ['21.2.a']], 'reviews' => ['iso27001' => ['5.36'], 'nis2' => ['21.2.f']], 'reporting' => ['nis2' => ['23']], 'networks' => ['iso27001' => ['8.20', '8.22']],
	];

	/** @return array<string, string> référence => libellé */
	public static function Of(string $sFramework): array
	{
		return array_map(static fn ($a) => Ui::T($a[0], $a[1]), self::ALL[$sFramework]);
	}

	public static function Exists(string $sFramework, string $sReference): bool
	{
		return isset(self::ALL[$sFramework][$sReference]);
	}

	public static function Name(string $sFramework): string
	{
		return ['iso27001' => 'ISO/IEC 27001:2022', 'nis2' => 'NIS2'][$sFramework];
	}

	/** @return string[] clés des relevés qui renseignent cette mesure */
	public static function MeasuresFor(string $sFramework, string $sReference): array
	{
		return array_keys(array_filter(self::MEASURES, static fn ($a) => in_array($sReference, $a[$sFramework] ?? [], true)));
	}
}
