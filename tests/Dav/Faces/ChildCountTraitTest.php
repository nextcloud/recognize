<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Recognize\Tests\Dav\Faces;

use OCA\Recognize\Dav\Faces\ChildCountTrait;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

final class ChildCountTraitTest extends TestCase {
	public function testCountsWhenAReadableMountFollowsAnUnreadableMount(): void {
		$unreadable = $this->createMock(File::class);
		$unreadable->method('isReadable')->willReturn(false);
		$readable = $this->createMock(File::class);
		$readable->method('isReadable')->willReturn(true);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->with(42)->willReturn([$unreadable, $readable]);
		$collection = new class($userFolder) {
			use ChildCountTrait;

			public function __construct(private Folder $userFolder) {
			}

			protected function getChildFileIds(): array {
				return [42, 42];
			}

			protected function getChildUserFolder(): Folder {
				return $this->userFolder;
			}

			public function readableFile(int $fileId): ?File {
				return $this->findReadableFile($this->userFolder, $fileId);
			}
		};

		$this->assertSame(2, $collection->getChildCount());
		$this->assertSame($readable, $collection->readableFile(42));
	}
}
