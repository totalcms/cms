<?php

declare(strict_types=1);

/*
 * The generic domains that name a feature domain (Commerce, Engagement)
 * today, the way StrictTypesBaseline.php holds the classes that predate
 * strict types.
 *
 * A feature is built on the generic domains (Object, Schema, Collection,
 * Property, Mailer, Package ...), so the arrow points one way: Commerce may
 * use Schema; Schema may not use Commerce. When a generic class has to ask a
 * feature something ("is this collection bookkeeping", "who may create
 * here"), the question belongs on a generic type the feature answers
 * through: an interface the feature implements, a registry it adds to, a
 * setting on the schema or the collection.
 *
 * The first list of each feature is where the feature plugs into the
 * framework, on the convention the code already had: its Twig adapters live
 * in Domain\Twig, its event payloads in Domain\Event, its admin fields in
 * Domain\Admin, and an extension registers its payment provider through
 * Domain\Extension. Those stay until the convention itself changes.
 *
 * The second list is a generic class that knows a feature by name to answer
 * a question of its own. Each is a place to give the question a generic
 * home; delete the line when you do.
 *
 * Never add a line to either list for new code.
 */

return [
	'TotalCMS\\Domain\\Commerce' => [
		// Where Commerce plugs in.
		'TotalCMS\\Domain\\Admin\\Form\\FormOptionSources',
		'TotalCMS\\Domain\\Admin\\Form\\FormServices',
		'TotalCMS\\Domain\\Admin\\Nav\\AdminNavRegistry',
		'TotalCMS\\Domain\\Event\\Payload\\OrderEventPayload',
		'TotalCMS\\Domain\\Event\\Payload\\SubscriptionEventPayload',
		'TotalCMS\\Domain\\Extension\\ExtensionContext',
		'TotalCMS\\Domain\\Extension\\Service\\Boot\\PaymentProvidersStep',
		'TotalCMS\\Domain\\Extension\\Service\\Boot\\PriceResolversStep',
		'TotalCMS\\Domain\\Extension\\Service\\ExtensionManager',
		'TotalCMS\\Domain\\Migration\\Migration\\RespellCanceledOrdersMigration',
		'TotalCMS\\Domain\\Twig\\Adapter\\CartTwigAdapter',
		'TotalCMS\\Domain\\Twig\\Adapter\\CommerceTwigAdapter',
		'TotalCMS\\Domain\\Twig\\Extension\\TotalCMSTwigExtension',

		// A generic class that asks Commerce by name.
		'TotalCMS\\Domain\\Builder\\Service\\StarterService',            // CommerceStarterSetup: a starter that needs the store
		'TotalCMS\\Domain\\Mailer\\Service\\EmailLayout',                // BusinessDetails: whose name and address an email carries
		'TotalCMS\\Domain\\Package\\Install\\Service\\PackageInstaller', // CommerceGate: a package that needs the store
		'TotalCMS\\Domain\\Schema\\Service\\SchemaLister',               // CommerceGate: which schemas a site without the store lists
		'TotalCMS\\Domain\\WebhookSubscription\\Service\\WebhookSubscriber', // CommerceSettings: which events a subscriber may ask for
	],

	'TotalCMS\\Domain\\Engagement' => [
		// Where ratings, reviews and comments plug in.
		'TotalCMS\\Domain\\Admin\\FormField\\CommentsField',
		'TotalCMS\\Domain\\Admin\\FormField\\RatingField',
		'TotalCMS\\Domain\\Admin\\Table\\StarColumn',
		'TotalCMS\\Domain\\Event\\Listener\\EngagementAggregateListener',
		'TotalCMS\\Domain\\Event\\Payload\\EngagementWritePayload',
		'TotalCMS\\Domain\\Property\\Data\\CommentsData',
		'TotalCMS\\Domain\\Property\\Data\\RatingData',
		'TotalCMS\\Domain\\Twig\\Adapter\\CommentsTwigAdapter',
		'TotalCMS\\Domain\\Twig\\Adapter\\EngagementTwigGuard',
		'TotalCMS\\Domain\\Twig\\Adapter\\RatingTwigAdapter',

		// A generic class that asks Engagement by name.
		'TotalCMS\\Domain\\Backup\\Listener\\ObjectBackupListener', // AggregateProperty: a count is not a change worth a version
		'TotalCMS\\Domain\\Object\\Service\\ObjectCloner',          // AggregateProperty: a copy starts with no reviews
		'TotalCMS\\Domain\\Object\\Service\\ObjectWriteGate',       // EngagementCollections: who may create in a reviews collection
		'TotalCMS\\Domain\\Schema\\Service\\SchemaLinter',          // RatingFieldType: what a rating property may be set to
	],
];
