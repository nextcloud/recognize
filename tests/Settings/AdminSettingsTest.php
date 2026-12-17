<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Settings;

use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Service\SettingsService;
use OCA\Recognize\Settings\AdminSettings;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\BackgroundJob\IJobList;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class AdminSettingsTest extends TestCase {
	/**
	 * @var array<string, mixed>
	 */
	private array $initialState = [];

	/**
	 * @param int $expected
	 * @dataProvider maintenanceWindowProvider
	 */
	public function testMaintenanceWindowStartInitialState(int $configured, int $expected): void {
		$this->initialState = [];
		$settings = $this->createAdminSettings($configured);

		$settings->getForm();

		$this->assertSame($expected, $this->initialState['maintenanceWindowStart'] ?? null);
	}

	/**
	 * @return iterable<string, array{int, int}>
	 */
	public static function maintenanceWindowProvider(): iterable {
		yield 'not configured' => [100, 100];
		yield 'midnight start' => [0, 0];
		yield 'typical start' => [1, 1];
		yield 'late start wraps around midnight' => [23, 23];
		yield 'out of range high' => [24, 100];
		yield 'negative is treated as configured by the server' => [-1, -1];
	}

	private function createAdminSettings(int $maintenanceWindowStart): AdminSettings {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value): void {
				$this->initialState[$key] = $value;
			});

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueInt')
			->with('maintenance_window_start', 100)
			->willReturn($maintenanceWindowStart);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturn(true);

		return new AdminSettings(
			$initialState,
			$this->createSettingsService(),
			$appManager,
			$config,
		);
	}

	private function createSettingsService(): SettingsService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturn('');

		// getFaceEmbeddingDimensions() must find no detections.
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturn($qb);
		$qb->method('from')->willReturn($qb);
		$qb->method('orderBy')->willReturn($qb);
		$qb->method('setMaxResults')->willReturn($qb);
		$result = $this->createMock(IResult::class);
		$result->method('fetchOne')->willReturn(null);
		$qb->method('executeQuery')->willReturn($result);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return new SettingsService(
			$appConfig,
			$this->createMock(IJobList::class),
			$this->createMock(IEventDispatcher::class),
			$db,
			new ContactFaceMapper($db),
		);
	}
}
