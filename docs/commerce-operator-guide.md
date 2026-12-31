# Llama Scout commerce operator guide

Internal training and operating reference · Updated December 30, 2026

Use this guide to practice in the Stripe test environment before handling customer transactions. The shop and membership billing are separate workflows. **Do not use a real payment method or submit a real fulfillment while practicing.**

## 1. Where to work

| Area | Open |
|---|---|
| Shop orders | [Admin → Commerce → Orders](https://admin.llamascout.com/orders.php) |
| Printful | [Admin → Commerce → Printful Orders](https://admin.llamascout.com/printful-orders.php) |
| Printify | [Admin → Commerce → Printify Orders](https://admin.llamascout.com/printify-orders.php) |
| Membership administration | [Admin → Memberships](https://admin.llamascout.com/memberships.php) |
| Email templates | [Admin → Emails](https://admin.llamascout.com/emails.php) |
| Customer order history | [Account → Orders & tracking](https://account.llamascout.com/orders.php) |
| Customer membership and billing | [Account → Membership & billing](https://account.llamascout.com/billing.php) |

Only authorized staff should have administrative access. Use your own account, a unique strong password, and the required MFA or passkey. Never share login credentials, recovery codes, API keys, or customer payment details.

## 2. Know the order states

Payment and fulfillment are different. Payment **Paid** means Stripe has confirmed the charge. It does not mean the merchandise has been shipped.

- **Pending payment:** wait for confirmation; do not collect another payment.
- **Paid / pending fulfillment:** payment confirmed; supplier has not necessarily started work.
- **Processing / submitted:** the provider has accepted work or is preparing it. Check the provider before changing the order.
- **Shipped / delivered:** merchandise has entered the delivery process. Record verified tracking and shipment information only.
- **Problem:** stop and review. Do not send to a provider or refund until the issue is understood.
- **Refunded / partially refunded:** see the original order, confirmed refund amounts and net paid. A partially refunded order may still have other merchandise to fulfill.

## 3. Review a paid merchandise order

1. Open Orders and select the order number.
2. Verify payment, items and quantities, delivery address, shipping amount and fulfillment provider.
3. Check for **Customer requests**, any shipping discrepancy, and a Problem status.
4. A pending cancellation request places supplier submission on hold. Do not circumvent it by opening the provider dashboard.
5. For Printful and Printify orders, inspect the matching provider fulfillment. If a provider order ID exists, verify its actual remote status before changing anything.
6. Submit to production only when authorized. Keep automatic supplier confirmation/submission disabled during testing and initial launch review.

Supplier shipping estimates are calculated for the actual items and destination. Items from the same provider are quoted together; different providers can involve separate packages. A quote is not a label purchase or a production order.

## 4. Handle customer cancellation requests

Customers signed in to their order history can select eligible items and quantities under **Cancellation & returns**. A cancellation request can be made before supplier fulfillment starts. It does not issue a refund.

1. In Admin Orders, locate the order flagged **Request pending**.
2. Read the selected items, quantity and any reason in **Customer requests**.
3. For an unsubmitted order, choose **Verify cancellation quote**.
4. Review the exact paid merchandise amount, original shipping, new shipping for the remaining items, and any positive shipping difference. The original purchase record must remain unchanged.
5. If every item is being canceled, use the existing full-order refund workflow, after verifying that supplier fulfillment is stopped.
6. If only some items are being canceled, leave the request pending and escalate for review. The preview is available, but the automatic partial-cancellation refund and remaining-fulfillment adjustment are not implemented yet. A shipping-tax adjustment can also need review.
7. **Mark handled** closes the request and releases any cancellation hold. It does not refund, remove an item, or alter stock. Use it only after the request has actually been resolved. **Decline** closes the request without refunding it and releases the hold.

Do not mark merchandise returned when it was never shipped. Do not submit a held order merely to make the return workflow available.

## 5. Handle shipped-item returns and refunds

A customer can request a return of eligible shipped quantities. A request is not physical receipt and is not permission to issue a duplicate refund.

1. Review the request in Admin Orders. Confirm return eligibility and that the merchandise has actually been received.
2. On the order, find **Customer payment → Receive return**.
3. Select quantities from the dropdowns (zero for items not received). Check ordered, shipped, already returned and returnable quantities.
4. Enter the reason and useful internal notes, including condition. Select **Record received return**.
5. Return receipt restores only eligible tracked sellable inventory. Do not manually restock again.
6. Back on the order, choose **Refund returned items**.
7. Select the returned item and quantity, then **Verify refund amount**.
8. Review the exact paid item amount including allocated tax and discounts. Outbound shipping is not refunded by this shipped-item workflow.
9. Confirm the item refund only after checking the amount and authorization. Wait for Stripe status **succeeded**, and verify the refund history.
10. Close the customer request as handled after the work is completed. The customer sees the item's refunded quantity and amount, original order total, refund and net paid.

**Example:** A two-item test order was $48.35 including $7.35 combined shipping. One $13.00 scrunchie was recorded returned and refunded. The scrunchie was struck through, the other item remained, and net paid became $35.35. No extra inventory was restored for print-on-demand merchandise.

## 6. Full-order refunds

1. Open the paid order, review fulfillment and stop the supplier order if it has been submitted. A supplier draft or archived order is not necessarily canceled.
2. If the merchandise shipped, follow the return process first. Existing refund blockers protect shipped quantities and previous refunds.
3. Choose **Refund customer** / the full refund action. Review the amount and choose the appropriate reason.
4. Wait for Stripe to confirm success. Do not repeat a pending refund; follow its existing record.
5. A verified full refund updates the order and payment status. Tracked sellable inventory restocks once through the ledger.

The collapsed **Already refunded directly in Stripe** option is for reconciliation only when a refund really occurred in the Stripe Dashboard. Never select it to create a new refund.

## 7. Membership billing

- A customer opens Membership, chooses monthly or annual, signs in, and completes Stripe checkout. Stripe confirms membership activation; Llama Scout updates access from that state.
- **Membership & billing** shows the current plan and invoices/receipts. Billing changes use the Stripe customer portal.
- When changing monthly to annual (or the reverse), read Stripe's displayed adjustment and new billing period before confirming. The membership record syncs after Stripe confirms. A membership-change email records the previous and new interval.
- **Cancel membership** schedules the end of access. The current plan stays active through the paid period; the page should show **Your membership is scheduled to end** and the scheduled end date.
- **Keep membership** removes the scheduled cancellation and restores automatic renewal. Verify the new renewal state.

Do not assume cancelling removes access immediately or generates a refund. Never change a customer's billing or membership on your own without authorization.

## 8. Email and troubleshooting

The Emails screen contains editable Commerce and Membership templates. Preview and test a template rather than altering a live transaction just to see an email.

Expected messages include order confirmation, shipment/delivery, full and item refund confirmations, cancellation/return request updates, membership activation and membership changes.

Shop email retries use the notification ledger (normally checked every five minutes; failed attempts wait an hour). Membership email maintenance uses its own worker. A sent payment event and an email delivery are separate; check the email log if a message is missing. Never repeat a refund or charge just because an email has not arrived.

If an error appears, record its `LS-...` reference, page and action. Do not share the customer's address or private data in public support channels.

## 9. Sandbox training checklist

With the owner supervising, use a test account and verify that both Stripe and supplier settings are safe:

- [ ] Add two items from the same supplier and verify combined shipping.
- [ ] Complete test checkout; confirmation updates automatically and matches amount paid.
- [ ] Before supplier submission, request an item cancellation; confirm the admin hold and quote.
- [ ] On a separate test-only order, practice recording a shipment and an item return. Never assign fake tracking to a real order, or submit a test order to a supplier.
- [ ] Verify and confirm an item refund, check the struck-out refunded line and net paid, and confirm its email.
- [ ] Submit a customer return request, review it in admin, and verify the customer sees the result.
- [ ] Purchase a monthly test membership, upgrade to annual, verify invoice/proration and current access.
- [ ] Schedule cancellation; verify the end date, then restore renewal with Keep membership.
- [ ] Verify applicable emails. Record any discrepancies for review.

## 10. Owner-only launch checks

Paid launch requires approved Stripe account activation, the correct legal business identity and tax registrations/classifications. Memberships are configured for Stripe Managed Payments for eligible digital services; physical merchandise uses standard Stripe and Stripe Tax. Shop automatic tax was off in sandbox testing and must be properly configured and verified before accepting taxable live sales. Do not treat a sandbox success as production readiness.

Before switching modes, back up and explicitly verify the relevant database, isolate test transactions and subscriptions from real reports, reconcile inventory and fulfillment records, and verify live Stripe prices and webhook settings. Keep supplier auto-submission off until approved. Never reset order IDs or delete records without a reviewed, backed-up cleanup plan.

Outstanding as of this revision: automated pre-shipment partial cancellation, exact shipping-tax adjustment, and live activation. Keep this manual updated when those change.
