# Double-Outbox Pattern: Per-Aggregate Ordering Across the Full Pipeline

## Problem

The standard outbox pattern guarantees at-least-once delivery from your application to a message broker (Kafka/Redpanda). But it only covers **half the pipeline**. Once a message is on Kafka and the consumer processes it, ordering guarantees end.

If the consumer calls an external API and that call fails, the next event for the same aggregate can overtake the failed one — breaking causal order on the downstream system.

```
App → Outbox → Relay → Kafka → Consumer → External API
                                              ↑
                              ordering breaks here if call fails
```

Example: order-A has events `CREATED → PAID → SENT`. The consumer processes `CREATED` but the external API returns 503. If the consumer then processes `PAID` successfully, the external system sees `PAID` before `CREATED` — a state machine violation.

## Solution: Apply the Outbox Pattern Twice

The consumer never calls the external API directly. Instead, it writes to the **same outbox table** with a different `channel`, and a dedicated relay handles the external API call with per-aggregate blocking.

```
App → outbox (channel=kafka) → Kafka Relay → Redpanda
                                                ↓
                                            Consumer
                                                ↓
     outbox (channel=external) → External Relay → External API
```

Both stages use the same table, same per-aggregate blocking query, same retry logic. The `channel` column distinguishes which stage a message belongs to.

## Outbox Table Schema

```sql
CREATE TABLE outbox_messages (
    id              VARCHAR(36) PRIMARY KEY,
    aggregate_id    VARCHAR(255) NOT NULL,
    aggregate_type  VARCHAR(100) NOT NULL,
    sequence        INTEGER NOT NULL,
    type            VARCHAR(255) NOT NULL,
    payload         TEXT NOT NULL,
    channel         VARCHAR(50) NOT NULL,        -- 'kafka' or 'external'
    status          VARCHAR(20) NOT NULL,         -- unsent, processed, failed, dead
    retry_count     INTEGER NOT NULL DEFAULT 0,
    max_retries     INTEGER NOT NULL DEFAULT 5,
    next_retry_at   TIMESTAMP DEFAULT NULL,
    occurred_at     TIMESTAMP NOT NULL,
    processed_at    TIMESTAMP DEFAULT NULL,
    error           TEXT DEFAULT NULL,

    UNIQUE (aggregate_id, sequence, channel)
);

CREATE INDEX idx_outbox_processable ON outbox_messages (status, channel, aggregate_id, sequence);
CREATE INDEX idx_outbox_retryable ON outbox_messages (status, channel, next_retry_at);
```

## Per-Aggregate Blocking Query

The relay picks up `UNSENT` messages but **skips aggregates that have a `FAILED` or `DEAD` message** in the same channel:

```sql
SELECT * FROM outbox_messages
WHERE status = 'unsent'
  AND channel = :channel
  AND aggregate_id NOT IN (
      SELECT DISTINCT aggregate_id
      FROM outbox_messages
      WHERE status IN ('failed', 'dead')
        AND channel = :channel
  )
ORDER BY sequence ASC
FOR UPDATE SKIP LOCKED
```

This is the core mechanism:
- If order-A has a FAILED message at sequence 1, sequences 2 and 3 are **held back**
- order-B, order-C proceed independently — no head-of-line blocking across aggregates
- When the failed message is retried and succeeds (or is manually resolved), the lane unblocks

## Sequence Number Flow

The sequence number is assigned once when the order status changes, and carried through the entire pipeline:

```
Order.version (1, 2, 3...)
    → outbox_messages.sequence (channel=kafka)
        → Kafka message payload
            → consumer reads sequence
                → outbox_messages.sequence (channel=external)
```

The consumer doesn't compute or assign sequences — it copies them from the incoming message.

## How the Consumer Forwards to External Outbox

The consumer handler (`ForwardToExternalOutboxHandler`) receives a message from Kafka and writes a copy to the external channel:

```php
class ForwardToExternalOutboxHandler
{
    public function __invoke(OutboxMessage $message): void
    {
        $externalMessage = new OutboxMessage(
            id:            Uuid::uuid4()->toString(),
            aggregateId:   $message->getAggregateId(),
            aggregateType: $message->getAggregateType(),
            sequence:      $message->getSequence(),     // carried from original
            type:          $message->getType(),
            payload:       $message->getPayload(),
            channel:       'external',
        );

        $this->outboxRepository->save($externalMessage);
    }
}
```

The consumer commits the Kafka offset immediately — it never blocks on external API availability.

## Full Sequence Diagram

```mermaid
sequenceDiagram
    participant EC as External System
    participant API as Middleware API
    participant DB as Database<br/>(outbox_messages)
    participant KR as Kafka Relay<br/>(channel=kafka)
    participant RP as Redpanda
    participant Con as Consumer
    participant ER as External Relay<br/>(channel=external)
    participant MK as External API

    Note over EC,MK: Stage 1 — Events arrive via API

    EC->>API: POST {order-A, created}
    API->>DB: INSERT order + outbox (ch=kafka, seq=1)
    API-->>EC: 202 Accepted

    EC->>API: POST {order-A, paid}
    API->>DB: INSERT order + outbox (ch=kafka, seq=2)
    API-->>EC: 202 Accepted

    EC->>API: POST {order-B, created}
    API->>DB: INSERT order + outbox (ch=kafka, seq=1)
    API-->>EC: 202 Accepted

    Note over DB,RP: Stage 2 — Kafka relay publishes

    KR->>DB: poll channel=kafka (per-aggregate lanes)
    KR->>RP: publish order-A CREATED (seq=1)
    KR->>RP: publish order-A PAID (seq=2)
    KR->>RP: publish order-B CREATED (seq=1)
    KR->>DB: mark all as PROCESSED

    Note over RP,DB: Stage 3 — Consumer forwards to external channel

    Con->>RP: consume order-A CREATED
    Con->>DB: INSERT outbox (ch=external, order-A, seq=1)
    Con->>RP: commit offset

    Con->>RP: consume order-A PAID
    Con->>DB: INSERT outbox (ch=external, order-A, seq=2)
    Con->>RP: commit offset

    Con->>RP: consume order-B CREATED
    Con->>DB: INSERT outbox (ch=external, order-B, seq=1)
    Con->>RP: commit offset

    Note over ER,MK: Stage 4 — External relay, order-A fails

    ER->>DB: poll channel=external
    ER->>MK: POST order-A CREATED
    MK-->>ER: 503 Service Unavailable
    ER->>DB: mark order-A seq=1 as FAILED

    ER->>MK: POST order-B CREATED
    MK-->>ER: 200 OK
    ER->>DB: mark order-B seq=1 as PROCESSED

    Note over ER,MK: Stage 5 — order-A blocked, order-B unaffected

    ER->>DB: poll channel=external
    Note over DB: order-A excluded (has FAILED message)<br/>order-B fully processed
    DB-->>ER: empty result

    Note over ER,MK: Stage 6 — Retry order-A CREATED

    ER->>DB: poll FAILED + retryable
    ER->>MK: POST order-A CREATED (retry)
    MK-->>ER: 200 OK
    ER->>DB: mark order-A seq=1 as PROCESSED

    Note over ER,MK: Stage 7 — order-A lane unblocked

    ER->>DB: poll channel=external
    Note over DB: order-A no longer blocked → seq=2 returned
    ER->>MK: POST order-A PAID
    MK-->>ER: 200 OK
    ER->>DB: mark order-A seq=2 as PROCESSED

    Note over MK: External API state correct:<br/>order-A: CREATED → PAID ✓<br/>order-B: CREATED ✓
```

## Multiple External Systems

If you have multiple downstream systems, use a **separate channel per system**:

```
channel=system1   → System 1 relay → System 1 API
channel=system2   → System 2 relay → System 2 API
channel=system3   → System 3 relay → System 3 API
```

Each channel has independent per-aggregate blocking. A failure at System 1 does not block System 2 or System 3 for the same order.

The consumer fans out to all channels:

```php
$handler->forward($message, 'system1');
$handler->forward($message, 'system2');
$handler->forward($message, 'system3');
```

The relay command is parameterized:

```bash
php bin/console app:external-outbox-relay --channel=system1
php bin/console app:external-outbox-relay --channel=system2
php bin/console app:external-outbox-relay --channel=system3
```

Same table, same query, same retry logic — just different channel values.

## Failure Handling Summary

| Status | Meaning | Effect on aggregate lane |
|--------|---------|--------------------------|
| `unsent` | Ready to process | Processable (if no blocker) |
| `processed` | Successfully sent | Lane open |
| `failed` | Will retry (with exponential backoff) | **Blocks lane** — subsequent sequences held |
| `dead` | Retries exhausted | **Blocks lane** — requires manual resolution |

## Trade-offs

| Concern | Single outbox | Double outbox |
|---------|---------------|---------------|
| DB writes per event | 1 | 2 (one per channel) |
| Consumer complexity | High (must handle retries, ordering) | Low (just writes to DB) |
| External API failure isolation | Consumer blocks on failure | Relay handles independently |
| Ordering guarantee | Only up to Kafka | End-to-end, including external API |
| Replay capability | Re-consume from Kafka | Replay from external channel outbox |
| Observability | Hidden in consumer | Visible in outbox table (auditable) |

## Running the Tests

The project includes integration tests that demonstrate the full double-outbox flow:

```bash
# Run all tests
make test

# Run only the double-outbox ordering tests
./test tests/Functional/Api/ExternalDownstreamOrderingTest.php
./test tests/Unit/Domain/Shared/OutboxAggregateOrderingTest.php
```

The integration tests exercise the real database with the actual SQL queries, proving that per-aggregate blocking works end-to-end.
