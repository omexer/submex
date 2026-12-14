# Public API for importers and extensions

What an importer (such as Submex Migration) or an extension can rely on to write
subscriptions that are not bought at checkout. Submex Pro uses the same API. Anything not
listed here, or in a docblock marked as a hook, is internal.

## Billing hold (`Submex\Billing\Billing_Hold`)

| Call | Does |
|---|---|
| `Billing_Hold::hold( $sub, $reason )` | Keeps the subscription in its real status while nothing may bill it: no renewal, early or admin renewal, sweep, reminder or customer-action lapse, and it is hidden in My Account. Unschedules what was queued. `$reason` is a short key, e.g. `migration`. |
| `Billing_Hold::release( $sub )` | Lifts the hold. Returns `false` if there was none, so it is safe to call twice or from two processes at once. Schedules nothing: set the next payment date, then call `Renewal_Scheduler::schedule_next()`. |
| `Billing_Hold::is_held( $sub_or_id )`, `Billing_Hold::reason( $sub )` | Read the hold. |
| action `submex_billing_hold_placed( $sub, $reason )` | After a hold is placed. |
| action `submex_billing_hold_released( $sub, $reason )` | After a hold is lifted, before anything is scheduled. Fires once per hold. Listeners that grant access catch up here. |

PayPal webhook events for a held subscription are logged and ignored; release logs how many,
and they can be resent from PayPal.

## Quiet scope

| Call | Does |
|---|---|
| `Submex\Plugin::quietly( callable )` | Runs the callback with listeners silenced: free sends no Submex email, changes no role and calls no integration. Data and the activity log are still written. Scopes nest, and the scope ends when the callback throws. Returns the callback's value. |
| `submex_is_quiet()` | `true` inside the scope. A listener on a Submex lifecycle hook that emails, notifies, tags or grants access returns early when it is `true`. |

WooCommerce's own order and account emails are not covered: an importer must not trigger them.

## Announcing an import

`Submex\Lifecycle\Import::announce( $sub, array $context )` is called once per imported
subscription, after it is saved. It logs "Imported from {source} (#{source_id})." and fires:

action `submex_subscription_imported( $sub, $context )`. `$context` always has `source`,
`source_id` and `batch` ('' when unknown) plus the importer's extra keys. Use it instead of
`submex_configure_subscription` (which assumes a checkout) to attach your own data. It
usually runs inside the quiet scope with a billing hold on: store data only.

## Renewal mode of an imported subscription

- `_submex_auto_renew` is `yes` or `no`; missing means on. **`no` ends the subscription at
  its next due date** (`submex_stop_billing`), on every payment method. Never write `no` to
  mean "the customer pays by hand".
- For a subscription the customer renews by hand, set the payment method to `submex_manual`.
  Each period raises an unpaid renewal order with a pay link, the subscription waits on hold
  with no deadline, and paying the order reactivates it and moves the next payment on.

## Unknown charge outcomes

- `Submex\Gateways\Charge_Result::resend_safe( string $message )`: from `reconcile()`, an
  unknown outcome whose gateway keeps the idempotency key's answer, so re-sending the identical
  request under the same key returns it (or makes the charge only if the first request never
  arrived). Return it only while the provider still keeps the key. Submex re-sends only the live
  slot, and only if it recorded when the slot was sent; a superseded slot, a subscription ending
  or a slot with no send time holds it. `is_transient()` is true and `is_resend_safe()` tells it apart. Test for it with
  `method_exists( Charge_Result::class, 'resend_safe' )`; on older versions return `error()`.
- Filter `submex_unresolved_charge_hours` (int, default 24): how long a charge may stay unknown
  before it is listed under Renewals needing attention and the notice shows.
- `Renewal_Processor::resolve_unknown( $subscription_id, $period_index, $paid )`: what the two
  admin actions call; false when the slot is no longer charging or a run holds the lock.

## Admin dashboard cards (JS)

`wp.hooks` filter `submex.dashboard.cards` (also `window.submex.shell.dashboardHooks.cards`).
Return the array with `{ key, render, order }` items added: `key` a unique string,
`render( { data } )` returns the card (`data` is the Overview's REST payload), `order` sorts
(default 10). Cards show above the setup card. A card whose `render` throws is dropped on its
own; a filter callback that throws drops all added cards for that render. Both are logged to
the console, and the rest of the Overview stays. Malformed items and duplicate keys are skipped.

```js
wp.hooks.addFilter( 'submex.dashboard.cards', 'my-plugin', ( cards ) => [
	...cards,
	{ key: 'my-plugin/status', order: 5, render: () => <MyCard /> },
] );
```
