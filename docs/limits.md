# Known limits

What Logward does not do, or does only partly. Each limit is stated as it stands in the current release.

* Values are scanned only if they are strings, arrays or objects. Numbers are not pattern checked, so put numeric identifiers under a sensitive key if they must be hidden.
* Objects that are not `Stringable`, `JsonSerializable`, enums, dates or exceptions are logged as `[object ClassName]` when PII is on, so their properties never leak.
* Pattern detection reduces risk; it does not guarantee that no personal data reaches your logs. Review what you log.
* The hash chain cannot detect removal of the most recent lines of a stream, or of a whole stream. Ship logs off the host promptly if that matters to you.
* A batch that goes to the fallback file leaves a gap in the main file's chain. Include the fallback file when you verify.
* Each encryption key is safe for about four billion lines. Rotate well before that.
* Lost encryption keys mean unreadable logs. Back them up.
* In `direct` mode, network sends happen in the PHP process: at the end of each request (after the response is sent under PHP-FPM), after each queued job, and whenever a buffer fills. A buffer that fills mid request adds the send time to that request. Use `spool` or `queue` delivery to keep the network out of requests.
* Azure Monitor and Datadog accept a request before indexing it. A successful response means accepted, not yet searchable.
* Fallback files are replayed automatically only when `LOGWARD_REPLAY_SCHEDULE` is on; otherwise run `logward:replay`.
* Deduplication folds repeats within one PHP process; it does not compare records across workers.
* Loki stores the valid entries of a push and refuses the rest with a 400 (for example entries older than its limit; confirmed against a real Loki server). Logward then treats the whole request as refused and keeps it in the fallback file, so replaying it can store the accepted entries a second time.
