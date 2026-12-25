---
category: fixed
type: patch
---

Provide a default-branch dispatch to recover a missing Dependabot fragment when the privileged PR event cannot start. Recovery verifies the exact PR head and signed bot metadata and leaves the contribution check required.
