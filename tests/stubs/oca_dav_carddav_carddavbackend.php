<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
namespace OCA\DAV\CardDAV;

use Sabre\CardDAV\Backend\BackendInterface;
use Sabre\CardDAV\Backend\SyncSupport;

class CardDavBackend implements BackendInterface, SyncSupport {
	/**
	 * @param string $principalUri
	 * @return array
	 */
	public function getAddressBooksForUser($principalUri) {
	}

	/**
	 * @param mixed $addressbookId
	 * @return array
	 */
	public function getCards($addressbookId) {
	}

	/**
	 * @param mixed $addressBookId
	 * @param string $cardUri
	 * @return array|false
	 */
	public function getCard($addressBookId, $cardUri) {
	}

	/**
	 * @param mixed $addressBookId
	 * @param array $uris
	 * @return array
	 */
	public function getMultipleCards($addressBookId, array $uris) {
	}

	public function getCardByUid(int $addressBookId, string $uid): ?array {
	}
}
