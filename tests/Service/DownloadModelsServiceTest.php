<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\Service\DownloadModelsService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\TestCase;

final class DownloadModelsServiceTest extends TestCase {
	/**
	 * @return array{DownloadModelsService, IClient}
	 */
	private function createServiceWithClient(callable $onGet): array {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback($onGet);

		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		return [new DownloadModelsService($clientService, true), $client];
	}

	public function testDownloadPassesProgressCallbackToHttpClient(): void {
		$messages = [];
		$capturedOptions = null;
		[$service] = $this->createServiceWithClient(static function (string $url, array $options) use (&$capturedOptions): void {
			$capturedOptions = $options;
			// Guzzle/cURL invokes the callback with floats and upload counters.
			$options['progress'](1000.0, 0.0, 0.0, 0.0);
			$options['progress'](1000.0, 250.0, 0.0, 0.0);
			$options['progress'](1000.0, 1000.0, 0.0, 0.0);
			// Simulate a failed download from here on; the point of this test
			// is the progress wiring, not a full download (which would
			// replace the models/ directory).
			throw new \Exception('network unreachable');
		});

		try {
			$service->download(static function (string $message) use (&$messages): void {
				$messages[] = $message;
			});
			self::fail('Expected the simulated network failure to bubble up');
		} catch (\Exception $e) {
			self::assertSame('network unreachable', $e->getMessage());
		}

		self::assertIsArray($capturedOptions);
		self::assertArrayHasKey('progress', $capturedOptions);
		self::assertIsCallable($capturedOptions['progress']);
		self::assertContains('Downloading models archive... 0%', $messages);
		self::assertContains('Downloading models archive... 25%', $messages);
		self::assertContains('Downloading models archive... 100%', $messages);
	}

	public function testProgressLoggerThrottlesToPercentChanges(): void {
		$messages = [];
		$progress = DownloadModelsService::createDownloadProgressLogger(static function (string $message) use (&$messages): void {
			$messages[] = $message;
		});

		$progress(1000, 0);
		$progress(1000, 5);
		$progress(1000, 15);
		$progress(1000, 19);
		$progress(1000, 500);
		$progress(1000, 999);
		$progress(1000, 1000);
		$progress(1000, 1200);

		self::assertSame([
			'Downloading models archive... 0%',
			'Downloading models archive... 1%',
			'Downloading models archive... 50%',
			'Downloading models archive... 99%',
			'Downloading models archive... 100%',
		], $messages);
	}

	public function testProgressLoggerWithoutKnownTotalLogsPerTenMegabytes(): void {
		$messages = [];
		$progress = DownloadModelsService::createDownloadProgressLogger(static function (string $message) use (&$messages): void {
			$messages[] = $message;
		});

		$progress(0, 1024 * 1024);
		$progress(0, 9 * 1024 * 1024);
		$progress(0, 10 * 1024 * 1024);
		$progress(0, 15 * 1024 * 1024);
		$progress(0, 20 * 1024 * 1024);

		self::assertSame([
			'Downloading models archive... 10.0 MB downloaded',
			'Downloading models archive... 20.0 MB downloaded',
		], $messages);
	}
}
