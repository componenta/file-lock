# Componenta File Lock

Local whole-file synchronization for PHP 8.4+. One implementation of native file locking, with explicit ownership, bounded waiting and stable lock files.

**Dependencies:** Componenta Clock 2.x (`componenta/clock:^2.1`) and the shared Lock 2.x shared key and mode contracts (`componenta/lock:^2.0`).

## Public API

File-specific types are in `Componenta\Stdlib`. Import the sole mode enum from `Componenta\Lock\LockMode`; the file package does not declare or alias a separate enum.

| Type | Contract |
| --- | --- |
| `LockMode` | `Shared` (multiple cooperating readers), `Exclusive` (one owner). |
| `ResourceFileLock` | Acquire on an already-open native regular-file stream supplied by the caller. |
| `FileLock` | Open/create a separate stable lock file without truncating it; own its descriptor. |
| `FileLockGuard` | Single acquired lock; explicit idempotent release after successful release. |
| `FileLockSet` | All-or-nothing acquisition of a list of stable lock files in a consistent device/inode order. |
| `FileLockManager` | Keyed local locks implementing `Componenta\Lock\LockManagerInterface`; delegates to FileLock. |

Each acquisition facade offers:

| Method | Result |
| --- | --- |
| `acquire(stream/path/paths, LockMode)` | Wait indefinitely for ownership (no library-imposed timeout). |
| `tryAcquire(stream/path/paths, LockMode)` | Return the guard/set, or `null` only for actual contention. |
| `acquireUntil(stream/path/paths, LockMode, Deadline, ?SleeperInterface)` | Wait with a monotonic deadline; throw `FileLockTimeoutException` if expired. |

For a single lock, the result is `FileLockGuard`; for a list of paths, it is `FileLockSet`. A deadline must still be live when a native attempt starts. Use `tryAcquire()` for an immediate attempt, including a zero waiting budget. An attempt begun before expiry may finish later: this is not a hard real-time deadline or a filesystem I/O timeout. Waiting polls only on contention and sleeps at most about one millisecond between attempts (rounding fractional microseconds upward, with a minimum positive sleep of one microsecond); the optional sleeper is primarily for testing and application waiting policies.

Call `release()` in a `finally` block. Destruction is best-effort fallback and does not report cleanup failures. `FileLockGuard::isHeld()` reports logical ownership of a still-open stream in the original process, not an independent kernel query. Guards and sets cannot be cloned or serialized.

## Keyed resource locks

```php
use Componenta\Stdlib\FileLockManager;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;

$manager = new FileLockManager('/var/lib/my-app/locks');
$lock = (new LockWaiter())->acquireWithin($manager, 'order:42', 200, LockMode::Exclusive);
if ($lock !== null) {
    try {
        // Cooperating local processes use the same directory and key.
    } finally {
        $lock->release();
    }
}
```

`tryAcquire()` also performs a single immediate attempt. Both shared and exclusive modes are supported. The manager implements neither the lease nor fencing interfaces: `flock()` has no TTL or fencing sequence. The optional `LockWaiter` is the core's existing polling policy, not an I/O timeout.

### Coordination domain

- The directory must already exist, be application-private and trusted, and reside on a filesystem with suitable native whole-file locking and usable file identity. Its canonical absolute path is resolved when the manager is created (a later change of working directory has no effect).
- Every cooperating process must use the same directory and key mapping. Keys obey the core's byte-level policy (1–512 bytes, no ASCII controls), and are not interpreted as paths. A key maps to the filename `componenta-lock-v1-` followed by lowercase SHA-256 of its exact bytes and `.lock`. This portable mapping assumes no SHA-256 collision. The digest is not a confidentiality or authorization mechanism.
- The manager delegates descriptor ownership, file identity verification, locking and cleanup to the same native FileLock implementation in this package. Existing lock files are not truncated or deleted. Do not write application data into lock files, rename, delete, rotate or replace the lock directory or its contents while any participant might use them. Directory replacement by an external actor is outside the guarantees. Lock-file count grows with the distinct key set; do not admit an unbounded attacker-controlled key space. Plan directory maintenance only while all participants and inherited descriptors are quiescent.
- Native advisory `flock()` is not a security boundary or a distributed lease. It is not guaranteed on arbitrary shared/network filesystems, threaded SAPIs or filesystems without stable identity. The same native constraints described below apply.
- An owned handle must be released explicitly. Dropping it delegates best-effort cleanup to the native guard. `isHeld()` is a logical snapshot. A handle cannot be cloned, serialized or used in a forked child; an independent manager may acquire through a newly opened descriptor. Inherited open descriptors can still retain kernel ownership; never fork while relying on the child to release the parent's lock. Async signal-handler interference is outside the supported execution model.

### Manager errors

`null` means confirmed contention only. Invalid key syntax raises `InvalidArgumentException`. Directory or native acquisition failures raise `LockException` with the original cause when available. A native composite cleanup failure during acquisition raises `IndeterminateLockException`. Successful explicit release returns `true`; later calls return `false` without affecting a new owner. Any release failure is conservatively indeterminate. That handle will continue to throw `IndeterminateLockException` for ownership inspection and release, rather than reporting false ownership loss; native cleanup already attempted to close the descriptor. Reconcile uncertain outcomes at the application boundary.

## Ownership and filesystem constraints

- Borrowed streams must be native, open, regular local files. The caller must exclusively control their lock state, must not close, re-lock or otherwise manipulate that state during acquisition or while a guard is live, and must flush writes before releasing. Borrowed streams are never closed by the library. A second Componenta guard on the exact same live PHP resource is rejected; separately duplicated OS descriptors or external native locking are outside that check.
- Stable lock paths must be in an existing, application-private, trusted directory. All participating processes must agree on the same lock-file identity and locking protocol. The library never removes lock files, including on contention and failure. Do not rotate, rename or delete active lock files. Lock-file creation obeys the process umask; the caller owns directory permissions. Do not write application data into lock files.
- The opened descriptor is inspected; if the native metadata omits the inode, it is inspected once more without reopening the file. A still-missing identity is an infrastructure failure. Its immutable device/inode identity is compared with fresh directory-entry metadata before and after acquisition, and again between timed attempts. A path replacement observed during contention is an infrastructure error, not a timeout. POSIX symbolic/hard links and nonregular targets are rejected; nonblocking open avoids waiting on a substituted FIFO. These checks are defense in depth, not a guarantee against an attacker able to mutate the directory concurrently.
- For data files published by atomic rename, lock a separate stable file. A lock on the old data inode does not protect the new inode. Atomic file publication, flushing and durability are separate concerns.
- A set opens every distinct normalized path before locking, rejects different paths referring to one file, acquires in the same device/inode order, and releases partial acquisitions in reverse order. A shared deadline is not reset for each file. Duplicate normalized paths are deduplicated; an empty set is a no-op. Use the set API consistently for multi-resource operations: unrelated nested acquisitions or different protocols can still deadlock.
- Locks follow the platform's native `flock()` semantics. This is not a distributed lock, lease, fencing mechanism, mandatory security boundary, fair queue or guarantee on arbitrary network filesystems or process-level-locking threaded SAPIs. Linux/POSIX advisory and Windows locking semantics differ. Only use filesystems with working whole-file locking and usable file identity. See the [PHP documentation](https://www.php.net/manual/en/function.flock.php).
- Do not use inherited guards or lock sets after forking, or pass them between processes. Explicit release of an inherited live guard or set is rejected before its ownership state changes. A child must acquire independently opened descriptors; the destructor does not explicitly unlock a parent's inherited guard. POSIX lock-file descriptors use close-on-exec.

## Errors

The exceptions in `Componenta\Stdlib\Exception` implement `FileLockExceptionInterface`: `FileLockFailureException` (I/O or native failures), `FileLockTimeoutException` (elapsed deadline), `FileLockCleanupException` (retains both earlier and cleanup failures). Clock and sleeper runtime failures are reported as infrastructure errors, even when a collaborator throws an exception named like a lock timeout. Only expiry observed by the acquisition algorithm produces a timeout. Invalid arguments and ownership violations use standard argument/logic exceptions. Cleanup attempts every acquired resource even when a previous cleanup fails.

## Development

Run `composer install` and `composer check` (portable contract runner and maximum-level PHPStan). `composer test:pest` runs the same cases through Pest; `composer coverage` additionally reports parent-process coverage when a coverage driver is enabled. `composer coverage:processes` (Python 3 and Xdebug on Linux) merges actual child-process line hits into the executable-line set from Pest's Clover report. Workers terminated by a signal cannot flush their coverage. CI targets PHP 8.4 and 8.5 on Linux and Windows; Pest and coverage are exercised on Linux to avoid silent empty-suite discovery on Windows. The same contract cases can run without Composer: set `COMPONENTA_CLOCK_SRC` and `COMPONENTA_LOCK_SRC` to the actual Clock 2.x and Lock 2.x source directories and run `php tests/run.php`. Multiprocess cases need `proc_open` and a local filesystem supporting `flock()`.

Run `composer mutation` on Linux with Python 3 and Xdebug. Infection enumerates the default-profile AST mutants across the entire source tree, including uncovered lines. Each mutant is physically installed in an isolated copy of the package before the real contract suite runs, so child processes test the mutant rather than the original. The report in `.mutation/results.json` distinguishes failed assertions, survivors, timeouts, invalid mutations and unexpected process errors. Only failed contract checks count as kills in the strict score; no blanket exclusions or automatic timeout credit. CI also runs the exact Linux non-killed mutations on Windows, checking identical source, test, Clock and Lock dependency manifests. The cross-platform report uses the same denominator, credits a mutation only once when detected on either platform, and keeps Linux and Windows counts separate.

CI enforces a minimum of 90% for merged process line coverage and the strict cross-platform mutation score, using exact counts rather than rounded percentages. The complete denominator remains intact. See the [2026-11-30 mutation audit](docs/mutation-audit-2026-11-30.md) for the residual-mutation review.

This package deliberately does not depend on file readers, file writers, Session, HTTP middleware, DI or Symfony Lock. The former staged `lock-file` module is consolidated here; there is no separate keyed-file adapter package or compatibility alias.

On Windows, use ordinary local or UNC paths. Device namespace prefixes and drive-relative names are rejected before directory resolution. Reserved device basenames are rejected even with spaces or dots preceding a filename extension, matching FileWriter's ordinary-file policy.

### Mixed native identity representations

The common identity order of `FileLockSet` requires all participants to observe the same stable device/inode identifiers and their integer representations. Do not mix 32-bit and 64-bit PHP workers on the same lock set when native identifiers may be truncated or represented differently. A truncated nonzero identifier can change the lexical ordering even when a single-file lock remains valid. Use a homogeneous runtime/identity representation, or a separately agreed application-level acquisition order for individual stable locks. The library cannot reconstruct unreported identifier bits or guarantee deadlock-free set acquisition across incompatible identity representations.

The unification branch uses the shared `LockKey::validate()` implementation. The `^2.0` requirement is provisional until the next core release. CI injects only the exact unreleased source checkout `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` via a local Composer path repository; the tracked package manifest contains no development repository or version alias. No release is created by these checks.

Clock ^2.1 and Lock ^2.0 are provisional unpublished dependencies; CI pins Clock `728700c39c9524abb3e13b954aab1b21bdd35151` and Lock `bc2a5a90995fcc4bd04f8ad759f7697c7d15fa8e` for both contract and physical mutation suites. FileLockManager's bounded polling composition now uses the shared typed timing interfaces. No native file algorithm or public file-lock operation changes.
