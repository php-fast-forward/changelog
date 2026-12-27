---
category: fixed
type: patch
issue: 128
---

Retry automatic pull request reference discovery once with a smaller Git blob filter when the filtered response for the original head exceeds 64 MiB.
