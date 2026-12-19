<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OCA\Recognize\AuditLog\AuditEventFactory;
use OCA\Recognize\AuditLog\Operation;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagNotFoundException;
use OCP\Util;

final class TagManager {
	public const RECOGNIZED_TAG = 'Tagged by recognize v3.0.0';

	private ISystemTagManager $tagManager;
	private ISystemTagObjectMapper $objectMapper;
	private IEventDispatcher $eventDispatcher;

	public function __construct(ISystemTagManager $systemTagManager, ISystemTagObjectMapper $objectMapper, IEventDispatcher $eventDispatcher) {
		$this->tagManager = $systemTagManager;
		$this->objectMapper = $objectMapper;
		$this->eventDispatcher = $eventDispatcher;
	}

	/**
	 * @param string $name
	 * @return \OCP\SystemTag\ISystemTag
	 */
	public function getTag(string $name) : ISystemTag {
		// Normalize the name the same way ISystemTagManager::createTag() does,
		// otherwise the exact-match lookup below misses tags that createTag() considers existing
		$name = Util::sanitizeWordsAndEmojis($name);
		try {
			return $this->tagManager->getTag($name, true, true);
		} catch (TagNotFoundException) {
		}
		try {
			return $this->tagManager->createTag($name, true, true);
		} catch (TagAlreadyExistsException $e) {
			// createTag() matches case-insensitively and regardless of visibility/assignability,
			// while getTag() only matches exactly: reuse the tag that already exists
			$existingTag = $this->findExistingTag($name);
			if ($existingTag === null) {
				throw $e;
			}
			return $existingTag;
		}
	}

	private function findExistingTag(string $name): ?ISystemTag {
		// The name column is 64 bytes long, longer names are stored truncated
		$candidateNames = array_unique([mb_strtolower($name), mb_strtolower(substr($name, 0, 64))]);
		$fallback = null;
		foreach ($this->tagManager->getAllTags(null, substr($name, 0, 64)) as $tag) {
			if (!in_array(mb_strtolower($tag->getName()), $candidateNames, true)) {
				continue;
			}
			if ($tag->isUserVisible() && $tag->isUserAssignable()) {
				return $tag;
			}
			$fallback ??= $tag;
		}
		return $fallback;
	}

	/**
	 * @return \OCP\SystemTag\ISystemTag
	 */
	public function getProcessedTag(): ISystemTag {
		try {
			$tag = $this->tagManager->getTag(self::RECOGNIZED_TAG, false, false);
		} catch (TagNotFoundException $e) {
			$tag = $this->tagManager->createTag(self::RECOGNIZED_TAG, false, false);
		}
		return $tag;
	}

	/**
	 * @param int $fileId
	 * @param string $name
	 * @param string $oldName
	 * @return void
	 */
	public function assignFace(int $fileId, string $name, string $oldName = '') {
		if ($oldName) {
			$this->getTag($oldName);
			$this->objectMapper->unassignTags((string)$fileId, 'files', [$this->getTag($oldName)->getId()]);
		}
		$this->assignTags($fileId, [$name]);
	}

	/**
	 * @param int $fileId
	 * @param array<string> $tags
	 * @return void
	 */
	public function assignTags(int $fileId, array $tags): void {
		$tags = array_map(function ($tag) : string {
			return $this->getTag($tag)->getId();
		}, $tags);
		$tags[] = $this->getProcessedTag()->getId();
		/** @var array<string, string[]> $tagsByFile */
		$tagsByFile = $this->objectMapper->getTagIdsForObjects([(string)$fileId], 'files');
		$oldTags = $tagsByFile[(string) $fileId];
		$this->objectMapper->assignTags((string)$fileId, 'files', array_values(array_unique(array_merge($tags, $oldTags))));
	}

	/**
	 * @param list<string> $fileIds
	 * @return array<array-key, array<array-key,ISystemTag>>
	 */
	public function getTagsForFiles(array $fileIds): array {
		/** @var array<string, string[]> $tagsByFile */
		$tagsByFile = $this->objectMapper->getTagIdsForObjects($fileIds, 'files');
		return array_map(function ($tags) : array {
			return $this->tagManager->getTagsByIds($tags);
		}, $tagsByFile);
	}

	/**
	 * Returns the ids of the given files that carry at least one of the
	 * named tags. Resolves the tag ids once and fetches all file-tag
	 * relations in one (server-side chunked) query, instead of resolving
	 * tag objects per file like getTagsForFiles() does. Tags that do not
	 * exist (yet) simply match nothing; none are created here.
	 *
	 * @param list<string> $fileIds
	 * @param list<string> $tagNames
	 * @return list<string>
	 */
	public function findFileIdsWithTags(array $fileIds, array $tagNames): array {
		if ($fileIds === [] || $tagNames === []) {
			return [];
		}
		$tagIds = [];
		foreach ($tagNames as $tagName) {
			try {
				$tagIds[] = $this->tagManager->getTag($tagName, true, true)->getId();
			} catch (TagNotFoundException) {
				// Tag does not exist yet; it cannot match any file.
			}
		}
		if ($tagIds === []) {
			return [];
		}
		/** @var array<array-key, list<string>> $tagsByFile */
		$tagsByFile = $this->objectMapper->getTagIdsForObjects($fileIds, 'files');
		$found = [];
		foreach ($tagsByFile as $fileId => $fileTagIds) {
			if (array_intersect($fileTagIds, $tagIds) !== []) {
				// Numeric string keys are cast to int by PHP.
				$found[] = (string)$fileId;
			}
		}
		return $found;
	}

	/**
	 * Returns the ids of the given files that already carry the processed tag.
	 * Unlike getTagsForFiles() this only resolves tag ids, so the whole batch
	 * is fetched with a single query instead of one query per file.
	 *
	 * @param list<string> $fileIds
	 * @return list<string>
	 */
	public function getProcessedFileIds(array $fileIds): array {
		if ($fileIds === []) {
			return [];
		}
		$processedTagId = $this->getProcessedTag()->getId();
		// Numeric string keys are cast to int by PHP, so the key type is array-key
		// even though the mapper documents string keys.
		/** @var array<array-key, list<string>> $tagsByFile */
		$tagsByFile = $this->objectMapper->getTagIdsForObjects($fileIds, 'files');
		$processedFileIds = [];
		foreach ($tagsByFile as $fileId => $tagIds) {
			if (in_array($processedTagId, $tagIds, true)) {
				$processedFileIds[] = (string)$fileId;
			}
		}
		return $processedFileIds;
	}

	/**
	 * @return list<string>
	 */
	public function findClassifiedFiles(): array {
		return $this->objectMapper->getObjectIdsForTags($this->getProcessedTag()->getId(), 'files');
	}

	/**
	 * @return array
	 */
	public function findMissedClassifications(): array {
		$classified = $this->findClassifiedFiles();
		$classifiedChunks = array_chunk($classified, 999, true);
		$missed = [];
		$processedId = $this->getProcessedTag()->getId();
		foreach ($classifiedChunks as $classifiedChunk) {
			/** @var array<string,string[]> $tagIdsByFile */
			$tagIdsByFile = $this->objectMapper->getTagIdsForObjects(array_values($classifiedChunk), 'files');
			$missedChunk = array_keys(array_filter($tagIdsByFile, function ($tags) use ($processedId) : bool {
				return count($tags) === 1 && $tags[0] !== $processedId;
			}));
			$missed = array_merge($missed, $missedChunk);
		}
		return $missed;
	}

	/**
	 * @return void
	 * @throws \JsonException
	 */
	public function resetClassifications(): void {
		$json = file_get_contents(__DIR__.'/../../src/things.json');
		/** @var string[] $things */
		$things = json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_OBJECT_AS_ARRAY);
		$tags = [];
		foreach ($things as $tagName) {
			try {
				$tags[] = $this->tagManager->getTag($tagName, true, true);
			} catch (TagNotFoundException $e) {
				// noop
			}
		}
		$tags[] = $this->getProcessedTag();
		$tagIds = array_map(static fn (ISystemTag $tag) => $tag->getId(), $tags);
		$fileIds = $this->findClassifiedFiles();
		foreach ($fileIds as $id) {
			$this->objectMapper->unassignTags($id, 'files', $tagIds);
		}
		if (count($fileIds) > 0) {
			$this->eventDispatcher->dispatchTyped(AuditEventFactory::create(
				Operation::ClassificationsReset,
				'Removed Recognize classification tags from %s files',
				['fileCount' => count($fileIds)],
			));
		}
	}

	/**
	 * @return void
	 */
	public function removeEmptyTags(): void {
		$tags = $this->tagManager->getAllTags();
		$deletedTagIds = [];
		foreach ($tags as $tag) {
			$files = $this->objectMapper->getObjectIdsForTags($tag->getId(), 'files', 1);
			if (empty($files)) {
				$this->tagManager->deleteTags($tag->getId());
				$deletedTagIds[] = $tag->getId();
			}
		}
		$this->logDeletedTags(Operation::EmptyTagsDeleted, 'Deleted %s empty system tags', $deletedTagIds);
	}

	public function removeTags(array $tagNames) :void {
		$tags = $this->tagManager->getAllTags();
		$deletedTagIds = [];
		foreach ($tags as $tag) {
			if (in_array($tag->getName(), $tagNames)) {
				$this->tagManager->deleteTags($tag->getId());
				$deletedTagIds[] = $tag->getId();
			}
		}
		$this->logDeletedTags(Operation::LegacyTagsDeleted, 'Deleted %s legacy Recognize system tags', $deletedTagIds);
	}

	/**
	 * @param list<string> $tagIds
	 */
	private function logDeletedTags(Operation $operation, string $message, array $tagIds): void {
		if (count($tagIds) === 0) {
			return;
		}
		$this->eventDispatcher->dispatchTyped(AuditEventFactory::create(
			$operation,
			$message,
			['count' => count($tagIds), 'tagIds' => $tagIds],
		));
	}
}
