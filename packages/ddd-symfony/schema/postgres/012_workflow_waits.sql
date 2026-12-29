-- tangible/ddd-symfony: what parked workflow runs wait for (Saga::wait()).
-- ddd_behaviour_workflow_waits: one row per wait. state is open (the run is
--   parked), settled (a wake ended the wait and is running the run on),
--   interrupted (that wake did not get through; the operator decides) or
--   rearmed (the operator decided that the run goes on; the next try of the
--   wake uses that up). The partial unique index allows one open wait per run.
--   settled_by is the idempotency key of the wake that ended it. awaited is
--   JSON text.
-- ddd_behaviour_workflow_wait_routes: the awaited event classes and keys, ''
--   for an unkeyed one. An arriving event finds its waits here.
-- The wakes themselves are `continue` rows of ddd_wakeups without a process id,
-- keyed wait:{id}:look, wait:{id}:event:{event id} and wait:{id}:due.

CREATE TABLE IF NOT EXISTS {{prefix}}ddd_behaviour_workflow_waits (
    id             VARCHAR(32)  PRIMARY KEY,
    workflow_id    BIGINT       NOT NULL,
    state          VARCHAR(16)  NOT NULL DEFAULT 'open',
    settled_by     VARCHAR(255) NULL,
    handler        VARCHAR(255) NOT NULL,
    behaviour_idx  INTEGER      NOT NULL,
    phase          INTEGER      NOT NULL,
    awaited        TEXT         NOT NULL,
    goes_on        BOOLEAN      NOT NULL DEFAULT FALSE,
    due_at         TIMESTAMPTZ  NULL,
    opened_at      TIMESTAMPTZ  NOT NULL,
    correlation_id VARCHAR(64)  NULL,
    CONSTRAINT {{prefix}}ddd_behaviour_workflow_waits_state_check CHECK (state IN ('open', 'settled', 'interrupted', 'rearmed'))
);

CREATE UNIQUE INDEX IF NOT EXISTS {{prefix}}ddd_behaviour_workflow_waits_open_idx
    ON {{prefix}}ddd_behaviour_workflow_waits (workflow_id)
    WHERE state = 'open';

CREATE INDEX IF NOT EXISTS {{prefix}}ddd_behaviour_workflow_waits_workflow_idx
    ON {{prefix}}ddd_behaviour_workflow_waits (workflow_id);

CREATE TABLE IF NOT EXISTS {{prefix}}ddd_behaviour_workflow_wait_routes (
    wait_id     VARCHAR(32)  NOT NULL REFERENCES {{prefix}}ddd_behaviour_workflow_waits (id) ON DELETE CASCADE,
    event_class VARCHAR(255) NOT NULL,
    await_key   VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (wait_id, event_class, await_key)
);

CREATE INDEX IF NOT EXISTS {{prefix}}ddd_behaviour_workflow_wait_routes_lookup_idx
    ON {{prefix}}ddd_behaviour_workflow_wait_routes (event_class, await_key);
