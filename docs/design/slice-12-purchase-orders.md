# Slice 12 design: purchase orders after final approval

Status: **revision 4, all decisions approved on 2026-12-29. Slice 1 (v2.6) is on `feature/slice-12-purchase-orders`, slice 2 (v2.7) on `feature/slice-12-order-correction`, slice 3 (v2.8) on `feature/slice-12-order-cancellation`, slice 4 (v2.9) on `feature/slice-12-confirm-cancellation`; none is merged.** Based on main at `053b2a9`, contract v2.5.
`docs/api-contract.md` is the source of truth for whatever has shipped.

**Changed in revision 4:**

- **P14:** the Manager who gave the final approval must confirm that an order was recorded in error. Until then no other order can be
  recorded. The confirmation releases no budget (section 5).
- **The wrong record is kept,** with its lines, as RECORDED_IN_ERROR. Nothing is deleted (section 8).
- **Two new unsettled states,** CORRECTION_REQUESTED and CORRECTION_DECLINED, and one rule for how they meet a pending or declined
  cancellation (P15, section 5).
- **Every order action now says which record it was made for,** also recording and closing, so an old screen cannot act on something it did not
  show (sections 9 and 11).
- **The correction is its own slice 2.** With a Manager's confirmation it is too large for slice 1 (section 12).

## 1. Decisions

**Decided by you**

| # | Decision |
|---|---|
| D1 | **ISSUED is recorded only after the order was really placed with the supplier.** Intending to place it is not a state |
| P5 | **A Manager confirms a cancellation.** Procurement can only ask for one. The full amount is released at the confirmation, not before |
| P14 | **The final approver confirms that an order was recorded in error.** Procurement can only ask for it. Until it is confirmed, the approval cannot be used for another order. No budget is released |
| P7 | **Procurement records what arrived, as a provisional rule.** No invoice or payment may be based on it |
| P9 | **Requests approved before orders existed stay outside.** Marked and refused by the API from slice 1 |

**Approved on 2026-12-29: new in revision 4**

| # | Question | Decision | Alternative (not chosen) |
|---|---|---|---|
| P15 | Procurement asked for the wrong one of the two, a cancellation or a correction. What now? | **They ask for the other one, and it replaces the first.** At most one request waits for the Manager at any time | They wait until the Manager declines. Until then the Manager could confirm something that is not true |

**Approved on 2026-12-29, from the earlier revisions**

| # | Question | Decision | Alternative (not chosen) |
|---|---|---|---|
| P10 | What must Procurement state about when it was placed? | **Procurement must give the date it was placed.** Not in the future, and not on an earlier day than the approval. This compares days, so it cannot tell what came first on the same day | No date: only the time of recording is known |
| P11 | Which Manager confirms a cancellation? | **Only the one who gave the final approval**: level 2 of a two-level approval, otherwise level 1. One confirmation is enough | Any Manager, or both levels |
| P12 | What does the Manager confirm? | **That the order no longer stands.** Procurement cancels with the supplier first, then asks. **If the Manager declines, the order is unresolved: CANCELLATION_DECLINED.** The budget stays held until Procurement settles it | The Manager gives permission before Procurement calls the supplier; needs one more state |
| P3 | How many orders per request? | **At most one real order, ever.** A record confirmed as an error does not count, and the request is "Not ordered yet" again | One record ever, so a wrong click costs a new request |
| P13 | How does the Manager find it, without notifications? | **In the list they already use** for decisions waiting for them, and in the Overview. This now covers corrections too | A separate list |

**Approved on 2026-12-29, unchanged**

| # | Question | Decision |
|---|---|---|
| P1 | Where does the order live? | Its own record. The request stays APPROVED, which remains final |
| P2 | Who records the order? | Procurement, any user with that role |
| P4 | What does it contain? | An exact copy of the approved quotation and the requested items. Only the date is typed |
| P6 | Only part arrives and the rest never will | Close with the received quantities. The budget does not change |
| P8 | What does the Employee see? | That an order was *recorded as placed*, recorded in error, closed or cancelled, and when. These are past events, not the current state. The role that did it is shown, as today, so a cancelled order and a confirmed error show "Manager". No supplier, amount or reason, and **not** that a cancellation or correction was asked for, withdrawn or declined |

## 2. The business problem

Today the trail stops at APPROVED. Nobody can answer three ordinary questions from the system: has it been ordered, did it arrive, and
did all of it arrive? And an approved amount stays in the budget forever, even if the supplier never delivers.

| Concept | Question it answers | In this version |
|---|---|---|
| **Approval** | May we buy this, from this supplier, for this amount? | Exists: the request becomes APPROVED |
| **Order** | Have we committed to the supplier? | **New** |
| **Receipt** | What arrived? | Only a final count, recorded when the order is closed. Provisional (P7) |
| **Invoice** | What does the supplier ask us to pay? | Not in the system |
| **Payment** | What did we pay? | Not in the system |

So no screen, field or document may say "spent", "paid" or "invoiced".

## 3. When ISSUED is recorded

The system does not place orders. Procurement does, by phone, letter or in the supplier's shop, and then records it:

1. The request is APPROVED. Staff see **"Not ordered yet"**.
2. Procurement places the order with the supplier: this supplier, these items, this amount.
3. Procurement presses **"Record placed order"** and enters the date. **Only now is the order ISSUED.**

What follows from that:

- **There is no state for "about to order".** Until step 3 the system says "Not ordered yet", which means "not recorded as ordered".
- **`placed_on` (P10)** makes the call a statement about the past, also when someone calls the API without a screen. The audit time says
  when it was *recorded*; the two may differ by days.
- **If the supplier now wants other terms, nothing can be recorded.** The approval covered the frozen terms, so this needs a new request.
- **If the order was never placed, there is nothing to record.**
- **A record that was wrong is corrected as wrong,** not cancelled (section 5). The form still asks for a confirmation that repeats supplier,
  amount and date.
- **`placed_on` may not be on an earlier day than the final approval.** This is a check of calendar days (UTC), nothing more. If both happened
  on the same day, the system cannot tell which came first, and an order placed that morning passes after an approval that afternoon. No
  screen or document may say that the system ensures "ordered after approval". A time field would not help: it would be typed too.
- **With an earlier day, the order is refused.** The request stays "Not ordered yet", also in Procurement's to-do list, until there is a "will
  not be ordered" action (section 7). Procurement has to know this, so that nobody enters a false date.
- **A wrong date on a real order cannot be corrected.** Nothing is calculated from it. It must not be reported as recorded in error either,
  because that says the order was never placed.
- The system cannot prove that the call took place either. It records who said so, and for which day.

**The price of this rule.** The system prevents two *records*, not two *phone calls*. Two colleagues can both order from the supplier before
either has recorded it. The second one then gets 409 `ORDER_EXISTS` with the first order, and has to cancel their own with the supplier.
A "someone is working on this" mark would help, but it adds a state that has to expire. I recommend waiting until this really happens.

## 4. One journey

Sarah in Operations asked for 10 office chairs at EUR 4,200.00 from Nordic Office Supplies. The Operations budget for 2027 is
EUR 50,000.00, with 7,500.00 reserved for other requests.

| | Step | Order | `approved_amount` | Available |
|---|---|---|---:|---:|
| | Before the decision (4,200.00 of 11,700.00 reserved is for the chairs) | | 25,800.00 | 12,500.00 |
| 1 | The Manager gives the final approval | none | 30,000.00 | 12,500.00 |
| 2 | Procurement orders the chairs by phone on 12 January | none | 30,000.00 | 12,500.00 |
| 3 | Procurement records it, placed on 12 January | ISSUED | 30,000.00 | 12,500.00 |
| 4 | All 10 arrive. Procurement closes with 10 of 10 | CLOSED | 30,000.00 | 12,500.00 |

Or **8 chairs arrive** and the model is discontinued: closed with 8 of 10 and a note. The figures stay as in step 4.

Or **the supplier cannot deliver at all:**

| | Step | Order | `approved_amount` | Available |
|---|---|---|---:|---:|
| 4 | Procurement cancels with the supplier, then asks for the cancellation with a reason | CANCELLATION_REQUESTED | 30,000.00 | 12,500.00 |
| 5 | The Manager who gave the final approval confirms | CANCELLED | **25,800.00** | **16,700.00** |

Sarah sees "Order recorded as placed", then "Order closed" or "Order cancelled". She does not see that a cancellation
or correction was asked for or declined, so no text may tell her that the order still stands.

Or **the order was never placed**, because Procurement recorded it on the wrong request:

| | Step | Order | `approved_amount` | Available |
|---|---|---|---:|---:|
| 4 | Procurement asks for a correction with a reason | CORRECTION_REQUESTED | 30,000.00 | 12,500.00 |
| 5 | The Manager who gave the final approval confirms | RECORDED_IN_ERROR, kept as history | 30,000.00 | 12,500.00 |
| 6 | Procurement orders the chairs and records it | A second record, ISSUED | 30,000.00 | 12,500.00 |

## 5. States, cancellation and correction

```mermaid
stateDiagram-v2
    direction LR
    state "Not ordered yet" as N
    [*] --> N: request APPROVED
    N --> ISSUED: Procurement placed it and records it
    ISSUED --> CLOSED: Procurement records what arrived
    ISSUED --> CANCELLATION_REQUESTED: Procurement asks
    CANCELLATION_REQUESTED --> CANCELLED: Manager confirms, budget released
    CANCELLATION_REQUESTED --> CANCELLATION_DECLINED: Manager declines
    ISSUED --> CORRECTION_REQUESTED: Procurement asks
    CORRECTION_REQUESTED --> RECORDED_IN_ERROR: Manager confirms, budget stays held
    CORRECTION_REQUESTED --> CORRECTION_DECLINED: Manager declines
    CLOSED --> [*]
    CANCELLED --> [*]
    RECORDED_IN_ERROR --> [*]
```

Not drawn, because it is the same for all four REQUESTED and DECLINED states: Procurement can go back to ISSUED, or ask for the other kind.
From a DECLINED state they can also ask for the same kind again. RECORDED_IN_ERROR ends the *record*, not the purchase: the request is "Not
ordered yet" again.

In this document, **unsettled** means one of these four states.

| Transition | Who | Condition | Input | Budget |
|---|---|---|---|---|
| → ISSUED | Procurement | Request is APPROVED, not marked as old (P9), has no order except records confirmed as errors | `placed_on` | None |
| ISSUED → CLOSED | Procurement | At least one unit arrived, never more than ordered | Received quantity per line; a note, required if anything is missing | None |
| ISSUED or unsettled → CANCELLATION_REQUESTED, unless it already is | Procurement asks | They have cancelled it with the supplier, nothing arrived and nothing will (their statement, the API cannot check it) | Which order, which request it replaces, a reason | None |
| ISSUED or unsettled → **CORRECTION_REQUESTED**, unless it already is | Procurement asks | The order was never placed (their statement) | The same | None |
| Unsettled → ISSUED | Procurement withdraws | The order was placed and still stands (their statement) | Which request, a reason | None |
| CANCELLATION_REQUESTED → CANCELLATION_DECLINED | The final approver declines | | Which request, a reason | None, stays held |
| CORRECTION_REQUESTED → **CORRECTION_DECLINED** | The final approver declines | | Which request, a reason | **None, stays held** |
| CANCELLATION_REQUESTED → CANCELLED | The final approver confirms | | Which request | **Full amount released** |
| CORRECTION_REQUESTED → **RECORDED_IN_ERROR** | **The final approver confirms** | | Which request | **None, stays held** |

CLOSED, CANCELLED and RECORDED_IN_ERROR are final. If part has arrived and the rest is still expected, the order stays ISSUED.

### What each state says, and what it does not

| State | Text on screen | Not claimed |
|---|---|---|
| ISSUED | "Recorded as placed on 12 January" | That the system checked it with the supplier |
| CANCELLATION_REQUESTED | "Procurement reports that this order was cancelled with the supplier. Waiting for {Manager}." | That the order is active, or that it is cancelled |
| CANCELLATION_DECLINED | "Cancellation not accepted. **It is not settled whether this order still stands.** Procurement has to clarify it. The amount stays held." | The same |
| CORRECTION_REQUESTED | "Procurement reports that this order was never placed. Waiting for {Manager}. Until then no other order can be recorded." | That it was placed, or that it was not |
| CORRECTION_DECLINED | "Correction not accepted. **It is not settled whether this order was placed.** Procurement has to clarify it. The amount stays held." | The same |
| RECORDED_IN_ERROR | Under "Earlier records": "Recorded in error, confirmed by {Manager}. Procurement reported that this order was never placed." | That anything was cancelled |
| CANCELLED | "Cancelled, confirmed by {Manager}. The amount was released." The last sentence only if there was a budget | That the system checked it with the supplier |
| CLOSED | "Closed. Received, as recorded by Procurement: 8 of 10" | That someone else confirmed it, or what it cost |

No text calls an order "active" or "open".

### Who confirms (P11, P14)

The same Manager for both, a cancellation and a correction:

| Approval | Who confirms | Other Managers |
|---|---|---|
| One level | The Manager who approved | See it, cannot act: 403 `NOT_ASSIGNED_MANAGER` |
| Two levels | **The level-2 Manager, alone** | The same, and this includes the level-1 Manager |

- That Manager's approval moved the amount into `approved_amount`, so they answer for taking it out again. A confirmed correction lets the
  same approval be used for another order, so they answer for that too.
- Two approvals protect against spending much. Neither step spends more than was approved, so a second confirmation would only add waiting.
- The rule exists already: `PurchaseRequest::currentApproverId()` names the final approver, and nobody can change it after the approval.
- It is a second person, because each user has one role and only Procurement can ask. This assumes that nobody changes a user's role in
  between. The application has no way to do that today; whoever adds user administration must check it.

**If that Manager is away or has left,** the order stays unsettled and the budget keeps the amount. That is the safe side, but there is no way
to name another Manager. For a cancellation, the amount can stay held for good. **For a correction the price is higher: the real purchase has
to wait as well,** because no other order can be recorded. If that happens in practice, the fix is a small later slice for both:
Procurement names another Manager with a reason, as with assignments today.

### What the Manager confirms for a cancellation (P12)

ISSUED records something that happened, so CANCELLED must too. The order of events is: Procurement cancels with the supplier, asks here with a reason,
and the Manager confirms. The Manager's question is: *does the reason convince me that nothing arrived, nothing will, and we owe nothing
under this order?* If the request has earlier records confirmed as errors, the form lists them and asks the same about them, because the full
amount is released. If the answer is no, they decline with a reason.

- **After a decline nobody pretends to know.** The supplier may already have cancelled, and the Manager's "no" does not bring the order back. So the
  order is CANCELLATION_DECLINED, the amount stays held, and it is Procurement's turn. They have three honest ways on:
  - *It is cancelled with the supplier:* ask again, with a better reason or proof. The Manager can then confirm.
  - *It still stands after all:* withdraw, with a reason. Only this statement makes it ISSUED again.
  - *It was never placed:* ask for a correction instead, see below.
- If the two never agree, it stays unresolved and the money stays held. The system does not decide it.
- **An unsettled order cannot be closed.** If goods arrive after all, the order evidently stood: Procurement withdraws, then closes.
- **Withdrawing now needs a reason,** because it states that the order stands, perhaps after saying the opposite. It needs nobody's consent,
  because it frees no money.
- **If the reason shows that the order was never placed,** the Manager declines, or Procurement replaces it with a correction. Otherwise a
  cancellation would be confirmed that never happened.
- **A Manager confirms exactly the reason they read.** They send the id of the cancellation request they saw. If it was replaced, or withdrawn
  and asked again with another reason, the answer is 409 `ORDER_CHANGED`.
- **Nobody can free budget alone.** What remains: the Manager relies on what Procurement writes, because the system cannot
  check the supplier's side. And Procurement can still use up an approval alone, by closing an order with 1 of 10 received. That frees
  no budget, and belongs to the provisional rule P7.

### An order that was never placed (P3, P14)

Example: Procurement records the order on the wrong request, or a colleague misunderstood that the call had not taken place. A cancellation would
be false, because there is nothing to cancel with a supplier.

**Pending, CORRECTION_REQUESTED.** Procurement asks with a reason. The record still counts: no other order can be recorded, it cannot be
closed, and the amount stays held.

**Confirmed, RECORDED_IN_ERROR.** The Manager's question is: *does the reason convince me that this order was never placed with the supplier?*

- **The original record is kept,** with its lines, supplier, amount and date. Only its status changes. It no longer counts as the
  request's order, so the request is "Not ordered yet" again and the real order can be recorded, for the same frozen terms.
- The audit event is ORDER_RECORDED_IN_ERROR, by the Manager. It does not claim that a cancellation took place.
- **The budget does not change.** The approval still holds and still sets the money aside.
- If it turns out later that the order was real after all, Procurement records it again with its true date. **This works only while no other
  order has been recorded since.** After that, only the kept record and the history show it.

**Declined, CORRECTION_DECLINED.** Nobody pretends to know whether the order exists. The record still counts and everything stays blocked, as while
it was pending. The ways on are the same three as after a declined cancellation:

- *It was really never placed:* ask again, with a better reason.
- *It was placed and still stands:* withdraw, with a reason. It is ISSUED again.
- *It was placed, but has been cancelled with the supplier:* ask for a cancellation.

**Limits.** Only before the order is CLOSED or CANCELLED. Not for a wrong date, and not for a real order that was cancelled. The form says so.

**What P14 changes.** Procurement can no longer remove a real order alone and place it a second time. What remains: the Manager relies on what
Procurement writes, because the system cannot ask the supplier. If both are wrong, something can be bought twice while the
budget holds the amount only once. The kept record and the names in the history then show it.

**Noticed too late:** after CANCELLED or CLOSED a wrong record cannot be corrected. The history then keeps a cancellation or a delivery that never
happened. After CANCELLED the money is released and buying needs a new request. After CLOSED the money stays held. This version accepts that.

### When both meet (P15)

**One rule: an order has at most one request that waits or was declined. Asking for the other kind replaces it, in one step.**

| Now | Procurement finds out | What they do | Result |
|---|---|---|---|
| CANCELLATION_REQUESTED or _DECLINED | It was never placed | Ask for a correction | CORRECTION_REQUESTED |
| CORRECTION_REQUESTED or _DECLINED | It was placed, and is now cancelled with the supplier | Ask for a cancellation | CANCELLATION_REQUESTED |
| Any of the four | It was placed and still stands | Withdraw | ISSUED |
| CANCELLATION_REQUESTED or CORRECTION_REQUESTED | They only want to word the reason better | Nothing: the same kind is already waiting (409 `ORDER_UNSETTLED`) | Unchanged |

- **Why not withdraw first?** Withdrawing states that the order still stands. Somebody who knows that it was never placed would have to
  write something false into the history.
- **The replaced request can no longer be confirmed.** The Manager's old screen sends its id and gets 409 `ORDER_CHANGED`. So a cancellation that
  was replaced can never release money.
- **The Manager sees all earlier requests for this order,** also withdrawn ones, with the reasons. "Cancelled with the supplier" yesterday and "never
  placed" today is a contradiction they should know about.
- **Nobody replaces what they have not seen.** The form sends the id of the request it showed, or `null` if there was none. If a colleague
  has asked in the meantime, the answer is 409 `ORDER_CHANGED`. One exception: if the Manager declined that same request a moment ago, the new
  one still goes through. That is harmless: nothing is released or unblocked, and the history shows both.

### Finding it (P13)

Without notifications, a request nobody sees is never confirmed. `actionable_for=me` and the Overview's "Needs your action" today hold the
decisions that wait for a Manager. They will also hold the cancellations and corrections that wait for them. This widens a rule in contract section 2.1.1, on purpose.
Declined ones are Procurement's turn. They find them with the list filters `order=cancellation_declined` and `order=correction_declined`.

## 6. The other rules

**P1, a separate record.** APPROVED is a decision, and carrying it out is something else. New request statuses would touch four
CHECK constraints, the budget rules, the Overview counts and the meaning of "final".

**P2, Procurement.** They run the supplier relationship. The Manager should not approve and also commit. The Employee may not see the
supplier or the amount, and Finance cannot see requests at all.

**P3, at most one real order.** An APPROVED request may have no order yet, so it is "at most one", not "exactly one". The approval covered one
purchase. After a confirmed cancellation the money is released, so a replacement would have to reserve budget again, which may no longer be there.
An order that was never placed used up nothing, so the approval still covers the real one, once the Manager has confirmed the error.

**P4, what is copied and frozen**

| Copied | From | Why |
|---|---|---|
| Supplier id and name | The selected quotation | The name the Manager approved. Procurement can rename a supplier record later |
| Total amount and currency | The selected quotation | The amount that was approved and counted in the budget |
| Description and quantity per item | The requested items | They give each line a place for the received quantity |

The source rows are locked after forwarding, but an order must not depend on another record staying unchanged. There are no line prices:
a quotation has one total, so the order has one too. That decides P6. Supplier contact details are not copied.

**P7, provisional.** One person can record the quotation, the order and the delivery. That is acceptable only while nothing is paid from it, so:

- The contract calls received quantities "as recorded by Procurement, not independently confirmed", and says that **no invoice, payment or
  actual-cost figure may be built on them.**
- Whoever designs invoices or payments must first replace this rule with a confirmation by someone else. The Employee already sees the
  items without amounts, so they are the natural person.
- Received quantities have no effect anywhere in this version: not on the budget, and not on any total.

## 7. What happens to `approved_amount`

| Step | Effect | Why |
|---|---|---|
| Final approval | Reserved becomes approved (as today) | |
| Record the order | None | It was already set aside. An order uses the permission, it does not add to it |
| Close, all or part received | None | Without line prices, nobody can say what a missing part is worth. Any figure would be invented |
| Ask for or withdraw a cancellation or a correction | None | Until the Manager confirms, we may still owe the money |
| **Decline a cancellation** | **None, the full amount stays held** | It is not settled whether we owe it. It stays held until a later confirmation |
| Decline a correction | None, the full amount stays held | It is not settled whether the order exists |
| **Confirm a correction** | **None, the full amount stays held** | The approval still holds, and the purchase can still happen |
| **Confirm a cancellation** | **The full amount is released** in the budget the request was forwarded against | In the same transaction as the status and the audit entry |

New meaning: *approved_amount = selected quotations of APPROVED requests, except those whose order is CANCELLED.*

- After a short delivery the budget shows more in use than it should. It can block a purchase, but not allow an overspend.
- Confirming a cancellation of an earlier year's order releases money in that year's budget, not the current one.
- A request without a budget (forwarded before v2.5) releases nothing; the status still changes.
- The release needs its own method in `BudgetReservation` that lowers only `approved_amount`. Today's `release()` lowers `reserved_amount` and
  would free the reservations of other requests.
- No split into "approved" and "ordered" figures: the orders say it, and a stored second total can drift.

**Known gap, now more visible:** a request that is approved but never ordered keeps its amount, as today. Since ISSUED may only be recorded
for a real order, there is no honest way to free that money. The same is true after a confirmed correction. A "will not be ordered" action, also confirmed by a Manager, is the natural
next feature after this one.

## 8. Schema

```mermaid
erDiagram
    purchase_requests ||--o{ purchase_orders : "one counts, wrong ones are kept"
    quotations ||--o{ purchase_orders : "the selected one"
    purchase_orders ||--|{ purchase_order_items : lines
    requested_items ||--o{ purchase_order_items : "copied from"
    purchase_requests ||--o{ audit_entries : history
    budgets |o--o{ purchase_requests : "holds the amount"
```

**`purchase_orders`**

| Column | Notes |
|---|---|
| `purchase_request_id` | Not unique any more, because wrong records are kept |
| `current_for_request_id` | **Generated, `UNIQUE`:** the request id, or NULL when the status is RECORDED_IN_ERROR. So at most one order counts per request, and any number of wrong records can be kept. The audit table already uses this technique |
| `quotation_id`, `supplier_id`, `supplier_name`, `currency`, `total_amount` | The frozen copy |
| `placed_on` | Date, required (P10) |
| `status` | `ISSUED`, `CORRECTION_REQUESTED`, `CORRECTION_DECLINED`, `CANCELLATION_REQUESTED`, `CANCELLATION_DECLINED`, `CLOSED`, `CANCELLED`, `RECORDED_IN_ERROR` |

- Foreign key `(purchase_request_id, quotation_id)` → `purchase_requests(id, selected_quotation_id)`: only the selected quotation.
- Foreign key `(quotation_id, supplier_id, currency, total_amount)` → `quotations`: MySQL refuses an order whose supplier, currency
  or amount differs from the quotation, and refuses changing that quotation afterwards.
- Both need a new unique key on the table they point to.

**`purchase_order_items`**: `purchase_order_id`, `requested_item_id`, `description`, `quantity`, `received_quantity`
(NULL until closed). `UNIQUE(purchase_order_id, requested_item_id)`. Both quantities are unsigned. CHECK: `quantity` is at least 1 and `received_quantity` is at most `quantity`.

**`purchase_requests`**: `approved_before_orders`, boolean, default false (P9). CHECK: true only on an APPROVED request. Staff-only: it
joins `$hidden` and stays out of `EMPLOYEE_COLUMNS`.

**No order action writes to `purchase_requests`**, not even `updated_at`. Employees see that time, so a change without a visible event would
tell them that something hidden happened.

Who asked, who confirmed, when and why is not stored on the order. The audit entries are the single record of it, as for forwarding. The
request that is pending or was declined is the latest ORDER_CORRECTION_REQUESTED or ORDER_CANCELLATION_REQUESTED entry of this order, whichever kind
the order's status names.

### What happens to the wrong record

**It is kept, never deleted.** No action deletes an order or its lines, and no action changes anything on an order except `status` and, when it is
closed, `received_quantity`.

- **One relation decides what "the order" is.** `PurchaseRequest::order` reads through `current_for_request_id`, so wrong records are left out
  automatically. Every action, filter, list, count and budget check uses this relation. Wrong records are only read for `orders_recorded_in_error`
  and for the check that a record form is up to date.
- **MySQL does not make the row itself immutable.** What cannot be changed is the audit trail, and it can tell the story without the row: ORDER_ISSUED
  has the order's id, date, author and time; the correction request has the reason; ORDER_RECORDED_IN_ERROR has the Manager and the time; and
  FORWARDED has supplier and amount. All order events carry `order_id`, so several records on one request stay apart. The requested items cannot
  change after submission.

**Not enforced by MySQL**, so the actions check it under the request lock: that the request is APPROVED and not marked, that the name and
lines match their source, the date rules, the allowed transitions, that received quantities are set exactly when the order is CLOSED, that
the confirming Manager is the final approver, that the order's status agrees with its audit entries, and that each
id stored in an audit entry is the right one.

### Audit

Ten events, all APPROVED → APPROVED, because the request does not change. All of them store `order_id`:

| Event | By | `step` | Also in `restricted_details` (staff-only) | Employee sees |
|---|---|---:|---|---|
| ORDER_ISSUED | Procurement | none, may repeat | `placed_on` | Yes, as "Order recorded as placed" |
| **ORDER_CORRECTION_REQUESTED** | Procurement | none, may repeat | Reason, `replaces_request_id` | Nothing |
| **ORDER_CORRECTION_WITHDRAWN** | Procurement | none, may repeat | `correction_request_id`, reason | Nothing |
| **ORDER_CORRECTION_DECLINED** | Manager | none, may repeat | `correction_request_id`, reason | Nothing |
| **ORDER_RECORDED_IN_ERROR** | **Manager** | none, may repeat | `correction_request_id` | Yes, as "It was confirmed that the order had been recorded by mistake" |
| ORDER_CANCELLATION_REQUESTED | Procurement | none, may repeat | Reason, `replaces_request_id` | Nothing |
| ORDER_CANCELLATION_WITHDRAWN | Procurement | none, may repeat | `cancellation_request_id`, reason | Nothing |
| ORDER_CANCELLATION_DECLINED | Manager | none, may repeat | `cancellation_request_id`, reason | Nothing |
| ORDER_CANCELLED | Manager | 4 | `cancellation_request_id`, released amount and budget id (both NULL without a budget) | Yes |
| ORDER_CLOSED | Procurement | 4 | For each line the `requested_item_id`, ordered and received quantity; note | Yes |

`correction_request_id` and `cancellation_request_id` are the id of the entry that asked. `replaces_request_id` is the pending or declined request, of
either kind, that this one takes the place of, or NULL. There is no separate "replaced" event. The action stores the ids it read under the lock, never
the client's values. Supplier and amount are not repeated here: the FORWARDED entry already has them. The received quantities are, because
audit entries cannot be changed later and order lines can.

"Yes" means today's Employee fields: event, both statuses, the role, the time, and `note`, which is always NULL here.

- **The order change, its audit entry and any budget release are one transaction.** If one fails, nothing is stored.
- `UNIQUE(purchase_request_id, step)` allows one ending: closed **or** cancelled. The other eight events have no step and may repeat, like
  today's assignment events. ORDER_ISSUED is one of them, because a wrong record may be followed by a real one. That never more than one order
  counts is ensured by the unique key on `purchase_orders`.
- The Employee sees ORDER_RECORDED_IN_ERROR because they saw "Order recorded as placed" before, and that was not true. They do not get the
  reason, and nothing while the correction is only asked for.
- A new CHECK fixes the shape of all ten: APPROVED → APPROVED, the role in the table, a numeric `order_id`, a non-blank reason on the six events that
  list one, a numeric link of the right kind on WITHDRAWN, DECLINED and both confirmations, and **`note` NULL**. `note` is shown to the
  Employee word for word, and a reason may name the supplier. MySQL thus refuses a confirmation without a link. That it is the right entry is up
  to the action.
- `audit_entries_restricted_details_shape` and `audit_entries_step_shape` list today's events, so both are replaced. The `event` list and
  `step` are extended, which rebuilds the table: the migration runs in maintenance mode.
- Refused attempts are not audited, as today.

## 9. API

| Endpoint | Role | Body | Contract |
|---|---|---|---|
| `POST /api/requests/{id}/order` | Procurement | `{ placed_on, previous_order_id }` | v2.6 |
| **`POST /api/requests/{id}/order/correction`** | Procurement | `{ order_id, replaces_request_id, reason }` | v2.7 |
| **`POST /api/requests/{id}/order/correction/withdraw`** | Procurement | `{ correction_request_id, reason }` | v2.7 |
| **`POST /api/requests/{id}/order/correction/decline`** | Manager | `{ correction_request_id, reason }` | v2.7 |
| **`POST /api/requests/{id}/order/correction/confirm`** | Manager | `{ correction_request_id }` | v2.7 |
| `POST /api/requests/{id}/order/cancellation` | Procurement | `{ order_id, replaces_request_id, reason }` | v2.8 |
| `POST /api/requests/{id}/order/cancellation/withdraw` | Procurement | `{ cancellation_request_id, reason }` | v2.8 |
| `POST /api/requests/{id}/order/cancellation/decline` | Manager | `{ cancellation_request_id, reason }` | v2.8 |
| `POST /api/requests/{id}/order/cancellation/confirm` | Manager | `{ cancellation_request_id }` | v2.9 |
| `POST /api/requests/{id}/order/close` | Procurement | `{ order_id, items: [{ id, received_quantity }], note }` | v2.10 |
| `GET /api/requests?order=none\|issued\|correction_requested\|correction_declined\|cancellation_requested\|cancellation_declined` | Staff | | v2.11 |

The first returns 201, the other actions 200, all with the staff detail. `order` is singular because at most one counts. The two
confirmations have separate addresses, because one releases money and the other must not. This replaces the single "recorded in error" endpoint of revision 3.

**Input, checked before the state** (422 `VALIDATION_FAILED`): `placed_on` is a date (`YYYY-MM-DD`), not after today. `reason` is required and not
blank. `items` is a list of 1 to 50, each `id` is the order line's id, and `received_quantity` is an integer of at least 0. `note` is a string or
`null`. `note` and `reason` are trimmed and have at most 2000 characters. The ids are integers of at least 1.
`replaces_request_id` and `previous_order_id` must be sent, and may be `null`; leaving one out is a 422, so that nobody acts on something by accident.
`previous_order_id` is the newest record confirmed as an error that the form showed, or `null` if there was none.

**Dates are UTC,** like the budget year. In Germany this means that today's date is refused in the first hour after midnight (two in summer).
The form offers only the allowed dates and says "UTC".

**Checks under the request lock, first failure wins**

| Action | Check | Response |
|---|---|---|
| Record order | Request is not APPROVED | 409 `REQUEST_NOT_APPROVED` |
| | **Approved before orders were used (P9)** | 409 `ORDER_NOT_TRACKED` |
| | An order exists, in any status except RECORDED_IN_ERROR. **So also while a correction is pending or was declined** | 409 `ORDER_EXISTS` |
| | `previous_order_id` is not the newest record confirmed as an error, or is `null` although there is one | 409 `ORDER_CHANGED` |
| | `placed_on` is before the UTC date of the final approval | 422 on `errors.placed_on`: "The date must not be earlier than the day of the final approval (…, UTC)." The same day is accepted, whatever the time. Without an APPROVED entry nothing is recorded |
| All others | No order, or only records confirmed as errors | 409 `NOT_ORDERED` |
| | Already closed or cancelled | 409 `ORDER_FINAL` |
| Ask for either, close | The order is not the one sent in `order_id` | 409 `ORDER_CHANGED` |
| Ask for either | The same kind is already pending | 409 `ORDER_UNSETTLED` |
| | `replaces_request_id` is not the request that is pending or declined now, or is `null` although there is one | 409 `ORDER_CHANGED` |
| Close | The order is unsettled | 409 `ORDER_UNSETTLED` |
| Withdraw | The request sent is not the current one of this kind, pending or declined. The id of the other kind never matches | 409 `ORDER_CHANGED` |
| Decline, confirm | The request sent is not the current one **of this kind**, or is no longer pending | 409 `ORDER_CHANGED` |
| | **The caller is not the final approver** | 403 `NOT_ASSIGNED_MANAGER` |
| Close | Lines missing, repeated or from another order; more than ordered | 422 on `errors.items…` |
| | Nothing arrived | 422: "Nothing was received. If the order was cancelled with the supplier, ask for a cancellation. If it was never placed, ask for a correction." |
| | Something is missing and there is no note | 422 on `errors.note` |

`ORDER_CHANGED` always means the same thing for the screen: it is out of date, reload. It replaces `NO_CANCELLATION` and `CANCELLATION_CHANGED`
from revision 3, and `ORDER_UNSETTLED` replaces `CANCELLATION_UNSETTLED`. The correction thus needs no error code of its own.

The 403 comes after the 409s, the same exception as for decisions (contract section 2). It needs its own message: today's says "the Manager
assigned to this request", and the level-1 Manager is one. Each 409 has `details.current_status`, plus
`order_status` when there is an order. A REJECTED request also gives `REQUEST_NOT_APPROVED`, an exception to the general `REQUEST_FINAL`.

**Staff detail** gains:

- `approved_before_orders` (v2.6), so a screen can tell "not ordered yet" from "not tracked"
- `order`: `null` or `{ id, status, placed_on, supplier_name, total_amount, currency, items: [{ id, description, quantity, received_quantity }],
  unsettled_request }`. The last is `null` unless a correction or cancellation is pending or declined, otherwise `{ id, reason, requested_by,
  requested_at, confirming_manager, decline_reason }`. `decline_reason` is `null` while it is pending. `status` says which kind it is
- `orders_recorded_in_error` (v2.6, always `[]` until v2.7): the kept wrong records, newest first, as `{ id, placed_on }`. Supplier, amount and lines
  are the approved ones in every record, so they are not repeated. Who and why is in the history, under the same `order_id`
- `history[].order`: `null` or `{ order_id, placed_on, correction_request_id, cancellation_request_id, replaces_request_id, reason, note,
  released_amount }`, each `null` where it does not apply. On an entry that asks, the id of its kind is its own, so a decline or confirmation
  can be matched to the reason it answers
- `allowed_actions`:

| | Procurement | The final approver | Other Managers |
|---|---|---|---|
| No order that counts, not marked | `issue_order` | | |
| No order, marked as old | | | |
| ISSUED | `close_order`, `request_order_cancellation`, `request_order_correction` | | |
| CORRECTION_REQUESTED | `withdraw_order_correction`, `request_order_cancellation` | `confirm_order_correction`, `decline_order_correction` | |
| CORRECTION_DECLINED | `withdraw_order_correction`, `request_order_correction`, `request_order_cancellation` | | |
| CANCELLATION_REQUESTED | `withdraw_order_cancellation`, `request_order_correction` | `confirm_order_cancellation`, `decline_order_cancellation` | |
| CANCELLATION_DECLINED | `withdraw_order_cancellation`, `request_order_cancellation`, `request_order_correction` | | |
| CLOSED, CANCELLED | | | |

An action is listed only from the slice in which its endpoint exists.

**Lists (v2.11).** Staff rows gain `order_status`. `order=none` returns APPROVED requests that are not marked and have no order that counts:
Procurement's to-do list. A request comes back to it when a correction is confirmed, not earlier. For an Employee, `order` is a 422, like `approver`.

`actionable_for=me` and the Overview include cancellations and corrections waiting for the caller. Such an Overview item has `status` APPROVED,
`approval_level` `null`, and `waiting_since` is the time of the request that is pending now, and `order_status` says which kind it is. From v2.7 to v2.10 a
Manager may already be offered `decline` or `confirm` on a request that these lists do not show yet; the contract says so until v2.11.

### Who sees what

| | Procurement | Manager | Employee | Finance |
|---|---|---|---|---|
| Order, supplier, amount, dates, quantities | Yes | Yes | No | No |
| Notes, reasons, wrong records, and that a cancellation or correction is pending or declined | Yes | Yes | No | No |
| That it was placed, confirmed as an error, closed or cancelled, and when recorded | Yes | Yes | Yes, own requests | No |
| Record, close, ask for a cancellation or correction, withdraw | Yes | 403 | 403 | 403 |
| Confirm, decline, for both kinds | 403 | Only the final approver | 403 | 403 |
| Effect on the budget | In the request | In the request | No | Only the lower `approved_amount` |

- **Security point:** `EmployeeHistoryEntry` passes on every event it is given. Slice 1 therefore adds a fixed list of events an Employee may
  see, applied in the query: today's eight, still with one generic entry for both assignment events, plus ORDER_ISSUED,
  ORDER_RECORDED_IN_ERROR, ORDER_CLOSED and ORDER_CANCELLED. An event that is not on the list never reaches them, also in later slices.
- `approved_amount` can now fall. Finance can infer the amount and time of a cancelled order from that, but not the request, its owner or the
  supplier. Contract section 5 accepts this only for `reserved_amount`, so slice 4 extends that paragraph.

## 10. Existing requests (P9, now slice 1)

"Release" means the deployment of **slice 1**. The endpoint can be called from that moment, with or without a button, so the marker, its
check in the action and `allowed_actions` all belong in the same change as the endpoint.

| Status at release | Treatment |
|---|---|
| DRAFT, SUBMITTED, PENDING_APPROVAL | Nothing. Orders apply once they are approved |
| REJECTED | Nothing |
| **APPROVED** | `approved_before_orders` = true. No order and no audit entry is created, and `updated_at` does not change |

`POST …/order` then answers 409 `ORDER_NOT_TRACKED`, and Procurement gets no `issue_order`.

**Order of the migrations.** Adding the column and marking the old approvals is the first one; creating `purchase_orders` comes later. If marking
fails, there is no table to store an order in. All of slice 1, migrations and code, is deployed in maintenance mode.

The system cannot know which old approvals were bought, and which were not. A year of them would fill the to-do list, and history is not
rewritten. This follows the earlier rule for budgets. The cost: an amount approved the day before release cannot be released through an order.

**Approved between slice 1 and the buttons (slice 7).** These requests are tracked, not marked. Until the buttons exist they are bought
as today and show no order. Procurement then records them with their true `placed_on`. That is one more reason for the date. The
shorter this gap, the less there is to catch up. Decided: the slices are merged one by one, and deployed together once the later slices and the
screens are ready.

**Rollback** is refused once an order event is in the history, also when that order was confirmed as an error. That check is in the newest migration of slice 1, because MySQL cannot undo the table changes
of the ones before it. Migrating up again marks every request that is APPROVED at that moment.

## 11. Concurrency

**Duplicate clicks.** The request together with `previous_order_id` identifies the attempt, so no idempotency key is needed. The button is disabled while sending, the request
lock makes a second call wait and then see the result, and the unique key on `current_for_request_id` is the backstop. If a response is lost, trying again
gives 409 and the screen reloads.

**Lock order stays as it is:** request, quotations, budget. Every order action locks its request first, so the order needs no lock of its
own. Confirming **a cancellation** then locks the budget. No other order action touches it, and that includes confirming a correction.

| Case | Result |
|---|---|
| Two people record the same order | One 201, one 409 `ORDER_EXISTS`; one order, one audit entry |
| Record while the last Manager approves | It waits. It succeeds if the approval came first, otherwise 409 `REQUEST_NOT_APPROVED` |
| Cancellation: confirm sent twice | Released once. The second gets 409 `ORDER_FINAL` |
| Cancellation: confirm and withdraw at the same time | The first wins. Withdraw then gets `ORDER_FINAL`, or confirm gets `ORDER_CHANGED` and releases nothing |
| Cancellation: confirm and decline from two windows | The same: one outcome, one audit entry |
| Cancellation: confirm on a stale screen, after withdraw and a new request | 409 `ORDER_CHANGED`, nothing released |
| Close and ask for a cancellation or correction at the same time | The first wins. The other gets `ORDER_FINAL` or `ORDER_UNSETTLED` |
| **Correction: confirm sent twice** | One change, one audit entry. The second gets `NOT_ORDERED`, `ORDER_CHANGED` if the real order is already recorded, or `ORDER_FINAL` if that one has ended. It never touches the real order |
| **Correction: confirm and decline, or confirm and withdraw, at the same time** | The first wins, and the other changes nothing. After a confirm it gets `NOT_ORDERED`; confirm gets `ORDER_CHANGED` |
| **Correction: record the real order while the Manager confirms** | It waits. If the confirmation came first, it gets 409 `ORDER_CHANGED`, because the form had not shown it; otherwise 409 `ORDER_EXISTS`. After a reload the real order can be recorded |
| **Two people record the real order right after the confirmation** | One 201, one 409 `ORDER_EXISTS` |
| **A correction replaces a cancellation while the Manager confirms that cancellation** | The first wins. Either the money is released and the correction gets `ORDER_FINAL`, or it was replaced, confirm gets `ORDER_CHANGED` and nothing is released. Never both |
| **A cancellation replaces a correction while the Manager confirms that correction** | The first wins. Either the record is an error and asking gets `NOT_ORDERED`, or confirm gets `ORDER_CHANGED` and the record still counts |
| **Two people ask at once, one for a cancellation and one for a correction** | The first wins. The second sent `null` and gets `ORDER_CHANGED`, so it does not replace what they had not seen |
| **Ask from an old screen, after the correction was confirmed and the real order recorded** | 409 `ORDER_CHANGED`. Otherwise the request would hit the real order |
| **Withdraw from an old screen, after a colleague asked again** | 409 `ORDER_CHANGED` |
| **Two people ask for the same kind at once** | One 200, one 409 `ORDER_UNSETTLED`; one audit entry |
| **Decline while Procurement withdraws or asks for the other kind** | If Procurement is first, the decline gets `ORDER_CHANGED`. If the decline is first, both succeed and are recorded in that order. No budget moves and no other order can be recorded |
| **Record from an old form or a repeated send, after that record was confirmed as an error** | 409 `ORDER_CHANGED`. Otherwise the wrong record would come back without anyone having seen the correction |
| Close from an old screen, after the correction was confirmed and the real order recorded | 409 `ORDER_CHANGED`. Nothing is closed |
| Two confirmations for one budget | They take turns at the budget. Both amounts are released |
| Confirm while another request is forwarded against the same budget | They take turns. If the forward is first and refused, it can be sent again |
| Confirm while Finance lowers the budget | They take turns. Finance can never go below what is in use at that moment |
| Orders for two different requests | They do not wait for each other |

### What I tested

On throwaway MySQL 8.4.11 containers (CI uses 8.4) with the project's real migrations and the proposed tables. These are tests of the
database rules in SQL, not of application code.

| Test | Result |
|---|---|
| "Does an order exist?" with a **locking** read (`FOR UPDATE`) | **Deadlock between two different requests.** Both lock the same empty gap, then both insert |
| The same check with a normal read, after the request lock | Correct. Different requests did not block, and the second call on one request saw the order |
| A normal read **before** the request lock | **Wrong.** The later check still saw no order. Only the unique key stopped the second one |
| Wrong supplier, amount or currency; a quotation that was not selected; a second order; more received than ordered | All refused by MySQL |
| The marker on existing requests | Only APPROVED ones marked, `updated_at` unchanged; refused on a SUBMITTED one |
| Request, decline, request, withdraw, request, confirm | All accepted; existing `step` values unchanged |
| ORDER_CANCELLED by Procurement; DECLINED by Procurement; REQUESTED by a Manager; a blank or missing reason; a `note` | All refused by MySQL |
| WITHDRAWN, DECLINED or CANCELLED with a missing, JSON `null` or text `cancellation_request_id` | Refused by MySQL |
| Cancelled twice; closed after cancelled | Refused by MySQL |
| Withdraw while a confirm is running | Withdraw waited and then saw CANCELLED |
| Two confirmations for one budget at once | Both amounts released, no deadlock |
| New: a second order while the first is in each of the seven counting statuses | Refused by MySQL every time, so also while a correction is pending or declined |
| New: confirm a correction and record the real order, twice on one request | Accepted. Both wrong records and their lines were still there with NULL in `current_for_request_id`, and `approved_amount` was unchanged |
| New: set a wrong record back to ISSUED while the real order exists; delete an order that has lines; the same item twice in one order | Refused by MySQL |
| New: correction asked by a Manager; declined or confirmed by Procurement; a blank or missing reason; a `note` | Refused by MySQL |
| New: a correction without a link, or a confirmation with the link of the other kind; ORDER_ISSUED or ORDER_CLOSED with a missing, JSON `null` or text `order_id` | Refused by MySQL |
| New: confirm a correction and record again on three different requests at once | No deadlock |
| New: record while a correction is being confirmed | It waited, then saw no counting order and was accepted |
| New: replace a cancellation while it is being confirmed, and the reverse; confirm while a decline is running | The second waited, then saw the new status |

So the rule for the code is: lock the request first, then read the order and its pending or declined request with a normal read. The unique key is
then only a backstop, like the one behind decisions, and needs no error code of its own.

## 12. Slices

Each one can be merged and tested alone, in this order. Because every endpoint can be called as soon as it is deployed, the last column says
what is true if we stop there.

| # | Slice | Contains | If we stop here |
|---|---|---|---|
| 1 | **Record an order** | Order tables; all audit events and statuses; **the marker, its migration and its enforcement**; the endpoint with `placed_on` and `previous_order_id` (always `null` until slice 2); staff `order` field; the Employee's list of visible events; frontend types, fixtures, event labels | Real orders stay ISSUED. A wrong record blocks its request until slice 2. Budget as today. Any order event blocks a rollback |
| 2 | **Correct a wrong record** | **Ask, withdraw, decline, confirm** for a correction, `orders_recorded_in_error` with content. No budget code | Wrong records can be corrected. Real orders stay ISSUED |
| 3 | **Ask for a cancellation, withdraw, decline** | Three endpoints, and **replacing one kind by the other (P15)**. No budget code | A cancellation can be asked for, declined and withdrawn, not completed. Nothing is released |
| 4 | **Confirm a cancellation and release** | The confirm endpoint, `BudgetReservation` release of an approved amount, the changed budget panel text | Cancelling is complete. A delivered order still cannot be closed, and must not be cancelled instead |
| 5 | **Close with quantities** | The close endpoint, and the P7 rule in the contract | Every order can end |
| 6 | **Finding work** | `order` filter, `order_status`, `actionable_for=me` and Overview with cancellations and corrections, demo data | Managers find what waits for them |
| 7 | **Order panel** | All buttons and forms for Procurement and Managers | Usable on screen |
| 8 | **Playwright journeys, and the feature in the README** | | Done |

**Why the correction left slice 1.** It was there because whoever can call the endpoint can make the mistake. It is now four endpoints and a
Manager's decision instead of one endpoint. Until slice 2 is there, a wrong record costs time but nothing else: it stays ISSUED, no money
moves, and slice 2 can correct it. The old-approval marker is different, because an order on an old request should never exist. So it stays in slice 1.

Buttons come after slice 6 on purpose: nobody can ask for a confirmation on screen before the Manager can find it. The contract and its
changelog change in slices 1 to 6, in the same commits.

### Tests

| Slice | Must prove |
|---|---|
| 1 | **MySQL refuses each bad row:** both composite foreign keys, the unique keys, quantities, the marker's CHECK, the shape of all ten events. **A second order is refused in each counting status, and accepted after RECORDED_IN_ERROR.** Rollback is refused once an order event exists, and works without one. Exact copy. One order after two parallel calls; two different requests do not deadlock. **An old APPROVED request is marked, otherwise unchanged, gets 409 `ORDER_NOT_TRACKED` when the endpoint is called directly, and is offered no `issue_order`; one approved after the migration can be ordered.** `previous_order_id` left out is a 422. `placed_on` missing, tomorrow and today; the day before the approval is refused; **the same day is accepted, and the test's name says "same day", not "after approval"**. The labels say "recorded as placed". A failed audit insert leaves no order. Every `AuditEvent` is listed as visible or hidden for Employees, and hidden ones inserted directly do not appear |
| 2 | **States:** ask gives CORRECTION_REQUESTED, decline CORRECTION_DECLINED and not ISSUED, withdraw ISSUED, confirm RECORDED_IN_ERROR. After a decline, ask again and withdraw work, and declining or confirming the declined request is refused. **Blocking:** recording another order gives `ORDER_EXISTS` while pending and after a decline, and 201 only after the confirmation. **Kept record:** after the confirmation the first order and its lines are unchanged except for `status`, it is in `orders_recorded_in_error`, and with two wrong records and one real order the history tells all three apart. **Budget:** the budget row and the request row are identical before and after each of the four actions, also after confirm. **Who:** one level, that Manager; two levels, only level 2, and level 1 gets 403; Procurement cannot confirm its own request. **Stale:** confirm, decline and withdraw with an old request id, one of another request, and one of an error confirmed earlier: `ORDER_CHANGED` or `NOT_ORDERED`, and a real order recorded since then is untouched; **a record form opened before the first order and sent after its correction was confirmed: `ORDER_CHANGED`, no order and no audit entry**; ask with an old `order_id`; ask without `replaces_request_id` is a 422, with an outdated one `ORDER_CHANGED`. **Concurrent, in separate database sessions:** confirm twice, confirm with decline, confirm with withdraw, decline with withdraw, two people asking, confirm with recording the real order, two recordings after a confirmation, corrections on two requests at once. Each time only the outcomes in section 11, with exactly their audit entries. The Employee's detail and list are identical before and after ask, withdraw and decline; the confirmation shows one event with the role Manager and no reason |
| 3 | `approved_amount` is unchanged after asking, withdrawing and declining. After a decline the status is CANCELLATION_DECLINED and not ISSUED; declining again is refused. A withdrawal without a reason is a 422. Decline: level-2 Manager yes; level-1 Manager of a two-level request, an unrelated Manager and Procurement no. `ORDER_CHANGED` on an old id and on one of another request, for withdraw too. **Replacing (P15):** from each of the four unsettled states to the other kind; the same kind while pending gives `ORDER_UNSETTLED`; the new entry names the replaced one; **the replaced request can no longer be confirmed, declined or withdrawn**; the id of one kind is refused at the endpoints of the other. **Concurrent:** two people ask for different kinds: one wins, the other gets `ORDER_CHANGED`. **A cancellation replaces a correction while it is being confirmed: either RECORDED_IN_ERROR and asking gets `NOT_ORDERED`, or CANCELLATION_REQUESTED, confirm gets `ORDER_CHANGED` and recording still gets `ORDER_EXISTS`.** Decline with replace. A correction confirmed after a declined cancellation releases nothing. The Employee's detail and list are identical before and after each action |
| 4 | Released once, at the confirmation, also with two parallel calls. One level: that Manager. **Two levels: only level 2, and level 1 gets 403 with nothing released.** A Manager reassigned before the approval cannot confirm. The right budget and year; no budget. `reserved_amount` is unchanged while another request holds a reservation there. A failed audit insert releases nothing. Confirm after a decline: `ORDER_CHANGED`, nothing released. Decline, ask again, confirm: released once, at the end. **Confirm a cancellation that a correction has replaced: `ORDER_CHANGED`, nothing released, also when both run at once. The id of a pending or declined correction, and of another request's cancellation, sent to this endpoint: `ORDER_CHANGED`, order, audit and budget unchanged.** Correction confirmed, real order recorded, that order cancelled: released once. Confirm racing withdraw, a forward and a Finance change. Totals equal the sum over requests |
| 5 | All, some, none, too many, negative, repeated, missing and foreign lines; the note rule; refused in each of the four unsettled states; an old `order_id` gives `ORDER_CHANGED`; close racing a cancellation request and a correction request: one wins; the budget row is unchanged |
| 6 | Filters match `allowed_actions`. `order` from an Employee is a 422, and their rows have no `order_status`. Old requests are not in the to-do list; one with a confirmed error is, and one with a pending or declined correction is not. A cancellation or correction is in the final approver's list and no other's, and leaves it when withdrawn, declined or confirmed. When one kind replaces the other, the request is listed once, with the new kind. A declined one is in its own filter. The wait counts from the request that is pending now |
| 7 | Vitest: every state for each role, no double submit, a 409 reloads, typed text is kept on 422, the wording says "placed" and not "place". **In the four unsettled states no text says that the order is placed, active, cancelled or a mistake as a fact, and the budget panel says the amount is still held.** The correction form and the Manager's confirmation say "never placed" and never "cancel", and that no budget is released. The Manager sees all earlier requests for the order, and earlier wrong records when confirming a cancellation. "Earlier records" shows every kept wrong record. Recording asks for a confirmation with supplier, amount and date; the date field offers only allowed dates and says "UTC" |
| 8 | Approve, record, close. Record by mistake, ask, decline, ask again, confirm, record the real order. Two-level: record, ask, decline, ask again, confirm, and then a request that was refused for budget goes through |

In **each of slices 1 to 5**, for every new endpoint: 401; 403 for each wrong role, also on an id that does not exist; 404 on a draft; 409 without
any change after CLOSED and after CANCELLED; nothing stored if the audit insert fails; and `updated_at` of the request unchanged.
Until slices 4 and 5 exist, the tests set CANCELLED and CLOSED directly in the database.

### Existing work that must change

- `ApprovalLevelsMigrationTest`, `DepartmentMigrationTest` and `RequestBudgetMigrationTest` compare every column of a request, so they
  must allow for `approved_before_orders` (slice 1). In the last one, `test_down_refuses_while_a_request_has_a_budget` compares the whole schema,
  so it must also migrate up again first.
- Test helpers: `requestIn(Approved)` in `TestCase` writes no APPROVED entry, which the date check reads. `SeparateSessions::otherSession`
  expects 200, but recording an order returns 201 (slice 1).
- `TwoLevelDecisionTest` and `DecisionTest` expect no actions for Procurement on an APPROVED request; now it is `issue_order` (slice 1).
- `assertBudgetsMatchTheirRequests` in `TestCase` counts every APPROVED request. It must leave out CANCELLED orders, and only those. A RECORDED_IN_ERROR order does not take its request out (slice 4).
- The budget panel says "is approved for this request and already taken off the available amount", which is false after a cancellation (slice 4).
- The Overview looks up the start of a wait and relies on at most one matching event. Cancellation and correction requests repeat, so it must take the
  one that is pending now (slice 6). `StaffRequestList` and its test tie "awaiting my decision" to "Pending approval", and `ActionableForTest` expects nothing
  in another status (slice 6).
- `StaffOverview` would label a waiting cancellation "First approved" or "Forwarded". It must say "Cancellation asked for" or "Correction asked for" (slice 6).
- `clearInbox` in `frontend/e2e/support/api.ts` rejects everything in a Manager's list. A waiting cancellation or correction would make it fail in every
  later run, so it must decline those (slice 6).
- The confidentiality tests need the new field names in their list of forbidden keys (slices 1 to 6).
- `DemoDataSeeder` approves about 110 requests, which would all land in the to-do list. It should record and close most of them (slice 6).
  `DemoDataSeederTest` fixes how much waits for each Manager.
- Contract: sections 1, 2, 2.1.1, 2.4.1, 2.6, 2.7, 3.1 to 3.5, 5 and 7, the error table, and the rule that every role gets no actions on APPROVED.
- READMEs, each in the slice that makes the sentence false: "no orders" (slice 1), releasing an approved amount and who calls
  `BudgetReservation` (slice 4).
- Comments in `E2eBudgetSeeder` and `budget-journey.spec.ts` say approved amounts are never released (slice 4).
- The Overview's "approved value" keeps counting decisions, so it includes cancelled orders. Its "needs action" list for Procurement stays
  limited to SUBMITTED requests. The contract should say both.

## 13. Minimal workflow or full lifecycle

| | This design | Full procurement lifecycle |
|---|---|---|
| Orders per request | At most one real order; wrong records are kept | Several, split by supplier or delivery |
| Prices | One total | Per line, with tax, discount and shipping |
| Changes | None: cancel and start again | Amendments, with approval again above a limit |
| Deliveries | Final count at closing, provisional | A dated receipt per delivery, confirmed by the receiver, returns |
| Invoice and payment | None | Invoices matched against order and receipt, credit notes, payment status |
| Budget | Release all or nothing | A ledger of movements, partial releases, actual cost |
| New tables | 2 | About 8 to 10 |
| New roles | None | Receiver, accounts payable |
| Answers "what did we spend?" | **No** | Yes |

**Recommendation: the minimal one.** The larger one depends on data nobody records today: line prices, dated receipts and invoices. It is not
blocked: receipts can later point to `purchase_order_items`, and invoices to `purchase_orders`, once P7 is replaced.

## 14. Not included

Notifications, emails to suppliers and payment integration, as requested. Also: placing an order from the system, printing it, order numbers
other than the id, the supplier's order number, line prices, tax, delivery dates, separate deliveries, returns, correcting a closed order or a
wrong date, changing an order, invoices, actual spending, naming another Manager for a cancellation or correction, and closing an approved request that will
never be ordered.
