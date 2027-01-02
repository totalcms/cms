<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Twig\Adapter;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Activity\Data\ActivityFilter;
use TotalCMS\Domain\Activity\Repository\ActivityRepository;
use TotalCMS\Domain\Activity\Service\MailActivity;
use TotalCMS\Domain\Automation\Service\AutomationRunnerHealth;
use TotalCMS\Domain\Automation\Service\AutomationRunReader;
use TotalCMS\Domain\Extension\Data\ExtensionState;
use TotalCMS\Domain\Extension\Repository\ExtensionStateRepository;
use TotalCMS\Domain\Extension\Service\UnlicensedExtensions;
use TotalCMS\Domain\JobQueue\Data\JobQueueHealthData;
use TotalCMS\Domain\JobQueue\Service\JobQueueHealth;
use TotalCMS\Domain\License\Data\LicenseStatusData;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\Security\Data\SecurityContext;
use TotalCMS\Domain\Security\Data\SecurityFinding;
use TotalCMS\Domain\Security\Data\SecurityReport;
use TotalCMS\Domain\Security\Data\Severity;
use TotalCMS\Domain\Security\Service\SecurityAuditor;
use TotalCMS\Domain\Security\Service\SecurityReportStore;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatAlert;
use TotalCMS\Domain\Twig\Service\DashboardRenderer;
use TotalCMS\Domain\Update\Data\UpdateInfo;
use TotalCMS\Domain\Update\Service\UpdateChecker;
use TotalCMS\Support\Config;

/**
 * Unit tests for AdminTwigAdapter::dashboardAlerts().
 *
 * The adapter is a large readonly class; we build it without the constructor
 * and inject only the collaborators the methods under test actually use —
 * the same pattern used by AdminTwigAdapterSettingsSectionsTest.
 *
 * AutomationRunReader and ExtensionStateRepository are declared `final`, so we
 * use hand-rolled stubs rather than createMock().
 */
#[AllowMockObjectsWithoutExpectations]
final class AdminTwigAdapterDashboardAlertsTest extends TestCase
{
	// -------------------------------------------------------------------------
	// Value-object helpers
	// -------------------------------------------------------------------------

	private function noUpdateInfo(): UpdateInfo
	{
		return new UpdateInfo(
			available: false,
			version: '3.5.0',
			releaseDate: '',
			severity: '',
			changelog: '',
			buildHash: '',
			downloadUrl: '',
		);
	}

	private function healthyQueueData(): JobQueueHealthData
	{
		return new JobQueueHealthData(stalled: false, pendingCount: 0, oldestAgeMinutes: 0, thresholdMinutes: 30);
	}

	// -------------------------------------------------------------------------
	// Stub factories for final classes
	// -------------------------------------------------------------------------

	/**
	 * Build a real AutomationRunReader backed by a hand-rolled storage stub.
	 *
	 * AutomationRunReader is final readonly — it cannot be mocked. We satisfy it
	 * by constructing a StorageAdapterInterface stub that returns our canned run
	 * records from the paths the reader's latestPerAutomation() method traverses.
	 *
	 * @param array<string,array<string,mixed>> $latest  keyed by automation id
	 */
	private function stubRunReader(array $latest): AutomationRunReader
	{
		$filesystem = new class($latest) implements StorageAdapterInterface {
			/** @param array<string,array<string,mixed>> $latest */
			public function __construct(private readonly array $latest)
			{
			}

			public function directoryExists(string $location): bool
			{
				if ($location === '.system/automations') {
					return $this->latest !== [];
				}

				// .system/automations/{id}/runs
				$parts = explode('/', $location);

				return count($parts) === 4
					&& $parts[0] === '.system'
					&& $parts[1] === 'automations'
					&& $parts[3] === 'runs'
					&& isset($this->latest[$parts[2]]);
			}

			public function listDirectories(string $directory): array
			{
				if ($directory !== '.system/automations') {
					return [];
				}

				return array_map(
					static fn (string $id): string => '.system/automations/' . $id,
					array_keys($this->latest),
				);
			}

			public function listFileTimes(string $directory): array
			{
				return array_fill_keys($this->listFiles($directory), 0);
			}

			public function listFiles(string $directory): array
			{
				$parts = explode('/', $directory);
				// .system/automations/{id}/runs
				if (count($parts) === 4 && isset($this->latest[$parts[2]])) {
					return [$directory . '/run-001.json'];
				}

				return [];
			}

			public function read(string $location): string
			{
				$parts = explode('/', $location);
				// .system/automations/{id}/runs/run-001.json
				if (count($parts) === 5 && isset($this->latest[$parts[2]])) {
					return (string)json_encode($this->latest[$parts[2]]);
				}

				return '{}';
			}

			public function fileExists(string $location): bool
			{
				return false;
			}

			public function write(string $location, string $contents): bool
			{
				return true;
			}

			public function writeStream(string $location, $stream): bool
			{
				return true;
			}

			public function import(string $import, string $dest): bool
			{
				return true;
			}

			public function move(string $old, string $new): bool
			{
				return true;
			}

			public function copyDirectory(string $old, string $new): bool
			{
				return true;
			}

			public function delete(string $location): bool
			{
				return true;
			}

			public function deleteDirectory(string $location): bool
			{
				return true;
			}

			public function mimeType(string $location): string
			{
				return '';
			}

			public function fileSize(string $location): int
			{
				return 0;
			}

			public function readStream(string $location)
			{
				return fopen('php://memory', 'r');
			}

			public function flysystem(): FilesystemOperator
			{
				throw new \LogicException('not needed in tests');
			}
		};

		return new AutomationRunReader($filesystem);
	}

	/**
	 * Build a real ExtensionStateRepository with a pre-loaded cache.
	 *
	 * ExtensionStateRepository is final — we build it without the constructor
	 * and inject the internal cache directly via reflection.
	 *
	 * @param array<string,array<string,mixed>> $rawStates  keyed by extension id
	 */
	private function stubStateRepo(array $rawStates): ExtensionStateRepository
	{
		$repo = (new \ReflectionClass(ExtensionStateRepository::class))->newInstanceWithoutConstructor();

		$states = [];
		foreach ($rawStates as $id => $data) {
			$states[$id] = ExtensionState::fromArray($data);
		}

		(new \ReflectionClass($repo))->getProperty('cache')->setValue($repo, $states);

		return $repo;
	}

	// -------------------------------------------------------------------------
	// Adapter factory
	// -------------------------------------------------------------------------

	/**
	 * @param array<string,mixed> $overrides
	 */
	private function makeAlertsAdapter(array $overrides = []): DashboardRenderer
	{
		$updateChecker  = $overrides['updateChecker'] ?? $this->mockUpdateChecker($this->noUpdateInfo());
		$licenseStatus  = $overrides['licenseStatus'] ?? $this->mockLicenseStatus(new LicenseStatusData(showIcon: false));
		$jobQueueHealth = $overrides['jobQueueHealth'] ?? $this->mockJobQueueHealth($this->healthyQueueData());
		$runReader      = $overrides['runReader'] ?? $this->stubRunReader([]);
		$stateRepo      = $overrides['stateRepo'] ?? $this->stubStateRepo([]);
		$activity       = $overrides['activity'] ?? $this->mockFailedEmails(0);

		// SMTP set up unless a test says otherwise.
		$config           = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->smtp     = $overrides['smtp'] ?? ['username' => 'site@example.com'];
		$config->security = ['ignore' => $overrides['securityIgnore'] ?? []];

		$adapter = (new \ReflectionClass(DashboardRenderer::class))->newInstanceWithoutConstructor();
		$ref     = new \ReflectionClass($adapter);

		$ref->getProperty('updateChecker')->setValue($adapter, $updateChecker);
		$ref->getProperty('licenseStatus')->setValue($adapter, $licenseStatus);
		$ref->getProperty('jobQueueHealth')->setValue($adapter, $jobQueueHealth);
		$ref->getProperty('automationRunReader')->setValue($adapter, $runReader);
		// The automations cron job comes by unless a test says otherwise.
		$runner = $this->createStub(AutomationRunnerHealth::class);
		$runner->method('alert')->willReturn($overrides['runnerAlert'] ?? null);
		$ref->getProperty('automationRunnerHealth')->setValue($adapter, $runner);
		$ref->getProperty('extensionStateRepository')->setValue($adapter, $stateRepo);
		$ref->getProperty('activity')->setValue($adapter, $activity);
		$ref->getProperty('config')->setValue($adapter, $config);

		$store = $overrides['securityStore'] ?? $this->mockSecurityStore(new SecurityReport([], '2026-10-31T10:00:00+00:00'));
		$ref->getProperty('securityReports')->setValue($adapter, $store);
		$ref->getProperty('securityAuditor')->setValue($adapter, $overrides['securityAuditor'] ?? new SecurityAuditor($config, []));
		// A bare one has nothing to scan with, so it raises no alert.
		$ref->getProperty('twigCompatAlert')->setValue($adapter, (new \ReflectionClass(TwigCompatAlert::class))->newInstanceWithoutConstructor());

		// Paid extensions the site has not bought: none, seen by a super admin.
		$auth = $this->createStub(AuthTwigAdapter::class);
		$auth->method('isAdmin')->willReturn($overrides['admin'] ?? true);
		$ref->getProperty('auth')->setValue($adapter, $auth);
		$unlicensed = $this->createStub(UnlicensedExtensions::class);
		$unlicensed->method('showing')->willReturn($overrides['unlicensed'] ?? []);
		$ref->getProperty('unlicensedExtensions')->setValue($adapter, $unlicensed);

		return $adapter;
	}

	private function mockSecurityStore(?SecurityReport $report): SecurityReportStore
	{
		$mock = $this->createMock(SecurityReportStore::class);
		$mock->method('latest')->willReturn($report);

		return $mock;
	}

	private function criticalReport(bool $ignored = false): SecurityReport
	{
		$finding = SecurityFinding::found('data-folder-public', Severity::Critical, 'Data folder is public', 'd', 'f', 'operations/security#data-folder-public');

		return new SecurityReport([$ignored ? $finding->withIgnored() : $finding], '2026-10-31T10:00:00+00:00');
	}

	private function mockFailedEmails(int $count): ActivityRepository
	{
		$mock = $this->createMock(ActivityRepository::class);
		$mock->method('count')->willReturn($count);

		return $mock;
	}

	private function mockUpdateChecker(UpdateInfo $info): UpdateChecker
	{
		$mock = $this->createMock(UpdateChecker::class);
		$mock->expects($this->atLeastOnce())->method('checkForUpdate')->with(false)->willReturn($info);

		return $mock;
	}

	private function mockLicenseStatus(LicenseStatusData $data): LicenseStatus
	{
		$mock = $this->createMock(LicenseStatus::class);
		$mock->method('getSidebarStatus')->willReturn($data);

		return $mock;
	}

	private function mockJobQueueHealth(JobQueueHealthData $data): JobQueueHealth
	{
		$mock = $this->createMock(JobQueueHealth::class);
		$mock->method('status')->willReturn($data);

		return $mock;
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — all-clear
	// -------------------------------------------------------------------------

	public function testAllClearReturnsEmptyArray(): void
	{
		$this->assertSame([], $this->makeAlertsAdapter()->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — security
	// -------------------------------------------------------------------------

	public function testStoredCriticalReportRaisesSecurityAlert(): void
	{
		$alerts = $this->makeAlertsAdapter(['securityStore' => $this->mockSecurityStore($this->criticalReport())])->dashboardAlerts();

		$this->assertCount(1, $alerts);
		$this->assertSame('error', $alerts[0]['level']);
		$this->assertTrue($alerts[0]['critical']);
		$this->assertSame('utils/server-checker', $alerts[0]['link']);
		$this->assertStringContainsString('1 critical security problem', $alerts[0]['message']);
	}

	public function testIgnoredCriticalRaisesNoSecurityAlert(): void
	{
		$alerts = $this->makeAlertsAdapter([
			'securityStore'  => $this->mockSecurityStore($this->criticalReport(true)),
			'securityIgnore' => ['data-folder-public'],
		])->dashboardAlerts();

		$this->assertSame([], $alerts);
	}

	public function testIdIgnoredAfterTheReportWasSavedRaisesNoSecurityAlert(): void
	{
		$alerts = $this->makeAlertsAdapter([
			'securityStore'  => $this->mockSecurityStore($this->criticalReport()),
			'securityIgnore' => ['data-folder-public'],
		])->dashboardAlerts();

		$this->assertSame([], $alerts);
	}

	public function testIdUnignoredAfterTheReportWasSavedRaisesTheAlert(): void
	{
		$alerts = $this->makeAlertsAdapter(['securityStore' => $this->mockSecurityStore($this->criticalReport(true))])->dashboardAlerts();

		$this->assertCount(1, $alerts);
	}

	public function testNoStoredReportRunsOfflineChecksOnlyAndDoesNotSave(): void
	{
		$auditor = $this->createMock(SecurityAuditor::class);
		$auditor->expects($this->once())
			->method('audit')
			->with($this->isInstanceOf(SecurityContext::class), true)
			->willReturn($this->criticalReport());
		$store = $this->mockSecurityStore(null);
		$store->expects($this->never())->method('save');

		$alerts = $this->makeAlertsAdapter(['securityStore' => $store, 'securityAuditor' => $auditor])->dashboardAlerts();

		$this->assertCount(1, $alerts);
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — email
	// -------------------------------------------------------------------------

	public function testNoUsernameWarnsThatEmailIsNotSetUp(): void
	{
		$alerts = $this->makeAlertsAdapter(['smtp' => ['host' => '127.0.0.1', 'username' => ' ', 'from' => 'site@example.com']])->dashboardAlerts();

		$this->assertCount(1, $alerts);
		$this->assertSame('settings/smtp', $alerts[0]['link']);
		$this->assertStringContainsString('password reset', $alerts[0]['message']);
		$this->assertTrue($alerts[0]['critical'], 'a forgotten password cannot be reset, so it is a banner');
	}

	public function testFailedEmailsSinceYesterdayLinkToThoseActivityRows(): void
	{
		$activity = $this->createStub(ActivityRepository::class);
		$activity->method('count')->willReturnCallback(function (ActivityFilter $filter): int {
			$this->assertSame(MailActivity::SENT, $filter->event);
			$this->assertSame('warning', $filter->level);
			$this->assertSame(date('Y-m-d', strtotime('-1 day')), $filter->from);

			return 3;
		});

		$alerts = $this->makeAlertsAdapter(['activity' => $activity])->dashboardAlerts();

		$this->assertCount(1, $alerts);
		$this->assertSame('3 emails could not be sent since yesterday.', $alerts[0]['message']);
		$this->assertStringStartsWith('utils/activity?event=mailer.sent&level=warning&from=', $alerts[0]['link']);
		$this->assertFalse($alerts[0]['critical']);
	}

	public function testOnlyAnInvalidLicenseIsCriticalNotATrialCountdown(): void
	{
		$invalid = $this->makeAlertsAdapter(['licenseStatus' => $this->mockLicenseStatus(new LicenseStatusData(showIcon: true, severity: 'error', tooltip: 'License invalid'))])->dashboardAlerts();
		$trial   = $this->makeAlertsAdapter(['licenseStatus' => $this->mockLicenseStatus(new LicenseStatusData(showIcon: true, severity: 'warning', tooltip: 'Trial ends soon', daysRemaining: 5))])->dashboardAlerts();

		$this->assertTrue($invalid[0]['critical']);
		$this->assertFalse($trial[0]['critical']);
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — update available
	// -------------------------------------------------------------------------

	public function testUpdateAvailableEmitsWarningAlert(): void
	{
		$update = new UpdateInfo(
			available: true,
			version: '3.6.0',
			releaseDate: '2026-07-01',
			severity: 'minor',
			changelog: '',
			buildHash: '',
			downloadUrl: '',
		);

		$alerts = $this->makeAlertsAdapter(['updateChecker' => $this->mockUpdateChecker($update)])->dashboardAlerts();
		$this->assertNotEmpty($alerts);
		$this->assertContains('warning', array_column($alerts, 'level'));

		$found = array_filter(array_column($alerts, 'message'), static fn (string $m): bool => str_contains($m, '3.6.0'));
		$this->assertNotEmpty($found, 'Alert message must contain the new version number.');
	}

	public function testNoUpdateAvailableEmitsNoAlert(): void
	{
		$this->assertSame([], $this->makeAlertsAdapter()->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — license status
	// -------------------------------------------------------------------------

	public function testLicenseInvalidEmitsErrorAlert(): void
	{
		$status  = new LicenseStatusData(showIcon: true, severity: 'error', tooltip: 'License validation failed');
		$adapter = $this->makeAlertsAdapter(['licenseStatus' => $this->mockLicenseStatus($status)]);

		$this->assertContains('error', array_column($adapter->dashboardAlerts(), 'level'));
	}

	public function testTrialExpiringEmitsAlert(): void
	{
		$status  = new LicenseStatusData(showIcon: true, severity: 'warning', daysRemaining: 5, tooltip: 'Trial expires in 5 days');
		$adapter = $this->makeAlertsAdapter(['licenseStatus' => $this->mockLicenseStatus($status)]);
		$alerts  = $adapter->dashboardAlerts();

		$this->assertNotEmpty($alerts);
		$levels = array_column($alerts, 'level');
		$this->assertTrue(
			in_array('warning', $levels, true) || in_array('error', $levels, true),
			'Expected a warning or error alert for trial expiry.',
		);
	}

	public function testLicenseShowIconFalseEmitsNoAlert(): void
	{
		$status  = new LicenseStatusData(showIcon: false);
		$adapter = $this->makeAlertsAdapter(['licenseStatus' => $this->mockLicenseStatus($status)]);

		$this->assertSame([], $adapter->dashboardAlerts(), 'No alerts when showIcon is false.');
	}

	public function testUnregisteredTrialEmitsInfoAlert(): void
	{
		$mock = $this->createStub(LicenseStatus::class);
		$mock->method('getSidebarStatus')->willReturn(new LicenseStatusData(showIcon: false));
		$mock->method('isUnregisteredTrial')->willReturn(true);

		$adapter = $this->makeAlertsAdapter(['licenseStatus' => $mock]);
		$alerts  = $adapter->dashboardAlerts();

		$this->assertNotEmpty($alerts);
		$this->assertContains('info', array_column($alerts, 'level'));
		$this->assertContains('Register your trial to get email reminders before it expires.', array_column($alerts, 'message'));
	}

	public function testRegisteredTrialEmitsNoUnregisteredTrialAlert(): void
	{
		$mock = $this->createStub(LicenseStatus::class);
		$mock->method('getSidebarStatus')->willReturn(new LicenseStatusData(showIcon: false));
		$mock->method('isUnregisteredTrial')->willReturn(false);

		$adapter = $this->makeAlertsAdapter(['licenseStatus' => $mock]);

		$this->assertSame([], $adapter->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — failed automations
	// -------------------------------------------------------------------------

	public function testFailedAutomationsEmitsWarningAlert(): void
	{
		$latest = [
			'send-digest'  => ['status' => 'failed',  'runAt' => time()],
			'clean-images' => ['status' => 'success', 'runAt' => time()],
		];

		$adapter = $this->makeAlertsAdapter(['runReader' => $this->stubRunReader($latest)]);
		$alerts  = $adapter->dashboardAlerts();

		$this->assertNotEmpty($alerts);
		$this->assertContains('warning', array_column($alerts, 'level'));
		$this->assertStringContainsString('1', implode(' ', array_column($alerts, 'message')));
	}

	public function testNoFailedAutomationsEmitsNoAlert(): void
	{
		$latest  = ['send-digest' => ['status' => 'success', 'runAt' => time()]];
		$adapter = $this->makeAlertsAdapter(['runReader' => $this->stubRunReader($latest)]);

		$this->assertSame([], $adapter->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — automations nobody runs
	// -------------------------------------------------------------------------

	public function testAutomationsWaitingOnACronJobThatDoesNotRunAreListed(): void
	{
		$alert  = ['level' => 'warning', 'message' => '1 automation is waiting to run, but the automations cron job has never run.', 'link' => 'docs/automations/overview', 'linkText' => 'Set up the cron job', 'critical' => false];
		$alerts = $this->makeAlertsAdapter(['runnerAlert' => $alert])->dashboardAlerts();

		$this->assertSame([$alert], $alerts);
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — job queue stalled
	// -------------------------------------------------------------------------

	public function testJobQueueStalledEmitsWarningAlert(): void
	{
		$data    = new JobQueueHealthData(stalled: true, pendingCount: 3, oldestAgeMinutes: 45, thresholdMinutes: 30);
		$adapter = $this->makeAlertsAdapter(['jobQueueHealth' => $this->mockJobQueueHealth($data)]);
		$alerts  = $adapter->dashboardAlerts();

		$this->assertNotEmpty($alerts);
		$this->assertContains('warning', array_column($alerts, 'level'));
	}

	public function testJobQueueNotStalledEmitsNoAlert(): void
	{
		$this->assertSame([], $this->makeAlertsAdapter()->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — extension boot failures
	// -------------------------------------------------------------------------

	public function testEnabledExtensionWithErrorEmitsWarningAlert(): void
	{
		$states = [
			'vendor/good' => ['enabled' => true,  'error' => null],
			'vendor/bad'  => ['enabled' => true,  'error' => 'boot() failed: Something went wrong'],
		];

		$adapter = $this->makeAlertsAdapter(['stateRepo' => $this->stubStateRepo($states)]);
		$alerts  = $adapter->dashboardAlerts();

		$this->assertNotEmpty($alerts);
		$this->assertContains('warning', array_column($alerts, 'level'));
	}

	public function testDisabledExtensionWithErrorEmitsNoAlert(): void
	{
		$states  = ['vendor/disabled-bad' => ['enabled' => false, 'error' => 'register() failed: crash']];
		$adapter = $this->makeAlertsAdapter(['stateRepo' => $this->stubStateRepo($states)]);

		$this->assertSame([], $adapter->dashboardAlerts(), 'Disabled extensions with errors must not produce alerts.');
	}

	public function testEnabledExtensionsWithNoErrorsEmitNoAlert(): void
	{
		$states = [
			'vendor/ext-a' => ['enabled' => true, 'error' => null],
			'vendor/ext-b' => ['enabled' => true, 'error' => null],
		];

		$adapter = $this->makeAlertsAdapter(['stateRepo' => $this->stubStateRepo($states)]);

		$this->assertSame([], $adapter->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — paid extensions the site has not bought
	// -------------------------------------------------------------------------

	/** @return array{id:string, name:string, product:string, enabled:bool, dismissed:bool, buyUrl:string} */
	private function unlicensedExtension(string $id): array
	{
		return ['id' => $id, 'name' => $id, 'product' => $id, 'enabled' => true, 'dismissed' => false, 'buyUrl' => 'https://totalcms.co/p/' . $id];
	}

	public function testUnlicensedExtensionsRaiseOneReminder(): void
	{
		$alerts = $this->makeAlertsAdapter(['unlicensed' => [$this->unlicensedExtension('acme/one')]])->dashboardAlerts();

		$this->assertSame([[
			'level'    => 'warning',
			'message'  => '1 extension is not licensed for this site.',
			'link'     => 'extensions',
			'linkText' => 'Review',
			// A reminder: the extension keeps working, so nothing is broken.
			'critical' => false,
		]], $alerts);

		$alerts = $this->makeAlertsAdapter(['unlicensed' => [$this->unlicensedExtension('acme/one'), $this->unlicensedExtension('acme/two')]])->dashboardAlerts();
		$this->assertSame('2 extensions are not licensed for this site.', $alerts[0]['message']);
	}

	public function testOnlyASuperAdminIsRemindedAboutUnlicensedExtensions(): void
	{
		$adapter = $this->makeAlertsAdapter(['admin' => false, 'unlicensed' => [$this->unlicensedExtension('acme/one')]]);

		$this->assertSame([], $adapter->dashboardAlerts());
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — return shape conformance
	// -------------------------------------------------------------------------

	public function testAlertShapeIsCorrect(): void
	{
		$update = new UpdateInfo(
			available: true,
			version: '3.6.0',
			releaseDate: '',
			severity: 'minor',
			changelog: '',
			buildHash: '',
			downloadUrl: '',
		);

		$adapter = $this->makeAlertsAdapter(['updateChecker' => $this->mockUpdateChecker($update)]);

		foreach ($adapter->dashboardAlerts() as $alert) {
			$this->assertArrayHasKey('level', $alert);
			$this->assertArrayHasKey('message', $alert);
			$this->assertArrayHasKey('link', $alert);
			$this->assertArrayHasKey('linkText', $alert);
			$this->assertIsBool($alert['critical']);
			$this->assertContains($alert['level'], ['warning', 'error', 'info']);
			$this->assertIsString($alert['message']);
			$this->assertTrue($alert['link'] === null || is_string($alert['link']));
			$this->assertTrue($alert['linkText'] === null || is_string($alert['linkText']));
		}
	}

	// -------------------------------------------------------------------------
	// dashboardAlerts() — multiple conditions produce multiple alerts
	// -------------------------------------------------------------------------

	public function testMultipleConditionsProduceMultipleAlerts(): void
	{
		$update  = new UpdateInfo(available: true, version: '3.6.0', releaseDate: '', severity: 'minor', changelog: '', buildHash: '', downloadUrl: '');
		$license = new LicenseStatusData(showIcon: true, severity: 'error', tooltip: 'License invalid');
		$queue   = new JobQueueHealthData(stalled: true, pendingCount: 2, oldestAgeMinutes: 60, thresholdMinutes: 30);
		$runs    = ['auto-a' => ['status' => 'failed', 'runAt' => time()]];
		$states  = ['vendor/bad' => ['enabled' => true, 'error' => 'boot() failed: crash']];

		$adapter = $this->makeAlertsAdapter([
			'updateChecker'  => $this->mockUpdateChecker($update),
			'licenseStatus'  => $this->mockLicenseStatus($license),
			'jobQueueHealth' => $this->mockJobQueueHealth($queue),
			'runReader'      => $this->stubRunReader($runs),
			'stateRepo'      => $this->stubStateRepo($states),
		]);

		$this->assertGreaterThanOrEqual(
			4,
			count($adapter->dashboardAlerts()),
			'Expected at least 4 alerts: update + license + queue + extension.',
		);
	}
}
