---
status: accepted (owner ruling, 2026-12-30)
---

# There is no 1.0 for now, and 0.9.x goes on until there is a reason for 0.10

Releases go on as 0.9.8, 0.9.9, 0.9.10 and so on. The middle number moves, to 0.10 and later 0.11, only for a stated reason, and going to 1.0 takes a new ruling. Feature parity between the hosts, a large release or a changed behaviour is not such a reason by itself: 0.9.6 and 0.9.7 changed behaviour too, and said so in the changelog and the [release ledger](../migration-0.2-to-0.3.md). A new middle number would not shield a consumer either. Composer reads `^0.9.6` as "0.9 only", so every consumer would have to change its constraint to build against 0.10, while the newest copy on a site serves every plugin there whatever their constraints say ([0008](0008-framework-first-consumers-follow-ledger.md)). Release numbers stay contiguous ([0009](0009-contiguous-version-tags.md)). The loader compares versions part by part, so 0.9.10 wins over 0.9.9, and 0.10.0 over both.
