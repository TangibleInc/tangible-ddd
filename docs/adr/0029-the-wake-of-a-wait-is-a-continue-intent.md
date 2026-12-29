---
status: accepted
---

# The wake of a workflow wait is stored as a `continue` intent

Wakeup intents store their kind, and a copy of the framework that does not know a kind throws while it reads a whole batch of them. One row of a new kind would therefore stop an older copy from waking long-running processes too, for example after a rollback, or while old and new workers run side by side in a deploy. So the wake of a wait is an intent of the existing kind `continue` without a process id, recognised by its key: `wait:{wait id}:look`, `wait:{wait id}:due` or `wait:{wait id}:event:{event id}`. An older copy cannot run it, so that run stays parked until the newer copy is back, but long-running processes keep waking. The cost is that code reading `continue` intents asks `WorkflowWaits::is_wake()` first. A kind of its own can replace this once every copy that may read the table skips a kind it does not know.
