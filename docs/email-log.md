# The email log

`Model\Entity\EmailLogEntity` maps `email_log`: one row per transactional email, linked to the order it was about,
if any. Like every entity, its columns live in an abstract base (`AbstractEmailLogEntity`) that a site can extend
with columns of its own, such as a link to some other record the email was about; see [entities](entities.md).

| Property | Column | Type |
| --- | --- | --- |
| `emailLogId` | `email_log_id` | `?int`, generated |
| `orderId` | `order_id` | `?int` |
| `recipient`, `subject` | same | `string`, required |
| `messageClass` | `message_class` | `?string` |
| `status` | `status` | `string`, the site's own vocabulary (`sent`, `failed`) |
| `error` | `error` | `?string` |
| `created` | `created` | `?DateTimeImmutable` |

`EmailLogRepository::findByOrderId(int)` returns an order's entries newest first.

## Queued order emails

The buyer's order emails are sent by the site, from the order events (contenir-commerce-mezzio's
`OrderEmailListener`). Code that changes orders where the site's listeners don't run, such as the CMS's commerce
add-on, registers `Order\Email\OrderEmailQueue` with its dispatcher for `OrderStatusChanged` and `RefundRecorded`
instead. It queues one row in `commerce_order_email_queue` for each email the site would have sent, and the site sends
them later (contenir-commerce-mezzio's `contenir-commerce-emails` command, from cron):

| Event | Queued email (`QueuedEmailKind`) |
| --- | --- |
| `OrderStatusChanged` to `dispatched` | `Dispatched` |
| `RefundRecorded` | `Refunded`, with the refund's `amount` in cents and whether it was `full`, which the order itself doesn't keep |

Other events queue nothing. A row that cannot be saved throws, for the dispatcher to catch: the order is already saved.

`Model\Entity\QueuedOrderEmailEntity` maps the rows:

| Property | Column | Type |
| --- | --- | --- |
| `queuedEmailId` | `queued_email_id` | `?int`, generated |
| `orderId` | `order_id` | `int` |
| `email` | `email` | `QueuedEmailKind` (`dispatched`, `refunded`) |
| `refundAmount` | `refund_amount` | `?int`, cents; `getRefundAmount()` reads it as `Money` |
| `refundFull` | `refund_full` | `bool` |
| `queuedAt`, `handledAt` | `queued_at`, `handled_at` | `?DateTimeImmutable`; `handled_at` is null until a sender takes the email |

`Model\Repository\QueuedOrderEmailRepository::findWaiting(int $limit)` returns the emails no sender has taken yet,
oldest first. `claim($email, $at)` sets `handled_at` in one conditional UPDATE and says whether this call took it, so
two senders running at once never send the same email twice. Take an email just before sending it: one taken is never
offered again, whether it then went out or failed (the email log says which).

MySQL:

```sql
CREATE TABLE commerce_order_email_queue (
  queued_email_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id int unsigned NOT NULL,
  email varchar(32) NOT NULL,
  refund_amount int unsigned DEFAULT NULL,
  refund_full tinyint(1) NOT NULL DEFAULT 0,
  queued_at datetime DEFAULT NULL,
  handled_at datetime DEFAULT NULL,
  KEY waiting (handled_at, queued_email_id)
);
```
