<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OCA\Recognize\Contacts\ContactCard;
use OCA\Recognize\Db\ContactFace;
use OCA\Recognize\Db\ContactFaceMapper;
use OCA\Recognize\Db\FaceCluster;
use OCA\Recognize\Db\FaceClusterMapper;
use OCA\Recognize\Db\FaceDetection;
use OCA\Recognize\Db\FaceDetectionMapper;
use OCA\Recognize\Exception\Exception;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IPreview;
use Psr\Log\LoggerInterface;

/**
 * Links face clusters to contacts.
 *
 * A link is either made by the user, or by matching the photo of a contact
 * against the clusters of the user. Links made by the user, including the
 * decision to have no link, are never changed automatically.
 */
final class ContactLinkService {
	/** Detections sampled per cluster to compute its centre. */
	public const CLUSTER_SAMPLE_SIZE = 50;
	/** Contact photos analyzed per run; the rest is picked up by the next run. */
	public const MAX_PHOTOS_PER_RUN = 200;
	/** Extra room around a face, as a share of the face size, when cropping it out of a photo. */
	public const CROP_MARGIN = 0.5;
	/** Previews are requested in this size when cropping a face, larger for large crops. */
	private const PREVIEW_SIZE_SMALL = 1024;
	private const PREVIEW_SIZE_LARGE = 2048;

	public function __construct(
		private FaceClusterMapper $clusterMapper,
		private FaceDetectionMapper $detectionMapper,
		private ContactFaceMapper $contactFaceMapper,
		private ContactsService $contactsService,
		private ContactPhotoAnalyzer $analyzer,
		private ContactPhotoTaskService $photoTaskService,
		private SettingsService $settingsService,
		private IRootFolder $rootFolder,
		private IPreview $previewManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether the scheduled matching of contact photos is turned on and can run.
	 */
	public function isAutoLinkingAvailable(): bool {
		return $this->settingsService->getSetting('faces.contactLinking') === 'true' && $this->analyzer->isAvailable();
	}

	/**
	 * Link the unlinked contacts with a photo of a user to their face clusters.
	 *
	 * A contact is linked to a cluster when its photo matches that cluster and no
	 * other one, and no other contact matches that cluster. Everything else is left
	 * for the user to decide.
	 *
	 * Automatic links to contacts the user can no longer see are removed first, so
	 * those clusters can be linked again, and the cached faces of contacts that are
	 * gone or have no photo anymore are deleted.
	 *
	 * With the TaskProcessing backend, photos that were not analyzed yet are handed
	 * over to it and only matched by the run that follows once their analysis is
	 * done, see {@see ContactPhotoTaskService}. While an analysis is in flight, no
	 * further photos are handed over.
	 *
	 * @return array{linked: int, analyzed: int, scheduled: int, ambiguous: int, unlinked: int}
	 * @throws \OCP\DB\Exception
	 * @throws Exception When the contact photos cannot be analyzed
	 */
	public function linkContactsForUser(string $userId): array {
		$report = ['linked' => 0, 'analyzed' => 0, 'scheduled' => 0, 'ambiguous' => 0, 'unlinked' => 0];

		if (!$this->analyzer->isAvailable()) {
			$this->logger->debug('Not linking contacts of user ' . $userId . ': ' . $this->analyzer->getUnavailableReason());
			return $report;
		}
		$async = $this->analyzer->isAsync();
		// Pending faces whose task is gone, e.g. as it failed, are analyzed again
		$analysisPending = $async && $this->photoTaskService->hasPendingTask($userId);

		$linkedContacts = $this->removeStaleLinks($userId, $report['unlinked']);

		/** @var array<string, ContactFace> $cachedFaces */
		$cachedFaces = [];
		foreach ($this->contactFaceMapper->findByUserId($userId) as $face) {
			$cachedFaces[self::contactKey($face->getAddressBook(), $face->getContactUid())] = $face;
		}

		$candidates = [];
		foreach ($this->clusterMapper->findAutoLinkCandidatesByUserId($userId) as $cluster) {
			$candidates[$cluster->getId()] = $cluster;
		}

		$dimensions = $this->analyzer->getDimensions();
		$centroids = [];
		foreach ($candidates as $clusterId => $cluster) {
			$sample = $this->detectionMapper->findClusterSample($clusterId, self::CLUSTER_SAMPLE_SIZE);
			if (count($sample) === 0 || count(reset($sample)->getVector()) !== $dimensions) {
				continue;
			}
			$centroids[$clusterId] = FaceClusterAnalyzer::calculateCentroidOfDetections($sample);
		}

		if (count($centroids) === 0 && count($cachedFaces) === 0) {
			$this->logger->debug('No face clusters of user ' . $userId . ' left to link to a contact');
			return $report;
		}

		$threshold = $this->analyzer->getMatchThreshold();
		/** @var array<string, true> $withPhoto Contacts that have a photo */
		$withPhoto = [];
		/** @var array<string, array{addressBook: string, uid: string, clusterIds: list<int>}> $matches */
		$matches = [];
		/** @var array<string, array{addressBook: string, uid: string, data: string, hash: string}> $toAnalyze */
		$toAnalyze = [];
		// Only what is needed later is kept of each contact, so the contacts
		// of large address books do not pile up in memory
		foreach ($this->contactsService->getAddressBooks($userId) as $book) {
			foreach ($this->contactsService->iterateContacts($userId, $book['uri']) as $contact) {
				try {
					$photo = $contact->getPhoto();
				} catch (\Throwable $e) {
					// Unparsable card data
					continue;
				}
				if ($photo === null) {
					continue;
				}
				$key = self::contactKey($contact->getAddressBookUri(), $contact->getUid());
				if (isset($withPhoto[$key])) {
					continue;
				}
				$withPhoto[$key] = true;
				if (count($centroids) === 0 || isset($linkedContacts[$key])) {
					continue;
				}

				$hash = sha1($photo['data']);
				$cached = $cachedFaces[$key] ?? null;
				if ($cached !== null && $cached->getPhotoHash() === $hash && $cached->isPending() && $analysisPending) {
					continue;
				}
				if ($cached !== null && $cached->getPhotoHash() === $hash && !$cached->isPending()) {
					$vector = $cached->getVector();
					if ($vector === null) {
						continue;
					}
					if (count($vector) === $dimensions) {
						$clusterIds = self::matchClusters($vector, $centroids, $threshold);
						if (count($clusterIds) > 0) {
							$matches[$key] = ['addressBook' => $contact->getAddressBookUri(), 'uid' => $contact->getUid(), 'clusterIds' => $clusterIds];
						}
						continue;
					}
				}
				if (!$analysisPending && count($toAnalyze) < self::MAX_PHOTOS_PER_RUN) {
					$toAnalyze[$key] = ['addressBook' => $contact->getAddressBookUri(), 'uid' => $contact->getUid(), 'data' => $photo['data'], 'hash' => $hash];
				}
			}
		}

		// Faces of contacts that were deleted, lost their photo or are no longer shared with the user
		foreach ($cachedFaces as $key => $face) {
			if (!isset($withPhoto[$key])) {
				try {
					$this->contactFaceMapper->delete($face);
				} catch (\OCP\DB\Exception $e) {
					$this->logger->warning('Could not delete the cached face of contact ' . $face->getContactUid(), ['exception' => $e]);
				}
			}
		}

		if ($async && count($toAnalyze) > 0) {
			$photos = [];
			foreach ($toAnalyze as $key => $entry) {
				$face = $this->storeCachedFace($userId, $entry['addressBook'], $entry['uid'], $entry['hash'], null, ContactFace::FACE_COUNT_PENDING, $cachedFaces[$key] ?? null);
				if ($face !== null) {
					$photos[] = ['face' => $face, 'data' => $entry['data']];
				}
			}
			unset($toAnalyze);
			$report['scheduled'] = $this->photoTaskService->schedule($userId, $photos);
			unset($photos);
		} elseif (count($toAnalyze) > 0) {
			$analyzed = $this->analyzer->analyze(array_map(static fn (array $entry): string => $entry['data'], $toAnalyze));
			$report['analyzed'] = count($analyzed);
			foreach ($analyzed as $key => $result) {
				$entry = $toAnalyze[$key];
				$this->storeCachedFace($userId, $entry['addressBook'], $entry['uid'], $entry['hash'], $result['vector'], $result['faceCount'], $cachedFaces[$key] ?? null);
				if ($result['vector'] !== null && count($result['vector']) === $dimensions) {
					$clusterIds = self::matchClusters($result['vector'], $centroids, $threshold);
					if (count($clusterIds) > 0) {
						$matches[$key] = ['addressBook' => $entry['addressBook'], 'uid' => $entry['uid'], 'clusterIds' => $clusterIds];
					}
				}
			}
			unset($toAnalyze, $analyzed);
		}

		/** @var array<int, int> $contactCountByCluster */
		$contactCountByCluster = [];
		foreach ($matches as $match) {
			foreach ($match['clusterIds'] as $clusterId) {
				$contactCountByCluster[$clusterId] = ($contactCountByCluster[$clusterId] ?? 0) + 1;
			}
		}

		foreach ($matches as $match) {
			$clusterIds = $match['clusterIds'];
			if (count($clusterIds) !== 1 || $contactCountByCluster[$clusterIds[0]] !== 1) {
				$report['ambiguous']++;
				$this->logger->debug('Contact ' . $match['uid'] . ' of user ' . $userId . ' matches several face clusters or shares a cluster with another contact, leaving the decision to the user');
				continue;
			}
			$contact = $this->contactsService->findContact($userId, $match['addressBook'], $match['uid']);
			if ($contact === null) {
				continue;
			}
			try {
				$this->linkCluster($candidates[$clusterIds[0]], $contact, FaceCluster::LINK_SOURCE_AUTO);
			} catch (\OCP\DB\Exception $e) {
				$this->logger->warning('Could not link face cluster ' . $clusterIds[0] . ' of user ' . $userId . ' to contact ' . $match['uid'], ['exception' => $e]);
				continue;
			}
			$report['linked']++;
		}

		$this->logger->info('Linked ' . $report['linked'] . ' face clusters of user ' . $userId . ' to contacts (' . $report['analyzed'] . ' contact photos analyzed, ' . $report['scheduled'] . ' handed over for analysis, ' . $report['ambiguous'] . ' ambiguous, ' . $report['unlinked'] . ' links to removed contacts dropped)');
		return $report;
	}

	/**
	 * Remove the automatic links of a user's clusters to contacts the user can no
	 * longer see, so the clusters can be linked again. Links the user made are
	 * kept, as the contact may come back, e.g. when an address book is shared again.
	 *
	 * @param int $removed Set to the number of links removed
	 * @return array<string, true> The contacts that are linked to a cluster
	 * @throws \OCP\DB\Exception
	 */
	public function removeStaleLinks(string $userId, int &$removed = 0): array {
		$removed = 0;
		$linkedContacts = [];
		/** @var array<string, bool> $contactExists */
		$contactExists = [];
		foreach ($this->clusterMapper->findLinkedByUserId($userId) as $cluster) {
			$addressBook = (string)$cluster->getContactAddressBook();
			$uid = (string)$cluster->getContactUid();
			$key = self::contactKey($addressBook, $uid);
			if ($cluster->getContactLinkSource() !== FaceCluster::LINK_SOURCE_AUTO) {
				$linkedContacts[$key] = true;
				continue;
			}
			if (!isset($contactExists[$key])) {
				$contactExists[$key] = $this->contactsService->findContact($userId, $addressBook, $uid) !== null;
			}
			if ($contactExists[$key]) {
				$linkedContacts[$key] = true;
				continue;
			}
			$cluster->setContactUid(null);
			$cluster->setContactAddressBook(null);
			$cluster->setContactLinkSource(null);
			$this->clusterMapper->update($cluster);
			$removed++;
		}
		return $linkedContacts;
	}

	/**
	 * Link a cluster to a contact.
	 *
	 * A cluster without a name takes the name of the contact, unless the user
	 * already has a person of that name. A name the user gave is kept.
	 *
	 * @param string $source One of the FaceCluster::LINK_SOURCE_* constants
	 * @throws \OCP\DB\Exception
	 */
	public function linkCluster(FaceCluster $cluster, ContactCard $contact, string $source): FaceCluster {
		$cluster->setContactUid($contact->getUid());
		$cluster->setContactAddressBook($contact->getAddressBookUri());
		$cluster->setContactLinkSource($source);
		if ($cluster->getTitle() === '') {
			$title = self::titleFromName($contact->getName());
			if ($title !== null && !$this->titleExists($cluster->getUserId(), $title)) {
				$cluster->setTitle($title);
			}
		}
		/** @var FaceCluster $cluster */
		$cluster = $this->clusterMapper->update($cluster);
		return $cluster;
	}

	/**
	 * Remove the link of a cluster. The cluster is not linked again automatically.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function unlinkCluster(FaceCluster $cluster): FaceCluster {
		$cluster->setContactUid(null);
		$cluster->setContactAddressBook(null);
		$cluster->setContactLinkSource(FaceCluster::LINK_SOURCE_MANUAL);
		/** @var FaceCluster $cluster */
		$cluster = $this->clusterMapper->update($cluster);
		return $cluster;
	}

	/**
	 * The linked contacts of many clusters, looked up in bulk.
	 *
	 * @param list<FaceCluster> $clusters
	 * @return array<int, ContactCard> The contacts by cluster id; clusters that are not linked or whose contact is gone are left out
	 * @throws \OCP\DB\Exception
	 */
	public function getLinkedContacts(array $clusters): array {
		/** @var array<array-key, list<FaceCluster>> $byUser Numeric user ids become int keys */
		$byUser = [];
		foreach ($clusters as $cluster) {
			if ($cluster->isLinked()) {
				$byUser[$cluster->getUserId()][] = $cluster;
			}
		}
		$contactsByCluster = [];
		foreach ($byUser as $userId => $userClusters) {
			$refs = array_map(static fn (FaceCluster $cluster): array => [
				'addressBook' => (string)$cluster->getContactAddressBook(),
				'uid' => (string)$cluster->getContactUid(),
			], $userClusters);
			$contacts = $this->contactsService->findContacts((string)$userId, $refs);
			foreach ($userClusters as $cluster) {
				$key = ContactsService::contactKey((string)$cluster->getContactAddressBook(), (string)$cluster->getContactUid());
				if (isset($contacts[$key])) {
					$contactsByCluster[$cluster->getId()] = $contacts[$key];
				}
			}
		}
		return $contactsByCluster;
	}

	/**
	 * @return ContactCard|null The linked contact, or null when the cluster is not linked or the contact is gone
	 */
	public function getLinkedContact(FaceCluster $cluster): ?ContactCard {
		if (!$cluster->isLinked()) {
			return null;
		}
		return $this->contactsService->findContact($cluster->getUserId(), (string)$cluster->getContactAddressBook(), (string)$cluster->getContactUid());
	}

	/**
	 * Cut the face of a detection out of its photo, as a square with some room around the face.
	 *
	 * @param int $size Width and height of the returned image
	 * @return array{mimeType: string, data: string}
	 * @throws NotFoundException When the photo is not available to the user
	 * @throws Exception When the photo cannot be processed
	 */
	public function cropFace(string $userId, FaceDetection $detection, int $size): array {
		$file = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($detection->getFileId());
		if (!$file instanceof File) {
			throw new NotFoundException('Photo ' . $detection->getFileId() . ' not found for user');
		}
		$previewSize = $size > 256 ? self::PREVIEW_SIZE_LARGE : self::PREVIEW_SIZE_SMALL;
		try {
			$preview = $this->previewManager->getPreview($file, $previewSize, $previewSize, false, IPreview::MODE_FILL);
			$image = @imagecreatefromstring($preview->getContent());
		} catch (\Throwable $e) {
			throw new Exception('Could not generate a preview of photo ' . $file->getId(), 0, $e);
		}
		if ($image === false) {
			throw new Exception('Could not decode the preview of photo ' . $file->getId());
		}

		$width = imagesx($image);
		$height = imagesy($image);
		$faceWidth = $detection->getWidth() * $width;
		$faceHeight = $detection->getHeight() * $height;
		$centerX = ($detection->getX() + $detection->getWidth() / 2) * $width;
		$centerY = ($detection->getY() + $detection->getHeight() / 2) * $height;

		$side = (int)round(max($faceWidth, $faceHeight) * (1 + 2 * self::CROP_MARGIN));
		$side = max(1, min($side, $width, $height));
		$left = max(0, min((int)round($centerX - $side / 2), $width - $side));
		$top = max(0, min((int)round($centerY - $side / 2), $height - $side));

		$cropped = imagecrop($image, ['x' => $left, 'y' => $top, 'width' => $side, 'height' => $side]);
		imagedestroy($image);
		if ($cropped === false) {
			throw new Exception('Could not crop the face out of photo ' . $file->getId());
		}
		if ($side !== $size) {
			$scaled = imagescale($cropped, $size, $size);
			imagedestroy($cropped);
			if ($scaled === false) {
				throw new Exception('Could not scale the face of photo ' . $file->getId());
			}
			$cropped = $scaled;
		}

		ob_start();
		imageinterlace($cropped, true);
		$written = imagejpeg($cropped, null, 90);
		$data = (string)ob_get_clean();
		imagedestroy($cropped);
		if (!$written) {
			throw new Exception('Could not encode the face of photo ' . $file->getId());
		}
		return ['mimeType' => 'image/jpeg', 'data' => $data];
	}

	/**
	 * @param list<float>|null $vector
	 * @return ContactFace|null The stored face, or null when it could not be stored
	 */
	private function storeCachedFace(string $userId, string $addressBook, string $uid, string $hash, ?array $vector, int $faceCount, ?ContactFace $existing): ?ContactFace {
		$face = $existing ?? new ContactFace();
		$face->setUserId($userId);
		$face->setAddressBook($addressBook);
		$face->setContactUid($uid);
		$face->setPhotoHash($hash);
		$face->setVector($vector);
		$face->setFaceCount($faceCount);
		try {
			if ($existing === null) {
				return $this->contactFaceMapper->insert($face);
			}
			return $this->contactFaceMapper->update($face);
		} catch (\OCP\DB\Exception $e) {
			$this->logger->warning('Could not cache the face of contact ' . $uid, ['exception' => $e]);
			return null;
		}
	}

	private function titleExists(string $userId, string $title): bool {
		try {
			$this->clusterMapper->findByUserAndTitle($userId, $title);
			return true;
		} catch (DoesNotExistException $e) {
			return false;
		} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
			return true;
		}
	}

	/**
	 * Turn the name of a contact into a name for a person in Photos.
	 *
	 * The name of a person is a path segment in the WebDAV tree of Photos, so it
	 * cannot hold a slash or control characters, and a name made of digits only
	 * would be mistaken for a cluster ID.
	 *
	 * @return string|null The name, or null when the contact name cannot be used
	 */
	public static function titleFromName(string $name): ?string {
		$title = str_replace('/', '-', $name);
		$title = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $title);
		$title = trim((string)preg_replace('/\s+/u', ' ', $title));
		if ($title === '' || $title === '.' || $title === '..' || preg_match('/^[0-9]+$/', $title) === 1) {
			return null;
		}
		return $title;
	}

	/**
	 * @param list<float> $vector
	 * @param array<int, list<float>> $centroids
	 * @return list<int> The clusters whose centre is close enough to the vector
	 */
	private static function matchClusters(array $vector, array $centroids, float $threshold): array {
		$clusterIds = [];
		foreach ($centroids as $clusterId => $centroid) {
			if (self::distance($vector, $centroid) <= $threshold) {
				$clusterIds[] = $clusterId;
			}
		}
		return $clusterIds;
	}

	private static function contactKey(string $addressBook, string $uid): string {
		return $addressBook . "\0" . $uid;
	}

	/**
	 * @param list<float> $a
	 * @param list<float> $b
	 */
	private static function distance(array $a, array $b): float {
		$sum = 0.0;
		foreach ($a as $i => $value) {
			$diff = $value - ($b[$i] ?? 0.0);
			$sum += $diff * $diff;
		}
		return sqrt($sum);
	}
}
