<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\BackgroundJobs;

use OCA\Recognize\BackgroundJobs\ClassifierJob;
use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Db\QueueFile;
use OCA\Recognize\Db\QueueMapper;
use OCA\Recognize\Service\QueueService;
use OCA\Recognize\Service\SettingsService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IUserMountCache;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ClassifierJobIntervalTest extends TestCase {
	/**
	 * @dataProvider clampProvider
	 */
	public function testClampIntervalSeconds(string $value, int $expected): void {
		$this->assertSame($expected, ClassifierJob::clampIntervalSeconds($value));
	}

	/**
	 * @return iterable<string, array{string, int}>
	 */
	public static function clampProvider(): iterable {
		yield 'default' => ['60', 60];
		yield 'below minimum' => ['59', 60];
		yield 'zero' => ['0', 60];
		yield 'empty' => ['', 60];
		yield 'not a number' => ['abc', 60];
		yield 'negative' => ['-30', 60];
		yield 'within range' => ['120', 120];
		yield 'maximum' => ['3600', 3600];
		yield 'above maximum' => ['3601', 3600];
		yield 'far above maximum' => ['999999', 3600];
	}

	/**
	 * @dataProvider jobIntervalProvider
	 */
	public function testJobUsesConfiguredInterval(string $configured, int $expected): void {
		$job = $this->createJob($configured);
		$this->assertSame($expected, $job->getInterval());
	}

	/**
	 * @return iterable<string, array{string, int}>
	 */
	public static function jobIntervalProvider(): iterable {
		yield 'default interval kept' => ['60', 60];
		yield 'custom interval' => ['300', 300];
		yield 'too small is clamped' => ['1', 60];
		yield 'too large is clamped' => ['86400', 3600];
	}

	private function createJob(string $configuredInterval): ClassifierJob {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')
			->willReturnCallback(static fn (string $key, string $default = '', bool $lazy = false): string => $key === 'classifier.intervalSeconds' ? $configuredInterval : $default);

		$db = $this->createMock(IDBConnection::class);
		$jobList = $this->createMock(IJobList::class);
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$settingsService = new SettingsService($appConfig, $jobList, $dispatcher, $db, new ContactFaceMapper($db));
		$queue = new QueueService(
			new QueueMapper($db),
			$jobList,
			$appConfig,
			$dispatcher,
		);

		return new class($this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class), $queue, $this->createMock(IUserMountCache::class), $jobList, $settingsService, ) extends ClassifierJob {
			protected function getBatchSize(): int {
				return 1;
			}

			/**
			 * @param list<QueueFile> $files
			 */
			protected function classify(array $files): void {
			}

			protected function run($argument): void {
			}
		};
	}
}
