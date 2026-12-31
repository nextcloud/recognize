<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Hooks;

use OCA\Recognize\Constants;
use OCA\Recognize\Db\FsActionMapper;
use OCA\Recognize\Service\IgnoreService;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Cache\CacheEntryInsertedEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\NodeRemovedFromCache;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<Event>
 */
final class FileListener implements IEventListener {
	private ?bool $movingFromIgnoredTerritory;
	private ?array $movingDirFromIgnoredTerritory;

	public function __construct(
		private LoggerInterface     $logger,
		private IgnoreService       $ignoreService,
		private IRootFolder         $rootFolder,
		private FsActionMapper      $fsActionMapper,
	) {
		$this->movingFromIgnoredTerritory = null;
		$this->movingDirFromIgnoredTerritory = null;
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof \OCP\Files\Config\Event\UserMountAddedEvent) {
				// Asynchronous, because we potentially recurse and this event needs to be handled fast
				$this->onAccessUpdate($event->mountPoint->getStorageId(), $event->mountPoint->getRootId());
			}

			if ($event instanceof \OCP\Files\Config\Event\UserMountRemovedEvent) {
				// Asynchronous, because we potentially recurse and this event needs to be handled fast
				$this->onAccessUpdate($event->mountPoint->getStorageId(), $event->mountPoint->getRootId());
			}
			
			if ($event instanceof BeforeNodeRenamedEvent) {
				$this->movingFromIgnoredTerritory = null;
				$this->movingDirFromIgnoredTerritory = [];
				if (in_array($event->getSource()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($event->getSource());
					return;
				}
				// We try to remember whether the source node is in ignored territory
				// because after moving isIgnored doesn't work anymore :(
				if ($event->getSource()->getType() !== FileInfo::TYPE_FOLDER) {
					if ($this->isFileIgnored($event->getSource())) {
						$this->movingFromIgnoredTerritory = true;
					} else {
						$this->movingFromIgnoredTerritory = false;
					}
				} else {
					// The marker directories may have moved with the folder; make
					// sure the cache reflects the state before the rename.
					$this->resetIgnoreCache($event->getSource());
					$this->movingDirFromIgnoredTerritory = $this->getDirIgnores($event->getSource());
				}
				return;
			}
			if ($event instanceof NodeRenamedEvent) {
				if (in_array($event->getSource()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true) &&
					in_array($event->getTarget()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($event->getTarget());
					$this->postInsert($event->getSource()->getParent());
					$this->postDelete($event->getTarget()->getParent());
					return;
				}

				if (in_array($event->getSource()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true) &&
					!in_array($event->getTarget()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->postInsert($event->getSource()->getParent());
					return;
				}

				if (!in_array($event->getSource()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true) &&
					in_array($event->getTarget()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($event->getTarget());
					$this->postDelete($event->getTarget()->getParent());
					return;
				}
				if ($event->getTarget()->getType() !== FileInfo::TYPE_FOLDER) {
					if ($this->movingFromIgnoredTerritory) {
						if ($this->isFileIgnored($event->getTarget())) {
							return;
						}
						$this->postInsert($event->getTarget());
						return;
					}
					if ($this->isFileIgnored($event->getTarget())) {
						$this->postDelete($event->getTarget());
						return;
					}
				} else {
					// A folder rename never invalidated the cached ignore paths; clear
					// it so a moved folder with its own .nomedia marker is still
					// recognised under the new path (#1204).
					$this->resetIgnoreCache($event->getTarget());
					if ($this->movingDirFromIgnoredTerritory !== null && count($this->movingDirFromIgnoredTerritory) !== 0) {
						$oldIgnores = $this->movingDirFromIgnoredTerritory;
						$newIgnores = $this->getDirIgnores($event->getTarget());
						$diff1 = array_diff($newIgnores, $oldIgnores);
						$diff2 = array_diff($oldIgnores, $newIgnores);
						if (count($diff1) !== 0 || count($diff2) !== 0) {
							if (count($diff1) !== 0) {
								$this->postDelete($event->getTarget(), true, $diff1);
							}
							if (count($diff2) !== 0) {
								$this->postInsert($event->getTarget(), true, $diff2);
							}
						}
						return;
					}
					$ignoredMimeTypes = $this->getDirIgnores($event->getTarget());
					if (!empty($ignoredMimeTypes)) {
						$this->postDelete($event->getTarget(), true, $ignoredMimeTypes);
						return;
					}
				}
				$this->postRename($event->getTarget());
				return;
			}
			if ($event instanceof BeforeNodeDeletedEvent) {
				$this->postDelete($event->getNode());
				return;
			}
			if ($event instanceof NodeDeletedEvent) {
				if (in_array($event->getNode()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($event->getNode());
					$this->postInsert($event->getNode()->getParent());
					return;
				}
			}
			if ($event instanceof NodeCreatedEvent) {
				if (in_array($event->getNode()->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($event->getNode());
					$this->postDelete($event->getNode()->getParent());
					return;
				}
				$this->postInsert($event->getNode(), false);
				return;
			}
			if ($event instanceof CacheEntryInsertedEvent) {
				$node = $this->rootFolder->getFirstNodeById($event->getFileId());
				if ($node === null) {
					return;
				}
				if ($node instanceof Folder) {
					return;
				}
				if (in_array($node->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($node);
					$this->postDelete($node->getParent());
					return;
				}
				$this->postInsert($node);
			}
			if ($event instanceof NodeRemovedFromCache) {
				$cacheEntry = $event->getStorage()->getCache()->get($event->getPath());
				if ($cacheEntry === false) {
					return;
				}
				$node = $this->rootFolder->getFirstNodeById($cacheEntry->getId());
				if ($node === null) {
					return;
				}
				if (in_array($node->getName(), [...Constants::IGNORE_MARKERS_ALL, ...Constants::IGNORE_MARKERS_IMAGE, ...Constants::IGNORE_MARKERS_AUDIO, ...Constants::IGNORE_MARKERS_VIDEO], true)) {
					$this->resetIgnoreCache($node);
					$this->postInsert($node->getParent());
					return;
				}
				$this->postDelete($node);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Error in recognize file listener', ['exception' => $e]);
		}
	}

	public function postDelete(Node $node, bool $recurse = true, ?array $mimeTypes = null): void {
		if ($node->getType() === FileInfo::TYPE_FOLDER) {
			// We have to recurse synchronously here, because the nodes will be gone by the time the deletion action is handled
			if (!$recurse) {
				return;
			}
			try {
				/** @var Folder $node */
				foreach ($node->getDirectoryListing() as $child) {
					$this->postDelete($child, true, $mimeTypes);
				}
			} catch (NotFoundException $e) {
				$this->logger->debug($e->getMessage(), ['exception' => $e]);
			}
			return;
		}

		if ($mimeTypes !== null && !in_array($node->getMimetype(), $mimeTypes)) {
			return;
		}

		$this->fsActionMapper->insertDeletion($node->getMountPoint()->getNumericStorageId(), $node->getId());
	}

	/**
	 * @throws \OCP\Files\InvalidPathException
	 * @throws NotFoundException
	 */
	public function postInsert(Node $node, bool $recurse = true, ?array $mimeTypes = null): void {
		if ($node->getType() !== FileInfo::TYPE_FOLDER && $mimeTypes !== null && !in_array($node->getMimetype(), $mimeTypes)) {
			return;
		}
		$storageId = $node->getMountPoint()->getNumericStorageId();
		if ($storageId === null) {
			return;
		}
		if (preg_match('#^/[^/]*?/files($|/)#', $node->getPath()) !== 1 && preg_match('#^/groupfolders/#', $node->getPath()) !== 1) {
			return;
		}
		if ($this->ignoreService->isExcludedFolderPath($node->getInternalPath())) {
			// Do not create fs_action rows for files in excluded folders
			// (e.g. huge .zfs/.recycle/.eaDir trees); they are discarded later.
			return;
		}
		$owner = $node->getOwner();
		if ($owner === null) {
			$this->logger->info('Node has no owner: ' . $node->getPath() . ' - Ignoring.');
			return;
		}
		$this->fsActionMapper->insertCreation($storageId, $node->getId(), $owner->getUID());
	}

	/**
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws Exception
	 */
	public function postRename(Node $target): void {
		if (preg_match('#^/[^/]*?/files/#', $target->getPath()) !== 1 && preg_match('#^/groupfolders/#', $target->getPath()) !== 1) {
			return;
		}

		// Who has access to the moved node, and to each file below it, is resolved when
		// the move is processed, so the node ID is all that needs to be recorded.
		$this->fsActionMapper->insertMove($target->getId());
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

	/**
	 * @param \OCP\Files\Node $node
	 * @return array
	 * @throws Exception
	 */
	public function getDirIgnores(Node $node) : array {
		$storageId = $node->getMountPoint()->getNumericStorageId();
		if ($storageId === null) {
			return [];
		}

		if ($this->ignoreService->isExcludedFolderPath($node->getInternalPath())) {
			return array_unique(array_merge(Constants::IMAGE_FORMATS, Constants::VIDEO_FORMATS, Constants::AUDIO_FORMATS));
		}

		$ignoredMimeTypes = [];
		foreach ([
			[Constants::IGNORE_MARKERS_IMAGE, Constants::IMAGE_FORMATS],
			[Constants::IGNORE_MARKERS_VIDEO, Constants::VIDEO_FORMATS],
			[Constants::IGNORE_MARKERS_AUDIO, Constants::AUDIO_FORMATS],
			[Constants::IGNORE_MARKERS_ALL, array_merge(Constants::IMAGE_FORMATS, Constants::VIDEO_FORMATS, Constants::AUDIO_FORMATS)],
		] as $iteration) {
			[$ignoreMarkers, $mimeTypes] = $iteration;
			$ignoredPaths = $this->ignoreService->getIgnoredDirectories($storageId, $ignoreMarkers);
			if ($this->ignoreService->isPathIgnored($node->getInternalPath(), $ignoredPaths)) {
				$ignoredMimeTypes = array_unique(array_merge($ignoredMimeTypes, $mimeTypes));
			}
		}

		return $ignoredMimeTypes;
	}

	private function resetIgnoreCache(Node $node) : void {
		$storageId = $node->getMountPoint()->getNumericStorageId();
		if ($storageId === null) {
			return;
		}
		$this->ignoreService->clearCacheForStorage($storageId);
	}

	/**
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	private function onAccessUpdate(int $storageId, int $rootId): void {
		$node = $this->rootFolder->getFirstNodeById($rootId);
		if (!$node || (preg_match('#^/[^/]*?/files($|/)#', $node->getPath()) !== 1 && preg_match('#^/groupfolders/#', $node->getPath()) !== 1)) {
			return;
		}
		$this->fsActionMapper->insertAccessUpdate($storageId, $rootId);
	}
}
