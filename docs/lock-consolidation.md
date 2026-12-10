# Keyed file lock consolidation

Source: componenta/lock at `3ce662d3c746f9b70855985e363a4444c832e733` (staged module `integration/file-lock`). Destination: componenta/file-lock, branch `refactor/unify-lock-contracts`.

- Move `FileLockManager` and its internal ownership handle into the existing `Componenta\Stdlib` namespace. Keep the sole `Componenta\Lock\LockMode`, core interfaces and native lock implementation. No alias, replacement package, or version publication.
- Preserve the exact key mapping, lock ownership, release errors, no-TTL semantics and coordination scope.
- Move the 11 portable contracts and all five POSIX diagnostics into the existing contract discovery path. Reuse the native Check and Child harnesses. Process coverage and physical mutation runners exercise the merged source/test set. Keep the 90% gates and count all generated mutants; previous adapter scores are historical, not the merged score.
- Run the full native Linux/Windows × PHP 8.4/8.5 matrix, merged process coverage, Linux mutation and Windows residual checks before final acceptance. The old module is removed from the Lock unification branch only after the destination contracts pass.
