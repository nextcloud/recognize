<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Recognize\Service;

use OCP\AppFramework\Services\IAppConfig;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IUserSession;
use OCP\Log\BeforeMessageLoggedEvent;
use OCP\User\Exceptions\UserNotFoundException;

final class ProcessingErrors {
	private const KEY = 'processingErrorFileIds';
	private const LIMIT = 50;

	public function __construct(
		private IAppConfig $config,
		private IRootFolder $rootFolder,
		private IUserSession $userSession,
	) {
	}

	public function record(BeforeMessageLoggedEvent $event): void {
		if ($event->getApp() !== 'recognize_backend') {
			return;
		}
		// Empty task results also mean "no matches". Only explicit backend errors identify failed files.
		$message = $event->getMessage()['message'] ?? null;
		if (!is_string($message) || !preg_match('/^(?:Failed to (?:download|load) file (\d+) for task \d+|Processor failed on file (\d+) \(task \d+\)):/', $message, $matches)) {
			return;
		}

		// Never store paths or the exception text. Keep the most recently reported IDs first.
		$id = (int)end($matches);
		try {
			$ids = $this->config->getAppValueArray(self::KEY, lazy: true);
			$ids = array_unique([$id, ...$ids]);
			$this->config->setAppValueArray(self::KEY, array_slice($ids, 0, self::LIMIT), lazy: true);
		} catch (\Exception) {
			// Diagnostics must not interrupt logging or trigger another log event.
		}
	}

	/** @return list<array{id: int, path: ?string}> */
	public function getFiles(): array {
		$ids = $this->config->getAppValueArray(self::KEY, lazy: true);
		$user = $this->userSession->getUser();
		if (!$ids || $user === null) {
			return [];
		}

		try {
			$folder = $this->rootFolder->getUserFolder($user->getUID());
		} catch (UserNotFoundException|NotPermittedException|StorageNotAvailableException) {
			$folder = null;
		}
		$files = [];
		foreach ($ids as $id) {
			$path = null;
			try {
				$file = $folder?->getFirstNodeById($id);
				if ($file instanceof File && $file->isReadable()) {
					$path = $folder->getRelativePath($file->getPath());
				}
			} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
				// Files may have moved, disappeared, or become inaccessible since processing.
			}
			$files[] = ['id' => $id, 'path' => $path];
		}
		return $files;
	}
}
