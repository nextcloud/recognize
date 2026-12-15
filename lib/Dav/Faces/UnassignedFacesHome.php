<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Dav\Faces;

use OCA\Recognize\Db\FaceDetectionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IPreview;
use OCP\ITagManager;
use OCP\IUser;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICollection;

final class UnassignedFacesHome implements ICollection {
	private IUser $user;
	private FaceDetectionMapper $faceDetectionMapper;
	private IRootFolder $rootFolder;
	/** @var list<UnassignedFacePhoto>  */
	private array $children = [];
	private ITagManager $tagManager;
	private IPreview $previewManager;

	public function __construct(IUser $user, FaceDetectionMapper $faceDetectionMapper, IRootFolder $rootFolder, ITagManager $tagManager, IPreview $previewManager) {
		$this->user = $user;
		$this->faceDetectionMapper = $faceDetectionMapper;
		$this->rootFolder = $rootFolder;
		$this->tagManager = $tagManager;
		$this->previewManager = $previewManager;
	}

	public function delete(): never {
		throw new Forbidden();
	}

	public function getName(): string {
		return 'unassigned-faces';
	}

	public function setName($name): never {
		throw new Forbidden('Permission denied to rename this folder');
	}

	public function createDirectory($name): never {
		throw new Forbidden('Not allowed to create directories in this folder');
	}

	public function createFile($name, $data = null): never {
		throw new Forbidden('Not allowed to create files in this folder');
	}

	/**
	 * @throws NotFound
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function getChild($name): UnassignedFacePhoto {
		if (count($this->children) !== 0) {
			foreach ($this->getChildren() as $child) {
				if ($child->getName() === $name) {
					return $child;
				}
			}
			throw new NotFound("$name not found");
		}
		[$detectionId,] = explode('-', $name);
		try {
			$detection = $this->faceDetectionMapper->find((int)$detectionId);
		} catch (DoesNotExistException $e) {
			throw new NotFound();
		}
		if ($detection->getUserId() !== $this->user->getUID() || $detection->getClusterId() !== -1) {
			throw new NotFound();
		}

		return new UnassignedFacePhoto($this->faceDetectionMapper, $detection, $this->rootFolder->getUserFolder($this->user->getUID()), $this->tagManager, $this->previewManager);
	}

	public function childExists($name): bool {
		try {
			$this->getChild($name);
			return true;
		} catch (NotFound $e) {
			return false;
		}
	}

	/**
	 * @return list<UnassignedFacePhoto>
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function getChildren(): array {
		if (count($this->children) !== 0) {
			return $this->children;
		}

		// Without face vectors: see FaceRoot::getChildren().
		$detections = $this->faceDetectionMapper->findRejectedByUserIdWithoutFaceVector($this->user->getUID());
		$userFolder = $this->rootFolder->getUserFolder($this->user->getUID());
		$this->children = [];
		foreach ($detections as $detection) {
			$node = $userFolder->getFirstNodeById($detection->getFileId());
			if ($node === null) {
				continue;
			}
			$this->children[] = new UnassignedFacePhoto(
				$this->faceDetectionMapper,
				$detection,
				$userFolder,
				$this->tagManager,
				$this->previewManager,
				$node instanceof File ? $node : null
			);
		}

		return $this->children;
	}

	/**
	 * Number of children as getChildren() would return them, without
	 * building the UnassignedFacePhoto objects: one light file-id query
	 * plus one permission-checked node lookup per distinct file (through
	 * the user folder, exactly like getChildren()).
	 *
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function getChildCount(): int {
		$fileIds = $this->faceDetectionMapper->findRejectedFileIdsByUserId($this->user->getUID());
		if ($fileIds === []) {
			return 0;
		}
		$userFolder = $this->rootFolder->getUserFolder($this->user->getUID());
		$accessible = [];
		foreach (array_unique($fileIds) as $fileId) {
			if ($userFolder->getFirstNodeById($fileId) !== null) {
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

	public function getLastModified(): int {
		return 0;
	}
}
