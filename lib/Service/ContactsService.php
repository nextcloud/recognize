<?php

/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
declare(strict_types=1);
namespace OCA\Recognize\Service;

use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Recognize\Contacts\ContactCard;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;

/**
 * Reads the contacts of a user through the CardDAV backend. Recognize never
 * writes contacts: clients do that through CardDAV.
 *
 * Only the address books the user has access to are ever touched, so
 * resolving a contact by (address book URI, UID) doubles as the access check.
 */
final class ContactsService {
	private const READ_ONLY_PROPERTY = '{http://owncloud.org/ns}read-only';
	/** Cards loaded at once when going through an address book. */
	private const CARD_CHUNK_SIZE = 100;

	/** @var array<string, list<array{id: int, uri: string, displayName: string, readOnly: bool}>> */
	private array $addressBooksByUser = [];

	public function __construct(
		private CardDavBackend $cardDavBackend,
		private IURLGenerator $urlGenerator,
		private IAppManager $appManager,
		private IDBConnection $db,
	) {
	}

	/**
	 * The address books a user can read, own ones and ones shared with them.
	 *
	 * @return list<array{id: int, uri: string, displayName: string, readOnly: bool}>
	 */
	public function getAddressBooks(string $userId): array {
		if (!isset($this->addressBooksByUser[$userId])) {
			$books = [];
			/** @var array<string, mixed> $row */
			foreach ($this->cardDavBackend->getAddressBooksForUser('principals/users/' . $userId) as $row) {
				$books[] = [
					'id' => (int)$row['id'],
					'uri' => (string)$row['uri'],
					'displayName' => (string)($row['{DAV:}displayname'] ?? $row['uri']),
					'readOnly' => (bool)($row[self::READ_ONLY_PROPERTY] ?? false),
				];
			}
			$this->addressBooksByUser[$userId] = $books;
		}
		return $this->addressBooksByUser[$userId];
	}

	/**
	 * The Contacts app identifies an address book by the last segment of its DAV
	 * href, so a percent-encoded URI is accepted as well.
	 *
	 * @return array{id: int, uri: string, displayName: string, readOnly: bool}|null
	 */
	public function findAddressBook(string $userId, string $addressBookUri): ?array {
		$decodedUri = rawurldecode($addressBookUri);
		foreach ($this->getAddressBooks($userId) as $book) {
			if ($book['uri'] === $addressBookUri || $book['uri'] === $decodedUri) {
				return $book;
			}
		}
		return null;
	}

	/**
	 * All contacts of one address book of the user, loaded a few at a time so
	 * large address books do not have to fit into memory at once.
	 *
	 * @return \Generator<int, ContactCard>
	 * @throws \OCP\DB\Exception
	 */
	public function iterateContacts(string $userId, string $addressBookUri): \Generator {
		$book = $this->findAddressBook($userId, $addressBookUri);
		if ($book === null) {
			return;
		}
		$lastId = 0;
		do {
			// The CardDAV backend can only list the cards of a book with their data,
			// so the URIs are read in chunks and the cards fetched by URI
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'uri')
				->from('cards')
				->where($qb->expr()->eq('addressbookid', $qb->createNamedParameter($book['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($lastId, IQueryBuilder::PARAM_INT)))
				->orderBy('id')
				->setMaxResults(self::CARD_CHUNK_SIZE);
			$result = $qb->executeQuery();
			$uris = [];
			while ($row = $result->fetch()) {
				$lastId = (int)$row['id'];
				$uris[] = (string)$row['uri'];
			}
			$result->closeCursor();
			if (count($uris) === 0) {
				return;
			}

			/** @var array<string, mixed> $row */
			foreach ($this->cardDavBackend->getMultipleCards($book['id'], $uris) as $row) {
				$card = $this->rowToCard($book, $row);
				if ($card !== null) {
					yield $card;
				}
			}
		} while (count($uris) === self::CARD_CHUNK_SIZE);
	}

	/**
	 * @return ContactCard|null The contact, or null when the user has no such contact
	 */
	public function findContact(string $userId, string $addressBookUri, string $uid): ?ContactCard {
		$book = $this->findAddressBook($userId, $addressBookUri);
		if ($book === null) {
			return null;
		}
		$row = $this->cardDavBackend->getCardByUid($book['id'], $uid);
		if ($row === null) {
			return null;
		}
		return $this->rowToCard($book, $row);
	}

	/**
	 * Look up many contacts at once, with one query per address book and chunk
	 * instead of one per contact.
	 *
	 * @param list<array{addressBook: string, uid: string}> $refs
	 * @return array<string, ContactCard> The contacts found, keyed by self::contactKey() of the requested address book URI and UID
	 * @throws \OCP\DB\Exception
	 */
	public function findContacts(string $userId, array $refs): array {
		/** @var array<int, array{book: array{id: int, uri: string, displayName: string, readOnly: bool}, uids: array<string, list<string>>}> $byBook */
		$byBook = [];
		foreach ($refs as $ref) {
			$book = $this->findAddressBook($userId, $ref['addressBook']);
			if ($book === null) {
				continue;
			}
			$byBook[$book['id']] ??= ['book' => $book, 'uids' => []];
			// Remember under which address book URI each UID was asked for
			$byBook[$book['id']]['uids'][$ref['uid']][] = $ref['addressBook'];
		}

		$contacts = [];
		foreach ($byBook as $bookId => $entry) {
			foreach (array_chunk(array_keys($entry['uids']), self::CARD_CHUNK_SIZE) as $uids) {
				$qb = $this->db->getQueryBuilder();
				$qb->select('uri')
					->from('cards')
					->where($qb->expr()->eq('addressbookid', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->in('uid', $qb->createNamedParameter(array_map('strval', $uids), IQueryBuilder::PARAM_STR_ARRAY)));
				$result = $qb->executeQuery();
				$uris = [];
				while ($row = $result->fetch()) {
					$uris[] = (string)$row['uri'];
				}
				$result->closeCursor();
				if (count($uris) === 0) {
					continue;
				}
				/** @var array<string, mixed> $row */
				foreach ($this->cardDavBackend->getMultipleCards($bookId, $uris) as $row) {
					$card = $this->rowToCard($entry['book'], $row);
					if ($card === null) {
						continue;
					}
					foreach ($entry['uids'][$card->getUid()] ?? [] as $requestedUri) {
						$contacts[self::contactKey($requestedUri, $card->getUid())] = $card;
					}
				}
			}
		}
		return $contacts;
	}

	public static function contactKey(string $addressBookUri, string $uid): string {
		return $addressBookUri . "\0" . $uid;
	}

	/**
	 * The page of the contact in the Contacts app, or null when that app is not available to the user.
	 */
	public function getContactUrl(string $userId, ContactCard $contact): ?string {
		if (!$this->appManager->isEnabledForUser('contacts')) {
			return null;
		}
		// The Contacts app knows the address book by the last segment of its DAV href
		return $this->urlGenerator->linkToRouteAbsolute('contacts.contacts.direct', [
			'contact' => $contact->getUid() . '~' . \Sabre\HTTP\encodePath($contact->getAddressBookUri()),
		]);
	}

	/**
	 * Where the photo of the contact can be fetched, which is the same endpoint the Contacts app uses.
	 */
	public function getPhotoUrl(string $userId, ContactCard $contact): string {
		return $this->urlGenerator->getAbsoluteURL(
			'remote.php/dav/addressbooks/users/' . rawurlencode($userId) . '/' . rawurlencode($contact->getAddressBookUri()) . '/' . rawurlencode($contact->getUri()) . '?photo'
		);
	}

	/**
	 * @return array{uid: string, addressBook: string, addressBookName: string, displayName: string, hasPhoto: bool, readOnly: bool, url: string|null, photoUrl: string|null}
	 */
	public function serializeContact(string $userId, ContactCard $contact): array {
		return array_merge($contact->toArray(), [
			'url' => $this->getContactUrl($userId, $contact),
			'photoUrl' => $contact->hasPhoto() ? $this->getPhotoUrl($userId, $contact) : null,
		]);
	}

	/**
	 * @param array{id: int, uri: string, displayName: string, readOnly: bool} $book
	 * @param array $row A row of the cards table
	 */
	private function rowToCard(array $book, array $row): ?ContactCard {
		$cardData = $row['carddata'] ?? null;
		if (is_resource($cardData)) {
			$cardData = stream_get_contents($cardData);
		}
		if (!is_string($cardData) || $cardData === '') {
			return null;
		}
		$card = new ContactCard(
			$book['id'],
			$book['uri'],
			$book['displayName'],
			$book['readOnly'],
			(string)$row['uri'],
			isset($row['uid']) ? (string)$row['uid'] : null,
			$cardData,
		);
		try {
			if ($card->getUid() === '') {
				return null;
			}
		} catch (\Throwable $e) {
			// Unparsable card data
			return null;
		}
		return $card;
	}
}
