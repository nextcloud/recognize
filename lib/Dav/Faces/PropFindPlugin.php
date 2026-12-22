<?php

/*
 * Copyright (c) 2022 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Dav\Faces;

use \OCA\DAV\Connector\Sabre\FilesPlugin;
use \OCA\DAV\Connector\Sabre\TagsPlugin;
use OCA\DAV\Connector\Sabre\File;
use OCA\Recognize\Contacts\ContactCard;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCA\Recognize\Db\FaceDetectionWithTitle;
use OCA\Recognize\Service\ContactLinkService;
use OCA\Recognize\Service\ContactsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\Files\DavUtil;
use OCP\IPreview;
use OCP\ITagManager;
use OCP\ITags;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\ICollection;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

final class PropFindPlugin extends ServerPlugin {
	public const FACE_DETECTIONS_PROPERTYNAME = '{http://nextcloud.org/ns}face-detections';
	public const FILE_NAME_PROPERTYNAME = '{http://nextcloud.org/ns}file-name';
	public const REALPATH_PROPERTYNAME = '{http://nextcloud.org/ns}realpath';
	public const NBITEMS_PROPERTYNAME = '{http://nextcloud.org/ns}nbItems';
	public const FACE_PREVIEW_IMAGE_PROPERTYNAME = '{http://nextcloud.org/ns}face-preview-image';
	public const FACE_CLUSTER_ID_PROPERTYNAME = '{http://nextcloud.org/ns}face-cluster-id';
	public const FACE_CONTACT_PROPERTYNAME = '{http://nextcloud.org/ns}face-contact';

	public const API_KEY_TIMEOUT = 60 * 60 * 24;

	private Server $server;

	/** @var array<int, list<FaceDetectionWithTitle>> */
	private array $cachedDetections = [];
	/** @var array<int, bool> */
	private array $cachedFavorites = [];
	/** @var array<string, true> */
	private array $preloadedCollections = [];
	/** @var array<int, ContactCard|null> The linked contacts of clusters, by cluster id */
	private array $cachedContacts = [];

	public function __construct(
		private FaceDetectionMapper $faceDetectionMapper,
		private IPreview $previewManager,
		private FaceClusterMapper $faceClusterMapper,
		private ICrypto $crypto,
		private LoggerInterface $logger,
		private ITimeFactory $timeFactory,
		private IAppConfig $appConfig,
		private ITagManager $tagManager,
		private IUserSession $userSession,
		// Contact linking needs many services, which are only resolved when a person is requested
		private ContainerInterface $container,
	) {
	}

	public function initialize(Server $server): void {
		$this->server = $server;

		$this->server->on('preloadCollection', $this->preloadCollection(...));
		$this->server->on('propFind', $this->propFind(...));
		$this->server->on('beforeMove', $this->beforeMove(...));
		$this->server->on('beforeMethod:*', $this->beforeMethod(...), 1);
	}


	/**
	 * Fetches face detections and favorites for all children of a collection in bulk,
	 * so that propFind doesn't have to query the DB once per child node
	 */
	public function preloadCollection(PropFind $propFind, ICollection $collection): void {
		if ($collection instanceof FacesHome) {
			$this->preloadContacts($propFind, $collection);
			return;
		}
		if (!($collection instanceof UnassignedFacesHome || $collection instanceof FaceRoot)) {
			return;
		}
		$path = $propFind->getPath();
		if (isset($this->preloadedCollections[$path])) {
			return;
		}
		$wantsDetections = $propFind->getStatus(self::FACE_DETECTIONS_PROPERTYNAME) !== null;
		$wantsFavorites = $propFind->getStatus(TagsPlugin::FAVORITE_PROPERTYNAME) !== null;
		if (!$wantsDetections && !$wantsFavorites) {
			return;
		}
		$this->preloadedCollections[$path] = true;

		$fileIds = [];
		foreach ($collection->getChildren() as $child) {
			if ($child instanceof FacePhoto) {
				$fileIds[] = $child->getFaceDetection()->getFileId();
			}
		}
		$fileIds = array_values(array_unique($fileIds));
		if (count($fileIds) === 0) {
			return;
		}

		$userId = $this->userSession->getUser()?->getUID();
		if ($wantsDetections && $userId !== null) {
			foreach ($fileIds as $fileId) {
				$this->cachedDetections[$fileId] = [];
			}
			foreach ($this->faceDetectionMapper->findByFileIdsWithTitleWithoutFaceVector($fileIds, $userId) as $detection) {
				$this->cachedDetections[$detection->getFileId()][] = $detection;
			}
		}

		if ($wantsFavorites) {
			$tagger = $this->tagManager->load('files');
			$tags = $tagger?->getTagsForObjects($fileIds);
			if ($tags === false || $tags === null) {
				return;
			}
			foreach ($fileIds as $fileId) {
				$this->cachedFavorites[$fileId] = in_array(ITags::TAG_FAVORITE, $tags[$fileId] ?? [], true);
			}
		}
	}

	/**
	 * Looks up the contacts linked to all people of a user in bulk,
	 * so that propFind doesn't have to read one vCard per person
	 */
	private function preloadContacts(PropFind $propFind, FacesHome $collection): void {
		$path = $propFind->getPath();
		if (isset($this->preloadedCollections[$path]) || $propFind->getStatus(self::FACE_CONTACT_PROPERTYNAME) === null) {
			return;
		}
		$this->preloadedCollections[$path] = true;

		$clusters = [];
		foreach ($collection->getChildren() as $child) {
			$clusters[] = $child->getCluster();
		}
		/** @var ContactLinkService $contactLinkService */
		$contactLinkService = $this->container->get(ContactLinkService::class);
		try {
			$contacts = $contactLinkService->getLinkedContacts($clusters);
		} catch (Exception $e) {
			$this->logger->warning('Could not look up the contacts linked to faces', ['exception' => $e]);
			return;
		}
		foreach ($clusters as $cluster) {
			$this->cachedContacts[$cluster->getId()] = $contacts[$cluster->getId()] ?? null;
		}
	}

	/**
	 * @return list<FaceDetectionWithTitle>
	 * @throws Exception
	 */
	private function getDetections(int $fileId): array {
		if (isset($this->cachedDetections[$fileId])) {
			return $this->cachedDetections[$fileId];
		}
		// Detections and cluster titles are private to each user
		$userId = $this->userSession->getUser()?->getUID();
		if ($userId === null) {
			return [];
		}
		return $this->faceDetectionMapper->findByFileIdWithTitleWithoutFaceVector($fileId, $userId);
	}

	public function propFind(PropFind $propFind, INode $node): void {
		if ($node instanceof FacePhoto) {
			$propFind->handle(self::FACE_DETECTIONS_PROPERTYNAME, function () use ($node) {
				return json_encode(
					array_map(
						fn (FaceDetectionWithTitle $face) => $face->toArray(),
						$this->getDetections($node->getFile()->getId())
					)
				);
			});
			$propFind->handle(self::FILE_NAME_PROPERTYNAME, fn () => $node->getFile()->getName());
			$propFind->handle(self::REALPATH_PROPERTYNAME, fn () => $node->getFile()->getPath());
			$propFind->handle(FilesPlugin::INTERNAL_FILEID_PROPERTYNAME, fn () => $node->getFile()->getId());
			$propFind->handle(FilesPlugin::GETETAG_PROPERTYNAME, fn () => $node->getETag());
			$propFind->handle(TagsPlugin::FAVORITE_PROPERTYNAME, fn () => ($this->cachedFavorites[$node->getFile()->getId()] ?? $node->isFavorite()) ? 1 : 0);
			$propFind->handle(FilesPlugin::HAS_PREVIEW_PROPERTYNAME, fn () => json_encode($this->previewManager->isAvailable($node->getFile()->getFileInfo())));
			$propFind->handle(FilesPlugin::PERMISSIONS_PROPERTYNAME, function () use ($node): string {
				$permissions = DavUtil::getDavPermissions($node->getFile(), $node->getFile()->getParent());
				$filteredPermissions = str_replace('R', '', $permissions);
				return $filteredPermissions;
			});

			foreach ($node->getFile()->getMetadata() as $metadataKey => $metadataValue) {
				/** @var string $metadataKey */
				$propFind->handle(FilesPlugin::FILE_METADATA_PREFIX.$metadataKey, $metadataValue);
			}
		}

		if ($node instanceof FaceRoot || $node instanceof UnassignedFacesHome) {
			// Permission-checked count without building all child nodes.
			$propFind->handle(self::NBITEMS_PROPERTYNAME, fn () => $node->getChildCount());
		}

		if ($node instanceof FaceRoot) {
			$propFind->handle(self::FACE_PREVIEW_IMAGE_PROPERTYNAME, fn () => $node->getPreviewImage());
			$propFind->handle(self::FACE_CLUSTER_ID_PROPERTYNAME, fn () => $node->getCluster()->getId());
			$propFind->handle(self::FACE_CONTACT_PROPERTYNAME, function () use ($node): string {
				$cluster = $node->getCluster();
				if (array_key_exists($cluster->getId(), $this->cachedContacts)) {
					$contact = $this->cachedContacts[$cluster->getId()];
				} else {
					/** @var ContactLinkService $contactLinkService */
					$contactLinkService = $this->container->get(ContactLinkService::class);
					$contact = $contactLinkService->getLinkedContact($cluster);
				}
				/** @var ContactsService $contactsService */
				$contactsService = $this->container->get(ContactsService::class);
				return json_encode([
					'linkSource' => $cluster->getContactLinkSource(),
					'contact' => $contact !== null ? $contactsService->serializeContact($cluster->getUserId(), $contact) : null,
				], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
			});
		}

		if ($node instanceof File) {
			$propFind->handle(self::FACE_DETECTIONS_PROPERTYNAME, function () use ($node) {
				return json_encode(
					array_map(
						fn (FaceDetectionWithTitle $face) => $face->toArray(),
						$this->getDetections((int)$node->getId()),
					)
				);
			});
		}
	}

	public function beforeMove(string $source, string $target): bool {
		// recognize/{userId}/faces/{name}
		if (str_starts_with($source, 'recognize') && str_starts_with($target, 'recognize')) {
			$sourceParts = explode('/', $source);
			$targetParts = explode('/', $target);
			if ($sourceParts[2] === 'faces' && $targetParts[2] === 'faces' && count($sourceParts) === 4 && count($targetParts) === 4) {
				try {
					$this->faceClusterMapper->findByUserAndTitle($targetParts[1], $targetParts[3]);
					throw new Forbidden('The target node already exists and cannot be overwritten');
				} catch (DoesNotExistException $e) {
					return true;
				} catch (MultipleObjectsReturnedException|Exception $e) {
					throw $e;
				}
			}
		}
		return true;
	}

	public function beforeMethod(RequestInterface $request, ResponseInterface $response): void {
		if (!str_starts_with($request->getPath(), 'recognize')) {
			return;
		}
		if ($this->appConfig->getAppValueString('require_api_key', 'true') !== 'true') {
			return;
		}
		$key = $request->getHeader('X-Recognize-Api-Key');
		if ($key === null) {
			throw new Forbidden('You must provide a valid X-Recognize-Api-Key');
		}
		try {
			$json = $this->crypto->decrypt($key);
		} catch (\Exception $e) {
			$this->logger->warning('Failed to decrypt recognize API key. Denying entry.', ['exception' => $e]);
			throw new Forbidden('You must provide a valid X-Recognize-Api-Key');
		}
		try {
			$data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			$this->logger->warning('Failed to decode recognize API key. Denying entry.', ['exception' => $e]);
			throw new Forbidden('You must provide a valid X-Recognize-Api-Key');
		}

		if (!isset($data['type']) || $data['type'] !== 'recognize-api-key' || !isset($data['version']) || $data['version'] !== 1 || !isset($data['timestamp'])) {
			$this->logger->warning('Failed to validate recognize API key.', ['data' => $data]);
			throw new Forbidden('You must provide a valid X-Recognize-Api-Key');
		}

		if ($this->timeFactory->now()->getTimestamp() - (int)$data['timestamp'] < self::API_KEY_TIMEOUT) {
			return;
		}

		$this->logger->info('API key is too old, denying entry', ['data' => $data]);
		throw new Forbidden('You must provide a valid X-Recognize-Api-Key');
	}
}
