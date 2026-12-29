<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Dav\Faces;

use OCA\Recognize\Db\FaceCluster;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetection;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\Files\IRootFolder;
use OCP\IPreview;
use OCP\ITagManager;
use OCP\IUser;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICollection;
use Sabre\DAV\IMoveTarget;
use Sabre\DAV\INode;

final class FaceRoot implements ICollection, IMoveTarget {
	use ChildCountTrait {
		getChildCount as private countAccessibleChildren;
	}

	private FaceClusterMapper $clusterMapper;
	private FaceCluster $cluster;
	private IUser $user;
	private FaceDetectionMapper $detectionMapper;
	private IRootFolder $rootFolder;
	private ITagManager $tagManager;
	private IPreview $previewManager;
	/**
	 * @var \OCA\Recognize\Dav\Faces\FacePhoto[]
	 */
	private array $children = [];
	private bool $childrenLoaded = false;
	private ?int $detectionCount = null;
	private ?string $previewImage = null;

	public function __construct(FaceClusterMapper $clusterMapper, FaceCluster $cluster, IUser $user, FaceDetectionMapper $detectionMapper, IRootFolder $rootFolder, ITagManager $tagManager, IPreview $previewManager, ?int $detectionCount = null) {
		$this->clusterMapper = $clusterMapper;
		$this->cluster = $cluster;
		$this->user = $user;
		$this->detectionMapper = $detectionMapper;
		$this->rootFolder = $rootFolder;
		$this->tagManager = $tagManager;
		$this->previewManager = $previewManager;
		$this->detectionCount = $detectionCount;
	}

	public function getCluster(): FaceCluster {
		return $this->cluster;
	}

	/**
	 * @inheritDoc
	 */
	public function getName(): string {
		return $this->cluster->getTitle() !== '' ? $this->cluster->getTitle() : ''.$this->cluster->getId();
	}

	/**
	 * @inheritDoc
	 */
	public function setName($name): void {
		try {
			$this->clusterMapper->findByUserAndTitle($this->user->getUID(), basename($name));
			throw new Forbidden('Not allowed to create duplicate names');
		} catch (DoesNotExistException $e) {
			// pass
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw $e;
		}
		$this->cluster->setTitle(basename($name));
		$this->clusterMapper->update($this->cluster);
	}

	/**
	 * @inheritDoc
	 */
	public function createDirectory($name): never {
		throw new Forbidden('Not allowed to create directories in this folder');
	}

	/**
	 * @inheritDoc
	 */
	public function createFile($name, $data = null): never {
		throw new Forbidden('Not allowed to create files in this folder');
	}

	/**
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function getChildren(): array {
		if (!$this->childrenLoaded) {
			// Without face vectors: listing a person with thousands of
			// detections must not drag every embedding through PHP.
			$detections = $this->detectionMapper->findByClusterIdWithoutFaceVector($this->cluster->getId());
			$userFolder = $this->rootFolder->getUserFolder($this->user->getUID());
			$this->children = [];
			foreach ($detections as $detection) {
				// Resolve the node once here (permission-checked through the
				// user folder) and hand it to the FacePhoto, instead of
				// looking it up again for every property of every child.
				$node = $this->findReadableFile($userFolder, $detection->getFileId());
				if ($node === null) {
					continue;
				}
				$this->children[] = new FacePhoto($this->detectionMapper, $detection, $userFolder, $this->tagManager, $this->previewManager, $node);
			}
			$this->childrenLoaded = true;
		}
		return $this->children;
	}

	public function getChild($name): FacePhoto {
		if ($this->childrenLoaded) {
			foreach ($this->children as $child) {
				if ($child->getName() === $name) {
					return $child;
				}
			}
			throw new NotFound("$name not found");
		}
		[$detectionId,] = explode('-', $name);
		try {
			$detection = $this->detectionMapper->find((int)$detectionId);
		} catch (DoesNotExistException $e) {
			throw new NotFound();
		}
		if ($detection->getUserId() !== $this->user->getUID() || $detection->getClusterId() !== $this->cluster->getId()) {
			throw new NotFound();
		}
		$userFolder = $this->rootFolder->getUserFolder($this->user->getUID());
		$node = $this->findReadableFile($userFolder, $detection->getFileId());
		if ($node === null) {
			throw new NotFound();
		}
		return new FacePhoto($this->detectionMapper, $detection, $userFolder, $this->tagManager, $this->previewManager, $node);
	}

	public function childExists($name): bool {
		try {
			$this->getChild($name);
			return true;
		} catch (NotFound $e) {
			return false;
		}
	}

	public function moveInto($targetName, $sourcePath, INode $sourceNode) {
		if ($sourceNode instanceof FacePhoto) {
			if ($sourceNode->getFaceDetection()->getUserId() !== $this->user->getUID()) {
				throw new Forbidden('Not allowed to move face detections of other users');
			}
			$sourceNode->getFaceDetection()->setClusterId($this->cluster->getId());
			$this->detectionMapper->update($sourceNode->getFaceDetection());
			// A new detection may be a better preview than the stored one;
			// clear the reference so the next read picks the best face again.
			if ($this->cluster->getPreviewDetectionId() !== null) {
				$this->cluster->setPreviewDetectionId(null);
				$this->clusterMapper->update($this->cluster);
			}
			$this->detectionMapper->invalidatePreviewDetectionCache($this->cluster->getId());
			$this->previewImage = null;
			$this->childrenLoaded = false;
			$this->detectionCount = null;
			return true;
		}
		throw new Forbidden('Not a photo with a detected face, you can only move photos from the faces collection or the unassigned-faces here');
	}

	/**
	 * @inheritDoc
	 * @throws \OCP\DB\Exception
	 */
	public function delete(): void {
		$this->clusterMapper->delete($this->cluster);
	}

	/**
	 * @inheritDoc
	 */
	public function getLastModified() : int {
		return 0;
	}

	/**
	 * Number of children for the nbItems DAV property. FacesHome preloads
	 * the counts of all persons in the overview in one grouped query; when
	 * no preloaded count is available (single person lookup), fall back to
	 * the permission-checked count from ChildCountTrait.
	 */
	public function getChildCount(): int {
		if ($this->detectionCount !== null) {
			return $this->detectionCount;
		}
		return $this->countAccessibleChildren();
	}

	/**
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	protected function getChildFileIds(): array {
		return $this->detectionMapper->findFileIdsByClusterId($this->cluster->getId());
	}

	/**
	 * @throws \OCP\Files\NotPermittedException
	 */
	protected function getChildUserFolder(): \OCP\Files\Folder {
		return $this->rootFolder->getUserFolder($this->user->getUID());
	}

	public function getPreviewImage() : string {
		if ($this->previewImage === null) {
			$detection = $this->findPreviewDetection();
			$this->previewImage = json_encode([
				'fileid' => $detection->getFileId(),
				'detection' => $detection->toArray()
			], \JSON_THROW_ON_ERROR);
		}
		return $this->previewImage;
	}

	/**
	 * The detection to show as this person's preview image. A stored
	 * reference (preview_detection_id on the cluster) is reused when it
	 * still points to a detection of this cluster; otherwise the best
	 * detection is selected and stored. That makes deletion/moves of the
	 * referenced detection self-healing: it either no longer exists or no
	 * longer belongs to the cluster, and the selection falls back to
	 * recomputing.
	 *
	 * @throws \OCP\DB\Exception
	 */
	private function findPreviewDetection(): FaceDetection {
		$previewDetectionId = $this->cluster->getPreviewDetectionId();
		if ($previewDetectionId !== null) {
			try {
				// Without the face vector: the preview only needs ids/geometry.
				$detection = $this->detectionMapper->findWithoutFaceVector($previewDetectionId);
				if ($detection->getClusterId() === $this->cluster->getId()) {
					return $detection;
				}
			} catch (DoesNotExistException $e) {
				// Referenced detection was deleted; recompute below.
			}
			// The memoized selection of this request may still hold the
			// stale detection; drop it so the recomputation is fresh.
			$this->detectionMapper->invalidatePreviewDetectionCache($this->cluster->getId());
		}

		$detection = $this->detectionMapper->findDetectionForPreviewImageByClusterId($this->cluster->getId());
		$this->cluster->setPreviewDetectionId($detection->getId());
		$this->clusterMapper->update($this->cluster);
		return $detection;
	}
}
