<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later.
 */
declare(strict_types=1);
namespace OCA\Recognize\Dav\Faces;

use OCP\Files\File;
use OCP\Files\Folder;

/**
 * Permission-checked child counting for the faces DAV collections:
 * counts exactly the detections getChildren() would list (accessible
 * through a readable mount in the user folder, duplicates included), without
 * building the child node objects.
 */
trait ChildCountTrait {
	/**
	 * File ids of this collection's detections, one entry per detection.
	 *
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	abstract protected function getChildFileIds(): array;

	/**
	 * @throws \OCP\Files\NotPermittedException
	 */
	abstract protected function getChildUserFolder(): Folder;

	/**
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function getChildCount(): int {
		$fileIds = $this->getChildFileIds();
		if ($fileIds === []) {
			return 0;
		}
		$userFolder = $this->getChildUserFolder();
		$accessible = [];
		foreach (array_unique($fileIds) as $fileId) {
			if ($this->findReadableFile($userFolder, $fileId) !== null) {
				$accessible[$fileId] = true;
			}
		}
		$count = 0;
		foreach ($fileIds as $fileId) {
			if (isset($accessible[$fileId])) {
				$count++;
			}
		}
		return $count;
	}

	protected function findReadableFile(Folder $userFolder, int $fileId): ?File {
		foreach ($userFolder->getById($fileId) as $node) {
			if ($node instanceof File && $node->isReadable()) {
				return $node;
			}
		}
		return null;
	}
}
