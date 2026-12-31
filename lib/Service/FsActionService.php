<?php

namespace OCA\Recognize\Service;

use OC\Files\SetupManager;
use OC\User\NoUserException;
use OCA\Recognize\BackgroundJobs\ClusterFacesJob;
use OCA\Recognize\Classifiers\Audio\MusicnnClassifier;
use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Classifiers\Images\ImagenetClassifier;
use OCA\Recognize\Classifiers\Video\MovinetClassifier;
use OCA\Recognize\Constants;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCA\Recognize\Db\FsAccessUpdate;
use OCA\Recognize\Db\FsActionMapper;
use OCA\Recognize\Db\FsCreation;
use OCA\Recognize\Db\FsDeletion;
use OCA\Recognize\Db\FsMove;
use OCA\Recognize\Db\QueueFile;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Psr\Log\LoggerInterface;

final class FsActionService {
	private const QUEUE_FLUSH_THRESHOLD = 1000;

	public const BATCH_SIZE = 1000;

	public function __construct(
		private FsActionMapper      $fsActionMapper,
		private LoggerInterface     $logger,
		private StorageService      $storageService,
		private IUserMountCache     $userMountCache,
		private IJobList            $jobList,
		private FaceDetectionMapper $faceDetectionMapper,
		private IRootFolder         $rootFolder,
		private QueueService        $queue,
		private IgnoreService       $ignoreService,
	) {
	}

	/**
	 * @param class-string<FsCreation|FsDeletion|FsMove|FsAccessUpdate> $className
	 */
	public function processActionsByClassAndStorageId(string $className, int $storageId): void {
		try {
			$actions = $this->fsActionMapper->findByStorageId($className, $storageId, self::BATCH_SIZE);
		} catch (Exception|\Exception $e) {
			$this->logger->error('Failed to retrieve access actions: ' . $e->getMessage(), ['exception' => $e]);
			return;
		}
		$this->processActions($actions);
	}

	/**
	 * @param class-string<FsCreation|FsDeletion|FsMove|FsAccessUpdate> $className
	 */
	public function processActionsByClass(string $className): void {
		try {
			$actions = $this->fsActionMapper->find($className, self::BATCH_SIZE);
		} catch (Exception|\Exception $e) {
			$this->logger->error('Failed to retrieve access actions: ' . $e->getMessage(), ['exception' => $e]);
			return;
		}
		$this->processActions($actions);
	}

	/**
	 * @param array<FsCreation|FsDeletion|FsMove|FsAccessUpdate> $actions
	 */
	public function processActions(array $actions): void {
		// The mount tables are read repeatedly while processing a batch, so refresh them
		// once here rather than on every lookup.
		$this->userMountCache->clear();
		$lastUserId = null;
		foreach ($actions as $action) {
			switch ($action::class) {
				case FsCreation::class:
					$this->logger->debug('Processing FsCreation action for storageId ' . $action->getStorageId() . ' and rootId ' . $action->getRootId());
					// Tear down to avoid memory leaks and OOMs
					// The fs event table is sorted by user ID, so we only need to tear down when the user ID changes
					$actionUserId = $action->getUserId();
					if ($actionUserId !== $lastUserId) {
						$lastUserId = $actionUserId;
						$setupManager = \OCP\Server::get(SetupManager::class);
						$setupManager->tearDown();
					}
					try {
						$rootNode = $this->rootFolder->getUserFolder($actionUserId)->getFirstNodeById($action->getRootId());
					} catch (NotPermittedException|NoUserException $e) {
						$this->logger->warning('Failed to find root node for creation action: ' . $e->getMessage(), ['exception' => $e]);
						break;
					}
					if ($rootNode === null) {
						$this->logger->info('Failed to find root node for creation action', ['nodeId' => $action->getRootId(), 'storageId' => $action->getStorageId()]);
						break;
					}
					try {
						$this->onCreation($rootNode); // todo add mimetypes filter here
					} catch (InvalidPathException $e) {
						$this->logger->warning('Failed to process creation action: ' . $e->getMessage() . ' Continuing.', ['exception' => $e]);
					}
					break;

				case FsDeletion::class:
					$this->logger->debug('Processing FsDeletion action for nodeId ' . $action->getNodeId());
					$this->onDeletion($action->getNodeId()); // todo add mimetypes filter here
					break;
				case FsAccessUpdate::class:
					$this->logger->debug('Processing FsAccessUpdate action for storageId ' . $action->getStorageId() . ' and rootId ' . $action->getRootId());
					try {
						$this->onAccessUpdate($action->getStorageId(), $action->getRootId());
					} catch (Exception|InvalidPathException|NotFoundException $e) {
						$this->logger->warning('Failed to process access update action: ' . $e->getMessage() . ' Continuing.', ['exception' => $e]);
					}
					break;
				case FsMove::class:
					$this->logger->debug('Processing FsMove action for nodeId ' . $action->getNodeId());
					$node = $this->rootFolder->getFirstNodeById($action->getNodeId());
					if ($node === null) {
						$this->logger->info('Failed to find root node for move action', ['nodeId' => $action->getNodeId()]);
						break;
					}
					try {
						$this->onMove($node);
					} catch (Exception|InvalidPathException|NotFoundException $e) {
						$this->logger->warning('Failed to process move action: ' . $e->getMessage() . ' Continuing.', ['exception' => $e]);
					}
					break;
				default:
					$this->logger->error('Failed to process action: Unknown action type ' . $action::class);
					break;
			}

			try {
				$this->fsActionMapper->delete($action);
			} catch (Exception $e) {
				$this->logger->error('Failed to delete access action: ' . $e->getMessage(), ['exception' => $e]);
			}
		}
	}


	/**
	 * @param int $nodeId
	 * @return list<string>
	 */
	private function getUsersWithFileAccess(int $nodeId): array {
		$mountInfos = $this->userMountCache->getMountsForFileId($nodeId);
		$userIds = array_map(static function (ICachedMountInfo $mountInfo) {
			return $mountInfo->getUser()->getUID();
		}, $mountInfos);

		return array_values(array_unique($userIds));
	}

	/**
	 * @throws NotFoundException
	 * @throws InvalidPathException
	 * @throws Exception
	 */
	private function onAccessUpdate(int $storageId, int $rootId): void {
		$files = $this->storageService->getFilesInMount($storageId, $rootId, [ClusteringFaceClassifier::MODEL_NAME], 0, 0);
		$userIdsToScheduleClustering = [];
		foreach ($files as $fileInfo) {
			$this->syncDetectionsForFile($fileInfo['fileid'], $userIdsToScheduleClustering);
		}
		foreach (array_keys($userIdsToScheduleClustering) as $userId) {
			$this->jobList->add(ClusterFacesJob::class, ['userId' => (string)$userId]);
		}
	}

	/**
	 * Gives every user with access to the file a copy of its face detections and removes
	 * the detections of users who lost access.
	 *
	 * Access is resolved per file rather than taken from an ancestor: a descendant can be
	 * shared directly, in which case it is reachable by users the ancestor is not shared
	 * with, and pruning against the ancestor's list would delete detections they still
	 * have access to.
	 *
	 * @param array<string, true> $userIdsToScheduleClustering
	 * @throws Exception
	 */
	private function syncDetectionsForFile(int $fileId, array &$userIdsToScheduleClustering): void {
		$detectionCountByUser = $this->getDetectionCountByUser($fileId);
		if (count($detectionCountByUser) === 0) {
			// Nothing detected for this file (yet): nothing to copy, nothing to prune
			return;
		}
		$targetUserIds = $this->getUsersWithFileAccess($fileId);
		if (count($targetUserIds) === 0) {
			// No mounts found, e.g. because the file vanished in the meantime: don't treat
			// that as everyone having lost access
			return;
		}
		$sourceUserId = (string)array_key_first($detectionCountByUser);
		foreach ($targetUserIds as $userId) {
			if (isset($detectionCountByUser[$userId])) {
				continue;
			}
			$this->faceDetectionMapper->copyDetectionsForFileFromUserToUser($fileId, $sourceUserId, $userId);
			$userIdsToScheduleClustering[$userId] = true;
		}
		$this->faceDetectionMapper->removeDetectionsForFileFromUsersNotInList($fileId, $targetUserIds);
	}

	/**
	 * How many face detections each user holds for a file, most complete set first.
	 *
	 * The first key is the user to copy detections from when granting access to further
	 * users. The file system owner cannot be used for that: group folder nodes have no
	 * owner when they are resolved outside of a user session, which is the case in the
	 * background jobs that process fs actions. Whoever already holds detections for the
	 * file is both a more reliable and a more direct answer to the question.
	 *
	 * @return array<string, int>
	 * @throws Exception
	 */
	private function getDetectionCountByUser(int $fileId): array {
		$detectionCountByUser = [];
		foreach ($this->faceDetectionMapper->findByFileId($fileId) as $detection) {
			$userId = (string)$detection->getUserId();
			$detectionCountByUser[$userId] = ($detectionCountByUser[$userId] ?? 0) + 1;
		}
		arsort($detectionCountByUser);
		return $detectionCountByUser;
	}

	/**
	 * @throws \OCP\Files\InvalidPathException
	 */
	public function onCreation(Node $node, bool $recurse = true, ?array $mimeTypes = null): void {
		if ($node->getType() === FileInfo::TYPE_FOLDER) {
			if (!$recurse) {
				return;
			}
			// Prune excluded folders instead of walking their whole subtree
			// (e.g. huge .zfs snapshot trees); their files are excluded anyway.
			if ($this->ignoreService->isExcludedFolderPath($node->getInternalPath())) {
				return;
			}
			// For normal inserts we probably get one event per node, but, when removing an ignore file,
			// we only get the folder passed here, so we recurse. The files are
			// collected and queued in batches per model instead of with per-file
			// existence checks and inserts, flushing every QUEUE_FLUSH_THRESHOLD
			// files to keep memory bounded for very large subtrees.
			/** @var array<string,list<QueueFile>> $byModel */
			$byModel = [];
			$collected = 0;
			$flush = function () use (&$byModel, &$collected): void {
				foreach ($byModel as $model => $queueFiles) {
					$this->flushQueueFiles($model, $queueFiles);
				}
				$byModel = [];
				$collected = 0;
			};
			try {
				/** @var Folder $node */
				foreach ($node->getDirectoryListing() as $child) {
					$this->collectQueueFiles($child, $byModel, $collected, $flush);
				}
			} catch (NotFoundException $e) {
				$this->logger->debug($e->getMessage(), ['exception' => $e]);
			}
			$flush();
			return;
		}

		if ($mimeTypes !== null && !in_array($node->getMimetype(), $mimeTypes)) {
			return;
		}

		$queueFile = new QueueFile();
		$storageId = $node->getMountPoint()->getNumericStorageId();
		if ($storageId === null) {
			$this->logger->debug('Storage ID is null for node ' . $node->getId());
			return;
		}
		$queueFile->setStorageId($storageId);
		$queueFile->setRootId($node->getMountPoint()->getStorageRootId());

		if ($this->isFileIgnored($node)) {
			$this->logger->debug('File ignored, skipping: ' . $node->getId());
			return;
		}

		try {
			$queueFile->setFileId($node->getId());
		} catch (InvalidPathException|NotFoundException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			return;
		}

		$queueFile->setUpdate(false);
		try {
			if (in_array($node->getMimetype(), Constants::IMAGE_FORMATS)) {
				$this->queue->insertIntoQueue(ImagenetClassifier::MODEL_NAME, $queueFile);
				$this->queue->insertIntoQueue(ClusteringFaceClassifier::MODEL_NAME, $queueFile);
			}
			if (in_array($node->getMimetype(), Constants::VIDEO_FORMATS)) {
				$this->queue->insertIntoQueue(MovinetClassifier::MODEL_NAME, $queueFile);
			}
			if (in_array($node->getMimetype(), Constants::AUDIO_FORMATS)) {
				$this->queue->insertIntoQueue(MusicnnClassifier::MODEL_NAME, $queueFile);
			}
		} catch (Exception $e) {
			$this->logger->error('Failed to add file to queue', ['exception' => $e]);
			return;
		}
	}

	/**
	 * Collect the queue entries for a folder subtree, grouped by model.
	 * Mirrors the per-file checks of onCreation() for single files.
	 *
	 * @param array<string, list<QueueFile>> $byModel
	 * @param int $collected Number of files collected since the last flush
	 * @param callable(): void $flush
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\InvalidPathException
	 */
	private function collectQueueFiles(Node $node, array &$byModel, int &$collected, callable $flush): void {
		if ($node->getType() === FileInfo::TYPE_FOLDER) {
			if ($this->ignoreService->isExcludedFolderPath($node->getInternalPath())) {
				return;
			}
			try {
				/** @var Folder $node */
				foreach ($node->getDirectoryListing() as $child) {
					$this->collectQueueFiles($child, $byModel, $collected, $flush);
				}
			} catch (NotFoundException $e) {
				$this->logger->debug($e->getMessage(), ['exception' => $e]);
			}
			return;
		}

		$storageId = $node->getMountPoint()->getNumericStorageId();
		if ($storageId === null) {
			$this->logger->debug('Storage ID is null for node ' . $node->getId());
			return;
		}

		if ($this->isFileIgnored($node)) {
			$this->logger->debug('File ignored, skipping: ' . $node->getId());
			return;
		}

		$queueFile = new QueueFile();
		$queueFile->setStorageId($storageId);
		$queueFile->setRootId($node->getMountPoint()->getStorageRootId());
		try {
			$queueFile->setFileId($node->getId());
		} catch (InvalidPathException|NotFoundException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			return;
		}
		$queueFile->setUpdate(false);

		$queued = false;
		if (in_array($node->getMimetype(), Constants::IMAGE_FORMATS)) {
			$byModel[ImagenetClassifier::MODEL_NAME][] = $queueFile;
			$byModel[ClusteringFaceClassifier::MODEL_NAME][] = $queueFile;
			$queued = true;
		}
		if (in_array($node->getMimetype(), Constants::VIDEO_FORMATS)) {
			$byModel[MovinetClassifier::MODEL_NAME][] = $queueFile;
			$queued = true;
		}
		if (in_array($node->getMimetype(), Constants::AUDIO_FORMATS)) {
			$byModel[MusicnnClassifier::MODEL_NAME][] = $queueFile;
			$queued = true;
		}
		if ($queued) {
			$collected++;
			if ($collected >= self::QUEUE_FLUSH_THRESHOLD) {
				$flush();
			}
		}
	}

	/**
	 * @param list<QueueFile> $queueFiles
	 */
	private function flushQueueFiles(string $model, array $queueFiles): void {
		if ($queueFiles === []) {
			return;
		}
		try {
			$this->queue->insertIntoQueueBatch($model, $queueFiles);
		} catch (Exception $e) {
			$count = count($queueFiles);
			$this->logger->error('Failed to add ' . $count . ' files to queue for model ' . $model, [
				'exception' => $e,
				'model' => $model,
				'count' => $count,
			]);
		}
	}

	/**
	 * @param \OCP\Files\Node $node
	 * @return bool
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\InvalidPathException
	 * @throws \OCP\Files\NotFoundException
	 */
	public function isFileIgnored(Node $node) : bool {
		$ignoreMarkers = [];
		$mimeType = $node->getMimetype();
		$storageId = $node->getMountPoint()->getNumericStorageId();

		if ($storageId === null) {
			return true;
		}

		if (in_array($mimeType, Constants::IMAGE_FORMATS)) {
			$ignoreMarkers = array_merge($ignoreMarkers, Constants::IGNORE_MARKERS_IMAGE);
		}
		if (in_array($mimeType, Constants::VIDEO_FORMATS)) {
			$ignoreMarkers = array_merge($ignoreMarkers, Constants::IGNORE_MARKERS_VIDEO);
		}
		if (in_array($mimeType, Constants::AUDIO_FORMATS)) {
			$ignoreMarkers = array_merge($ignoreMarkers, Constants::IGNORE_MARKERS_AUDIO);
		}

		if (count($ignoreMarkers) === 0) {
			return true;
		}

		$ignoreMarkers = array_merge($ignoreMarkers, Constants::IGNORE_MARKERS_ALL);
		$ignoredPaths = $this->ignoreService->getIgnoredDirectories($storageId, $ignoreMarkers);


		$internalPath = $node->getInternalPath();
		return $this->ignoreService->isPathIgnored($internalPath, $ignoredPaths)
			|| $this->ignoreService->isExcludedFolderPath($internalPath);
	}

	public function onDeletion(int $nodeId, ?array $mimeTypes = null): void {
		// Try Deleting possibly existing face detections
		try {
			/**
			 * @var \OCA\Recognize\Db\FaceDetection[] $faceDetections
			 */
			$faceDetections = $this->faceDetectionMapper->findByFileId($nodeId);
			foreach ($faceDetections as $detection) {
				$this->logger->debug('Delete face detection ' . $detection->getId());
				$this->faceDetectionMapper->delete($detection);
			}
		} catch (Exception $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
		}

		// Try removing file from possibly existing queue entries
		try {
			$this->queue->removeFileFromAllQueues($nodeId);
		} catch (Exception $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
		}
	}

	/**
	 * @throws Exception|InvalidPathException|NotFoundException
	 */
	private function onMove(Node $node): void {
		$userIdsToScheduleClustering = [];
		$this->moveNode($node, $userIdsToScheduleClustering);
		foreach (array_keys($userIdsToScheduleClustering) as $userId) {
			$this->jobList->add(ClusterFacesJob::class, ['userId' => (string)$userId]);
		}
	}

	/**
	 * @param array<string, true> $userIdsToScheduleClustering
	 * @throws Exception|InvalidPathException|NotFoundException
	 */
	private function moveNode(Node $node, array &$userIdsToScheduleClustering): void {
		if ($node instanceof Folder) {
			foreach ($node->getDirectoryListing() as $n) {
				// Recurse into subfolders: we only get a rename event for the top node,
				// so the whole subtree has to be walked here.
				if ($n->getType() !== FileInfo::TYPE_FOLDER && !in_array($n->getMimetype(), Constants::IMAGE_FORMATS)) {
					continue;
				}
				try {
					$this->moveNode($n, $userIdsToScheduleClustering);
				} catch (NotFoundException|Exception|InvalidPathException $e) {
					// Per child, so one unreadable node doesn't abandon the rest of the subtree:
					// the action row is deleted either way, so skipped files are never retried.
					$this->logger->warning('Failed to process move for node ' . $n->getId(), ['exception' => $e]);
				}
			}
			return;
		}
		$this->syncDetectionsForFile($node->getId(), $userIdsToScheduleClustering);
	}
}
