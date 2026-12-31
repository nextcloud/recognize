<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Service\IgnoreService;
use OCA\Recognize\Service\SettingsService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class IgnoreServiceTest extends TestCase {
	public function testParseExcludedFolderNames(): void {
		$this->assertSame([], IgnoreService::parseExcludedFolderNames(''));
		$this->assertSame([], IgnoreService::parseExcludedFolderNames("  \n, ,"));
		$this->assertSame(
			['.recycle', '.zfs'],
			IgnoreService::parseExcludedFolderNames(' .recycle, .zfs '),
		);
		$this->assertSame(
			['.recycle', '.zfs', 'custom'],
			IgnoreService::parseExcludedFolderNames(".recycle\n.zfs,custom"),
		);
	}

	public function testParseExcludedFolderNamesDeduplicatesAndRejectsPaths(): void {
		$this->assertSame(
			['keep'],
			IgnoreService::parseExcludedFolderNames('keep, keep, foo/bar, .., ., a\\b, keep'),
		);
	}

	/**
	 * @param list<string> $ignoredDirectories
	 * @dataProvider isPathIgnoredProvider
	 */
	public function testIsPathIgnored(string $path, array $ignoredDirectories, bool $expected): void {
		$this->assertSame($expected, IgnoreService::isPathIgnored($path, $ignoredDirectories));
	}

	/**
	 * @return iterable<string, array{string, list<string>, bool}>
	 */
	public static function isPathIgnoredProvider(): iterable {
		yield 'file in subfolder of ignored directory' => ['Photos/sub/a.jpg', ['Photos'], true];
		yield 'ignored folder itself' => ['Photos', ['Photos'], true];
		yield 'sibling with same prefix' => ['Photos2/a.jpg', ['Photos'], false];
		yield 'root marker ignores everything' => ['anything/deep/a.jpg', [''], true];
		yield 'case-insensitive as before' => ['photos/a.jpg', ['Photos'], true];
		yield 'unrelated directory' => ['Photos/a.jpg', ['Other'], false];
		yield 'nested ignored directory' => ['Photos/2024/.zfs/snap/a.jpg', ['Photos/2024/.zfs'], true];
		yield 'exact nested folder' => ['Photos/2024/.zfs', ['Photos/2024/.zfs'], true];
	}

	/**
	 * @param list<string> $excludedNames
	 * @dataProvider hasExcludedSegmentProvider
	 */
	public function testHasExcludedSegment(string $path, array $excludedNames, bool $expected): void {
		$this->assertSame($expected, IgnoreService::hasExcludedSegment($path, $excludedNames));
	}

	/**
	 * @return iterable<string, array{string, list<string>, bool}>
	 */
	public static function hasExcludedSegmentProvider(): iterable {
		yield 'root level excluded folder' => ['.zfs/a.jpg', ['.zfs'], true];
		yield 'nested recycle bin' => ['Photos/.recycle/a.jpg', ['.recycle'], true];
		yield 'deep snapshot folder' => ['Photos/2024/.zfs/snapshots/a.jpg', ['.zfs'], true];
		yield 'similar name does not match' => ['Photos/.recycle-backup/a.jpg', ['.recycle'], false];
		yield 'case-insensitive like the marker checks' => ['Photos/.ZFS/a.jpg', ['.zfs'], true];
		yield 'no exclusion configured' => ['.zfs/a.jpg', [], false];
	}

	public function testGetExcludedFolderNamesReadsSettingOnce(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('getAppValueString')
			->willReturnCallback(static function (string $key, string $default = '', bool $lazy = false): string {
				return $key === 'ignore.excludedFolders' ? ' .zfs, custom,.zfs, foo/bar ' : $default;
			});

		$service = $this->createService($appConfig);
		$this->assertSame(['.zfs', 'custom'], $service->getExcludedFolderNames());
		// Memoized: a second call must not consult the app config again.
		$this->assertSame(['.zfs', 'custom'], $service->getExcludedFolderNames());
		$this->assertTrue($service->isExcludedFolderPath('Photos/.zfs/a.jpg'));
		$this->assertFalse($service->isExcludedFolderPath('Photos/a.jpg'));
	}

	/**
	 * @return IgnoreService
	 */
	private function createService(?IAppConfig $appConfig = null): IgnoreService {
		/** @var IAppConfig&MockObject $appConfig */
		$appConfig ??= $this->createMock(IAppConfig::class);
		$db = $this->createMock(IDBConnection::class);
		$settingsService = new SettingsService(
			$appConfig,
			$this->createMock(IJobList::class),
			$this->createMock(IEventDispatcher::class),
			$db,
			new ContactFaceMapper($db),
		);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createLocal')->willReturn($this->createMock(ICache::class));

		return new IgnoreService(
			$this->createMock(IDBConnection::class),
			$cacheFactory,
			$this->createMock(IFilesMetadataManager::class),
			$settingsService,
		);
	}
}
