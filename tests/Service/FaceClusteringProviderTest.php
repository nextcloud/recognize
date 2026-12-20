<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\BackgroundJobs\ClusterFacesJob;
use OCA\Recognize\Command\ClusterFaces;
use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCA\Recognize\Service\FaceClusterAnalyzer;
use OCA\Recognize\Service\Logger;
use OCA\Recognize\Service\SettingsService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The local clustering entry points must stay idle when an external provider
 * owns the face clusters, so both implementations cannot overwrite each other.
 */
final class FaceClusteringProviderTest extends TestCase {
	private SettingsService $settingsService;
	private Logger $logger;
	private IDBConnection&MockObject $db;

	protected function setUp(): void {
		parent::setUp();
		$this->settingsService = $this->createSettingsService(SettingsService::FACE_CLUSTERING_PROVIDER_EXTERNAL);
		$this->logger = new Logger($this->createMock(LoggerInterface::class));
		$this->db = $this->createMock(IDBConnection::class);
	}

	private function createSettingsService(string $provider): SettingsService {
		$stored = ['clusterFaces.provider' => $provider];
		$config = $this->createMock(IAppConfig::class);
		$config->method('getAppValueString')
			->willReturnCallback(static function (string $key, string $default = '', bool $lazy = false) use (&$stored): string {
				return $stored[$key] ?? $default;
			});
		$config->method('setAppValueString')
			->willReturnCallback(static function (string $key, string $value, bool $lazy = false) use (&$stored): bool {
				$stored[$key] = $value;
				return true;
			});

		return new SettingsService(
			$config,
			$this->createMock(IJobList::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(IDBConnection::class),
			new ContactFaceMapper($this->createMock(IDBConnection::class)),
		);
	}

	private function createAnalyzer(): FaceClusterAnalyzer {
		$this->db->expects($this->never())->method('getQueryBuilder');

		return new FaceClusterAnalyzer(
			new FaceDetectionMapper(
				$this->db,
				$this->createMock(IConfig::class),
				$this->settingsService,
				$this->createMock(IEventDispatcher::class),
			),
			new FaceClusterMapper($this->db, $this->createMock(IEventDispatcher::class)),
			$this->logger,
			$this->settingsService,
		);
	}

	public function testAnalyzerSkipsClusteringWhenProviderIsExternal(): void {
		$analyzer = $this->createAnalyzer();

		$this->assertFalse($analyzer->calculateClusters('alice'));
	}

	public function testCommandSkipsClusteringWhenProviderIsExternal(): void {
		$analyzer = $this->createAnalyzer();
		$detectionMapper = new FaceDetectionMapper(
			$this->db,
			$this->createMock(IConfig::class),
			$this->settingsService,
			$this->createMock(IEventDispatcher::class),
		);
		$command = new ClusterFaces($this->logger, $detectionMapper, $analyzer, $this->settingsService);
		$tester = new CommandTester($command);

		$this->assertSame(0, $tester->execute([]));
		$this->assertStringContainsString('provided externally', $tester->getDisplay());
	}

	public function testBackgroundJobSkipsClusteringWhenProviderIsExternal(): void {
		$reflection = new \ReflectionClass(ClusterFacesJob::class);
		$job = $reflection->newInstanceWithoutConstructor();
		$lockingProvider = $this->createMock(ILockingProvider::class);
		$lockingProvider->expects($this->never())->method('acquireLock');

		foreach (['logger' => $this->logger, 'settingsService' => $this->settingsService, 'lockingProvider' => $lockingProvider] as $name => $value) {
			$property = $reflection->getProperty($name);
			$property->setAccessible(true);
			$property->setValue($job, $value);
		}
		$run = $reflection->getMethod('run');
		$run->setAccessible(true);

		$run->invoke($job, ['userId' => 'alice']);
	}
}
