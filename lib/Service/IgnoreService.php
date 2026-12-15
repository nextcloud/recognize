<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OC\Files\Cache\CacheQueryBuilder;
use OCA\Recognize\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;

final class IgnoreService {
	private array $inMemoryCache = [];
	private ICache $localCache;
	/** @var list<string>|null */
	private ?array $excludedFolderNames = null;

	public function __construct(
		private IDBConnection $db,
		ICacheFactory $cacheFactory,
		private IFilesMetadataManager $metadataManager,
		private IMimeTypeLoader $mimeTypes,
		private SettingsService $settingsService) {
		$this->localCache = $cacheFactory->createLocal('recognize-ignored-directories');
	}

	/**
	 * Parse the `ignore.excludedFolders` setting into a list of plain folder
	 * names. Entries are comma/newline separated; anything that is not a
	 * single path segment (contains a slash, or is `.`/`..`) is dropped so a
	 * misconfigured value cannot turn into a path pattern.
	 *
	 * @return list<string>
	 */
	public static function parseExcludedFolderNames(string $setting): array {
		$names = [];
		foreach (preg_split('/[,\r\n]+/', $setting) ?: [] as $name) {
			$name = trim($name);
			if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')) {
				continue;
			}
			if (!in_array($name, $names, true)) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * @return list<string>
	 */
	public function getExcludedFolderNames(): array {
		if ($this->excludedFolderNames === null) {
			$this->excludedFolderNames = self::parseExcludedFolderNames($this->settingsService->getSetting('ignore.excludedFolders'));
		}
		return $this->excludedFolderNames;
	}

	/**
	 * Directories (filecache paths) whose folder name is in the configured
	 * exclusion list, on the given storage. Only folders match, never files
	 * that happen to carry an excluded name. The result is merged into the
	 * same prefix exclusions as the marker directories, so it applies
	 * recursively and is filtered in SQL before pagination limits.
	 *
	 * The CacheQueryBuilder chain is untyped in the OCP stubs, hence the
	 * Mixed* suppressions (the same reason getIgnoredDirectories() was
	 * baselined before).
	 *
	 * @return list<string>
	 * @throws \OCP\DB\Exception
	 * @psalm-suppress MixedMethodCall
	 * @psalm-suppress MixedAssignment
	 * @psalm-suppress MixedReturnStatement
	 */
	public function getExcludedDirectories(int $storageId): array {
		$names = $this->getExcludedFolderNames();
		if ($names === []) {
			return [];
		}

		// Deliberately not stored in the shared local cache: unlike marker
		// files, creating/deleting an excluded folder does not invalidate
		// it, so a cross-process cache could serve a stale directory list
		// to crawls. The in-memory cache still covers crawls within this
		// process (one query per crawl job instead of per page).
		$cacheKey = $storageId . '-excluded-' . md5(implode(',', $names));
		if (isset($this->inMemoryCache[$cacheKey])) {
			return $this->inMemoryCache[$cacheKey];
		}

		$qb = new CacheQueryBuilder($this->db->getQueryBuilder(), $this->metadataManager);
		$result = $qb->selectFileCache()
			->andWhere($qb->expr()->in('name', $qb->createNamedParameter($names, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('mimetype', $qb->createNamedParameter($this->mimeTypes->getId(Constants::DIRECTORY_FORMATS[0]), IQueryBuilder::PARAM_INT)))
			->executeQuery();
		/**
		 * @var list<array{path: string}> $rows
		 */
		$rows = $result->fetchAll();
		$directories = array_map(static fn ($row): string => $row['path'], $rows);
		$this->inMemoryCache[$cacheKey] = $directories;
		return $directories;
	}

	/**
	 * Whether $path is inside (or exactly is) one of the ignored directories.
	 * The exact match matters for folder nodes themselves, which the previous
	 * `dir . '/'` prefix-only check missed when a folder was moved (#1204).
	 * Comparison is case-insensitive, as before.
	 *
	 * @param list<string> $ignoredDirectories
	 */
	public static function isPathIgnored(string $path, array $ignoredDirectories): bool {
		foreach ($ignoredDirectories as $ignoredDirectory) {
			if ($ignoredDirectory === '') {
				return true;
			}
			if (strcasecmp($path, $ignoredDirectory) === 0 || stripos($path, $ignoredDirectory . '/') === 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any segment of $path is an excluded folder name.
	 * Case-insensitive, like isPathIgnored(), so the live-event checks agree
	 * with the marker checks (the crawl's name lookup additionally depends
	 * on the database collation, as it does for marker files).
	 *
	 * @param list<string> $excludedNames
	 */
	public static function hasExcludedSegment(string $path, array $excludedNames): bool {
		if ($excludedNames === []) {
			return false;
		}
		foreach (explode('/', $path) as $segment) {
			foreach ($excludedNames as $excludedName) {
				if (strcasecmp($segment, $excludedName) === 0) {
					return true;
				}
			}
		}
		return false;
	}

	public function isExcludedFolderPath(string $internalPath): bool {
		return self::hasExcludedSegment($internalPath, $this->getExcludedFolderNames());
	}

	/**
	 * @param int $storageId
	 * @param string[] $ignoreMarkers
	 * @return list<string>
	 * @throws \OCP\DB\Exception
	 * @psalm-suppress MixedMethodCall
	 * @psalm-suppress MixedAssignment
	 * @psalm-suppress MixedReturnStatement
	 */
	public function getIgnoredDirectories(int $storageId, array $ignoreMarkers): array {
		$cacheKey = $storageId . '-' . implode(',', $ignoreMarkers);
		if (isset($this->inMemoryCache[$cacheKey])) {
			return $this->inMemoryCache[$cacheKey];
		}
		/** @var list<string> $directories */
		$directories = $this->localCache->get($cacheKey);
		if ($directories !== null) {
			return $directories;
		}

		$qb = new CacheQueryBuilder($this->db->getQueryBuilder(), $this->metadataManager);
		$result = $qb->selectFileCache()
			->andWhere($qb->expr()->in('name', $qb->createNamedParameter($ignoreMarkers, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		/**
		 * @var list<array{path: string}> $ignoreFiles
		 */
		$ignoreFiles = $result->fetchAll();
		$directories = array_map(static fn ($file): string => dirname($file['path']) === '.' ? '' : dirname($file['path']), $ignoreFiles);
		$this->inMemoryCache[$cacheKey] = $directories;
		$this->localCache->set($cacheKey, $directories);
		return $directories;
	}

	public function clearCacheForStorage(int $storageId) : void {
		$this->inMemoryCache = [];
		$this->localCache->clear($storageId . '-');
		// The memoized names are per-process only; re-read them next time.
		$this->excludedFolderNames = null;
	}
}
