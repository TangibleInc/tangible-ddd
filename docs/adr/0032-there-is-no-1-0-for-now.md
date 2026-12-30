---
status: accepted (owner ruling, 2026-12-30)
---

# There is no 1.0 for now; 0.9 is followed by 0.10 and 0.11

The version keeps its leading zero whatever a release contains: after the 0.9 line come 0.10, 0.11 and so on, and going to 1.0 takes a new ruling. Reaching feature parity between the hosts, or a large release, is not a reason for it. Release numbers stay contiguous ([0009](0009-contiguous-version-tags.md)). The loader compares versions part by part, so 0.10.0 wins over 0.9.7 when a site holds both. Composer reads `^0.9.6` as "0.9 only", so a consumer changes its constraint to move to 0.10. That protects its build and not its site: the newest copy on a site serves every plugin there ([0008](0008-framework-first-consumers-follow-ledger.md)), so what a release changes for existing consumers still goes into the ledger.
