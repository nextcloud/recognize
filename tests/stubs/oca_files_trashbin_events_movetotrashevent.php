<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
namespace OCA\Files_Trashbin\Events;

use OCP\EventDispatcher\Event;
use OCP\Files\Node;

/**
 * Event to allow other apps to disable the trash bin for specific files
 */
class MoveToTrashEvent extends Event {
	public function __construct(
		private Node $node,
	) {
	}

	public function getNode(): Node {
	}

	public function disableTrashBin(): void {
	}

	public function shouldMoveToTrashBin(): bool {
	}
}
