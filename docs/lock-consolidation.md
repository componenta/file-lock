# Keyed file lock consolidation

Source: componenta/lock at `3ce662d3c746f9b70855985e363a4444c832e733` (staged module `integration/file-lock`). Destination: componenta/file-lock, branch `refactor/unify-lock-contracts`.

- Move `FileLockManager` and its internal ownership handle into the existing `Componenta\Stdlib` namespace. Keep the sole `Componenta\Lock\LockMode`, core interfaces and native lock implementation. No alias, replacement package, or version publication.
- Preserve the exact key mapping, lock ownership, release errors, no-TTL semantics and coordination scope.
- Move the 11 portable contracts and all five POSIX diagnostics into the existing contract discovery path. Reuse the native Check and Child harnesses. Process coverage and physical mutation runners exercise the merged source/test set. Keep the 90% gates and count all generated mutants; previous adapter scores are historical, not the merged score.
- Run the full native Linux/Windows × PHP 8.4/8.5 matrix, merged process coverage, Linux mutation and Windows residual checks before final acceptance. The old module is removed from the Lock unification branch only after the destination contracts pass.

## Verified consolidation, 2026-12-10

Source and tests at `48d6693c2be2a7b62a700c0459632097a38c1bf2` passed [all four Linux/Windows × PHP 8.4/8.5 contract configurations](https://github.com/componenta/file-lock/actions/runs/48586067790). Linux: 92 portable/Pest scenarios, 447 Pest assertions, merged statement coverage 355/368 (96.47%, 67 child reports); Windows: 58 portable scenarios. PHPStan MAX passed on all platforms. The [full cross-platform mutation audit](https://github.com/componenta/file-lock/actions/runs/48586067651) detected 469/499 mutations (93.988%; 464 on Linux plus 5 on Windows, 30 residual). The complete denominator was retained; both 90% floors passed. The old module was removed from the Lock unification branch at `526fb23957dcb8e3bf16db3864233509261d6527`. Neither main branch nor a release was changed.

The shared key validator is now owned by the core Lock library. FileLockManager delegates directly; the filename mapping, exception type, accepted bytes and native synchronization are unchanged. Existing contract tests verify the public acquisition seam. The new dependency is provisionally `^1.1`; CI uses a local path fixture of exact core commit `f92456018d12ca9cb98e9e568e7b68e78d93d7d0` until a stable release is authorized. The same source is used in Linux and Windows mutation runs.

## Lock / Clock integration

The new core `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` and Clock `b0ca06ebc4af660e70e533ab1a8528a4d7e50cb9` are pinned in every Linux/Windows contract and mutation job, using provisional Lock 2.0 and Clock 2.1 metadata. The existing actual-file waiting test uses ManualMonotonicClock and the shared SleeperInterface while releasing the real first owner; it retains the exact 2 ms acquisition observation, shared mode and conditional ownership checks. No File Lock production source is changed in this slice. Both dependency trees participate in the existing physical mutation source manifests. No release authorized.

## Shared Clock fixture alignment

The candidate contract and mutation matrices pin Clock `728700c39c9524abb3e13b954aab1b21bdd35151` instead of `b0ca06ebc4af660e70e533ab1a8528a4d7e50cb9` to exercise shared raw-reading validation and the integer fast path. The exact-source guards include MonotonicReading and MonotonicClock. The Lock core source and physical mutation checks are unchanged. Historical results remain attached to their original revisions. Acceptance requires a successful new CI run; no release is authorized.
