<?php

namespace Tests\Unit\Domain\Settings\Services;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Settings\Repository\SettingsRepository;
use TotalCMS\Domain\Settings\Services\SettingsSaver;
use TotalCMS\Domain\Settings\Services\SettingsValidator;

#[AllowMockObjectsWithoutExpectations]
final class SettingsSaverTest extends TestCase
{
	private SettingsSaver $saver;
	private MockObject $validator;
	private MockObject $cacheManager;
	private MockObject $settingsRepository;

	protected function setUp(): void
	{
		$this->validator           = $this->createMock(SettingsValidator::class);
		$this->cacheManager        = $this->createMock(CacheManager::class);
		$this->settingsRepository  = $this->createMock(SettingsRepository::class);

		$this->saver = new SettingsSaver(
			$this->validator,
			$this->cacheManager,
			$this->settingsRepository
		);
	}

	public function testSaveSectionValidatesData(): void
	{
		$section       = 'smtp';
		$sectionData   = ['host' => 'smtp.example.com', 'port' => 587];
		$processedData = ['host' => 'smtp.example.com', 'port' => 587, 'secure' => 'tls'];

		$this->validator->expects($this->once())
			->method('processSection')
			->with($section, $sectionData)
			->willReturn($processedData);

		$this->settingsRepository->method('loadBase')->willReturn([
			'smtp' => ['host' => 'old.example.com'],
		]);

		$this->cacheManager->expects($this->once())
			->method('clearAllCaches');

		$this->settingsRepository->expects($this->once())
			->method('saveBase');

		$this->saver->saveSection($section, $sectionData);
	}

	public function testSaveSectionMergesWithExistingSection(): void
	{
		$section          = 'smtp';
		$existingSettings = [
			'smtp' => [
				'host'     => 'old.example.com',
				'port'     => 465,
				'username' => 'user@example.com',
			],
		];
		$newData = ['host' => 'new.example.com', 'port' => 587];

		$this->validator->method('processSection')->willReturn($newData);
		$this->settingsRepository->method('loadBase')->willReturn($existingSettings);
		$this->cacheManager->expects($this->once())->method('clearAllCaches');

		// Capture the merged settings that will be saved
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with($this->callback(fn ($settings): bool =>
				// Verify deep merge occurred
				$settings['smtp']['host'] === 'new.example.com'
					   && $settings['smtp']['port'] === 587
					   && $settings['smtp']['username'] === 'user@example.com'));

		$this->saver->saveSection($section, $newData);
	}

	public function testSaveSectionHandlesGeneralSectionSpecially(): void
	{
		$existingSettings = [
			'sentry'   => 'old-key',
			'timezone' => 'UTC',
		];
		$newData = ['sentry' => 'new-key', 'notfound' => '/404'];

		$this->validator->method('processSection')->willReturn($newData);
		$this->settingsRepository->method('loadBase')->willReturn($existingSettings);
		$this->cacheManager->expects($this->once())->method('clearAllCaches');

		// Verify general settings are merged at top level
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with($this->callback(fn ($settings): bool => $settings['sentry'] === 'new-key'
					   && $settings['timezone'] === 'UTC'
					   && $settings['notfound'] === '/404'));

		$this->saver->saveSection('general', $newData);
	}

	public function testSaveSectionCreatesNewSection(): void
	{
		$existingSettings = ['sentry' => 'test'];
		$newData          = ['key1' => 'value1', 'key2' => 'value2'];

		$this->validator->method('processSection')->willReturn($newData);
		$this->settingsRepository->method('loadBase')->willReturn($existingSettings);
		$this->cacheManager->expects($this->once())->method('clearAllCaches');

		// Verify new section was created
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with($this->callback(fn ($settings): bool => isset($settings['newsection'])
					   && $settings['newsection'] === $newData));

		$this->saver->saveSection('newsection', $newData);
	}

	public function testSaveSettingsWritesEntireArray(): void
	{
		$settings = [
			'sentry' => 'test',
			'smtp'   => ['host' => 'smtp.example.com'],
			'cache'  => ['enabled' => true],
		];

		$this->cacheManager->expects($this->once())->method('clearAllCaches');

		// Verify exact settings were saved
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with($settings);

		$this->saver->saveSettings($settings);
	}

	public function testDeleteSectionRemovesSection(): void
	{
		$existingSettings = [
			'sentry' => 'test',
			'smtp'   => ['host' => 'smtp.example.com'],
			'cache'  => ['enabled' => true],
		];

		$this->settingsRepository->method('loadBase')->willReturn($existingSettings);
		// deleteSection() now asks the repository which keys the section owns
		// (SettingsRepository::sectionKeys()) rather than unsetting the section
		// name directly, so the mock must answer that call too or nothing gets
		// removed and the assertion below would fail for the wrong reason.
		$this->settingsRepository->method('sectionKeys')->willReturn(['smtp']);
		$this->cacheManager->expects($this->once())->method('clearAllCaches');

		// Verify section was removed
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with($this->callback(fn ($settings): bool => !isset($settings['smtp'])
					   && isset($settings['sentry'])
					   && isset($settings['cache'])));

		$this->saver->deleteSection('smtp');
	}

	public function testDeleteSectionHandlesNonExistentSection(): void
	{
		$existingSettings = [
			'sentry' => 'test',
			'cache'  => ['enabled' => true],
		];

		$this->settingsRepository->method('loadBase')->willReturn($existingSettings);
		$this->cacheManager->expects($this->once())->method('clearAllCaches');
		$this->settingsRepository->expects($this->once())->method('saveBase');

		// Should not throw exception when deleting non-existent section
		$this->saver->deleteSection('nonexistent');
	}

	public function testClearsCacheAfterSaveSection(): void
	{
		$this->validator->method('processSection')->willReturn(['key' => 'value']);
		$this->settingsRepository->method('loadBase')->willReturn([]);
		$this->settingsRepository->method('saveBase');

		$this->cacheManager->expects($this->once())
			->method('clearAllCaches');

		$this->saver->saveSection('test', ['key' => 'value']);
	}

	public function testClearsCacheAfterSaveSettings(): void
	{
		$this->settingsRepository->method('saveBase');

		$this->cacheManager->expects($this->once())
			->method('clearAllCaches');

		$this->saver->saveSettings(['sentry' => 'test.com']);
	}

	public function testClearsCacheAfterDeleteSection(): void
	{
		$this->settingsRepository->method('loadBase')->willReturn(['test' => ['key' => 'value']]);
		$this->settingsRepository->method('saveBase');

		$this->cacheManager->expects($this->once())
			->method('clearAllCaches');

		$this->saver->deleteSection('test');
	}

	public function testHandlesNestedArrayMerging(): void
	{
		$existingSettings = [
			'cache' => [
				'redis' => [
					'host'     => 'localhost',
					'port'     => 6379,
					'database' => 0,
				],
			],
		];

		$newData = [
			'redis' => [
				'host'     => '127.0.0.1',
				'password' => 'secret',
			],
		];

		$this->validator->method('processSection')->willReturn($newData);
		$this->settingsRepository->method('loadBase')->willReturn($existingSettings);
		$this->cacheManager->method('clearAllCaches');

		// Verify deep merge preserved existing keys
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with($this->callback(fn ($settings): bool => $settings['cache']['redis']['host'] === '127.0.0.1'
					   && $settings['cache']['redis']['port'] === 6379
					   && $settings['cache']['redis']['database'] === 0
					   && $settings['cache']['redis']['password'] === 'secret'));

		$this->saver->saveSection('cache', $newData);
	}

	public function testHandlesEmptySettings(): void
	{
		$this->settingsRepository->expects($this->once())
			->method('saveBase')
			->with([]);

		$this->saver->saveSettings([]);
	}

	public function testDeepMergeArraysStaticMethod(): void
	{
		$array1 = [
			'a' => 'value1',
			'b' => ['b1' => 'value2', 'b2' => 'value3'],
		];

		$array2 = [
			'b' => ['b2' => 'overridden', 'b3' => 'value4'],
			'c' => 'value5',
		];

		$result = SettingsSaver::deepMergeArrays($array1, $array2);

		$this->assertEquals('value1', $result['a']);
		$this->assertEquals('value2', $result['b']['b1']);
		$this->assertEquals('overridden', $result['b']['b2']);
		$this->assertEquals('value4', $result['b']['b3']);
		$this->assertEquals('value5', $result['c']);
	}

	public function testDeepMergeReplacesListArraysInsteadOfMergingByIndex(): void
	{
		// The CORS-settings bug: saving a shorter (or empty) list must REPLACE the
		// stored list, not merge it by index (which left removed items behind).
		$existing = ['mcp' => ['allowedOrigins' => [
			'https://chatgpt.com', 'https://claude.ai', 'https://gemini.google.com',
		]]];

		// Save just '*' → result is exactly ['*'], NOT ['*', 'https://claude.ai', …].
		$result = SettingsSaver::deepMergeArrays($existing, ['mcp' => ['allowedOrigins' => ['*']]]);
		$this->assertSame(['*'], $result['mcp']['allowedOrigins']);

		// Clear the list → result is empty, NOT the old list resurrected.
		$cleared = SettingsSaver::deepMergeArrays($existing, ['mcp' => ['allowedOrigins' => []]]);
		$this->assertSame([], $cleared['mcp']['allowedOrigins']);
	}

	public function testDeepMergeStillMergesAssociativeMapsAlongsideLists(): void
	{
		// A list replaces; sibling scalar/map keys still deep-merge.
		$existing = ['mcp' => ['enabled' => true, 'allowedOrigins' => ['a', 'b']]];
		$new      = ['mcp' => ['allowedOrigins' => ['c']]];

		$result = SettingsSaver::deepMergeArrays($existing, $new);
		$this->assertTrue($result['mcp']['enabled']);               // preserved (map merge)
		$this->assertSame(['c'], $result['mcp']['allowedOrigins']); // replaced (list)
	}
}
