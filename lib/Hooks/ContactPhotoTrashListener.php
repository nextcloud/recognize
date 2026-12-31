<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Hooks;

use OCA\Files_Trashbin\Events\MoveToTrashEvent;
use OCA\Recognize\Service\ContactPhotoTaskService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Deletes the contact photos handed over to the TaskProcessing backend for
 * good, instead of filling the trash bin of the user with them.
 *
 * @template-implements IEventListener<Event>
 */
final class ContactPhotoTrashListener implements IEventListener {
	public function handle(Event $event): void {
		if (!$event instanceof MoveToTrashEvent) {
			return;
		}
		if (ContactPhotoTaskService::isHandOverNode($event->getNode())) {
			$event->disableTrashBin();
		}
	}
}
