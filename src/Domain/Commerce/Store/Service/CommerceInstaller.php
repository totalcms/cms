<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Commerce\Store\Data\InstallReport;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Support\PathResolver;

/**
 * Gives a site what Commerce stores its records in and the emails it sends.
 *
 * Safe to run any number of times: it creates what is missing and never
 * changes what a site made its own. An email whose HTML body is still one
 * an earlier version shipped was never edited, so it gets the body this
 * version ships. A collection of the right id on another schema is
 * the site's own, so it is reported and left alone; the operator points
 * `commerce.collections.{role}` at a free id instead. The one exception is
 * products: a store's own product schema, one that inherits
 * `commerce-product-base` at any depth, is a products collection too.
 */
final readonly class CommerceInstaller
{
	/**
	 * What the admin calls each kind of commerce record. The schema each is
	 * created on is CollectionRoles::SCHEMAS.
	 *
	 * @var array<string,array{name: string, singular: string}>
	 */
	private const array COLLECTIONS = [
		'products'      => ['name' => 'Products', 'singular' => 'Product'],
		'orders'        => ['name' => 'Orders', 'singular' => 'Order'],
		'transactions'  => ['name' => 'Transactions', 'singular' => 'Transaction'],
		'carts'         => ['name' => 'Carts', 'singular' => 'Cart'],
		'subscriptions' => ['name' => 'Subscriptions', 'singular' => 'Subscription'],
		'discounts'     => ['name' => 'Discount codes', 'singular' => 'Discount code'],
	];

	/** The emails Commerce ships, each a file in resources/commerce/mailers. */
	private const array MAILERS = ['commerce-receipt', 'commerce-payment-failed', 'commerce-account', 'commerce-refund'];

	private const string MAILER_COLLECTION = 'mailer';

	/**
	 * The sha1 of every HTML body an earlier version shipped for each email
	 * (line ends as \n, trimmed). A stored email with one of these was never
	 * edited. When a shipped body changes, add the sha1 of the one it
	 * replaces: tests/Feature/Commerce/CommerceInstallerTest.php fails until
	 * the body before the last change is listed.
	 */
	private const array SHIPPED_BODIES = [
		'commerce-receipt' => ['55b5f8ad0b6761262a0716c84f6cef291ec68e51', '8339674e6236cb994b3a92357353e356302c6020', '3427d400f66d0d00f1d517566ea88206d5f63d34', '6ee79b313ca45c2bc4d3e5c4818876f8d6d61587', '4e814cf5fe517cfade60aaf5adbebbe9dedef66d', '893dfd67031b449dc770cc577d753df351cf48ad', 'b5d61f9bcbd76af52ce478f31f4c7d41863e4530', 'e5f599ea568d36f77694890b5589a278c85e7db3'],
		'commerce-payment-failed' => ['a233e5c5e7419005b92549933a5277a35d3a7d6e', '34e1060f3ec0171338a46b61a64ad72d34a57d34', '039d53fb41b4e08736d51b50c8bdce3d84cfc6a2', 'c4625c31590ef8bd2fc4580c8b0e6b04d536917e', '7fb534b66a05862654ce126867a4e1e0700e50cc'],
		'commerce-account' => ['916a8b6d0e97f2c026b399231157fef64a0caf1b', '8d80cd23b429772f48a710dc86aaa19ce997d40e', '8a45790f688db6dcbecc3ef81237f4396f171162'],
		'commerce-refund' => ['b48d6e0012636e0fffb9a5ef389d652ea418fa44', '4ea2f72c95bb72d9dd55b0e831c54941b3360af1'],
	];

	/**
	 * The sha1 of every subject, preheader and text body an earlier version
	 * shipped for each email, as {@see bodyHash()} takes it. Those were
	 * English sentences; what ships now takes its words from Total CMS's own
	 * text, in the language of the order. A field still as an earlier
	 * version wrote it follows the HTML body when that is brought up to
	 * date. When one of them changes in a shipped file, add the sha1 of the
	 * value it replaces: tests/Feature/Commerce/CommerceInstallerTest.php
	 * fails until it is listed.
	 */
	private const array SHIPPED_WORDS = [
		'commerce-receipt' => [
			'subject' => ['4b362d1ec6381195eb21d8aca3b3d56f98600c4a', '8eb06e42b37d94e043c167fa3058036bc57d30f2'],
			'preheader' => ['c38aa12dd6135e8fb7b73d6c590fbaf44b8f4c56'],
			'bodyText' => ['655be5e6b8d2dc1c96f4734cfcb8ae56cfbaf3ff', 'ff662a38a69c01c0b84b8aca147149c8fefaae12', '22b0e47d68d4956f383541af99eb6ce4c2173cd3', '4a7282664847b0c24b166a498ebb6273c62abbc8', '54649577f0e856008271cc70f7a0858dd562375e', '830be22cd780b95b4b6696708e25d653f6034181'],
		],
		'commerce-payment-failed' => [
			'subject' => ['e4df79f12c80a12fd7238a659b9c2b261b2785e3', '1bf5c51592fccb04431fa2549bf6105a1745d582'],
			'preheader' => ['00c597c5ac7a51ff1814739f35f8b6938fd71700'],
			'bodyText' => ['dfbfc50dbe7dda04ee078647782bb30c370baff7', '290bd1024a815cde7f11d8f24d48f1bba57576f4'],
		],
		'commerce-account' => [
			'subject' => ['d0c3f7bacd5aa14e46b65e16deca5e3720e562ad'],
			'preheader' => ['42499ce6e6536f3ac0b12156d66384fe143203f7'],
			'bodyText' => ['f7cc0ad7060de369658c54689a8a2b1bc91ac6ec'],
		],
		'commerce-refund' => [
			'subject' => ['2bded7e997e8346aa573f9581da148b62194743e'],
			'preheader' => ['8566d776b59152b8e487c77a41fadf426410d7f2'],
			'bodyText' => ['b253c7d862ddcbc2002d04061a8259414e71f967'],
		],
	];

	/**
	 * The group that may fetch a product's files through the site's ordinary
	 * download and stream addresses. Super admins always may.
	 */
	private const string FILE_ACCESS_GROUP = 'admin';

	/** The collections the engine writes: created in the sqlite format. */
	private const array RECORD_ROLES = ['orders', 'transactions', 'carts', 'subscriptions'];

	public function __construct(
		private CommerceSettings $settings,
		private CollectionFetcher $collections,
		private CollectionSaver $collectionSaver,
		private ObjectSaver $objects,
		private MailerFetcher $mailers,
		private ActorContext $actors,
		private CollectionRoles $roles,
		private ObjectFetcher $objectFetcher,
		private ObjectUpdater $objectUpdater,
	) {
	}

	/**
	 * This installer, reading the store's settings from `$settings`. For the
	 * request that has just saved them: every service it was given was built
	 * on the settings as they were when the request began.
	 */
	public function withSettings(CommerceSettings $settings): self
	{
		return new self($settings, $this->collections, $this->collectionSaver, $this->objects, $this->mailers, $this->actors, $this->roles, $this->objectFetcher, $this->objectUpdater);
	}

	/**
	 * What {@see install()} would make: the collections, by id, and the
	 * emails, as `mailer/{id}`, that are not there. Empty on a store that
	 * is installed.
	 *
	 * @return list<string>
	 */
	public function missing(): array
	{
		$missing = [];
		foreach (array_keys(self::COLLECTIONS) as $role) {
			$id = $this->settings->collection($role);
			if (!$this->collections->fetchCollection($id) instanceof CollectionData) {
				$missing[] = $id;
			}
		}
		foreach (self::MAILERS as $mailer) {
			if (!$this->mailers->exists($mailer)) {
				$missing[] = self::MAILER_COLLECTION . '/' . $mailer;
			}
		}

		return $missing;
	}

	public function install(): InstallReport
	{
		// Whoever runs it, the install is the site's own work.
		return $this->actors->runAs(Actor::system(), function (): InstallReport {
			$done = ['created' => [], 'existing' => [], 'errors' => [], 'notes' => []];

			foreach (array_keys(self::COLLECTIONS) as $role) {
				$this->record($done, $this->settings->collection($role), fn (string $id): string => $this->installCollection($role, $id));
				$this->noteFileFormat($done, $role, $this->settings->collection($role));
			}
			foreach (self::MAILERS as $mailer) {
				$this->record($done, self::MAILER_COLLECTION . '/' . $mailer, fn (): string => $this->installMailer($mailer));
				$this->refreshMailer($done, $mailer);
			}
			$this->noteEmailSettings($done);

			return new InstallReport($done['created'], $done['existing'], $done['errors'], $done['notes']);
		});
	}

	/**
	 * Run one step and file its outcome. A step that fails is reported and
	 * the rest still run: one collection in the way does not strand the others.
	 *
	 * @param array{created: list<string>, existing: list<string>, errors: list<string>, notes: list<string>} $done
	 * @param \Closure(string): string                                                   $step returns 'created' or 'existing'
	 */
	private function record(array &$done, string $name, \Closure $step): void
	{
		try {
			$done[$step($name) === 'created' ? 'created' : 'existing'][] = $name;
		} catch (\Throwable $e) {
			$done['errors'][] = $e->getMessage();
		}
	}

	/**
	 * A record collection that was there before this install is left in the
	 * format it has: converting moves every record, and that is the
	 * operator's to start. The report says how.
	 *
	 * @param array{created: list<string>, existing: list<string>, errors: list<string>, notes: list<string>} $done
	 */
	private function noteFileFormat(array &$done, string $role, string $id): void
	{
		if (!in_array($role, self::RECORD_ROLES, true)) {
			return;
		}

		$collection = $this->collections->fetchCollection($id);
		if ($collection instanceof CollectionData && $this->roles->serves($role, $collection->schema) && !$collection->isSqlite()) {
			$done['notes'][] = sprintf('Collection "%s" keeps its records as %s files. To move them into SQLite: tcms collection:convert %s --to=sqlite', $id, $collection->format, $id);
		}
	}

	/**
	 * Says so when the store sends a template other than the one installed
	 * here. That can be the operator's own choice, so the setting is left as
	 * it is. It can also be a choice nobody made: Settings → Commerce, saved
	 * before the templates existed, used to store the first mailer template
	 * on the site for both emails, and a buyer would get that as a receipt.
	 *
	 * @param array{created: list<string>, existing: list<string>, errors: list<string>, notes: list<string>} $done
	 */
	private function noteEmailSettings(array &$done): void
	{
		$inUse = [
			'Receipt Email'        => [$this->settings->receiptMailer(), 'commerce-receipt'],
			'Failed Payment Email' => [$this->settings->paymentFailedMailer(), 'commerce-payment-failed'],
			'New Account Email'    => [$this->settings->accountMailer(), 'commerce-account'],
			'Refund Email'         => [$this->settings->refundMailer(), 'commerce-refund'],
		];

		foreach ($inUse as $setting => [$chosen, $installed]) {
			if ($chosen !== $installed) {
				$done['notes'][] = sprintf('%s is set to the mailer template "%s", not to "%s". If nobody chose that, change it in Settings → Commerce.', $setting, $chosen, $installed);
			}
		}
	}

	/** @throws \RuntimeException when a collection of that id is on another schema */
	private function installCollection(string $role, string $id): string
	{
		$wanted   = self::COLLECTIONS[$role];
		$existing = $this->collections->fetchCollection($id);

		if ($existing instanceof CollectionData) {
			if (!$this->roles->serves($role, $existing->schema)) {
				throw new \RuntimeException("Collection \"{$id}\" exists with schema \"{$existing->schema}\"; set commerce.collections.{$role} to another id.");
			}

			// An existing collection is left as it is, its File Access Groups too.
			return 'existing';
		}

		$this->collectionSaver->saveCollection([
			'id'               => $id,
			'schema'           => CollectionRoles::SCHEMAS[$role],
			// What the store writes and nobody edits by hand is kept as rows:
			// a payment saves its order several times and looks records up
			// by reference, and a busy store has no use for a file per order.
			// What the merchant edits (products, discount codes) stays as files.
			'format'           => in_array($role, self::RECORD_ROLES, true) ? CollectionData::FORMAT_SQLITE : CollectionData::FORMAT_JSON,
			'name'             => $wanted['name'],
			'labelPlural'      => $wanted['name'],
			'labelSingular'    => $wanted['singular'],
			'category'         => 'Commerce',
			// Nothing here is public until the operator says so. For orders,
			// transactions, carts, subscriptions and discount codes it never is.
			'publicOperations' => [],
			// File Access Groups. A product's files, the download a buyer pays
			// for among them, are closed to the public from the first upload.
			// The owner may change the groups; a buyer's own link asks for none.
			'groups'           => $role === 'products' ? [self::FILE_ACCESS_GROUP] : [],
		]);

		return 'created';
	}

	/**
	 * Give an email nobody edited the HTML body this version ships. An email
	 * whose HTML body was edited is the site's own and stays as it is, all
	 * of it.
	 *
	 * The subject, the preheader and the text body follow the HTML body,
	 * each on its own: one still as an earlier version shipped it is given
	 * this version's, and one the owner rewrote is kept. The sender and the
	 * addresses are never touched.
	 *
	 * The shipped body is a fragment, written to go in the site's email
	 * layout. An email saved before a template had a Layout has none stored,
	 * which means None, so it is given the shipped one with the body. A
	 * layout the owner chose is kept. The preheader is filled the same way,
	 * where none is stored.
	 *
	 * @param array{created: list<string>, existing: list<string>, errors: list<string>, notes: list<string>} $done
	 */
	private function refreshMailer(array &$done, string $id): void
	{
		try {
			if (!$this->mailers->exists($id)) {
				return;
			}

			$stored   = $this->objectFetcher->fetchObject(self::MAILER_COLLECTION, $id)->toArray();
			$template = $this->shippedMailer($id);
			$body     = is_string($stored['bodyHtml'] ?? null) ? $stored['bodyHtml'] : '';
			if (!is_string($template['bodyHtml'] ?? null)) {
				return;
			}
			$shipped = [...(self::SHIPPED_BODIES[$id] ?? []), self::bodyHash($template['bodyHtml'])];
			if (!in_array(self::bodyHash($body), $shipped, true)) {
				return;
			}

			$update             = $stored;
			$update['bodyHtml'] = $template['bodyHtml'];
			// A field added after the email was installed: filled only where the stored one is empty.
			foreach (['layout', 'preheader'] as $field) {
				if (($stored[$field] ?? '') === '' && is_string($template[$field] ?? null)) {
					$update[$field] = $template[$field];
				}
			}
			foreach (self::SHIPPED_WORDS[$id] ?? [] as $field => $earlier) {
				if (is_string($stored[$field] ?? null) && is_string($template[$field] ?? null) && in_array(self::bodyHash($stored[$field]), $earlier, true)) {
					$update[$field] = $template[$field];
				}
			}
			if ($update === $stored) {
				return;
			}

			$this->objectUpdater->updateObject(self::MAILER_COLLECTION, $id, $update);
			$done['notes'][] = sprintf('The email "%s" was as an earlier version shipped it, so it now is as this version ships it. An email you have edited is never changed.', $id);
		} catch (\Throwable $e) {
			$done['errors'][] = sprintf('The email "%s" could not be brought up to date: %s', $id, $e->getMessage());
		}
	}

	/** The fingerprint SHIPPED_BODIES lists: line ends and outer blank space do not count as an edit. */
	public static function bodyHash(string $body): string
	{
		return sha1(trim(str_replace("\r\n", "\n", $body)));
	}

	/**
	 * The email as this version ships it.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws \RuntimeException when the shipped template cannot be read
	 */
	private function shippedMailer(string $id): array
	{
		$file     = PathResolver::packageRoot() . "/resources/commerce/mailers/{$id}.json";
		$template = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
		if (!is_array($template)) {
			throw new \RuntimeException("The {$id} email template is missing from this install.");
		}

		return $template;
	}

	/** @throws \RuntimeException when the shipped template cannot be read or the mailer collection cannot be made */
	private function installMailer(string $id): string
	{
		if (!$this->collections->fetchOrCreateReserved(self::MAILER_COLLECTION) instanceof CollectionData) {
			throw new \RuntimeException("The mailer collection could not be created, so the {$id} email was not installed.");
		}

		// An email that is there may have been rewritten by the operator.
		if ($this->mailers->exists($id)) {
			return 'existing';
		}

		$this->objects->saveObject(self::MAILER_COLLECTION, ['id' => $id] + $this->shippedMailer($id));

		return 'created';
	}
}
