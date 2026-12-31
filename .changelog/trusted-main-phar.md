---
category: changed
type: patch
issue: 178
---

Builds the release CLI once on the current main commit before preparing the signed version pull request. Its final check verifies the same artifact and reports when main has moved.
