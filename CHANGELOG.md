# Changelog

## 1.4.3

* **Fixed: two ways a Stripe renewal could be charged a second time.** (1) When a charge got no answer and Stripe's reply to the look-up could not be read (a success status without its list), Submex took it as "no such charge" and sent the charge again. It is now an unknown outcome: nothing is sent until Stripe answers properly. (2) When a renewal run recorded the customer's pay-page bank debit as pending, and the debit then failed, the next attempt charged the saved card under a new key, even if an earlier automatic charge without an answer had gone through. `Stripe_Gateway::check_intent()` now looks for that earlier charge before the failure counts. If it went through, it pays the renewal, and the subscription is not put on hold. If it is still clearing, Submex waits for it. If Stripe cannot say, nothing is charged and Stripe is asked again every hour. If it never went through, or was refunded in full, the renewal is declined and retried as before. While Stripe cannot say, the order has a note. A renewal settled by the earlier charge comes off Renewals needing attention if it was listed there as paid twice, with a note not to refund that charge. Test: `test-stripe-unattended` 1 and 2d.
* **Fixed: three more ways a renewal could be charged a second time.** (1) Stripe: an answer to a renewal charge that is not a payment (a success status with no payment ID or status) counted as a refusal. That gave the next attempt a new key, so the card could be charged again. It is now an unknown outcome, under the same key. (2) Stripe: an unreadable answer about the renewal's Checkout session counted as unpaid, so the card was charged while the customer may have paid on the pay page. It now waits for Stripe to answer. (3) When the customer was asked to confirm a payment (3-D Secure), and the charge was then sent again without an answer, the confirmation deadline declined the renewal and changed the key without asking whether the second send had gone through. `Renewal_Processor::lapse_customer_action()` now asks the gateway first. If the charge was taken, it pays the renewal. If it was taken, the renewal is credited only as far as the subscription's status allows, so a cancellation stands. If the gateway cannot say, nothing is declined. The order goes back to pending without its confirmation link, and after 24 hours the renewal is listed under Renewals needing attention. If there is no record of it, or the gateway says it still needs confirming, the renewal is declined as before. Orders already waiting for a confirmation before this version are declined at their deadline as before. Test: `test-stripe-unattended` 2b, 2c and 4.
* **Fixed: nobody was told when a renewal was paid twice at Stripe.** An automatic charge can go through although its answer is lost. If the customer then paid the same renewal at Stripe, the order was settled by their payment and the charge was never asked about again. Submex now looks the charge up 10 minutes after the customer's payment, twice more within about a day if Stripe shows nothing, and for up to two days if Stripe cannot be asked. Accounts without Stripe's search are covered by reading the customer's payments. A payment already refunded at Stripe is not reported. If both were taken, or Stripe never says, the order gets a note and the renewal is listed under Renewals needing attention, with both references, until somebody chooses "Dealt with" (`Billing\Second_Payments`). The other order is covered too: a Checkout session still open when the automatic charge pays the renewal is watched until it closes, even if the customer never comes back. Nothing is refunded automatically. Not covered: a renewal paid through another gateway, or marked paid by hand with no Checkout payment, while its Stripe charge had no answer. Test: `test-stripe-unattended` 2c.
* **Fixed: a renewal being paid on its pay page could be charged as well.** When an automatic charge got no answer and the customer then paid the same renewal on its pay page by Direct Debit or bank transfer, a later run sent the charge again if the gateway had no record of it (or said it was safe to re-send), or marked the order being paid as failed if the gateway reported a refusal, so the next attempt charged it. `Renewal_Processor::resume()` now leaves the slot, order and subscription alone while that payment clears: paid, the order settles the period; failed, the next hourly run takes the charge up again. If the gateway did take the first charge, it is recorded and an order note says the customer may have paid twice. Tests: `test-pending-charge`, `test-stripe-unattended`.
* **Fixed: Stripe bank debits paid on a renewal's pay page.** While one clears, the renewal order waits without its confirmation link, so it can neither be paid twice nor be failed by the confirmation deadline; once the debit fails or its session expires the order is marked failed, so the renewal is charged again instead of waiting for ever; and a renewal run that meets one first records it as pending rather than charging the saved card. If Stripe cannot say whether the session was paid, the charge waits instead of going ahead. Sessions are watched for 30 days instead of 7.
* **Fixed: "It wasn't paid" could leave a renewal stuck for good.** If the customer had paid on the renewal's pay page, or confirmed the payment (3-D Secure), and that payment was still clearing, choosing **It wasn't paid** under Renewals needing attention released the charge but left its order on hold, so no run took it up and it was no longer listed. The order now fails, so the customer can pay it and the next run or retry can charge it. When the subscription was on hold for the confirmation, it also counts as a failed renewal (`submex_renewal_failed`), so retries start. The payment provider is still asked once more, under the same idempotency key, before anything is sent. Stripe: an order failed while it waits for a bank debit is no longer put back on hold by the hourly check, and a debit still clearing is waited for rather than collected twice, also when the customer tries to pay the renewal again: no new checkout starts until Stripe says the earlier payment is paid or has failed. The list now warns when a pay-page payment may still be clearing, and a payment that lands before or during the click is recorded, never overwritten. Tests: `test-pending-charge`, `test-stripe-unattended`.
* **Fixed: Stripe asked for a refund of an order's only payment.** When the store had marked an order paid by hand and the customer then came back from Stripe, the order said Stripe took a second payment and to refund it. The payment is now recorded on the order, with a note to refund it only if the customer also paid another way. If an automatic charge was sent for the same renewal and its outcome was never confirmed, the note asks the store to look for both. Saving a card with nothing to pay is no longer reported as a payment. Test: `test-stripe-renewal-pay`.
* **Admin notice when renewals stop on an old paid date.** If a next payment date is set back to the start of a paid period older than the latest, Submex skips the renewal (charging it would bill a paid period, and moving on from it would set the period count back). It used to log that on every run and say nothing else; now it logs once and shows a warning on Submex screens, WooCommerce settings and the orders screens, linking to each subscription with the date it is paid until (`Billing\Renewal_Stall_Notice`, option `submex_renewal_stalled`). A subscription drops off the notice as soon as its date is fixed or it ends. Test: `test-renewal-superseded-slot`.

* **Integrations screen: logos, shorter descriptions, one Others group.** Payment gateways keep their own group; everything else is under Others, and the filter menu still narrows by kind.
## 1.4.2

* **New look for the admin screens.** Slate text, a navy primary colour, cards without outlines or shadows, a tinted table header and squarer status badges, set in the shared `--submex-*` and `--sb-*` tokens and the `window.submex.ui` components, so Pro's screens change with it. Light theme only. No markup, hook or export changes.
* **Inter in the admin.** `Admin\Assets` loads the Inter file WooCommerce ships. Nothing is bundled or fetched remotely, and the system font is used when the file is missing.
* **Wider screens.** Content is up to 1350px wide (1600px from 1920px), with a full-width header bar.
* **Fixed: table row dividers were missing, and sortable headings sat off their columns.**

## 1.4.1

* **Fixed: a retried first order kept the first payment method on its subscription.** `Subscription_Factory::activate_for_order()` now copies the paid parent order's payment method and title onto the subscription before `submex_subscription_activated` fires, so a gateway capturing its mandate on that hook (Pro's Adyen, for example) finds the subscription on its own method. Subscriptions already activated with the wrong method are not changed.
* **Renewals needing attention.** A renewal charge that got no answer from its payment provider for more than 24 hours (filter `submex_unresolved_charge_hours`) is listed under Settings → General → Health, with a warning notice on Submex, WooCommerce settings and order screens. After checking the provider, the merchant records **It was paid** (the renewal is paid and the subscription moves on as far as its status allows, without contacting the provider) or **It wasn't paid** (the next run asks the provider again, up to three times if it cannot answer, then sends it under the same idempotency key; on a subscription that is no longer renewing the attempt is abandoned and its order cancelled). A renewal waiting for its customer to confirm the payment (3-D Secure) is not listed: it lapses on its own deadline. Marking paid a duplicate of a period already paid records it without moving the schedule and logs that one should be refunded. Both ask for confirmation, need `manage_woocommerce` and a nonce bound to the subscription, period and choice, and are logged with who did it. The Health panel's **Unresolved charges** line uses the same list and links each subscription.
* **New gateway result `Charge_Result::resend_safe( $message )`.** An unknown outcome whose gateway still keeps the key's answer, so re-sending the identical request under the same key is the lookup. Submex re-sends it only for the live slot with a recorded send time; a superseded slot, a subscription ending or a slot with no send time holds it like any unknown outcome. It is `is_transient()`, so older code treats it as `error()`. Extensions can test `method_exists( Charge_Result::class, 'resend_safe' )`.
* **Fixed: "no record" could re-send or abandon a charge that may have landed.** Each slot now records when its current key was first sent (`sent_gmt`, DB version 4), written before the gateway call, kept on re-sends and cleared when a decline rotates the key. A slot charging with no send time (sent before this update, or cut off between claiming and sending) is unknown: reconcile's "no record" no longer re-sends it, abandons it as superseded, or lets a subscription end over it. It waits for the merchant under Renewals needing attention.
* **Fixed: integrations took access back as soon as a cancellation was scheduled.** A subscription moving to Cancelling lost its courses, groups, lists, tags and licence keys at once, though it was paid until the end of the period. `Integrations::on_status_changed()` now grants on `submex-cancelling` when it comes from Active or Trialling, `on_cancelled()` ignores the `submex_subscription_cancelled` that announces a scheduled cancellation, and `Integrations::grants_access()` is true for a cancelling subscription until its next payment date, so another subscription ending does not take what it still holds. Cancelling from On hold gives nothing back. Test: `test-fluentcrm`.
* **Fixed: the Subscriptions tab disappeared from My Account while WooPayments was active.** WooPayments hides its retired subscriptions by endpoint slug, which is also Submex's, so it removed the tab and redirected the list and each subscription's page. `Frontend\MyAccount\WooPayments_Guard` takes those callbacks off only for Submex's own endpoint; WooPayments still blocks its own. Test: `test-account-woopayments`.
* **A second safeguard against charging one due date twice.** `Renewal_Processor` refuses a slot whose period a lower, live slot already covers, and a slot moves to charging by compare-and-set, so only one worker can send it. Until now only the per-subscription lock prevented this. Test: `test-renewal-superseded-slot`.

## 1.4.0

Public API for importers such as Submex Migration (`docs/HOOKS.md`). Nothing changes for a store until an importer uses it.

* **Billing hold.** `Billing\Billing_Hold::hold( $sub, $reason )` keeps a subscription in its real status while nothing may bill it: no renewal, early or admin renewal (REST `renew_now` answers 409 `submex_billing_held`), overdue sweep (left out in the `due_ids` SQL on HPOS and legacy storage), reminder or customer-action lapse, and it is hidden in My Account. PayPal webhooks for it are logged, counted and ignored, and can be resent from PayPal later. `release()` claims the hold with one `DELETE`, so two processes releasing at once fire `submex_billing_hold_released( $sub, $reason )` once; it logs how many events were ignored and schedules nothing. Also `is_held()`, `reason()` and action `submex_billing_hold_placed`.
* **Quiet scope.** `Plugin::quietly( callable )` and `submex_is_quiet()`: inside it the mailer sends and queues no Submex email, roles are neither granted nor taken away, and integrations are not called. Data and the activity log are still written. Scopes nest and end when the callback throws.
* **Import announcement.** `Lifecycle\Import::announce( $sub, $context )` fires `submex_subscription_imported` once per saved subscription with `source`, `source_id` and `batch` always present, and logs where it came from. Extensions attach their own data there instead of `submex_configure_subscription`.
* **Overview cards from other plugins.** JS filter `submex.dashboard.cards` (`window.submex.shell.dashboardHooks.cards`) adds `{ key, render, order }` cards above the setup card; each renders in its own error boundary.
* Tests pin the renewal-mode rules importers rely on: `_submex_auto_renew = no` ends a subscription at its due date on every payment method, and the manual method renews through the renewal order's pay link.

* **Fixed: reduced-rate subscriptions renewed at the Standard rate.** A subscription bought at a reduced or zero tax rate was charged the Standard rate from its first renewal on, because the subscription line (`Checkout\Subscription_Factory::create`) and each renewal order line (`Billing\Renewal_Order_Factory::create`) were written without the line's tax class. Both now keep it, so **reduced-rate subscriptions will now renew at their correct rate**. Existing subscriptions are repaired once, in the background: `Billing\Line_Tax_Class_Restore` (Action Scheduler, group `submex`, 50 per batch, option `submex_line_tax_class_restored`) gives each line of a subscription that can still renew the tax class of its parent order's line, recalculates subscriptions that show tax, and adds an activity note with the amount before and after. Lines that already have a class, parents with the product at two classes, and ended subscriptions are left alone; subscriptions that show no tax keep their totals so the renewal-tax Repair still finds them. Customers who already renewed at the Standard rate may be owed the difference. New public constant `SUBMEX_RENEWAL_KEEPS_TAX_CLASS` (true) lets add-ons that predict a renewal's total know which rate applies. Tests: `test-renewal-tax` (reduced-rate checkout → renewal), `test-line-tax-class-restore`.

* **Fixed: keyboard focus could leave an open dialog.** The shared `Dialog` (`@submex/ui`, `window.submex.ui.Dialog`) now keeps Tab and Shift+Tab inside while it is open: from the last control Tab goes to the first, from the first Shift+Tab goes to the last, focus that got behind the dialog comes back in, and a dialog with nothing to press keeps focus on itself. Hidden and disabled controls are skipped. Test: `src/ui/test/dialog.test.js`.

* **Stripe and PayPal: the Submex panel is the only form.** Their WooCommerce forms no longer carry Title, Description or a second Enable switch; the panel below holds every setting and its button reads "Save changes". Extensions mark such a panel with the new `only_form` key of `submex_gateway_settings_panels`. Every gateway panel now sits inside WooCommerce's 30px side gutters, without its own title, intro or top border. Test: `test-own-gateway-pages`.
* **Fixed: the setup guide's gateway button** now opens Submex → Integrations.
* **bKash dropped** from Submex → Settings, since Pro no longer ships bKash renewals.

## 1.3.0

* **Fixed: saving a gateway's Submex panel.** On a WooCommerce payment page (Stripe, PayPal), "Save Submex settings" could do nothing. WooCommerce's payment pages remove wp-admin's 65px clearance under the content, so the absolutely placed admin footer covered the lower half of the button and took its clicks; the panel now keeps that clearance itself (`.submex-gateway-panel` in `assets/css/admin.css`). WooCommerce's settings script also set its "changes may not be saved" warning on any edit in the panel and cleared it only for its own Save button, so Chrome asked "Leave site?" before saving; `assets/js/admin.js` now clears that warning when the panel is submitted. The warning stays when a field of WooCommerce's own form on the same page was changed, because those changes are not saved by the panel and would be lost. Jest: `tests/js/test/gateway-panel-unload.test.js`.
* **Add-ons screen.** Submex → Add-ons lists optional features as cards (icon, name, description, status, on/off switch) in a 3/2/1-column grid. Add-ons register on the `submex_addons` filter (`Addons\Registry`); the on/off state is one option, `submex_enabled_addons`, off by default (`Addons\Addons::is_enabled()`, `set_enabled()`, actions `submex_addon_enabled` / `submex_addon_disabled` after the save). REST: `GET /submex/v1/addons`, `POST /submex/v1/addons/{id}`, `POST /submex/v1/addons/{id}/actions/{action}` (typed confirmation), all `manage_woocommerce`. Add-ons that need Pro show "Requires Submex Pro" with the switch disabled while Pro is not active. Switching off asks first when the add-on gives a warning. New shared `Dialog` in `window.submex.ui`.

* **Gateway settings on the gateway's WooCommerce page.** `Admin\Gateway_Panel` draws a Submex settings section on a WooCommerce payment gateway page, after WooCommerce's own form, as a form of its own posting to Submex → Settings (`Settings_Page::render_panel_form()`, saved by `maybe_save()` as before and redirected back with `submex_saved`). Outside WooCommerce's form because some providers (Square, WooPayments) draw their settings in their own app, hide what follows it inside the form and do not use WooCommerce's Save changes. Extensions register panels on the `submex_gateway_settings_panels` filter, keyed by section: `gateways` (WooCommerce gateway ids), or `tab` (a settings tab of its own, drawn on its first page), and an optional `url`; a panel with only a `url` has no page yet and only redirects. Stripe and PayPal register theirs.
* **Moved sections leave Submex → Settings.** `Settings_Page::sections()`, the menu and `GET /submex/v1/settings/{section}` leave them out (404); `Settings_Page::section_url()` returns where the section now lives, so every existing link follows it, and an old `?section=` URL redirects there. The Payments group is hidden once empty; sections an older Pro registers stay in it.
* **One switch per gateway.** Where Submex mirrors a gateway's Enable (`Gateway_Switch::is_linked()`), WooCommerce's Enable/Disable is left off that gateway's page while the panel shows.
* **Stripe and PayPal cards** in the Integrations screen's Payment Gateways group, connected when switched on and configured, with Settings opening their page.

* **Activate now on the Integrations screen.** A card whose plugin is installed but inactive offers Activate now instead of Install; the same `submex_install_integration` action activates it without downloading anything, and needs only `activate_plugins`. A card whose plugin is active while the integration is not yet connected offers no button, and an installed plugin no longer shows Get it. Both the app (`activate` in `GET /submex/v1/integrations`) and the server-rendered screen do this; `Integration_Installer::state()` says which applies.
* **Group order.** Integrations are sorted by group, then title. A card's optional `category_order` (default 10, lower first) puts its group ahead of the alphabetical ones, for Submex Pro's Payment Gateways.

## 1.2.4

* **Link buttons keep their colours.** A `Button` rendered as a link (`asChild` with an `<a>`), such as New subscription product and All subscriptions on the Overview, took wp-admin's `a:hover` / `a:focus` / `a:active` colour, which outranks a single utility class, so the white label turned blue on hover. Each variant now restates its text colour for those states.

## 1.2.3

* **One-click WooCommerce.** When WooCommerce is missing, Submex's notice offers Install and activate WooCommerce; when it is installed but off, Activate WooCommerce. Without direct file access it hands over to WordPress's own install screen, which asks for the credentials.
* **"Recurring total" is now "Recurring amount"** on the subscriptions list, the subscription screen, My Account and the privacy export.
* **The subscriptions list names an installment plan by its parts,** such as "3 installments", where it showed how often they fall.
* **PayPal has its own sandbox and live credentials.** Client ID, secret and webhook ID are kept per environment, so going live asks for the live app and webhook instead of using the sandbox ones. Credentials saved before move to the environment chosen at the time, and keep working until then.
* **Stripe and PayPal settings.** Each opens with a numbered setup card that ticks a step once its keys or switch are filled in, with one button on the step to do now. Stripe shows only the test key in Test mode and only the live key in Live; the hidden key keeps its saved value through every save. PayPal's webhook URL sits in a read-only box with a Copy button and its six events listed under it. Every key says where to find it and links that page of the provider's dashboard in a new tab.
* **Settings renderer.** A field can declare `submex_show_when` (option id => value or values) to show only while a select holds one of them; the page draws it hidden from the saved value, so nothing flashes, and the app switches it as the select changes. Hidden rows stay in the form and keep their values. A `submex_setup` field draws a setup card (`Submex\Admin\Setup_Card`). After a save the app reloads the section, so rows drawn on the server reflect it.
* **Product screen.** WooCommerce's General, Shipping, Linked Products, Attributes and Advanced tabs, and with them a simple product's price fields, were hidden on WooCommerce's own product types since 0.18.3. Submex's types are now added only to tabs WooCommerce already limits to some types.
* **Renewal reminder.** Not sent while `submex_stop_billing` stops billing (an instalment plan paid in full, a payment cap reached, auto-renew off). It stays queued and is decided when due, so switching auto-renew back on still sends it.
* **Activity log.** Store-side status changes from the Subscriptions screen, single or bulk, write a status line; the no-JavaScript list's bulk actions now go through the REST route. Staff are recorded as `admin:<id>` over REST too, where `is_admin()` is false.
* **Overview.** The forecast tile is called Expected monthly revenue, since Submex Pro's Reports now show monthly recurring revenue as money collected.

## 1.2.2

1.2.1 was a test build and was never released; everything in it ships here.

* **Variable subscriptions.** `woocommerce_add_to_cart_handler` routes the type as variable, so the chosen variation reaches the cart. The product screen keeps its General tab with taxes off.
* **Block cart and checkout terms.** The extension data is read from the Fill's child, where it actually arrives. The consent names a sign-up fee.
* **Products.** The checklist creates the Subscription type; saving a legacy simple product no longer clears its meta.
* **Schedule.** Moving `next_payment` reschedules the charge and reminder; past dates are refused; an end date can be cleared; unchanged fields in the form are ignored.
* **Renew now.** Refused for 60 seconds after running (shared with Pay early), returns the decline reason as a 402, reports each outcome as `renewal_result`, refused for gateway-managed subscriptions and on the last paid period. `Renewal_Processor::process` no longer finishes a subscription early when asked ahead of its due date.
* **Tax.** When amounts are shown excluding tax, the terms and consent say so.
* **Filter.** `submex_reactivate_subscription` lets an extension handle Reactivate.
* **Pay by link.** Reminder, renewal, failed-payment emails, the Renew now dialog and its help text branch on `Gateway_Model::Manual`.
* **Cancellation off.** Disclosure lines, consent and emails follow `Cancellation_Policy`. Merchant cancel email is neutral on who cancelled and gives no access date once cancelled.
* **Admin.** Checklist asks what is really offered at checkout; list sorts by next payment; `payments_made` excludes a $0 checkout; Reactivate refuses running subscriptions and emails on hold to active; test renewal leaves nothing queued; schedule inputs say UTC.
* **Pay early.** Copy matches the result, and a double press pays once.
* **Order summary.** New `Checkout\Order_Summary` on the thank-you page and customer order emails. An account made at this checkout sees its order page for ten minutes without logging in (`_submex_new_account`).
* **Stripe.** A customer created to recover a card carries the billing address, which Stripe requires for off-session charges on some accounts.

* **PayPal bills what the order costs.** A PayPal plan is cached per product, so quantity, one-off items, tax and shipping never reached PayPal while the whole order was marked paid. Each subscription now overrides the plan with the order's recurring total per cycle and the rest of today's total as the setup fee; an order costing less than one renewal (beyond a cent of rounding) is refused. The pay-for-order page offers PayPal only for orders with a subscription.
* **Provider amounts in the currency's own units.** `Currency::decimals()` / `Currency::minor_units()` give ISO 4217 minor units; Stripe uses them (with its own zero-decimal list, and three-decimal currencies rounded to 10) instead of WooCommerce's display decimals.
* **PayPal webhooks.** The payment taken at approval is recorded on the checkout order (and marks it paid if the customer never returned) instead of booking a renewal; it is told apart by PayPal's own payment time. `BILLING.SUBSCRIPTION.CANCELLED` fires `submex_subscription_cancelled`; a failed payment fires `submex_gateway_payment_failed`, which sends Payment failed with no order to pay.
* **Stripe without the customer.** Unknown charges are reconciled by their own idempotency key (`metadata.submex_key`; older charges by their renewal order). Checkout payments are found by a scheduled session check and before any retry. `processing` is pending, polled daily for a fortnight. 401/403/409/429 and idempotency conflicts are retried, not declined, and a refused key raises an admin warning. `process_refund` is implemented. The renewal adapter is registered whenever keys are saved, so the switch only stops new sign-ups.
* **Renewal engine.** A renewal paid after its period passed rolls the next payment forward under the default catch-up policy; the next payment is saved before status hooks run; a declined early payment is abandoned without a hold (`submex_early_renewal_declined`); a renewal waiting for the customer becomes a failed payment after `submex_customer_action_days` (7), except manual renewals; Reactivate is refused while a renewal waits for the customer (`Subscriptions_Controller::waiting_renewal()`).
* **Checkout.** Subscriptions are created pending, trials included, and start when the parent order goes from unpaid to paid (or on hold with nothing to pay); `submex_subscription_activated` fires once. Merchant New subscription is sent on activation. A guest's failed-payment account is reused only by the same session, before anyone logs into it.
* **Product screen.** Attribute rows added later get "Used for variations" on variable subscriptions, new attributes default to it, and switching to Variable subscription clears Virtual and Downloadable.
* **Emails.** Merchant emails default to WooCommerce's new-order recipient and have a Recipient(s) field.
* **Uninstall.** Six Pro settings older than its prefix are kept; deleting a Pro before 0.54.0 no longer removes the Stripe keys.

## 1.2.0

* **Stripe is included.** The Stripe gateway moves from Submex Pro into the free plugin, whole: the card checkout on Stripe's hosted page, automatic renewals charged off-session against the saved card, the block checkout, the Submex → Settings → Stripe section and the notice when the key for the chosen mode is missing. A free trial saves the card in setup mode without charging it.
* **Nothing to migrate.** The gateway ID (`submex_stripe`), option names, card meta keys and return URL are the ones Pro used, so a store's keys, titles and every subscription's saved card carry straight over.
* **Older Pro keeps its Stripe.** With Submex Pro before 0.54.0 active, Pro's Stripe stays in charge and free registers none of its own, so a store never sees two. Pro 0.54.0 drops its copy.
* Deleting Submex with "delete data" on also removes `woocommerce_submex_paypal_settings` and `woocommerce_submex_stripe_settings`.
* readme: Stripe is listed under External services, with what is sent and when.
* For developers: `Plugin::owns_stripe()` says whether free is the one offering Stripe.

## 1.1.3

* **Fixed: subscription settings hidden on a saved product.** Opening an existing Subscription or Variable subscription product hid its General tab, so the price, the billing fields and WooCommerce's Virtual box were all missing, and a membership or other digital subscription could not be marked Virtual and so always required shipping at checkout. WooCommerce's first show/hide pass ran before Submex had tagged those fields for its product types; Submex now reruns WooCommerce's own handler after tagging them.
* **One place for settings.** The Subscriptions tab under WooCommerce → Settings was a second copy of Submex → Settings and is removed. Old links to it redirect to Submex → Settings, keeping the section they pointed at.
* **Manage under WooCommerce → Payments** opens Submex → Settings → PayPal, where the credentials are, instead of WooCommerce's form with only a title and description.
* For developers: `Product_Meta_Fields::PRIORITY_SHIPS` (10) places a field at the top of the Shipping section, above the delivery fields. Submex Pro 0.53.3 uses it for its Enable shipping switch.

## 1.1.2

* **Fixed: PayPal missing at checkout.** "Enable PayPal" under Submex's settings and PayPal's switch under WooCommerce → Settings → Payments were two separate switches, and the checkout read only WooCommerce's. A store that turned PayPal on in Submex and added its keys showed no PayPal to customers, and no notice said why. Now turning either one on turns on the other, and turning Submex's off turns checkout off too. Turning PayPal off under WooCommerce → Payments alone still stops only new sign-ups, so existing subscribers keep renewing. On update: PayPal on under Payments also gets renewals on; PayPal on in Submex with the Payments switch never set gets checkout on; a Payments switch turned off by hand is left off.
* For developers: `Gateway_Switch::link( string $gateway_id, string $option )` ties a WooCommerce gateway's `enabled` setting to a Submex option (on carries both ways, off only from the Submex option), and reconciles the two once.

## 1.1.1

* The cancel form in My Account names the right end date when an extension moves it. With Submex Pro 0.53.1, a paused subscription shows the date its banked time runs out, not the renewal date from before the pause.
* For developers: **`submex_cancel_access_until( ?string $until, Subscription $subscription )`** filters when a cancel at the end of the period would end access (a UTC `Y-m-d H:i:s` date); `Cancellation_Policy::access_until()` reads it.

## 1.1.0

* **Ask before cancelling.** A new switch under **Submex → Retention Flow**, off by default. When it is on, a customer who presses Cancel in My Account first sees a short screen asking for their main reason, with **Keep Subscription** and **Continue canceling** buttons. Picking a reason is optional, and Continue canceling cancels in one click on every screen. The screen is a plain form, so it works without JavaScript. When the switch is off, cancelling works exactly as before.
* **Editable reasons.** Add, rename, reorder (drag, or the up and down buttons), switch off and delete the reasons customers can pick. A subscription keeps the reason it gave even after that reason is renamed or deleted, so its history and your cancellation email still show it. The free-text box appears only for "Something else".
* **Display settings for the reasons screen:** title, description (bold, italic, underline and lists), text sizes, alignment and button labels, with a live preview.
* **Confirmation messages.** After a customer cancels through the reasons screen they see your message (title, text and a Close button) instead of the one-line notice. Switch it off to keep the notice.
* The **Home** menu item is now **Overview**. Without Submex Pro, the menu has an **Upgrade to Pro** link.
* Database: a new table, `submex_retention_events`, records each step of the reasons screen (created automatically). Deleting the plugin with "delete data" on removes it.
* Fixed: on sites without pretty permalinks, the links from the subscriptions list and the return to a subscription after an action in My Account landed on the account dashboard. They now open the subscription.
* Fixed: sending the cancel form again (back button and resubmit) announced the cancellation a second time, sending the cancellation emails again. It now says the subscription is already cancelled.
* Fixed: the Submex logo in the admin header was cut off.
* Template headers name the folder WooCommerce reads theme overrides from: `yourtheme/woocommerce/myaccount/…` and `yourtheme/woocommerce/emails/…`.

### For developers: the retention flow

* **`submex_retention_offer_for( null $offer, Subscription $subscription, string $reason_id )`**: return an offer to show before the cancel, or null. `$reason_id` is empty when no reason was picked.
* **`submex_retention_render_offer( mixed $offer, Subscription $subscription, string $reason_id )`**: draw the offer and its own accept form; Submex prints the "No thanks, continue cancelling" form under it.
* **`submex_retention_decline_text( string $text, mixed $offer, Subscription $subscription )`**: the label of that "No thanks" button.
* **`submex_retention_reason_deleted( string $reason_id )`**: fires after a reason is deleted.
* **`submex_retention_reason_usage( int $count, string $reason_id )`**: how many offers use a reason, shown before it is deleted.
* **`submex_retention_message_types( string[] $types )`**: the confirmation messages the store can edit; `cancel` by default, add `pause` and `offer_accept`.
* `Cancel_Flow::confirm( Subscription $subscription, string $type, string $notice, array $placeholders = array() ): string` shows the store's `cancel`, `pause` or `offer_accept` message once (or `$notice` when it is off) and returns the URL to redirect to. `{resume_date}` is the only placeholder.
* `Retention_Event_Repository` (service `retention_events`): `log()`, `last()`, `for_subscription()`, `between()`, `count()` and `count_by_reason()`. Events: `started` (once per subscription per 30 minutes), `reason`, `kept`, `offer_shown`, `offer_accepted`, `cancelled`.
* **`submex_status_presentation( array $state, Subscription $subscription )`**: how a subscription's state reads to its customer (`label`, `tone`, `detail`), for a state only an extension knows, such as paused.
* From `@submex/shell`: `retentionHooks` names the screen's `@wordpress/hooks` filters, and `addFilter`, `applyFilters` and `removeFilter` are re-exported.
  * **`submex.retention.offersTab`**: the Offers tab component, given `{ reasons }`; the default is the "Offers are part of Submex Pro" card.
  * **`submex.retention.reasonStats`**: `null`, or `{ Header, Row }` components given `{ reasons }` and `{ reason }`; also passed the reasons.
  * **`submex.retention.messageTypes`**: the Confirmation Message rows, `[ { id, label } ]`, also passed the messages by type.
* REST, `manage_woocommerce` only: `GET`/`POST /submex/v1/retention`, `POST /retention/messages/<type>`, `GET`/`POST`/`PUT /retention/reasons` (`PUT` reorders) and `POST`/`DELETE /retention/reasons/<id>`.
* The `cancel_survey` form handler is gone; no template ever drew its form. `Cancellation_Survey::reasons()`, `reason_for()` and `tally()` keep working, and the `submex_cancellation_reasons` filter still applies.

## 1.0.1

* Renamed to Submex Subscription Billing for WooCommerce (slug `submex`). Options, tables, hooks, order statuses and the text domain use the `submex` prefix, so a store that ran an earlier build under the old name starts fresh.
* Integrations: installing an integration plugin no longer reloads core admin files WordPress has already loaded, and uninstalling no longer loads `wp-admin/includes/plugin.php` itself.

## 1.0.0

* First stable release. Submex is no longer a development release: everything from 0.32.0, with the readme and user guide updated to match.

## 0.32.0

* **Notices (WordPress.org Guideline 11).** The PayPal setup notices ("not offering a payment method at checkout", "PayPal renewals will not be recorded") and the guest checkout warning show only on Submex's screens and WooCommerce → Settings; the "tax added twice" repair notice shows there and on the WooCommerce orders screens. Dismiss is stored per user and lasts until the problem changes: a different PayPal field missing, a problem that was fixed and came back, or more subscriptions needing the tax repair.
* **Downloads follow the line that paid for them.** A downloadable normal product sold on a subscription line (and its renewals) loses its files when that subscription ends; the same product bought once keeps them. Subscription products are gated as before. The list is now filtered at `woocommerce_customer_available_downloads`, so `wc_get_customer_available_downloads()` agrees with My Account.
* **One subscription per order, at checkout too.** A cart holding more than one subscription line (a saved cart merged at login is never checked line by line) is refused at both checkouts until all but one are removed.
* **PayPal plans per set of terms.** The billing plan is cached in the product meta `_submex_paypal_plans` (fingerprint => plan id) instead of `_submex_paypal_plan_id` / `_submex_paypal_plan_hash`. The fingerprint covers product, currency, recurring price, period, interval, trial length and unit, sign-up fee and total cycles, so two schedules of one product get two plans, and a change to the payment cap now makes a new plan. The plan bills the order line's price. The first PayPal checkout after updating creates a fresh plan per product; existing PayPal subscriptions stay on theirs.
* **Uninstall leaves extensions' data alone.** With "delete data on uninstall" on, deleting Submex removed every `submex_` option, Submex Pro's and the Content Restriction add-on's included. It now removes only its own options and transients, leaving `submex_pro_*`, `submex_submex_*` (Pro's gateways) and `submex_cr_*`, and keeps the delete-data switch while Pro or the add-on is still installed so their own uninstall can read it.
* The Settings menu no longer lists a Content Restriction section; it moves to its own add-on.
* `@submex/ui` gains `Switch`: a checkbox with `role="switch"`, taking every input prop plus `onCheckedChange( checked )`.

### For developers: a cart line can be a subscription

A normal simple or variable product's line can now be sold as a subscription, on terms of its own, through the cart, both checkouts, PayPal, the created subscription and its renewals. With nothing hooked in, every path answers as before.

* **`submex_cart_item_is_subscription( bool $recurring, array $cart_item, string $cart_key )`** is now asked for **every** cart line; `$recurring` defaults to whether the product is a subscription product. Return true to make a normal product's line recurring, false to sell a subscription product once. Read by the one-subscription rule, mixed-cart rule, first payment, trial payment step, guest checkout, PayPal's availability and every cart disclosure.
* **`submex_adding_subscription( bool $recurring, int $product_id, int $variation_id, array $cart_item_data )`** is now asked for every product added to the cart (classic and Store API); same default. `$cart_item_data` is what the Store API route passes; the classic form passes none, so read the request there.
* **`submex_create_subscription_for_item( bool $create, WC_Order_Item_Product $item, WC_Product $product, WC_Order $order )`** is now asked for every product line of an order; same default. Answer it as the cart line was answered, from what the order line carries (stamp your own meta on it in `woocommerce_checkout_create_order_line_item`). Read by `Subscription_Factory`, the zero-total payment step and PayPal checkout. Helper: `Subscription_Product::order_item_is_subscription( $item, $order )`.
* **New `submex_line_terms( array $terms, WC_Product $product, ?array $cart_item, ?WC_Order_Item_Product $order_item )`.** The terms one line is sold on: `price` (float, per period, as product prices are entered), `period` and `trial_period` (`day`|`week`|`month`|`year`), `interval` (int ≥ 1), `trial_length` (int ≥ 0) and `signup_fee` (float). Defaults are the product's own settings, with `price` from `submex_cart_recurring_price` for a cart line and the product's recurring price otherwise. Fired for a cart line (`$cart_item` set; resolved once per line per request, before the cart lowers the line's price to today's amount, so the product's price is still the catalogue price), for an order line (`$order_item` set) when the subscription is created and when PayPal prices its plan, and for the product page (both null). Missing or invalid keys fall back to the defaults. Read through `Submex\Product\Line_Terms::for_cart_item()`, `for_order_item()` and `for_product()`.
* **`submex_configure_subscription( Subscription $subscription, WC_Product $product, ?WC_Order_Item_Product $item )`**: the order line is the new third argument. Callers outside a checkout may still pass two, so give it a default of null.
* **`submex_disclosure_lines`, `submex_disclosure_price_line`, `submex_disclosure_sentence`** receive the `Line_Terms` they were written from as a third argument; its `cart_item()` / `order_item()` is the line, if any. `Disclosure::lines()`, `price_line()`, `sentence()` and `render()` take optional `Line_Terms`, so an extension can render the disclosure for terms the customer is choosing on the product page.
* **`submex_paypal_total_cycles( int $cycles, WC_Product $product, Line_Terms $terms )`**: the terms are the new third argument.
* `Initial_Payment::first_payment()` takes optional `Line_Terms`; `Subscription_Product::cart_subscription_items()` and `cart_item_is_subscription()` are new.
* `Notice_Dismissals::shows_problem( $notice, $problem )`, `problem_key( array $parts )` and `problem_url()`: sticky dismissal keyed by which problem it is rather than how many. `Notices::in_context( bool $with_orders = false )` says whether the current screen is Submex's, WooCommerce → Settings, or (when asked) a WooCommerce orders screen.

### Known limitations

* A normal product sold on a subscription line gets the store-wide **Role while subscribed**, but not a per-product role: **Grant role while active** is set on a subscription product's panel.

## 0.31.0

* **EasySubscription is now Submex.** New name, slug (`submex`) and prefixes throughout. Settings and data from EasySubscription are not carried over.
* Admin notices from WordPress and other plugins are no longer moved into the notification bell; only Submex's own are.
* Markup is escaped where it is printed, and the product-type script is enqueued rather than printed.

## 0.30.3

* **WordPress.org Plugin Check:** the FluentCRM tile no longer loads its icon from another site, and the readme changelog is shorter; the full history is in CHANGELOG.md.

## 0.30.2

* **Fix:** with the real FluentCRM plugin, no contact was created or tagged when a subscription started.

## 0.30.1

* **Fix:** FluentCRM tags and lists did not appear on subscription products, and were not applied, with the real FluentCRM plugin active.

## 0.30.0

* **FluentCRM integration.** Choose FluentCRM tags and lists on each subscription product: they are added when the subscription starts and removed when it ends, after any grace period. Tags a customer already had are never removed.

## 0.29.0

* Email Notifications (renamed from Notifications): turn each email on or off, and preview it as your customers will see it.
* Cart & Checkout keeps guest checkout and mixed checkout.
* Payments: PayPal. Stripe, one-click checkout, custom button labels, the trial ending and expiring soon reminders, in-app email editing and API access are part of Submex Pro.
* The product's Shipping settings appear only when an add-on uses them; WooCommerce's own Virtual option decides whether a subscription ships.
* Tested with WordPress 7.1.

## 0.28.1

* The notification bell sits beside Help and Settings with its count as a small pill next to it, instead of a badge that covered the bell.

## 0.28.0

* **SubKit is now Submex in every name:** folder, files, code, settings, database tables, hooks, the API (`submex/v1`) and the repository. It is a new plugin: nothing is carried over from SubKit.
* **Quieter admin notices.** Only what needs you now — renewals or money at risk, or the result of something you just did — shows under the header, as compact cards (three at most). Everything else, including other plugins' notices, waits in a bell with a count in the top bar.

## 0.27.0

* **Your logo.** The Submex logo leads every screen, and its icon marks the admin menu.
* **Notifications.** Every Submex email is listed with one switch — the same switch WooCommerce uses, so both screens always agree — and edited inside Submex: subject, heading, additional content and format, with a preview. The renewal reminder is now set in hours before the renewal (existing stores are converted automatically).
* **New emails:** a trial ending reminder (3 days before a free trial turns into a paid subscription), an expiring soon reminder for subscriptions with an end date, and a subscription reactivated email.
* **Cart & Checkout:** choose whether subscriptions and one-time products can be bought together, send customers straight to checkout when they subscribe, and set the Subscribe button text.
* **API Settings:** let WooCommerce API keys use the subscription API (off by default; a read-only key can only read), with the list of endpoints and a link to create keys. Payment webhooks are unaffected.

## 0.26.1

* Settings show a number's unit in its title, such as "Grace period after due date (Days)", instead of beside the box.

## 0.26.0

* **Settings without reloads.** Switching sections is instant, settings that depend on a switch appear and disappear as you toggle it, and Save stores your changes in place with a confirmation. Unsaved changes are kept while you move between sections, and you are asked before leaving with changes unsaved.

## 0.25.0

* **The admin is one app.** Home, All subscriptions, Settings, Integrations and Help open inside one screen: moving between them, from the sidebar or from links, no longer reloads the page, and the browser's back and forward buttons work. Links and bookmarks keep working as before. Integrations and Help are rebuilt for it.
* The dashboard's "needs attention" links now open the subscription list already filtered.

## 0.24.0

* **Submex is now Submex.** The plugin, its menus, screens, notices and emails use the new name. Nothing else changes: settings, subscriptions, data and URLs stay exactly as they were.

## 0.23.0

* **Customers keep access during the grace period.** When a renewal payment fails, the subscription waits on hold but the customer keeps their role, downloads and members-only content until the grace period ends. If it is still unpaid then, access ends. My Account and the payment-failed email say until when.
* Renewal & Billing reads more plainly: the grace period explains that retries happen within it, and the renewal reminder is set as "days before renewal" (0 turns it off). A reminder queued before it was turned off is no longer sent.

## 0.22.0

* **New settings screen.** Submex → Settings is reorganised into General, Customer Controls, Renewal & Billing, Upgrade & Downgrade, Cart & Checkout, Shipping, Notifications, Payments and Integrations, with switches for on/off settings. Settings that depend on another appear only when it is switched on. Every setting keeps its value.
* **Customer controls.** Choose whether customers may cancel from their account, and when a cancellation takes effect: at the end of the billing cycle (the default) or immediately. Customers are no longer asked to choose; the cancel form says which applies.

## 0.21.1

* **Fixed: deleting Submex left its scheduled renewals and reminders behind.** Uninstalling with data removal now clears every scheduled Submex job.
* Integration tiles link to where each integration is set up, or say it is set per product.
* The grace-period setting is shown only when Submex Pro, which uses it, is active.

## 0.21.0

* **Stores are told when subscriptions renew with tax added twice.** An admin notice gives the count and links to the list, where each can be repaired; it can be dismissed and comes back if more appear. Repair now returns you to the screen you started from, and says so when a subscription changed since the list was made.
* "Payments awaiting confirmation" now lists each renewal waiting more than 10 days — subscription, amount, days waiting and renewal order — and counts the wait from when the payment was submitted, not from when the period began.
* Database: the charge ledger records when a payment was submitted (upgraded automatically).

## 0.20.0

* **A renewal waiting for the bank to confirm it now says so.** Customers see "Active · Payment processing" with the date the payment was submitted, instead of a next-payment date in the past, and "Pay early" is not offered until it settles. The subscription list and screen show the same state to the store, and "Renew now" is hidden while it waits.
* **Pay-by-link renewals no longer read as failed payments.** For subscriptions paid by invoice or payment link, the account page says "Renewal due — your renewal is ready to pay" with a "Pay renewal" button, and never claims the subscription renews automatically.
* If a store marks a waiting renewal paid by hand and the payment provider later reports that payment failed, the order and the subscription's activity now say so once, so the store can collect or cancel. Nothing is changed automatically.

## 0.19.5

* **Fixed: a renewal waiting for its payment to clear could be paid a second time.** When a renewal first asked the customer to confirm their payment and later went to "awaiting confirmation" from the payment provider, the order stayed payable from the customer's account. The confirmation link is now cleared once the payment is submitted.

## 0.19.4

* **Fixed: stores that enter prices including tax charged tax twice on every renewal.** A subscription sold for 12.00 including 20% tax renewed at 14.40. New subscriptions now renew at exactly what the checkout charged, in both tax modes and every rounding setting. Existing subscriptions are not changed silently: WooCommerce → Settings → Subscriptions → Health lists the ones renewing with tax added twice, each with a Repair action — and customers may be owed a refund for renewals already taken.
* **Fixed: VAT-exempt customers were taxed on renewals.** The exemption now carries from the checkout to the subscription and every renewal, including for existing subscriptions.
* A subscription's shown total now includes its tax, so it matches what each renewal charges, and the dashboard's revenue figures exclude tax.

## 0.19.3

* **Fixed: a coupon that made the first payment free left the subscription unable to renew.** Only free trials asked for a card when nothing was due today, so a checkout brought to zero by a coupon saved no payment method and every renewal then failed. A checkout that costs nothing today now asks for a card whenever a later payment will actually charge something. Free-forever plans, and coupons that make every renewal free, are still not asked.
* The "collect payment on free trials" setting is now called "Free first payments", since it also covers coupons.

## 0.19.2

* **Fixed: two background workers could both believe they held a subscription's lock.** On current WordPress the lock that keeps renewal runs and follow-up emails from overlapping was not truly exclusive, so a rare race could send a win-back or anniversary email (and its coupon) twice. Payments were never at risk. The lock now has exactly one holder, and a worker whose lock expired can no longer release someone else's.

## 0.19.1

* The hourly renewal check no longer spends its batch on payments that are still clearing, so a store with many Direct Debits pending cannot starve renewals that genuinely need picking up.
* A retry that finds a renewal still clearing from its payment page now keeps the subscription on hold instead of leaving it active and unpaid.
* New status check: renewals awaiting payment confirmation for more than 10 days are flagged, in case the payment provider's confirmation never arrived.
* Once a pending payment is confirmed, the next renewal is scheduled for its date straight away rather than waiting for the hourly check.

## 0.19.0

* **New for payment gateways: payments confirmed days later.** A gateway can now report a renewal as pending — Direct Debit and bank payments that clear over several days. While it is pending the customer keeps their access, the renewal order waits on hold so it cannot be paid twice, and Submex never retries or re-charges it; the gateway settles it once the money is confirmed or refused. Used by Submex Pro's GoCardless, Razorpay and other gateways.
* A subscription that is ending waits for a pending renewal before it closes, and a renewal whose payment is still clearing from its pay page is not charged again.

## 0.18.7

* **Fixed: renewals ran up to an hour late, and busy stores fell behind.** After charging a renewal, Submex failed to queue the next one, so every renewal waited for the hourly check — which queues at most 50 at a time, so a store with more renewals than that each hour slipped further behind. The next renewal is now queued as soon as one is charged.
* A payment gateway that keeps timing out is now retried with growing waits (2, 4, 8, 16 and 32 minutes) and then left to the hourly check, instead of the intended limit being ignored.

## 0.18.6

* **Fixed: subscriptions could not be read on stores using WooCommerce's legacy order storage.** Loading a subscription through the legacy (posts) order store failed, which broke those stores, stores running HPOS with compatibility sync turned on, and `wp wc hpos sync`. A save after a partial read could also wipe the subscription's next payment date, end date and parent order. Subscriptions now load with every field intact on both storages.

## 0.18.5

* **Fixed: subscriptions cancelled "at the end of the period" never ended.** They stayed in Cancelling for ever, so the customer kept their downloads, role and access, and nothing that reacts to a cancellation ever ran. They now end when the paid period runs out: access stops, a PayPal agreement is told to stop billing, and nothing is charged. Subscriptions already stuck in Cancelling are ended by the next hourly check.
* A renewal whose outcome was unknown when the customer cancelled is checked with the payment gateway before the subscription ends, so a payment that did go through is honoured rather than lost.

## 0.18.4

* **Fixed: paying a declined renewal could charge the customer twice.** Paying a failed renewal from its payment link (or marking a bank transfer paid) left the renewal unsettled, so the next automatic retry charged the card again — or, once retries ran out, cancelled a customer who had paid. A paid renewal now restarts the subscription exactly once, keeps the card it was paid with for future renewals, and is never charged again.
* **Fixed: renewals waiting on the customer could not be paid.** Bank-transfer renewals and renewals needing 3-D Secure authentication sat on hold with no way to pay them. They can now be paid from their payment link, and the 3-D Secure link opens Stripe's own page instead of a link that did nothing.
* **Security:** the 3-D Secure link no longer carries a Stripe client secret, which ended up in emails and server logs.
* A renewal's payment page now offers only the subscription's own payment method, and never PayPal, which would have started a second PayPal billing agreement.

## 0.18.3

* **Fixed: Stripe renewals always failed.** Stripe checkout saved the card without a Stripe customer, and a card with no customer cannot be charged again, so every Stripe subscription went on hold at its first renewal with "No stored Stripe payment method". Checkout now creates the customer. Subscriptions already affected repair themselves: the card from their first payment is attached to a new Stripe customer on the next attempt. Reactivate any that are on hold to charge the renewal they missed.

## 0.18.2

* **Security: "Role while subscribed" could grant Administrator.** A Shop Manager can change that setting, so they could make themselves — or any customer — an administrator by buying a subscription. It now offers, and will only ever apply, roles that cannot run the site or the store. A role saved by an earlier version that no longer qualifies is ignored; check the setting after updating.
* **Fixed: a Shop Manager who bought a subscription lost the store.** The role change replaced every role a user had. Staff are now left as they are.

## 0.18.1

* **Fixed: renewals silently failed until an administrator opened wp-admin.** Submex created its tables only on an admin page view, so a store activated from WP-CLI, deployed by a host, or updated in the background had none — and every renewal until someone logged in failed against a table that did not exist. They are now created on the first request of any kind.
* **Fixed: the "Missed renewals" setting did nothing.** Its default — charge once and move the schedule forward — was saved and shown but never applied, so a subscription whose site had stopped running its scheduler was charged once for every missed period when it came back: three months down meant three charges within three hours. It now takes one charge covering the whole gap and resumes on the original day of the month. Choosing "Charge for every missed period" keeps the old behaviour.

## 0.18.0

* New filter `submex_gateway_for_subscription`, so an extension can answer for a subscription whose WooCommerce payment method is not the id of the thing that renews it. Submex Pro needs this to charge Mollie, Razorpay, Xendit, Square, Authorize.net or Braintree at all.

## 0.17.0

* **Fixed: every renewal was skipping a billing period.** A monthly subscription charged on 20 September was next charged on 20 November. Every store was billing half as often as it sold.
* **Free trials work.** A trial product used to charge its full price at checkout and then sit in "trialling" for ever, never converting. The trial is now free, the sign-up fee the product page promised is actually taken, and the first payment falls on the day the trial ends — which is what the customer was told all along.
* **Trial signups now capture a card.** A trial that costs nothing makes WooCommerce skip the payment step entirely, so no payment method was stored and the first renewal had nothing to charge. The payment step is kept for trial checkouts, on the classic checkout and on blocks. Switch it off under WooCommerce → Settings → Subscriptions if you would rather chase customers for a card later.
* **Upcoming renewal email.** Sent to the customer a configurable number of days before their card is charged — three by default, 0 to switch it off. A subscription still on trial is told its trial is ending rather than that it is renewing.
* **The store is told when a subscription is cancelled or ends**, with the reason the customer gave. Cancelling from the admin screen now tells the customer too; only the My Account route ever did.
* **Customers can pay a period early.** Off by default. The renewal date does not move — paying early settles the payment that was already coming. The admin's "Renew now" also charges now, instead of quietly doing nothing unless the subscription was already overdue.
* PayPal's setup notice no longer claims a missing webhook ID stops PayPal being offered at checkout. It does something different and worse: every webhook is rejected, so renewals are never recorded. Both notices now link to the section of Settings that fixes them.
* Overdue trials are picked up by the hourly sweeper, which only looked at active subscriptions.
* A subscription's recurring amount comes from the product rather than from the first order, so a one-off checkout coupon no longer discounts every renewal for ever.
* New filters let an extension sell one product on more than one plan — see Submex Pro's new Plans.
* The plugin is now called Submex Subscription Billing for WooCommerce. Only the name changes: same plugin, same settings, updated in place.
* Deleting the plugin can now remove its data with it, if you ask it to under WooCommerce → Settings → Subscriptions. Off by default, and subscriptions and their orders are never deleted either way.

## 0.16.0

* The subscriptions list leads with the customer, says how far off the next payment is ("today", "11 days overdue") rather than only its date, and puts the status tabs, search and bulk actions in one toolbar - the bulk bar appears when you select something instead of sitting there disabled. An empty list now says what will fill it, and a filtered one offers to clear the filters.
* A subscription's own screen leads with the three figures that answer "what is this and what happens next", keeps the rest as details, and groups the activity log under the day each thing happened. Changing the schedule and ending the subscription are separate sections that say what they do first, and cancelling is no longer a button the same size and weight as Reactivate.
* Fixed: every outlined button and bordered panel in Submex's screens was drawing no border, because the stylesheet's own reset outranked the border it was meant to leave alone.
* Notices from other plugins no longer open every Submex screen. They are one line in the header bar that opens them; Submex's own and WooCommerce's stay where they are.

## 0.15.0

* Submex -> Settings is a screen of its own instead of a jump into the WooCommerce settings tab: sections down the left, the settings in cards, and a panel on the right with quick links and whether renewals can actually run. Everything Submex and Submex Pro add appears here, and the old WooCommerce tab still works.
* Fixed: an edited stylesheet or script could stay cached in the browser until the next release. Admin assets now carry the file's own timestamp.

## 0.14.0

* The subscription settings on the product screen are laid out in sections - Pricing, Billing settings, Shipping settings - with the number and unit of "Bill every" and "Free trial" on one row. The sign-up fee sits with the regular and sale price.
* Free trials can be set in weeks, months or years as well as days. A one-month trial that starts on 31 January ends on 28 February. Existing trials are unchanged: they are read as days.
* "Shipping required" in the panel is the same setting as WooCommerce's Virtual box, from the other side.
* Fixed: a subscription's end date was stored but never enforced, so renewals carried on past it. No renewal is now charged on or after the end date; the period already paid for runs to its end, and the subscription then expires.
* Fixed: on the classic checkout, the sentence beside Place order showed "<bdi>" tags around the amounts.
* When a subscription cannot be cancelled online, My Account now says so and why, in place of a Cancel button that only refused once pressed. For developers: the `submex_cancel_refused_message` and `submex_disclosure_sentence` filters are new, and the product panel's sections are actions extensions can add rows to.
* Submex Pro 0.13.0 needs this version.

## 0.13.2

* The plugin description now says what Submex does today - the Stripe and PayPal gateways, the block checkout, Home and the rest - and why it is still a development release. It had not been updated since the first release.
* No code changes.

## 0.13.1

* Fixed: on a store with more than 50 active subscriptions, the hourly check for missed renewals could skip overdue ones indefinitely. It looked at the 50 oldest subscriptions and only then checked which were due, so a newer subscription whose renewal had been missed was never picked up. It now asks for due subscriptions directly, soonest first.

## 0.13.0

* Submex has a Home screen. Until setup is finished it leads with the checklist; after that it shows recurring revenue, what needs your attention, and your most recent subscriptions.
* The subscriptions list has its own page, Submex → All subscriptions. Old links to a subscription or a filtered list still work: they are sent to the new address.
* Every Submex screen sits in the same frame now - a header with breadcrumbs, the page heading and a footer - in a new design. Integrations are cards grouped by what they connect to, and Help collects where to look first, with a one-click copy of the system report.

## 0.12.3

* Fixed: the product page showed the price twice - "$5.00", then "$5.00 every month" - because WooCommerce printed the plain price and the terms block printed it again. The price itself now says how often it recurs, and the terms block starts with the facts.
* The price now says how often it recurs wherever WooCommerce prints one: the shop, category pages, related products. A product on sale keeps its struck-through old price. An instalment or split plan shows the plan instead of a price that would misstate it.

## 0.12.2

* Fixed: Submex's payment methods never appeared on the block checkout, which is the default checkout in current WooCommerce. A classic gateway is invisible there until it registers itself with the blocks registry, so a shop using blocks saw "There are no payment methods available" while the payments screen said Active. Both gateways now register.
* Fixed: the rule that keeps Submex's gateways off a cart with no subscription in it read the classic checkout only, so it could not answer correctly over the Store API the block checkout uses. It now looks at the cart, and gives the same answer to both.

## 0.12.1

* Fixed: subscription products had no Add to cart button on their own product page, so they could not be bought from it. WooCommerce draws that button per product type, and the subscription types were not asking it to.
* A gateway that is switched on but has no credentials now says so in the admin. It still hides itself at checkout — a customer must never pick a payment method that cannot work — but "Active" on the payments screen and "no payment methods available" at checkout are no longer two facts with nothing connecting them.

## 0.12.0

* The subscriptions list and the single subscription screen are rebuilt in React. Status tabs, search, sorting, bulk actions and paging all happen without a page load.
* Sorting is done by the server, so it orders every subscription rather than reordering the page you happen to be looking at.
* The single subscription screen can now change the next payment and end dates in place, and its activity is shown as it happens rather than after a reload.
* Anything another plugin adds to the subscription screen still renders, below the new one.
* New: a bulk actions endpoint, so changing twenty subscriptions is one request rather than twenty.

## 0.11.0

* The free plugin now has a REST API of its own: list and read subscriptions, change their status, move their dates, and read their history. These routes used to be part of Pro; they are free because the admin screens read them, and a screen that only works with a licence is not a screen.
* Pro's Reports and Health screens are rebuilt in React. Reports gets a date range you can change without a page load; Health gets live filtering, search, and its fixes applied in place.
* Both new screens keep their old server-rendered version behind them, and only replace it once real figures arrive.

## 0.10.0

* The figures above the subscriptions list are now a live panel: monthly recurring revenue with a 30-day trend line, live subscriptions, and a bar showing where every subscription stands. Built with React and shadcn/ui.
* The panel is drawn beside the old one and only replaces it once real figures arrive, so a failed request leaves the working summary on screen rather than an error.
* New for developers: a read-only /submex/v1/overview endpoint, and the shared admin components Submex Pro's screens will be rebuilt on.

## 0.9.2

* The plugin is now called Submex Subscription Billing for WooCommerce. Nothing else changes; the same plugin, updated in place.
* Variable subscription is only offered as a product type when Submex Pro can actually bill it. Free registered the type but could not give a variation a schedule, so a customer buying one was charged once and never again. A product that is already a variable subscription keeps its type and says so on the edit screen.
* Submex Pro now refuses to activate without Submex, and is deactivated along with it, instead of sitting in the plugin list doing nothing.
* New guide: worked setups for twelve kinds of subscription business, with the field values to type and the integrations each one needs. See docs/BUSINESS-EXAMPLES.md.

## 0.9.1

* Fixed: choosing Subscription showed a "Billing schedule" heading with no fields under it.
* Fixed: the setup checklist asked every shop to connect PayPal, even one already using Stripe. It now names whichever gateway you connected.
* Fixed: the grace period setting appeared twice on the settings screen, and the two could disagree.
* Deleting a subscription now removes its charge ledger and activity rows instead of leaving them behind forever.
* The user guide is now a complete manual: every setting explained, every product field, and which product type to choose.

## 0.9.0

* The subscriptions list gains search, sortable columns, checkboxes, bulk actions and per-row actions.
* Bulk changes respect the subscription's status rules: one that cannot legally change is skipped and reported, never forced.
* Integrations can install and activate the plugin they need, where that plugin is on WordPress.org.
* Subscription health gains Retry now and Ask the customer.
* Row actions no longer reload the page, and still work with JavaScript switched off.

## 0.8.0

* Reports opens with charts: recurring revenue over time, new subscriptions per day, and a status ring with a legend.
* Charts are drawn as inline SVG on the server, so they print, stay sharp on any screen, and need no charting library.

## 0.7.0

* Subscription and Variable subscription are now product types in the Product data dropdown, rather than a checkbox hidden inside Simple product.
* Products made with the old checkbox keep working and keep billing; convert them whenever convenient.
* The admin screens have a proper stylesheet: stat tiles, a numbered setup checklist, colour-coded status, and real empty states.
* Fixed: a variable subscription reported no variations at all, because WooCommerce fell back to the wrong data store for the new type.

## 0.6.1

* The admin menu is now called Submex rather than Subscriptions.
* Submex Pro can be activated whatever folder the free plugin sits in, including the submex-main that a GitHub ZIP produces.
* Developers can exercise the licence screens without a store; see docs/TESTING.md.

## 0.6.0

* Subscriptions now has its own top-level admin menu instead of four separate entries under WooCommerce.
* New Integrations screen: what Submex can connect to, and whether each connection is live.
* New Help screen with a system report to paste into a support request. It never includes credentials.
* Guest checkout: a customer can buy a subscription without an account, and gets one made at checkout.
* Customers can turn off automatic renewal and keep what they paid for until the period ends.
* Subscriber roles and downloadable-file gating follow the subscription's status.
* Monthly recurring revenue, live count and a daily snapshot on the Subscriptions screen.
* Create your first subscription product straight from the setup checklist.
* Fixed: schedule changes could silently vanish when set before anything read them.
* Fixed: a store selling in more than one currency could not open the Subscriptions screen.
* Fixed: a yearly plan normalised to 10.01 a month instead of 10.00.
* Static analysis (PHPStan and PHP_CodeSniffer) now runs on every change.

## 0.1.0

* First development release: subscription products, renewal pipeline, My Account screens, admin screens.
