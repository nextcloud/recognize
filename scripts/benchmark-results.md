# Clustering benchmark results

Measured with `scripts/benchmark-clustering.php` on synthetic,
embedding-like data (128 dimensions, 25 detections per person,
well-separated persons) in this development environment
(PHP 8.5, single machine). Re-run locally with:

```
php scripts/benchmark-clustering.php 250 1000 5000 20000
```

| Detections | Persons | Wall time | Peak memory | Clusters found |
|---:|---:|---:|---:|---:|
| 250 | 10 | 0.06 s | 6 MB | 10 |
| 1,000 | 40 | 0.94 s | 24 MB | 40 |
| 5,000 | 200 | 5.9 s | 182 MB | 200 |
| 20,000 | 800 | 124 s | 2,912 MB | 800 |

Notes:

* Time and memory grow superlinearly. The dual-tree implementation
  keeps quadratic interpoint-distance caches (`MrdBallTree` /
  `MstSolver`), which dominate both. Extrapolating to 1M+
  detections in one batch is not viable; production runs are
  bounded by `FaceClusterAnalyzer`'s batch sizes and the PHP
  memory limit, at the cost of more partial clustering rounds.
* All synthetic persons were found at every size (clusters ==
  persons), so the numbers measure the algorithm's scaling on
  separable data, not accuracy on real embeddings.
* These numbers are a starting point for todo.md P3/P4 work
  (streaming/blocked core-distance computation, persistent
  workers), not a claim about production instances, whose
  hardware and data differ.
