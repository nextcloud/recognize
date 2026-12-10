#!/usr/bin/env bash
#
# Copyright (c) 2026 The Recognize contributors.
# This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
#
# End-to-end check of linking face clusters to contacts, used by full-run-test.yml.
# Run it from the root of the Nextcloud server, with SQLite as the database.
#
#   contact-linking-e2e.sh setup <photo dir>  Create a contact for every <Person_Name>_0ID.jpg in <photo dir>,
#                                             with that picture as the contact photo
#   contact-linking-e2e.sh check <photo dir>  Assert that every such contact was linked automatically to
#                                             exactly one face cluster, and that this cluster mostly holds
#                                             photos of that person
#
# The ID photos are kept out of the files that are uploaded, so the contact photos
# are pictures the face clusters have never seen.

set -euo pipefail

USER_ID=admin
PASSWORD=password
ADDRESS_BOOK=contacts
BASE_URL=http://localhost:8080
DB=data/nextcloud.db

sq() { sqlite3 -cmd ".timeout 60000" "$DB" "$1"; }

# Sao_Mai_0ID.jpg -> Sao_Mai
person_of() { basename "$1" _0ID.jpg; }
# Sao_Mai -> sao-mai
uid_of() { echo "$1" | tr '[:upper:]_' '[:lower:]-'; }

setup() {
	local photo_dir=$1
	# The default address book may already exist, as it is created on the first login
	./occ dav:create-addressbook "$USER_ID" "$ADDRESS_BOOK" || true

	for photo in "$photo_dir"/*_0ID.jpg; do
		local person uid card
		person=$(person_of "$photo")
		uid=$(uid_of "$person")
		card=$(mktemp)
		printf 'BEGIN:VCARD\r\nVERSION:4.0\r\nUID:%s\r\nFN:%s\r\nPHOTO:data:image/jpeg;base64,%s\r\nEND:VCARD\r\n' \
			"$uid" "${person//_/ }" "$(base64 -w0 "$photo")" > "$card"
		curl --fail --silent --show-error -u "$USER_ID:$PASSWORD" -X PUT \
			-H 'Content-Type: text/vcard; charset=utf-8' --data-binary "@$card" \
			"$BASE_URL/remote.php/dav/addressbooks/users/$USER_ID/$ADDRESS_BOOK/$uid.vcf"
		rm "$card"
		echo "Created contact $uid"
	done
}

check() {
	local photo_dir=$1
	local failed=0

	echo 'Face clusters:'
	sq "select c.id, c.title, c.contact_uid, c.contact_link_source, count(d.id) from oc_recognize_face_clusters c left join oc_recognize_face_detections d on d.cluster_id = c.id where c.user_id = '$USER_ID' group by c.id;"
	echo 'Cached contact faces:'
	sq "select contact_uid, face_count, vector is not null from oc_recognize_contact_faces where user_id = '$USER_ID';"

	for photo in "$photo_dir"/*_0ID.jpg; do
		local person uid clusters cluster source total own
		person=$(person_of "$photo")
		uid=$(uid_of "$person")

		clusters=$(sq "select count(*) from oc_recognize_face_clusters where user_id = '$USER_ID' and contact_address_book = '$ADDRESS_BOOK' and contact_uid = '$uid';")
		if [ "$clusters" -ne 1 ]; then
			echo "::error title=Contact not linked::Contact $uid is linked to $clusters face clusters instead of 1"
			failed=1
			continue
		fi

		cluster=$(sq "select id from oc_recognize_face_clusters where user_id = '$USER_ID' and contact_uid = '$uid';")
		source=$(sq "select contact_link_source from oc_recognize_face_clusters where id = $cluster;")
		if [ "$source" != 'auto' ]; then
			echo "::error title=Wrong link source::Cluster $cluster is linked to $uid with source '$source' instead of 'auto'"
			failed=1
		fi

		# The photos were uploaded flat into the user's root, so their name tells whose they are
		total=$(sq "select count(*) from oc_recognize_face_detections where cluster_id = $cluster;")
		own=$(sq "select count(*) from oc_recognize_face_detections d join oc_filecache f on f.fileid = d.file_id where d.cluster_id = $cluster and f.name like '${person}\_%' escape '\\';")
		echo "Contact $uid -> cluster $cluster: $own of $total detections are photos of $person"
		if [ $((own * 2)) -le "$total" ]; then
			echo "::error title=Linked to the wrong cluster::Contact $uid is linked to cluster $cluster, of whose $total detections only $own are photos of $person"
			failed=1
		fi
	done

	# The photos handed over for analysis in TaskProcessing mode must be gone
	local leftover
	leftover=$(find "data/$USER_ID/files/.recognize-contact-photos" -type f ! -name .nomedia 2>/dev/null | wc -l)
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
