<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Recognize\Tests\Db;

use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Db\QueueFile;
use OCA\Recognize\Db\QueueMapper;
use OCA\Recognize\Service\QueueService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @group DB
 */
final class QueueMapperBatchTest extends TestCase {
	private const MODEL = ClusteringFaceClassifier::MODEL_NAME;

	private QueueMapper $queueMapper;
	private IJobList&MockObject $jobList;
	private QueueService $queueService;

	protected function setUp(): void {
		parent::setUp();
		$db = Server::get(IDBConnection::class);
		$this->queueMapper = new QueueMapper($db);
		$this->jobList = $this->createMock(IJobList::class);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')
			->willReturnCallback(static fn (string $key, string $default = ''): string => $key === self::MODEL . '.enabled' ? 'true' : $default);
		$this->queueService = new QueueService(
			$this->queueMapper,
			$this->jobList,
			$appConfig,
			$this->createMock(IEventDispatcher::class),
		);

		$this->queueMapper->clearQueue(self::MODEL);
	}

	protected function tearDown(): void {
		$this->queueMapper->clearQueue(self::MODEL);
		parent::tearDown();
	}

	private static function queueFile(int $fileId, int $storageId = 1, int $rootId = 2): QueueFile {
		$file = new QueueFile();
		$file->setFileId($fileId);
		$file->setStorageId($storageId);
		$file->setRootId($rootId);
		$file->setUpdate(false);
		return $file;
	}

	public function testInsertIntoQueueBatchAndFindExisting(): void {
		$this->queueService->insertIntoQueueBatch(self::MODEL, [
			self::queueFile(1),
			self::queueFile(2),
			self::queueFile(2),
			self::queueFile(3, 1, 99),
		]);

		$this->assertSame(3, $this->queueMapper->count(self::MODEL));
		$this->assertEqualsCanonicalizing([1, 2, 3], $this->queueMapper->findExistingFileIds(self::MODEL, [1, 2, 3, 4]));
		$this->assertSame([], $this->queueMapper->findExistingFileIds(self::MODEL, []));
	}

	public function testInsertIntoQueueBatchSkipsExistingAndSchedulesOncePerRoot(): void {
		// Pre-queue file 2 through the single-item path.
		$this->queueMapper->insertIntoQueue(self::MODEL, self::queueFile(2));

		$this->jobList->method('has')->willReturn(false);
		// One job per (model, storage, root) of the newly inserted files:
		// (1,2) for file 1 and (1,99) for file 3.
		$this->jobList->expects($this->exactly(2))
			->method('add')
			->with(
				$this->anything(),
				$this->callback(static fn (array $args): bool => isset($args['storageId'], $args['rootId'])),
			);

		$this->queueService->insertIntoQueueBatch(self::MODEL, [
			self::queueFile(1),
			self::queueFile(2),
			self::queueFile(3, 1, 99),
			self::queueFile(4),
		]);

		$this->assertSame(4, $this->queueMapper->count(self::MODEL));
	}

	public function testGetFromQueueReturnsOldestFirst(): void {
		$this->queueMapper->insertIntoQueue(self::MODEL, self::queueFile(30));
		$this->queueMapper->insertIntoQueue(self::MODEL, self::queueFile(10));
		$this->queueMapper->insertIntoQueue(self::MODEL, self::queueFile(20));

		$files = $this->queueMapper->getFromQueue(self::MODEL, 1, 2, 2);
		$this->assertSame([30, 10], array_map(static fn (QueueFile $f): int => $f->getFileId(), $files));

		$rest = $this->queueMapper->getFromQueue(self::MODEL, 1, 2, 10);
		$this->assertSame([30, 10, 20], array_map(static fn (QueueFile $f): int => $f->getFileId(), $rest));
	}

	public function testInsertIntoQueueBatchWithEmptyInputIsNoOp(): void {
		$this->jobList->expects($this->never())->method('add');
		$this->queueService->insertIntoQueueBatch(self::MODEL, []);
		$this->assertSame(0, $this->queueMapper->count(self::MODEL));
	}
}
