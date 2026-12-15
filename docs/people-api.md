# People API design proposal (draft)

Status: proposal, not implemented. This document describes how a
compact JSON API for the people overview could be built on the
mapper-level building blocks that already exist, without changing
the WebDAV faces API that Memories/Photos rely on today.

## Motivation

The DAV faces endpoints (`recognize/{user}/faces`) enumerate
*all* people and, per person, *all* photos. That contract is
correct for sync clients, but a people overview in a browser only
needs, per person: stable id, display name, photo count and one
preview reference — for one page at a time.

## Building blocks (already in the codebase)

* `FaceClusterMapper::findByUserIdPaginated($userId, $afterId, $limit)`
  — cursor pagination over non-empty clusters, ordered by cluster id.
* `FaceDetectionMapper::findByClusterIdPaginated($clusterId, $afterId, $limit)`
  — cursor pagination over one person's detections (without vectors).
* `FaceDetectionMapper::countByClusterId()` /
  `findFileIdsByClusterId()` — cheap counts; the latter plus a
  user-folder node check gives permission-checked visible counts.
* Preview selection with a persisted reference
  (`recognize_face_clusters.preview_detection_id`, validated on use).

## Proposed endpoints

All under `/apps/recognize/api/v1/people`, OCS-authenticated as the
current user; every query is scoped to that user and file
accessibility is resolved through the user folder (never by id
 alone), exactly like the DAV layer.

### `GET /people?after_id={id}&limit=100`

Returns one page of people:

```json
{
  "people": [
    {
      "id": 123,
      "title": "Jane Doe",
      "photo_count": 42,
      "detection_count": 57,
      "preview": { "file_id": 9001, "detection_id": 8115 }
    }
  ],
  "next_after_id": 456
}
```

* `id` is the stable cluster id (never the mutable title; the DAV
  layer accepts both, this API only uses ids).
* `null` values: `next_after_id: null` on the last page.
* `limit` is clamped server-side (1–1000, default 100).
* `photo_count` counts distinct accessible files;
  `detection_count` counts detections. Computing both per person
  for a page is one `GROUP BY cluster_id` aggregate over the
  page's ids (no N+1), restricted to files the user can access
  via the same distinct-file resolution the DAV counts use.

### `GET /people/{id}/photos?after_id={detectionId}&limit=200`

One page of a person's detections without vectors:
`detection_id`, `file_id`, geometry (`x/y/width/height`).

### `GET /people/photos?cluster_ids=1,2,3&after_id=...`

Intersection/union over several people for multi-select views:
detections whose `cluster_id` is in the set, cursor-paginated by
detection id. This is a single `IN` query; no per-person fan-out.

## Deliberate non-goals

* No changes to the DAV faces API or its payloads.
* No incremental sync protocol in v1; `after_id` cursors are
  stable under inserts of new clusters/detections (ids only grow),
  but deletions of already-seen entries are simply absent from
  later pages. A `modified_since` sync would need change
  timestamps on clusters/detections first.
* No server-side thumbnail generation: previews stay references
  (`file_id` + detection geometry); clients keep using the
  existing preview endpoints, which is also what makes preview
  caching/invalidation a client/files-layer concern.

## Open questions for maintainers

1. Should `photo_count` hide inaccessible files (current DAV
   `nbItems` semantics, slower) or report raw detection counts
   (cheaper aggregate, but leaks counts of inaccessible files)?
2. Sorting: by id (cursor-stable, proposed here) or by title
   (needs keyset pagination on `(title, id)` and is unstable
   under renames)?
3. Should the endpoint live in this app or in the Photos/Memories
   app that consumes it?
