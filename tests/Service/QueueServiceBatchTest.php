<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Recognize\Tests\Service;

use OCA\Recognize\Db\QueueFile;
use OCA\Recognize\Service\QueueService;
use PHPUnit\Framework\TestCase;

final class QueueServiceBatchTest extends TestCase {
	private static function queueFile(int $fileId, int $storageId = 1, int $rootId = 2): QueueFile {
		$file = new QueueFile();
		$file->setFileId($fileId);
		$file->setStorageId($storageId);
		$file->setRootId($rootId);
		$file->setUpdate(false);
		return $file;
	}

	/**
	 * @param list<QueueFile> $files
	 * @return list<int>
	 */
	private static function fileIds(array $files): array {
		return array_map(static fn (QueueFile $file): int => $file->getFileId(), $files);
	}

	public function testGroupNewQueueFilesFiltersExistingAndDuplicates(): void {
		$files = [
			self::queueFile(1),
			self::queueFile(2),
			self::queueFile(2),
			self::queueFile(3),
			self::queueFile(1),
		];

		$new = QueueService::groupNewQueueFiles($files, [3]);

		$this->assertSame([1, 2], self::fileIds($new));
		// The first occurrence wins so callers keep their QueueFile instance.
		$this->assertSame($files[0], $new[0]);
		$this->assertSame($files[1], $new[1]);
	}

	public function testGroupNewQueueFilesWithEmptyInput(): void {
		$this->assertSame([], QueueService::groupNewQueueFiles([], [1, 2]));
		$this->assertSame([], QueueService::groupNewQueueFiles([self::queueFile(1)], [1]));
	}
}
