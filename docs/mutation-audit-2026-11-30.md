# Residual mutation audit — 2026-11-30

## Scope and reproducibility

Production sources were unchanged during this pass. The starting revision was
[0176d67](https://github.com/componenta/file-lock/commit/0176d678ef22ba716ca3f13b45768a4880256b77);
the final tested revision is
[0e4c048](https://github.com/componenta/file-lock/commit/0e4c0488d6c85ce252e94f3c84c13220ecc882dc).
Source locations below refer to that unchanged production tree.

| Metric | Baseline | Final |
| --- | ---: | ---: |
| Linux contract scenarios | 66 | 73 |
| Windows contract scenarios | 43 | 44 |
| Merged executable lines | 311/321 | 312/321 (97.20%) |
| Linux mutants killed | 382/423 | 393/423 (92.91%) |
| Additional Windows kills | 4 | 4 |
| Cross-platform strict score | 386/423 (91.25%) | 397/423 (93.85%) |
| Remaining mutants | 37 | 26 |
| Timeouts / invalid / execution errors | 0 | 0 |

Evidence: [baseline mutation run](https://github.com/componenta/file-lock/actions/runs/46483005780),
[final contract and coverage run](https://github.com/componenta/file-lock/actions/runs/46485252139),
[final mutation run](https://github.com/componenta/file-lock/actions/runs/46485252266).
The generated and combined JSON reports are available as workflow artifacts.
No mutation exclusions were introduced. The review below is a semantic
classification under the documented supported contract, not a proof of
equivalence for arbitrary application code, hostile directory changes or
malformed internal objects. All survivors remain in the score denominator.

## All 41 baseline Linux survivors

### Detected on Windows (4)

| Source location | Mutator | Reason |
| --- | --- | --- |
| Internal/LocalLockFile.php:25 | LogicalAndSingleSubExprNegation | Windows trailing separator rules |
| Internal/LocalLockFile.php:32 | Identical | Windows-specific name validation |
| Internal/LocalLockFile.php:33 | MethodCallRemoval | Windows reserved device names |
| Internal/LocalLockFile.php:62 | IncrementInteger | Platform-specific directory mode bits |

### Detected after strengthening the tests (11)

| Source location | Mutator | Observation |
| --- | --- | --- |
| FileLockGuard.php:70 | MethodCallRemoval | Replaced path reaches native flock before validation |
| FileLockGuard.php:107 | ReturnRemoval | Releasing an already released guard after fork ceases to be idempotent |
| Internal/LocalLockFile.php:38 | UnwrapRtrim | Incorrect root path normalization |
| Internal/LocalLockFile.php:53 | ReturnRemoval | Canonical path unnecessarily requires usable directory identity |
| Internal/LocalLockFile.php:116 | MethodCallRemoval | Open returns an invalidated owned descriptor |
| Internal/LocalLockFile.php:163 | MethodCallRemoval | Retained alias keeps an owned descriptor open after destruction |
| Internal/LocalLockFile.php:108 | Throw_ | FIFO substitution loses the infrastructure error classification |
| Internal/LocalLockFile.php:175 | LogicalOr | Added retry changes the metadata boundary exercised by the special-file scenario |
| Internal/LocalLockFile.php:180 | MethodCallRemoval | A previously observed invalid symlink can be accepted on retry |
| Internal/LocalLockFile.php:181 | FunctionCallRemoval | Retry can read stale cached metadata |
| Internal/LocalLockFile.php:183 | DecrementInteger | Persistent unknown identity can proceed to open/create |

Ten of these changes were separately applied to isolated local copies and
verified to fail the new contract tests. The additional LogicalOr mutation was
detected by the full suite. That extra retry is not independently established
as a production defect: an earlier rejection of a substituted special file
can be safe even if it changes the causal exception. The original source
remains unchanged.

### Remaining on both platforms (26)

| Source location | Mutator(s) | Count | Classification and reasoning |
| --- | --- | ---: | --- |
| FileLockGuard.php:118 | ReturnRemoval | 1 | Redundant fallthrough after forget; no held lock remains. |
| FileLockGuard.php:149 | FalseValue | 1 | Inaccessible held flag when the stream is null; observable isHeld remains false. |
| FileLockGuard.php:222 | UnwrapFinally | 1 | All Throwable failures are caught; forget still follows the try/catch on ordinary unwinding. |
| FileLockGuard.php:85 | MethodCallRemoval | 1 | Failed forked acquisition has no returned guard; ordinary destructor unwinding forgets the local reference. Keep explicit early abandonment. |
| FileLockGuard.php:86 | Throw_ | 1 | After forget, release is a no-op; cleanup still rethrows the original failure. |
| FileLockSet.php:82 | TrueValue | 1 | Only associative keys are consumed; the boolean values are unused. |
| FileLockSet.php:152 | LogicalOr | 1 | Extra destructor call in an empty/inherited state is harmless in the documented lifecycle because release rejects live inherited ownership. |
| FileLockSet.php:153 | ReturnRemoval | 1 | Same defense-in-depth destructor boundary; exceptions are caught. |
| Internal/FileLockNative.php:105 | DecrementInteger | 1 | Both initial sentinels are distinct from the native contention value 1. |
| FileLock.php:51 | Throw_ | 1 | Unreachable after FileLockCleanup::run with a non-null original failure. |
| FileLockGuard.php:89 | Throw_ | 1 | Same unreachable fallback. |
| FileLockSet.php:99 | Throw_ | 1 | Same unreachable fallback. |
| Internal/LocalLockFile.php:122 | Throw_ | 1 | Same unreachable fallback. |
| Internal/FileLockNative.php:26 | TrueValue | 1 | Repeats immutable native-function availability checks; overhead only. |
| Internal/LocalLockFile.php:58 | DecrementInteger, LessThan | 2 | Additional bounded directory identity observations; possible timing/availability difference during churn, not a proven mutual-exclusion violation. |
| Internal/LocalLockFile.php:60 | FunctionCallRemoval | 1 | Redundant stat-cache clear under ordinary distinct path observations; retain for freshness defense. |
| FileLockSet.php:129 | UnwrapArrayReverse | 1 | Changes order of closing remaining descriptors after acquired guards have been unwound; may change cleanup diagnostic order, not guaranteed unacquired-file close order. |
| Internal/FileLockNative.php:33 | DecrementInteger, IncrementInteger | 2 | Changes numeric ErrorException code only; no stable diagnostic code promised. |
| Internal/FileLockNative.php:67 | Throw_ | 1 | Native false-stat access would raise a warning converted to the same infrastructure failure; original explicit failure is clearer and safer. |
| Internal/LocalLockFile.php:74 | TrueValue | 1 | Changes capture of stat/realpath warnings and their causal exception; failure category remains infrastructure. |
| Internal/LocalLockFile.php:73 | Throw_ | 1 | Missing string return becomes a TypeError wrapped by the native scope; original explicit failure is preferable. |
| FileLockGuard.php:220 | ReturnRemoval | 1 | Protects partial construction/uninitialized objects; no supported client obtains such a guard. |
| Internal/LocalLockFile.php:202 | DecrementInteger | 1 | Unknown zero identity is rejected by earlier checks or identity comparisons; retain explicit defensive check. |
| Internal/LocalLockFile.php:203 | Throw_ | 1 | Same defensive check. |

Group totals: 9 redundant under the supported lifecycle/value semantics,
4 unreachable cleanup fallbacks, 4 overhead/freshness variants, 6 diagnostic
or cleanup-order differences, and 3 defensive/uninitialized-state variants.
No new proven public-contract defect was identified in the remaining group.
The 26 are deliberately not marked ignored or formally equivalent.

## Remaining limits

- Tests and full AST generation were executed on Linux PHP 8.4; exact Linux
  survivors were rechecked on Windows PHP 8.4. The ordinary contract suite
  also passed PHP 8.5 on both platforms. This is not exhaustive mutation
  testing of every platform, filesystem or PHP version.
- Existing lock-directory trust, advisory locking and fork restrictions remain.
- The rare Windows zero-inode failure observed in an earlier audit was not
  observed in the final CI matrix. Its precise native root cause is not
  established; bounded fresh metadata retries and fail-closed behavior remain.
- Stable release is still blocked by the development Clock dependency. No
  consumers were migrated and no release was published during this audit.

The CI floor checks use the complete merged line and cross-platform mutation
counts, with exact integer comparisons at 90%. The mutation workflow must
finish both platform phases before the floor is evaluated.
