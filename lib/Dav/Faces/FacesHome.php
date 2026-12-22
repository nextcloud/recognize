<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Dav\Faces;

use OCA\Recognize\Db\FaceCluster;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\IRootFolder;
use OCP\IPreview;
use OCP\ITagManager;
use OCP\IUser;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICollection;

final class FacesHome implements ICollection {
	private FaceClusterMapper $faceClusterMapper;
	private IUser $user;
	private FaceDetectionMapper $faceDetectionMapper;
	private IRootFolder $rootFolder;
	/**
	 * @var FaceRoot[]
	 */
	private array $children = [];
	private bool $childrenLoaded = false;
	private ITagManager $tagManager;
	private IPreview $previewManager;

	public function __construct(FaceClusterMapper $faceClusterMapper, IUser $user, FaceDetectionMapper $faceDetectionMapper, IRootFolder $rootFolder, ITagManager $tagManager, IPreview $previewManager) {
		$this->faceClusterMapper = $faceClusterMapper;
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
		return 'faces';
	}

	public function setName($name): never {
		throw new Forbidden('Permission denied to rename this folder');
	}

	public function createDirectory($name) {
		if ($this->childExists(basename($name))) {
			throw new Forbidden('Not allowed to create duplicate names');
		}
		if (preg_match('/^[0-9]+$/', basename($name), $matches) != false) {
			throw new Forbidden('Not allowed to use numbers as names');
		}
		$entity = new FaceCluster();
		$entity->setUserId($this->user->getUID());
		$entity->setTitle(basename($name));
		$this->faceClusterMapper->insert($entity);
	}

	public function createFile($name, $data = null): never {
		throw new Forbidden('Not allowed to create files in this folder');
	}

	public function getChild($name) : FaceRoot {
		if ($this->childrenLoaded) {
			foreach ($this->children as $child) {
				if ($child->getName() === $name) {
					return $child;
				}
			}
			throw new NotFound();
		}
		try {
			$cluster = $this->faceClusterMapper->findByUserAndTitle($this->user->getUID(), $name);
		} catch (DoesNotExistException $e) {
			try {
				$cluster = $this->faceClusterMapper->find((int) $name);
				if ($cluster->getUserId() !== $this->user->getUID()) {
					throw new NotFound();
				}
			} catch (DoesNotExistException $e) {
				throw new NotFound();
			}
		}

		return new FaceRoot($this->faceClusterMapper, $cluster, $this->user, $this->faceDetectionMapper, $this->rootFolder, $this->tagManager, $this->previewManager);
	}

	/**
	 * @return \OCA\Recognize\Dav\Faces\FaceRoot[]
	 * @throws \OCP\DB\Exception
	 */
	public function getChildren(): array {
		if (!$this->childrenLoaded) {
			$this->childrenLoaded = true;
			// findByUserId() only returns clusters with detections (EXISTS),
			// so no per-cluster filter is needed. Counts for the nbItems
			// property come from one grouped query instead of a file-id query
			// and permission checks per detection during the propfind.
			$clusters = $this->faceClusterMapper->findByUserId($this->user->getUID());
			$detectionCounts = $this->faceDetectionMapper->findClusterDetectionCountsByUserId($this->user->getUID());
			$this->children = array_map(function (FaceCluster $cluster) use ($detectionCounts) {
				return new FaceRoot($this->faceClusterMapper, $cluster, $this->user, $this->faceDetectionMapper, $this->rootFolder, $this->tagManager, $this->previewManager, $detectionCounts[$cluster->getId()] ?? 0);
			}, $clusters);
		}
		return $this->children;
	}

	public function childExists($name): bool {
		try {
			$this->getChild($name);
			return true;
		} catch (NotFound $e) {
			return false;
		}
	}

	public function getLastModified(): int {
		return 0;
	}
}
