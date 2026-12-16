<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OCA\Recognize\AppInfo\Application;
use OCA\Recognize\BackgroundJobs\LinkContactsJob;
use OCA\Recognize\Db\ContactFace;
use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Exception\Exception;
use OCA\Recognize\TaskProcessing\ImageFaceRecognitionTaskType;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * Has contact photos analyzed by the TaskProcessing backend.
 *
 * The face recognition task only takes files the user can access, so the photos
 * are written into a hidden folder in the user's home, which holds a .nomedia
 * marker to keep them out of the user's photos and out of the face clusters.
 * Every photo gets a pending {@see ContactFace} whose id is part of the file
 * name, so the result can be stored for the right contact when the task is done.
 * The files are deleted once the task has finished.
 *
 * Only one such task per user is in flight at a time.
 */
final class ContactPhotoTaskService {
	/** The custom id of the tasks, which tells them apart from those analyzing the user's files. */
	public const CUSTOM_ID = 'contact-photos';
	/** The folder in the user's home the photos are handed over in. */
	public const FOLDER_NAME = '.recognize-contact-photos';

	public function __construct(
		private ITaskProcessingManager $taskProcessingManager,
		private IRootFolder $rootFolder,
		private ContactFaceMapper $contactFaceMapper,
		private ContactPhotoAnalyzer $analyzer,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
	}

	public static function isOwnTask(Task $task): bool {
		return $task->getAppId() === Application::APP_ID
			&& $task->getTaskTypeId() === ImageFaceRecognitionTaskType::ID
			&& $task->getCustomId() === self::CUSTOM_ID;
	}

	/**
	 * Whether a task analyzing contact photos of the user is scheduled or running.
	 *
	 * @throws Exception When the tasks cannot be looked up
	 */
	public function hasPendingTask(string $userId): bool {
		try {
			$tasks = $this->taskProcessingManager->getUserTasksByApp($userId, Application::APP_ID, self::CUSTOM_ID);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			throw new Exception('Could not look up the contact photo tasks of user ' . $userId, 0, $e);
		}
		foreach ($tasks as $task) {
			if (in_array($task->getStatus(), [Task::STATUS_SCHEDULED, Task::STATUS_RUNNING], true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hand the photos over to the TaskProcessing backend.
	 *
	 * Must only be called when {@see hasPendingTask()} is false, as files left
	 * over from earlier tasks are deleted.
	 *
	 * @param list<array{face: ContactFace, data: string}> $photos The pending faces of the contacts with their raw photo
	 * @return int The number of photos handed over
	 * @throws Exception When the task cannot be scheduled
	 */
	public function schedule(string $userId, array $photos): int {
		if (count($photos) === 0) {
			return 0;
		}

		$folder = $this->getFolder($userId);
		$this->clearFolder($folder);

		$fileIds = [];
		try {
			foreach ($photos as $photo) {
				$face = $photo['face'];
				$jpeg = $this->analyzer->toJpeg($photo['data']);
				if ($jpeg === null) {
					$face->setVector(null);
					$face->setFaceCount(0);
					$this->contactFaceMapper->update($face);
					continue;
				}
				$file = $folder->newFile(self::fileName($face), $jpeg);
				$fileIds[] = $file->getId();
			}
		} catch (\OCP\Files\NotPermittedException|\OCP\Files\GenericFileException|\OCP\Lock\LockedException|\OCP\DB\Exception $e) {
			$this->clearFolder($folder);
			throw new Exception('Could not prepare the contact photos of user ' . $userId . ' for analysis', 0, $e);
		}

		if (count($fileIds) === 0) {
			return 0;
		}

		$task = new Task(ImageFaceRecognitionTaskType::ID, ['input' => $fileIds], Application::APP_ID, $userId, self::CUSTOM_ID);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (\Throwable $e) {
			$this->clearFolder($folder);
			throw new Exception('Could not schedule the analysis of the contact photos of user ' . $userId, 0, $e);
		}
		$this->logger->debug('Scheduled the analysis of ' . count($fileIds) . ' contact photos of user ' . $userId);
		return count($fileIds);
	}

	/**
	 * Store the faces found in the photos and link the contacts of the user again.
	 */
	public function handleSuccess(Task $task): void {
		$userId = $task->getUserId();
		if ($userId === null) {
			return;
		}
		$input = $task->getInput()['input'] ?? null;
		$output = ($task->getOutput() ?? [])['output'] ?? null;
		if (!is_array($input) || !is_array($output)) {
			$this->logger->warning('Contact photo analysis of user ' . $userId . ' has an unexpected input or output shape');
			$this->deleteFiles($userId, is_array($input) ? $input : []);
			return;
		}
		$results = $output;

		$stored = 0;
		foreach ($input as $i => $fileId) {
			$file = $this->findFile($userId, (int)$fileId);
			if ($file === null) {
				continue;
			}
			$face = $this->findPendingFace($userId, $file->getName());
			if ($face !== null && isset($results[$i])) {
				$result = $this->analyzer->pickFaceFromTaskResult((string)$results[$i]);
				$face->setVector($result['vector']);
				$face->setFaceCount($result['faceCount']);
				try {
					$this->contactFaceMapper->update($face);
					$stored++;
				} catch (\OCP\DB\Exception $e) {
					$this->logger->warning('Could not cache the face of contact ' . $face->getContactUid(), ['exception' => $e]);
				}
			}
			$this->deleteNode($file);
		}

		$this->logger->debug('Stored the analysis of ' . $stored . ' contact photos of user ' . $userId);
		if ($stored > 0) {
			$this->jobList->add(LinkContactsJob::class, ['userId' => $userId]);
		}
	}

	/**
	 * Delete the photos handed over. Their pending faces are analyzed again by the next run.
	 */
	public function handleFailure(Task $task): void {
		$userId = $task->getUserId();
		if ($userId === null) {
			return;
		}
		$input = $task->getInput()['input'] ?? null;
		$this->deleteFiles($userId, is_array($input) ? $input : []);
	}

	/**
	 * Whether the node lies in the folder photos are handed over in.
	 */
	public static function isHandOverNode(Node $node): bool {
		// /<user>/files/<FOLDER_NAME>/...
		$parts = explode('/', ltrim($node->getPath(), '/'));
		return count($parts) >= 3 && $parts[1] === 'files' && $parts[2] === self::FOLDER_NAME;
	}

	private static function fileName(ContactFace $face): string {
		return $face->getId() . '-' . $face->getPhotoHash() . '.jpg';
	}

	/**
	 * The pending face the file was written for, unless the photo changed since.
	 */
	private function findPendingFace(string $userId, string $fileName): ?ContactFace {
		if (preg_match('/^(\d+)-([0-9a-f]{40})\.jpg$/', $fileName, $matches) !== 1) {
			return null;
		}
		try {
			$face = $this->contactFaceMapper->findById($userId, (int)$matches[1]);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception) {
			// The contact was deleted or lost its photo in the meantime
			return null;
		}
		if (!$face->isPending() || $face->getPhotoHash() !== $matches[2]) {
			return null;
		}
		return $face;
	}

	/**
	 * @throws Exception
	 */
	private function getFolder(string $userId): Folder {
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
			try {
				$folder = $userFolder->get(self::FOLDER_NAME);
				if (!$folder instanceof Folder) {
					throw new Exception('Cannot hand over contact photos of user ' . $userId . ': ' . self::FOLDER_NAME . ' is not a folder');
				}
			} catch (NotFoundException) {
				$folder = $userFolder->newFolder(self::FOLDER_NAME);
			}
			if (!$folder->nodeExists('.nomedia')) {
				$folder->newFile('.nomedia', '');
			}
		} catch (\Throwable $e) {
			if ($e instanceof Exception) {
				throw $e;
			}
			throw new Exception('Could not create the folder to hand over contact photos of user ' . $userId, 0, $e);
		}
		return $folder;
	}

	private function clearFolder(Folder $folder): void {
		try {
			$nodes = $folder->getDirectoryListing();
		} catch (NotFoundException $e) {
			return;
		}
		foreach ($nodes as $node) {
			if ($node->getName() !== '.nomedia') {
				$this->deleteNode($node);
			}
		}
	}

	/**
	 * @param array<array-key, mixed> $fileIds
	 */
	private function deleteFiles(string $userId, array $fileIds): void {
		foreach ($fileIds as $fileId) {
			if (!is_numeric($fileId)) {
				continue;
			}
			$file = $this->findFile($userId, (int)$fileId);
			if ($file !== null) {
				$this->deleteNode($file);
			}
		}
	}

	private function findFile(string $userId, int $fileId): ?File {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not look up handed over contact photo ' . $fileId . ' of user ' . $userId, ['exception' => $e]);
			return null;
		}
		// Never touch a file of the user that is not one of the photos handed over
		if (!$node instanceof File || !self::isHandOverNode($node)) {
			return null;
		}
		return $node;
	}

	private function deleteNode(Node $node): void {
		try {
			$node->delete();
		} catch (\Throwable $e) {
			$this->logger->warning('Could not delete handed over contact photo ' . $node->getPath(), ['exception' => $e]);
		}
	}
}
