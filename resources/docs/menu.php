<?php

/**
 * Total CMS documentation menu structure.
 *
 * Consumed by:
 *   - src/Action/Admin/AdminDocsAction.php — passes to admin/docs.twig
 *   - bin/build-docs-index.php             — builds path→group lookup for search
 *
 * Two shapes are supported per top-level group:
 *   1. Flat:   ['title' => 'Group', 'sub' => [['title' => 'Page', 'path' => 'foo/bar'], ...]]
 *   2. Nested: ['title' => 'Group', 'groups' => [['title' => 'Subgroup', 'sub' => [...]], ...]]
 *
 * Top-level groups can also carry both `sub` and `groups`; `sub` entries render
 * before the subgroup disclosures.
 *
 * Folder convention: every doc page's path begins with the kebab-cased name of
 * its top-level group folder (get-started/, collections/, fields/, etc.).
 * Subgroups (e.g. Fields > Field Types) exist only in the menu — the files
 * themselves are flat within the group folder.
 *
 * Ordering: a group or subgroup is written in the order it should read in,
 * unless it carries `'sort' => 'alpha'`, in which case its `sub` entries are
 * sorted by title here, before the array is returned, so every consumer —
 * this admin, the index builder, the validator and the docs site's sidebar
 * builder — sees the same order. Reference lists (Operations, Field Types,
 * Bundled Extensions) are sorted; learning paths are not. An entry marked
 * `'pinned' => true` stays at the top of a sorted list in its written order,
 * for the overview page a reference list still wants first.
 */
$menu = [
	[
		'title' => 'Get Started',
		'sub'   => [
			['title' => 'Welcome',         'path' => 'get-started/welcome'],
			['title' => 'Requirements',    'path' => 'get-started/requirements'],
			['title' => 'Installation',    'path' => 'get-started/installation'],
			['title' => 'Your First Site', 'path' => 'get-started/your-first-site'],
		],
	],
	[
		'title' => 'Collections',
		'sub'   => [
			['title' => 'Collection Settings', 'path' => 'collections/settings'],
			['title' => 'Storage Format',      'path' => 'collections/storage-format'],
			['title' => 'Form Settings',       'path' => 'collections/form-settings'],
			['title' => 'Data Views',          'path' => 'collections/data-views'],
			['title' => 'Importing Data',      'path' => 'collections/import'],
			['title' => 'Migrating from another CMS', 'path' => 'collections/migrate'],
			['title' => 'Exporting Data',      'path' => 'collections/export'],
			['title' => 'Sitemap Builder',     'path' => 'collections/sitemap-builder'],
			['title' => 'RSS Feeds',           'path' => 'collections/rss-feed'],
			['title' => 'Podcasts',            'path' => 'collections/podcast'],
		],
	],
	[
		'title' => 'Schemas',
		'sub'   => [
			['title' => 'Schema Reference',  'path' => 'schemas/reference'],
			['title' => 'Schema Validation', 'path' => 'schemas/validation'],
			['title' => 'Form Grid Layout',  'path' => 'schemas/formgrid'],
			['title' => 'Schemas in Twig',   'path' => 'schemas/twig'],
		],
	],
	[
		'title'  => 'Fields',
		'groups' => [
			[
				'title' => 'Field Types',
				'sort'  => 'alpha',
				'sub'   => [
					['title' => 'Choosing a Field',      'path' => 'fields/choosing-a-field', 'pinned' => true],
					['title' => 'All Fields',            'path' => 'fields/all-fields', 'pinned' => true],
					['title' => 'Card',                  'path' => 'fields/card'],
					['title' => 'Code Editor',           'path' => 'fields/code-editor'],
					['title' => 'Color',                 'path' => 'fields/color'],
					['title' => 'Comments',              'path' => 'fields/comments'],
					['title' => 'Date',                  'path' => 'fields/date'],
					['title' => 'Deck',                  'path' => 'fields/deck'],
					['title' => 'File & Depot',          'path' => 'fields/file-depot'],
					['title' => 'ID',                    'path' => 'fields/id'],
					['title' => 'Image & Gallery',       'path' => 'fields/image-gallery'],
					['title' => 'Like',                  'path' => 'fields/like'],
					['title' => 'Lists',                 'path' => 'fields/lists'],
					['title' => 'Localized Text',        'path' => 'fields/localized-text'],
					['title' => 'Markdown',              'path' => 'fields/markdown'],
					['title' => 'Number & Range',        'path' => 'fields/number-range'],
					['title' => 'Password',              'path' => 'fields/password'],
					['title' => 'Price',                 'path' => 'fields/price'],
					['title' => 'Radio & Checklist', 'path' => 'fields/radio-checklist'],
					['title' => 'Rating',                'path' => 'fields/rating'],
					['title' => 'Reviews',               'path' => 'fields/reviews'],
					['title' => 'Secret',                'path' => 'fields/secret'],
					['title' => 'Select',                'path' => 'fields/select'],
					['title' => 'Styled Markdown',       'path' => 'fields/styled-markdown'],
					['title' => 'Styled Text',           'path' => 'fields/styled-text'],
					['title' => 'SVG',                   'path' => 'fields/svg'],
					['title' => 'Text Inputs',           'path' => 'fields/text-inputs'],
					['title' => 'Video',                 'path' => 'fields/video'],
				],
			],
			[
				'title' => 'Field Options',
				'sub'   => [
					['title' => 'Static Options',       'path' => 'fields/static-options'],
					['title' => 'Property Options',     'path' => 'fields/property-options'],
					['title' => 'Relational Options',   'path' => 'fields/relational-options'],
					['title' => 'Sorting Options',      'path' => 'fields/sorting-options'],
					['title' => 'Access Group Options', 'path' => 'fields/access-group-options'],
				],
			],
		],
	],
	[
		'title' => 'Site Builder',
		'sub'   => [
			['title' => 'Site Builder Overview',  'path' => 'site-builder/overview'],
			['title' => 'Builder CLI',            'path' => 'site-builder/cli'],
			['title' => 'Builder Admin UI',       'path' => 'site-builder/admin'],
			['title' => 'Starter Templates',     'path' => 'site-builder/starters'],
			['title' => 'Frontend Assets',       'path' => 'site-builder/frontend'],
			['title' => 'Builder Twig Reference', 'path' => 'site-builder/twig'],
			['title' => 'SEO',                    'path' => 'site-builder/seo'],
			['title' => 'Share Cards',            'path' => 'site-builder/share-cards'],
		],
	],
	[
		'title'  => 'Twig',
		'groups' => [
			[
				'title' => 'Twig Basics',
				'sub'   => [
					['title' => 'Twig Overview',        'path' => 'twig/overview'],
					['title' => 'CMS Variables',        'path' => 'twig/variables'],
					['title' => 'CMS Content',          'path' => 'twig/totalcms'],
					['title' => 'Data',                 'path' => 'twig/data'],
					['title' => 'Render',               'path' => 'twig/render'],
					['title' => 'Commerce',             'path' => 'twig/commerce'],
					['title' => 'Colors',               'path' => 'twig/colors'],
					['title' => 'Templates',            'path' => 'twig/templates'],
					['title' => 'Conditionals',         'path' => 'twig/conditionals'],
					['title' => 'Markdown',             'path' => 'twig/markdown'],
					['title' => 'Feeds',                'path' => 'twig/feeds'],
					['title' => 'Factory',              'path' => 'twig/factory'],
					['title' => 'Collections',          'path' => 'twig/collections'],
					['title' => 'Ratings and Reviews',  'path' => 'twig/ratings'],
					['title' => 'Comments',             'path' => 'twig/comments'],
					['title' => 'Collection Filtering', 'path' => 'twig/collection-filtering'],
					['title' => 'Object Linking',       'path' => 'twig/object-linking'],
					['title' => 'Views',                'path' => 'twig/views'],
					['title' => 'CMS Grid Tag',         'path' => 'twig/cmsgrid-tag'],
					['title' => 'Cache Tag',            'path' => 'twig/cache-tag'],
					['title' => 'Load More',            'path' => 'twig/load-more'],
					['title' => 'HTMX Recipes',         'path' => 'twig/htmx'],
					['title' => 'Twig Recipes',         'path' => 'twig/recipes'],
					['title' => 'Twig Playground',      'path' => 'twig/playground'],
					['title' => 'Preparing for Twig 4', 'path' => 'twig/twig-4'],
				],
			],
			[
				'title' => 'Filters & Functions',
				'sub'   => [
					['title' => 'Twig Filters',    'path' => 'twig/filters'],
					['title' => 'Twig Functions',  'path' => 'twig/functions'],
					['title' => 'Utilities',       'path' => 'twig/utils'],
					['title' => 'Edition Helpers', 'path' => 'twig/edition'],
					['title' => 'Barcodes',        'path' => 'twig/barcodes'],
					['title' => 'QR Codes',        'path' => 'twig/qrcodes'],
					['title' => 'Badges',          'path' => 'twig/badges'],
				],
			],
			[
				'title' => 'Media',
				'sub'   => [
					['title' => 'Media',      'path' => 'twig/media'],
					['title' => 'ImageWorks', 'path' => 'twig/imageworks'],
				],
			],
			[
				'title' => 'Internationalization',
				'sub'   => [
					['title' => 'Locale',       'path' => 'twig/locale'],
					['title' => 'Localization', 'path' => 'twig/localization'],
				],
			],
		],
	],
	[
		'title' => 'Forms',
		'sub'   => [
			['title' => 'Forms Overview',      'path' => 'forms/overview'],
			['title' => 'Form Builder',        'path' => 'forms/builder'],
			['title' => 'Deck Forms',          'path' => 'forms/deck'],
			['title' => 'Field Settings',      'path' => 'forms/fields'],
			['title' => 'Form Options',        'path' => 'forms/options'],
			['title' => 'Validation Patterns', 'path' => 'forms/patterns'],
			['title' => 'Public Uploads',      'path' => 'forms/public-uploads'],
			['title' => 'Report Form',         'path' => 'forms/report'],
			['title' => 'Specialized Forms',   'path' => 'forms/specialized'],
		],
	],
	[
		'title' => 'Commerce',
		'sub'   => [
			['title' => 'Commerce Overview',      'path' => 'commerce/overview'],
			['title' => 'Set Up Your Store',      'path' => 'commerce/setup'],
			['title' => 'Products',               'path' => 'commerce/products'],
			['title' => 'Name Your Price',        'path' => 'commerce/name-your-price'],
			['title' => 'Discount Codes',         'path' => 'commerce/discounts'],
			['title' => 'Tax',                    'path' => 'commerce/tax'],
			['title' => 'Shipping',               'path' => 'commerce/shipping'],
			['title' => 'Cart and Checkout',      'path' => 'commerce/cart-and-checkout'],
			['title' => 'Digital Delivery',       'path' => 'commerce/digital-delivery'],
			['title' => 'Subscriptions',          'path' => 'commerce/subscriptions'],
			['title' => 'Memberships',            'path' => 'commerce/memberships'],
			['title' => 'Orders',                 'path' => 'commerce/orders'],
			['title' => 'Events and Extensions',  'path' => 'commerce/events-and-extensions'],
		],
	],
	[
		'title' => 'Automations',
		'sub'   => [
			['title' => 'Overview',              'path' => 'automations/overview'],
			['title' => 'Triggers',              'path' => 'automations/triggers'],
			['title' => 'Writing Handlers',      'path' => 'automations/handlers'],
			['title' => 'Webhooks',              'path' => 'automations/webhooks'],
			['title' => 'Extension Automations', 'path' => 'automations/extensions'],
		],
	],
	[
		'title' => 'Admin',
		'sub'   => [
			['title' => 'Dashboard',   'path' => 'admin/dashboard'],
			['title' => 'White Label', 'path' => 'admin/whitelabel'],
			['title' => 'Admin Twig',  'path' => 'admin/twig'],
		],
	],
	[
		'title' => 'Notifications',
		'sub'   => [
			['title' => 'Mailer',   'path' => 'notifications/mailer'],
		],
	],
	[
		'title' => 'Auth',
		'sub'   => [
			['title' => 'Authentication', 'path' => 'auth/auth'],
			['title' => 'Access Groups',  'path' => 'auth/access-groups'],
			['title' => 'Password Reset', 'path' => 'auth/password-reset'],
			['title' => 'Email Changes',  'path' => 'auth/email-changes'],
			['title' => 'Auth Twig',      'path' => 'auth/twig'],
		],
	],
	[
		'title' => 'APIs',
		'sub'   => [
			['title' => 'REST API',              'path' => 'apis/rest-api'],
			['title' => 'PHP API',               'path' => 'apis/php-api'],
			['title' => 'API Keys',              'path' => 'apis/api-keys'],
			['title' => 'Event Webhooks',        'path' => 'apis/event-webhooks'],
			['title' => 'OAuth Server',          'path' => 'apis/oauth'],
			['title' => 'Index Filter',          'path' => 'apis/index-filter'],
			['title' => 'OpenAPI Docs',          'path' => 'apis/openapi'],
			['title' => 'WordPress Publishing',  'path' => 'apis/wordpress-publishing'],
		],
	],
	[
		'title' => 'MCP',
		'sub'   => [
			['title' => 'MCP Server',        'path' => 'mcp/server'],
			['title' => 'Connecting AI Clients', 'path' => 'mcp/connect'],
			['title' => 'Editing with AI Agents', 'path' => 'mcp/agent-editing'],
			['title' => 'Saved-Query Tools', 'path' => 'mcp/saved-query-tools'],
			['title' => 'Documentation Tools', 'path' => 'mcp/docs-tools'],
			['title' => 'Prompts',           'path' => 'mcp/prompts'],
			['title' => 'Extending MCP',     'path' => 'mcp/extensions'],
			['title' => 'Troubleshooting',   'path' => 'mcp/troubleshooting'],
		],
	],
	[
		'title'  => 'Extensions & CLI',
		'sub'    => [
			['title' => 'Extensions Overview', 'path' => 'extensions/overview'],
			['title' => 'Manifest',            'path' => 'extensions/manifest'],
			['title' => 'Stability & Safety',  'path' => 'extensions/safety'],
			['title' => 'Developer Guidelines', 'path' => 'extensions/guidelines'],
			['title' => 'Extension Points',    'path' => 'extensions/extension-points'],
			['title' => 'Events',              'path' => 'extensions/events'],
			['title' => 'Schemas',             'path' => 'extensions/schemas'],
			['title' => 'CLI',                 'path' => 'extensions/cli'],
			['title' => 'AI Integration',      'path' => 'extensions/ai-integration'],
		],
		'groups' => [
			[
				'title' => 'Bundled Extensions',
				'sort'  => 'alpha',
				'sub'   => [
					['title' => 'Bundled Overview', 'path' => 'extensions/bundled', 'pinned' => true],
					['title' => 'A/B Split',        'path' => 'extensions/ab-split'],
					['title' => 'Algolia Search',   'path' => 'extensions/algolia-search'],
					['title' => 'Client Help',      'path' => 'extensions/client-help'],
					['title' => 'Geo Redirect',     'path' => 'extensions/geo-redirect'],
					['title' => 'Maintenance',      'path' => 'extensions/maintenance'],
					['title' => 'PayPal Payments',  'path' => 'extensions/paypal'],
					['title' => 'Podcast',          'path' => 'extensions/podcast'],
					['title' => 'Protect',          'path' => 'extensions/protect'],
					['title' => 'Pushover',         'path' => 'extensions/pushover'],
					['title' => 'S3 Uploads',       'path' => 'extensions/s3-uploads'],
					['title' => 'Scheduled',        'path' => 'extensions/scheduled'],
					['title' => 'Stock Photos',     'path' => 'extensions/stock-photos'],
					['title' => 'Stripe Payments',  'path' => 'extensions/stripe'],
					['title' => 'WebMCP',           'path' => 'extensions/webmcp'],
				],
			],
		],
	],
	[
		'title' => 'Operations',
		'sort'  => 'alpha',
		'sub'   => [
			['title' => 'Deployment',        'path' => 'operations/deployment'],
			['title' => 'Apache',            'path' => 'operations/apache'],
			['title' => 'Nginx',             'path' => 'operations/nginx'],
			['title' => 'Security',          'path' => 'operations/security'],
			['title' => 'Sharing Sessions',  'path' => 'operations/sharing-sessions'],
			['title' => 'Demo Mode',         'path' => 'operations/demo-mode'],
			['title' => 'Impersonation',     'path' => 'operations/impersonation'],
			['title' => 'Server Sizing',     'path' => 'operations/server-sizing'],
			['title' => 'Filesystem',        'path' => 'operations/filesystem'],
			['title' => 'Shared Data',       'path' => 'operations/shared-data'],
			['title' => 'Sync',              'path' => 'operations/sync'],
			['title' => 'Activity Log',      'path' => 'operations/activity'],
			['title' => 'Backups',           'path' => 'operations/backups'],
			['title' => 'Git-First Templates', 'path' => 'operations/git-first-templates'],
			['title' => 'Cron URLs',         'path' => 'operations/cron-urls'],
			['title' => 'Updates',           'path' => 'operations/updates'],
			['title' => 'JumpStart',         'path' => 'operations/jumpstart'],
			['title' => 'Packages',          'path' => 'operations/packages'],
			['title' => 'Search Backends',   'path' => 'operations/search'],
			['title' => 'Supported Locales', 'path' => 'operations/supported-locales'],
			['title' => 'Licenses',          'path' => 'operations/licenses'],
			['title' => 'Migrating from v1', 'path' => 'operations/migration-total-cms-one'],
			['title' => 'Configuration',     'path' => 'operations/configuration'],
			['title' => 'Total CMS Studio',  'path' => 'operations/studio'],
		],
	],
];

// Apply `sort => 'alpha'`: pinned entries first in their written order, then
// the rest by title. Natural, case-insensitive, and locale-independent —
// strnatcasecmp folds case through LC_CTYPE, which sorts non-ASCII titles
// differently on macOS and Linux.
$sortPages = static function (array $node): array {
	if (($node['sort'] ?? null) !== 'alpha' || !is_array($node['sub'] ?? null)) {
		return $node;
	}
	$pinned = array_values(array_filter($node['sub'], static fn (array $e): bool => ($e['pinned'] ?? false) === true));
	$rest   = array_values(array_filter($node['sub'], static fn (array $e): bool => ($e['pinned'] ?? false) !== true));
	usort($rest, static fn (array $a, array $b): int => strnatcmp(mb_strtolower((string)($a['title'] ?? '')), mb_strtolower((string)($b['title'] ?? ''))));
	$node['sub'] = [...$pinned, ...$rest];

	return $node;
};

foreach ($menu as &$group) {
	$group = $sortPages($group);
	foreach ($group['groups'] ?? [] as &$subgroup) {
		$subgroup = $sortPages($subgroup);
	}
	unset($subgroup);
}
unset($group);

return $menu;
