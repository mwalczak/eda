# Outbox + Inbox Pattern: End-to-End Per-Aggregate Ordering

## Problem

The standard outbox pattern guarantees at-least-once delivery from your application to a message broker (Kafka/Redpanda). But it only covers **half the pipeline**. Once a message is on Kafka and the consumer processes it, ordering guarantees end.

If the consumer calls an external API and that call fails, the next event for the same aggregate can overtake the failed one — breaking causal order on the downstream system.

```
App → Outbox → Relay → Kafka → Consumer → External API
                                              ↑
                              ordering breaks here if call fails
```

Example: order-A has events `CREATED → PAID → SENT`. The consumer processes `CREATED` but the external API returns 503. If the consumer then processes `PAID` successfully, the external system sees `PAID` before `CREATED` — a state machine violation.

## Solution: Outbox for Kafka, Inbox for External Delivery

Instead of a double-outbox with channels, we use two distinct tables with clear responsibilities:

- **`outbox_messages`** — Kafka delivery only. The Kafka relay reads unsent messages, publishes to Redpanda, marks as processed.
- **`inbox_messages`** — Deduplication AND ordered external delivery queue. The Kafka consumer writes to inbox (with dedup check), and a separate external relay reads from inbox with per-aggregate blocking.

```
App → outbox_messages → Kafka Relay → Redpanda
                                         ↓
                                     Consumer
                                  (InboxMiddleware)
                                         ↓
                              inbox_messages → External Relay → External API
```

Both tables use the same per-aggregate blocking logic. The inbox serves dual purpose: idempotent message consumption and ordered external delivery.

## Architecture Overview

```
┌─────────────────────────────────────────────────────────────┐
│                    OUTBOX + INBOX PATTERN                    │
│                                                             │
│  ┌──────────┐    ┌──────────────────┐    ┌──────────────┐  │
│  │ External  │───▶│  Middleware API   │───▶│   Database   │  │
│  │  System   │    │  (POST /events)  │    │              │  │
│  └──────────┘    └──────────────────┘    │ ┌──────────┐ │  │
│                                          │ │  orders   │ │  │
│                                          │ └──────────┘ │  │
│                                          │ ┌──────────┐ │  │
│       OUTBOX (Kafka delivery only)       │ │  outbox_  │ │  │
│  ┌──────────────────────────────────┐    │ │ messages  │ │  │
│  │  Kafka Relay Command             │◀───│ └──────────┘ │  │
│  │  • Reads UNSENT from outbox      │    │ ┌──────────┐ │  │
│  │  • Per-aggregate blocking        │    │ │  inbox_   │ │  │
│  │  • Publishes to Redpanda         │    │ │ messages  │ │  │
│  │  • Marks PROCESSED               │    │ └──────────┘ │  │
│  └───────────────┬──────────────────┘    └──────────────┘  │
│                  │                              ▲           │
│                  ▼                              │           │
│  ┌──────────────────────────────────┐           │           │
│  │           Redpanda               │           │           │
│  └───────────────┬──────────────────┘           │           │
│                  │                              │           │
│                  ▼                              │           │
│       INBOX (Dedup + External queue)            │           │
│  ┌──────────────────────────────────┐           │           │
│  │  Kafka Consumer                  │           │           │
│  │  (InboxMiddleware)               │───────────┘           │
│  │  • Checks EXISTS → dedup         │                       │
│  │  • Writes full message to inbox  │                       │
│  │  • Does NOT call handlers        │                       │
│  │  • Commits Kafka offset          │                       │
│  └──────────────────────────────────┘                       │
│                                                             │
│  ┌──────────────────────────────────┐    ┌──────────────┐  │
│  │  External Relay Command          │───▶│ External API  │  │
│  │  • Reads UNSENT from inbox       │    │              │  │
│  │  • Per-aggregate blocking        │◀───│  200 / 503   │  │
│  │  • Retries with exp. backoff     │    └──────────────┘  │
│  │  • FAILED blocks aggregate lane  │                       │
│  │  • DEAD requires manual resolve  │                       │
│  └──────────────────────────────────┘                       │
└─────────────────────────────────────────────────────────────┘
```

## Table Schemas

### outbox_messages (Kafka delivery)

```sql
CREATE TABLE outbox_messages (
    id              VARCHAR(36) PRIMARY KEY,
    aggregate_id    VARCHAR(255) NOT NULL,
    aggregate_type  VARCHAR(100) NOT NULL,
    sequence        INTEGER NOT NULL,
    type            VARCHAR(255) NOT NULL,
    payload         TEXT NOT NULL,
    status          VARCHAR(20) NOT NULL,         -- unsent, processed, failed, dead
    retry_count     INTEGER NOT NULL DEFAULT 0,
    max_retries     INTEGER NOT NULL DEFAULT 5,
    next_retry_at   TIMESTAMP DEFAULT NULL,
    occurred_at     TIMESTAMP NOT NULL,
    processed_at    TIMESTAMP DEFAULT NULL,
    error           TEXT DEFAULT NULL,

    UNIQUE (aggregate_id, sequence)
);
```

### inbox_messages (Dedup + External delivery)

```sql
CREATE TABLE inbox_messages (
    id              VARCHAR(36) PRIMARY KEY,
    aggregate_id    VARCHAR(255) NOT NULL,
    aggregate_type  VARCHAR(100) NOT NULL,
    sequence        INTEGER NOT NULL,
    type            VARCHAR(255) NOT NULL,
    payload         TEXT NOT NULL,
    status          VARCHAR(20) NOT NULL,         -- unsent, processed, failed, dead
    retry_count     INTEGER NOT NULL DEFAULT 0,
    max_retries     INTEGER NOT NULL DEFAULT 5,
    next_retry_at   TIMESTAMP DEFAULT NULL,
    occurred_at     TIMESTAMP NOT NULL,
    processed_at    TIMESTAMP DEFAULT NULL,
    error           TEXT DEFAULT NULL,

    UNIQUE (aggregate_id, sequence)
);
```

The `id` in `inbox_messages` matches the `id` from the original `outbox_messages` row — this is what enables deduplication. If a Kafka message is redelivered, the middleware checks `EXISTS` by this ID and skips the duplicate.

## Per-Aggregate Blocking Query

The same blocking logic is used for both outbox and inbox relays:

```sql
SELECT * FROM inbox_messages  -- or outbox_messages
WHERE status = 'unsent'
  AND aggregate_id NOT IN (
      SELECT DISTINCT aggregate_id
      FROM inbox_messages  -- or outbox_messages
      WHERE status IN ('failed', 'dead')
  )
ORDER BY occurred_at ASC, sequence ASC
LIMIT :limit
FOR UPDATE SKIP LOCKED
```

This is the core mechanism:
- If order-A has a FAILED message at sequence 1, sequences 2 and 3 are **held back**
- order-B, order-C proceed independently — no head-of-line blocking across aggregates
- When the failed message is retried and succeeds (or is manually resolved), the lane unblocks

```
Per-Aggregate Blocking:

  ┌─────────┬─────────┬─────────┐
  │ order-A │ order-B │ order-C │  ← independent lanes
  ├─────────┼─────────┼─────────┤
  │ seq=1 ✓ │ seq=1 ✗ │ seq=1 ✓ │  ← seq=1 processed/failed
  │ seq=2 … │ seq=2 ■ │ seq=2 … │  ← seq=2 processable/blocked
  │ seq=3 … │ seq=3 ■ │         │  ← seq=3 processable/blocked
  └─────────┴─────────┴─────────┘
    ✓ PROCESSED   ✗ FAILED   ■ HELD (blocked)   … UNSENT (processable)
```

## Sequence Number Flow

The sequence number is assigned once when the order status changes, and carried through the entire pipeline:

```
Order.version (1, 2, 3...)
    → outbox_messages.sequence
        → Kafka message payload
            → InboxMiddleware reads sequence
                → inbox_messages.sequence
```

The consumer doesn't compute or assign sequences — it copies them from the incoming `OutboxMessage`.

## InboxMiddleware: Dedup + Queue Writer

The `InboxMiddleware` is a Symfony Messenger middleware that intercepts consumed Kafka messages:

```php
final class InboxMiddleware implements MiddlewareInterface
{
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();

        // Only for received OutboxMessage instances
        if (!$envelope->last(ReceivedStamp::class) || !$message instanceof OutboxMessage) {
            return $stack->next()->handle($envelope, $stack);
        }

        // Dedup check
        if ($this->inboxRepository->exists($message->getMessageId())) {
            return $envelope; // skip duplicate
        }

        // Write to inbox for external relay
        $inboxMessage = new InboxMessage(
            id:            $message->getMessageId(),
            aggregateId:   $message->getAggregateId(),
            aggregateType: $message->getAggregateType(),
            sequence:      $message->getSequence(),
            type:          $message->getType(),
            payload:       $message->getPayload(),
        );
        $this->inboxRepository->save($inboxMessage);

        // Do NOT call $stack->next() — external relay handles delivery
        return $envelope;
    }
}
```

Key design decisions:
- The middleware does **not** call downstream handlers — the external relay command is responsible for delivery
- The Kafka offset is committed immediately — the consumer never blocks on external API availability
- The inbox `id` matches the outbox `id`, enabling deduplication across redeliveries

## Full Sequence Diagram

```mermaid
sequenceDiagram
    participant EC as External System
    participant API as Middleware API
    participant DB as Database
    participant KR as Kafka Relay<br/>(outbox_messages)
    participant RP as Redpanda
    participant Con as Consumer<br/>(InboxMiddleware)
    participant ER as External Relay<br/>(inbox_messages)
    participant EXT as External API

    Note over EC,EXT: Stage 1 — Events arrive via API → outbox

    EC->>API: POST {order-A, created}
    API->>DB: INSERT order + outbox_messages (seq=1)
    API-->>EC: 202 Accepted

    EC->>API: POST {order-A, paid}
    API->>DB: INSERT order + outbox_messages (seq=2)
    API-->>EC: 202 Accepted

    EC->>API: POST {order-B, created}
    API->>DB: INSERT order + outbox_messages (seq=1)
    API-->>EC: 202 Accepted

    Note over DB,RP: Stage 2 — Kafka relay publishes from outbox

    KR->>DB: SELECT FROM outbox_messages<br/>WHERE status = 'unsent'<br/>FOR UPDATE SKIP LOCKED
    KR->>RP: publish order-A CREATED (seq=1)
    KR->>RP: publish order-A PAID (seq=2)
    KR->>RP: publish order-B CREATED (seq=1)
    KR->>DB: mark all as PROCESSED

    Note over RP,DB: Stage 3 — Consumer writes to inbox (dedup + queue)

    Con->>RP: consume order-A CREATED
    Con->>DB: EXISTS in inbox_messages? → No
    Con->>DB: INSERT inbox_messages (order-A, seq=1, status=unsent)
    Con->>RP: commit offset

    Con->>RP: consume order-A PAID
    Con->>DB: EXISTS in inbox_messages? → No
    Con->>DB: INSERT inbox_messages (order-A, seq=2, status=unsent)
    Con->>RP: commit offset

    Con->>RP: consume order-B CREATED
    Con->>DB: EXISTS in inbox_messages? → No
    Con->>DB: INSERT inbox_messages (order-B, seq=1, status=unsent)
    Con->>RP: commit offset

    Note over ER,EXT: Stage 4 — External relay, order-A fails

    ER->>DB: SELECT FROM inbox_messages<br/>WHERE status = 'unsent'<br/>AND aggregate_id NOT IN<br/>(SELECT aggregate_id WHERE status IN ('failed','dead'))<br/>FOR UPDATE SKIP LOCKED
    ER->>EXT: POST order-A CREATED
    EXT-->>ER: 503 Service Unavailable
    ER->>DB: mark order-A seq=1 as FAILED (retry_count=1)

    ER->>EXT: POST order-B CREATED
    EXT-->>ER: 200 OK
    ER->>DB: mark order-B seq=1 as PROCESSED

    Note over ER,EXT: Stage 5 — order-A blocked, order-B done

    ER->>DB: poll inbox_messages
    Note over DB: order-A excluded (has FAILED seq=1)<br/>order-A seq=2 held back<br/>order-B fully processed
    DB-->>ER: empty result

    Note over ER,EXT: Stage 6 — Retry order-A CREATED

    ER->>DB: SELECT FROM inbox_messages<br/>WHERE status = 'failed'<br/>AND next_retry_at <= NOW()
    ER->>EXT: POST order-A CREATED (retry)
    EXT-->>ER: 200 OK
    ER->>DB: mark order-A seq=1 as PROCESSED

    Note over ER,EXT: Stage 7 — order-A lane unblocked

    ER->>DB: poll inbox_messages
    Note over DB: order-A no longer blocked → seq=2 returned
    ER->>EXT: POST order-A PAID
    EXT-->>ER: 200 OK
    ER->>DB: mark order-A seq=2 as PROCESSED

    Note over EXT: External API received in correct order:<br/>order-A: CREATED → PAID ✓<br/>order-B: CREATED ✓

    Note over EC,EXT: Dedup — duplicate message from Kafka

    Con->>RP: consume order-A CREATED (redelivery)
    Con->>DB: EXISTS in inbox_messages? → Yes
    Note over Con: Skipped — already in inbox
    Con->>RP: commit offset
```

## Failure Handling Summary

| Status | Meaning | Effect on aggregate lane |
|--------|---------|--------------------------|
| `unsent` | Ready to process | Processable (if no blocker) |
| `processed` | Successfully sent | Lane open |
| `failed` | Will retry (with exponential backoff) | **Blocks lane** — subsequent sequences held |
| `dead` | Retries exhausted | **Blocks lane** — requires manual resolution |

## Multiple External Systems

If you have multiple downstream systems, you can either:

1. **Multiple inbox tables** — one per external system, each with independent blocking
2. **Re-introduce a channel column on inbox** — same table, filtered by channel per relay

The external relay command is parameterized:

```bash
php bin/console app:external-relay              # default
php bin/console app:external-relay --system=crm # if multi-system
```

Each system has independent per-aggregate blocking. A failure at System 1 does not block System 2 for the same order.

## Trade-offs vs Double-Outbox

| Concern | Double outbox (channel) | Outbox + Inbox |
|---------|------------------------|----------------|
| Tables | 1 (outbox with channel) | 2 (outbox + inbox) |
| Separation of concerns | Mixed in one table | Clear: outbox=Kafka, inbox=external |
| Consumer complexity | Writes to outbox (ForwardHandler) | Middleware writes to inbox (no handler) |
| Deduplication | Separate concern | Built into inbox |
| Query performance | Channel filter on every query | No filter needed, dedicated indexes |
| Observability | Single table, filter by channel | Distinct tables, clear pipeline stage |

## Running the Tests

```bash
# Run all tests
make test

# Run only the outbox+inbox ordering tests
./test tests/Functional/Api/ExternalDownstreamOrderingTest.php
./test tests/Unit/Domain/Shared/OutboxAggregateOrderingTest.php
```

The integration tests exercise the real database with the actual SQL queries, proving that per-aggregate blocking works end-to-end across both outbox and inbox.
