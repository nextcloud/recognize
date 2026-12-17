#!/usr/bin/env bash
#
# Copyright (c) 2026 The Recognize contributors.
# This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
#
# End-to-end check of linking face clusters to contacts, used by cluster-faces-test.yml.
# Run it from the root of the Nextcloud server, with SQLite as the database.
#
#   contact-linking-e2e.sh setup <photo dir>  Create a contact for every <Identity>.jpg in <photo dir>,
#                                             with that picture as the contact photo
#   contact-linking-e2e.sh check <photo dir>  Score the links that were made automatically
#
# The photos of <Identity> in the user's files must sit in a folder named <Identity>,
# as in the IMDb-Face set, and the contact photos must not be among them
# (select-contact-photos.js takes care of both).
#
# check scores every contact against the clusters:
#   linkable   some cluster holds mostly photos of the contact's identity, and a usable face
#              was found in the contact photo (face detection is scored elsewhere)
#   correct    the contact is linked to such a cluster
#   wrong      the contact is linked to a cluster that holds mostly photos of others
# and fails when
#   precision = correct / (correct + wrong) < MIN_LINK_PRECISION (default 0.9)
#   recall    = correct / linkable          < MIN_LINK_RECALL    (default 0.7)
# A contact linked to more than one cluster, a link not marked 'auto' and contact
# photos left over from TaskProcessing always fail the check.

set -euo pipefail

USER_ID=admin
PASSWORD=password
ADDRESS_BOOK=contacts
BASE_URL=http://localhost:8080
DB=data/nextcloud.db
MIN_LINK_PRECISION=${MIN_LINK_PRECISION:-0.9}
MIN_LINK_RECALL=${MIN_LINK_RECALL:-0.7}

sq() { sqlite3 -cmd ".timeout 60000" "$DB" "$1"; }
# Quote a value for an SQL string literal
sql_quote() { printf "'%s'" "${1//\'/\'\'}"; }

# Some_Name.jpg -> Some_Name
person_of() { basename "$1" .jpg; }
# Avram_'Butch'_Kaplan -> avram--butch--kaplan; usable in URLs and SQL as is
uid_of() { echo "$1" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9]/-/g'; }
# Escape a vCard text value
vcard_text() { printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/,/\\,/g' -e 's/;/\\;/g'; }

setup() {
	local photo_dir=$1
	# The default address book may already exist, as it is created on the first login
	./occ dav:create-addressbook "$USER_ID" "$ADDRESS_BOOK" > /dev/null 2>&1 || true
	# Nextcloud puts an example contact, with a photo, into the default address book.
	# Remove it and anything else in there, so the address book holds only our contacts.
	local card_uri
	for card_uri in $(sq "select c.uri from oc_cards c join oc_addressbooks a on a.id = c.addressbookid where a.principaluri = 'principals/users/$USER_ID' and a.uri = '$ADDRESS_BOOK';"); do
		curl --fail --silent --show-error -u "$USER_ID:$PASSWORD" -X DELETE \
			"$BASE_URL/remote.php/dav/addressbooks/users/$USER_ID/$ADDRESS_BOOK/$card_uri"
	done

	local count=0
	for photo in "$photo_dir"/*.jpg; do
		local person uid card
		person=$(person_of "$photo")
		uid=$(uid_of "$person")
		card=$(mktemp)
		printf 'BEGIN:VCARD\r\nVERSION:4.0\r\nUID:%s\r\nFN:%s\r\nPHOTO:data:image/jpeg;base64,%s\r\nEND:VCARD\r\n' \
			"$uid" "$(vcard_text "${person//_/ }")" "$(base64 -w0 "$photo")" > "$card"
		curl --fail --silent --show-error -u "$USER_ID:$PASSWORD" -X PUT \
			-H 'Content-Type: text/vcard; charset=utf-8' --data-binary "@$card" \
			"$BASE_URL/remote.php/dav/addressbooks/users/$USER_ID/$ADDRESS_BOOK/$uid.vcf"
		rm "$card"
		count=$((count + 1))
	done
	echo "Created $count contacts"
}

check() {
	local photo_dir=$1
	local failed=0 contacts=0 with_cluster=0 linkable=0 correct=0 wrong=0

	echo 'Automatically linked face clusters:'
	sq "select c.id, c.contact_uid, count(d.id) from oc_recognize_face_clusters c left join oc_recognize_face_detections d on d.cluster_id = c.id where c.user_id = '$USER_ID' and c.contact_uid is not null group by c.id;"
	echo 'Cached contact faces (uid, faces found, usable):'
	sq "select contact_uid, face_count, face_vector is not null from oc_recognize_contact_faces where user_id = '$USER_ID';"

	# Detections per cluster and person, where the person is the name of the folder the photo is in
	local per_cluster="select d.cluster_id as cluster_id, p.name as person, count(*) as n
		from oc_recognize_face_detections d
		join oc_filecache f on f.fileid = d.file_id
		join oc_filecache p on p.fileid = f.parent
		where d.user_id = '$USER_ID' and d.cluster_id is not null
		group by d.cluster_id, p.name"
	local totals="select cluster_id, sum(n) as total from ($per_cluster) group by cluster_id"

	for photo in "$photo_dir"/*.jpg; do
		local person uid quoted clusters cluster source total own
		person=$(person_of "$photo")
		uid=$(uid_of "$person")
		quoted=$(sql_quote "$person")
		contacts=$((contacts + 1))

		# Is there a cluster that holds mostly photos of this person, and a usable face in the contact photo?
		if [ "$(sq "select count(*) from ($per_cluster) pc join ($totals) t using (cluster_id) where pc.person = $quoted and pc.n * 2 > t.total;")" -gt 0 ]; then
			with_cluster=$((with_cluster + 1))
			if [ "$(sq "select count(*) from oc_recognize_contact_faces where user_id = '$USER_ID' and address_book = '$ADDRESS_BOOK' and contact_uid = '$uid' and face_vector is not null;")" -gt 0 ]; then
				linkable=$((linkable + 1))
			fi
		fi

		clusters=$(sq "select count(*) from oc_recognize_face_clusters where user_id = '$USER_ID' and contact_address_book = '$ADDRESS_BOOK' and contact_uid = '$uid';")
		if [ "$clusters" -eq 0 ]; then
			continue
		fi
		if [ "$clusters" -gt 1 ]; then
			echo "::error title=Contact linked twice::Contact $uid is linked to $clusters face clusters"
			failed=1
			continue
		fi

		cluster=$(sq "select id from oc_recognize_face_clusters where user_id = '$USER_ID' and contact_address_book = '$ADDRESS_BOOK' and contact_uid = '$uid';")
		source=$(sq "select contact_link_source from oc_recognize_face_clusters where id = $cluster;")
		if [ "$source" != 'auto' ]; then
			echo "::error title=Wrong link source::Cluster $cluster is linked to $uid with source '$source' instead of 'auto'"
			failed=1
		fi

		total=$(sq "select count(*) from oc_recognize_face_detections where cluster_id = $cluster;")
		own=$(sq "select coalesce(sum(n), 0) from ($per_cluster) where cluster_id = $cluster and person = $quoted;")
		if [ $((own * 2)) -gt "$total" ]; then
			correct=$((correct + 1))
		else
			wrong=$((wrong + 1))
			echo "Wrong link: contact $uid -> cluster $cluster, of whose $total detections $own are photos of $person"
		fi
	done

	local precision recall
	precision=$(awk -v c="$correct" -v w="$wrong" 'BEGIN { printf "%.4f", (c + w) ? c / (c + w) : 1 }')
	recall=$(awk -v c="$correct" -v l="$linkable" 'BEGIN { printf "%.4f", l ? c / l : 0 }')
	echo "contacts=$contacts with_cluster=$with_cluster linkable=$linkable correct=$correct wrong=$wrong precision=$precision recall=$recall"
	if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
		{
			echo "### Contact linking"
			echo
			echo "| contacts | with cluster | linkable | correct | wrong | precision | recall |"
			echo "|---|---|---|---|---|---|---|"
			echo "| $contacts | $with_cluster | $linkable | $correct | $wrong | $precision | $recall |"
		} >> "$GITHUB_STEP_SUMMARY"
	fi

	if [ "$linkable" -eq 0 ]; then
		echo "::error title=Nothing to link::No cluster holds mostly photos of any contact's identity, so linking was not tested"
		failed=1
	fi
	if awk -v v="$precision" -v min="$MIN_LINK_PRECISION" 'BEGIN { exit !(v < min) }'; then
		echo "::error title=Link precision too low::$precision < $MIN_LINK_PRECISION: $wrong of $((correct + wrong)) links point to a cluster of someone else"
		failed=1
	fi
	if awk -v v="$recall" -v min="$MIN_LINK_RECALL" 'BEGIN { exit !(v < min) }'; then
		echo "::error title=Link recall too low::$recall < $MIN_LINK_RECALL: only $correct of $linkable linkable contacts were linked to their cluster"
		failed=1
	fi

	# The photos handed over for analysis in TaskProcessing mode must be gone
	local leftover
	leftover=0
	if [ -d "data/$USER_ID/files/.recognize-contact-photos" ]; then
		leftover=$(find "data/$USER_ID/files/.recognize-contact-photos" -type f ! -name .nomedia | wc -l)
	fi
	if [ "$leftover" -ne 0 ]; then
		echo "::error title=Contact photos left over::$leftover contact photos handed over for analysis were not deleted"
		failed=1
	fi

	return $failed
}

case "${1:-}" in
	setup) setup "$2" ;;
	check) check "$2" ;;
	*) echo "Usage: $0 setup|check <photo dir>" >&2; exit 2 ;;
esac
