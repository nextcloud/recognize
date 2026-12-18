<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OC\Files\Cache\CacheQueryBuilder;
use OCA\Recognize\Classifiers\Audio\MusicnnClassifier;
use OCA\Recognize\Classifiers\Images\ClusteringFaceClassifier;
use OCA\Recognize\Classifiers\Images\ImagenetClassifier;
use OCA\Recognize\Classifiers\Images\LandmarksClassifier;
use OCA\Recognize\Classifiers\Video\MovinetClassifier;
use OCA\Recognize\Constants;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\IMimeTypeLoader;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\IDBConnection;

final class StorageService {
	public const ALLOWED_MOUNT_TYPES = [
		'OC\Files\Mount\LocalHomeMountProvider',
		'OC\Files\Mount\ObjectHomeMountProvider',
		'OCA\Files_External\Config\ConfigAdapter',
		'OCA\GroupFolders\Mount\MountProvider'
	];

	public const HOME_MOUNT_TYPES = [
		'OC\Files\Mount\LocalHomeMountProvider',
		'OC\Files\Mount\ObjectHomeMountProvider',
	];

	public function __construct(
		private IDBConnection $db,
		private Logger $logger,
		private IgnoreService $ignoreService,
		private IMimeTypeLoader $mimeTypes,
		private IFilesMetadataManager $metadataManager,
		private IFileAccess $fileAccess,
	) {
	}

	/**
	 * Build the LIKE prefix pattern that excludes a directory subtree.
	 * Literal %, _ and \ in folder names are escaped (backslash is the
	 * default LIKE escape character on MySQL/MariaDB and PostgreSQL).
	 */
	private static function ignorePathLikePattern(string $path): string {
		if ($path === '') {
			return '%';
		}
		return self::escapeLikeWildcards($path) . '/%';
	}

	private static function escapeLikeWildcards(string $value): string {
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
	}

	/**
	 * Match a path that does not match the given LIKE pattern. Wrap iLike() in
	 * NOT() instead of using notLike()/notILike(): on SQLite and Oracle the
	 * server only appends ESCAPE '\\' for like()/iLike(), so the escaped
	 * wildcards would otherwise be treated as literal backslashes there.
	 */
	private static function doesNotMatchPathPattern(IQueryBuilder $qb, string $pattern): IQueryFunction {
		return $qb->createFunction('NOT (' . $qb->expr()->iLike('path', $qb->createNamedParameter($pattern)) . ')');
	}

	/**
	 * LIKE patterns matching paths inside (or directly under) a folder with the
	 * given name at any depth, without listing every matching directory.
	 *
	 * @return list<string>
	 */
	public static function excludedFolderLikePatterns(string $name): array {
		$escaped = self::escapeLikeWildcards($name);
		return ['%/' . $escaped . '/%', $escaped . '/%'];
	}

	/**
	 * @return \Generator<array{root_id: int, override_root: int, storage_id: int}>
	 * @throws \OCP\DB\Exception
	 */
	public function getMounts(): \Generator {
		foreach ($this->fileAccess->getDistinctMounts(self::ALLOWED_MOUNT_TYPES) as $mount) {
			yield [
				'storage_id' => $mount['storage_id'],
				'root_id' => $mount['root_id'],
				'override_root' => $mount['overridden_root'],
			];
		}
	}

	/**
	 * @param int $storageId
	 * @param int $rootId
	 * @param array $models
	 * @param int $lastFileId
	 * @param int $maxResults
	 * @return \Generator<int,array{fileid:int, image:bool, video:bool, audio:bool},mixed,void>
	 * @psalm-suppress MixedReturnStatement the CacheQueryBuilder expr() chain is untyped in the stubs
	 */
	public function getFilesInMount(int $storageId, int $rootId, array $models, int $lastFileId = 0, int $maxResults = 100) : \Generator {
		$qb = new CacheQueryBuilder($this->db->getQueryBuilder(), $this->metadataManager);
		try {
			$result = $qb->selectFileCache()
				->andWhere($qb->expr()->eq('filecache.fileid', $qb->createNamedParameter($rootId, IQueryBuilder::PARAM_INT)))
				->executeQuery();
			/** @var array{path:string}|false $root */
			$root = $result->fetch();
			$result->closeCursor();
		} catch (Exception $e) {
			$this->logger->error('Could not fetch storage root', ['exception' => $e]);
			return;
		}

		if ($root === false) {
			$this->logger->error('Could not fetch storage root');
			return;
		}

		try {
			$ignorePathsAll = $this->ignoreService->getIgnoredDirectories($storageId, Constants::IGNORE_MARKERS_ALL);
			$ignorePathsImage = $this->ignoreService->getIgnoredDirectories($storageId, Constants::IGNORE_MARKERS_IMAGE);
			$ignorePathsVideo = $this->ignoreService->getIgnoredDirectories($storageId, Constants::IGNORE_MARKERS_VIDEO);
			$ignorePathsAudio = $this->ignoreService->getIgnoredDirectories($storageId, Constants::IGNORE_MARKERS_AUDIO);
		} catch (Exception $e) {
			$this->logger->error('Could not fetch ignore files', ['exception' => $e]);
			return;
		}

		$imageTypes = array_map(fn ($mimeType) => $this->mimeTypes->getId($mimeType), Constants::IMAGE_FORMATS);
		$videoTypes = array_map(fn ($mimeType) => $this->mimeTypes->getId($mimeType), Constants::VIDEO_FORMATS);
		$audioTypes = array_map(fn ($mimeType) => $this->mimeTypes->getId($mimeType), Constants::AUDIO_FORMATS);

		$qb = new CacheQueryBuilder($this->db->getQueryBuilder(), $this->metadataManager);
		$ignoreFileidsExpr = [];
		if (count(array_intersect([ClusteringFaceClassifier::MODEL_NAME, ImagenetClassifier::MODEL_NAME, LandmarksClassifier::MODEL_NAME], $models)) > 0) {
			$expr = array_map(fn (string $path): IQueryFunction => self::doesNotMatchPathPattern($qb, self::ignorePathLikePattern($path)), $ignorePathsImage);
			$ignoreFileidsExpr[] = $qb->expr()->andX($qb->expr()->in('mimetype', $qb->createNamedParameter($imageTypes, IQueryBuilder::PARAM_INT_ARRAY)), ...$expr);
		}
		if (in_array(MovinetClassifier::MODEL_NAME, $models)) {
			$expr = array_map(fn (string $path): IQueryFunction => self::doesNotMatchPathPattern($qb, self::ignorePathLikePattern($path)), $ignorePathsVideo);
			$ignoreFileidsExpr[] = $qb->expr()->andX($qb->expr()->in('mimetype', $qb->createNamedParameter($videoTypes, IQueryBuilder::PARAM_INT_ARRAY)), ...$expr);
		}
		if (in_array(MusicnnClassifier::MODEL_NAME, $models)) {
			$expr = array_map(fn (string $path): IQueryFunction => self::doesNotMatchPathPattern($qb, self::ignorePathLikePattern($path)), $ignorePathsAudio);
			$ignoreFileidsExpr[] = $qb->expr()->andX($qb->expr()->in('mimetype', $qb->createNamedParameter($audioTypes, IQueryBuilder::PARAM_INT_ARRAY)), ...$expr);
		}
		if (count($ignoreFileidsExpr) === 0) {
			return;
		}

		try {
			$path = $root['path'] === '' ? '' :  $root['path'] . '/';
			// Excluded folders (#1385) apply to every classifier. Match them by
			// name segment instead of listing every directory, so excluding a
			// common folder name (e.g. @eaDir on Synology) does not blow up the
			// number of query parameters.
			$ignoreExprAll = array_map(fn (string $path): IQueryFunction => self::doesNotMatchPathPattern($qb, self::ignorePathLikePattern($path)), $ignorePathsAll);
			foreach ($this->ignoreService->getExcludedFolderNames() as $excludedName) {
				foreach (self::excludedFolderLikePatterns($excludedName) as $pattern) {
					$ignoreExprAll[] = self::doesNotMatchPathPattern($qb, $pattern);
				}
			}

			$qb->selectFileCache()
				->whereStorageId($storageId)
				->andWhere($qb->expr()->like('path', $qb->createNamedParameter($path . '%')))
				->andWhere($qb->expr()->eq('storage', $qb->createNamedParameter($storageId)))
				->andWhere($qb->expr()->gt('filecache.fileid', $qb->createNamedParameter($lastFileId)))
				->andWhere($qb->expr()->orX(...$ignoreFileidsExpr));
			if (count($ignoreExprAll) > 0) {
				$qb->andWhere($qb->expr()->andX(...$ignoreExprAll));
			}
			if ($maxResults !== 0) {
				$qb->setMaxResults($maxResults);
			}
			$files = $qb->orderBy('filecache.fileid', 'ASC')
				->executeQuery();
		} catch (Exception $e) {
			$this->logger->error('Could not fetch files', ['exception' => $e]);
			return;
		}

		while (
			/** @var array */
			$file = $files->fetch()
		) {
			yield [
				'fileid' => (int) $file['fileid'],
				'image' => in_array((int) $file['mimetype'], $imageTypes),
				'video' => in_array((int) $file['mimetype'], $videoTypes),
				'audio' => in_array((int) $file['mimetype'], $audioTypes),
			];
		}

		$files->closeCursor();
	}
}
