<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

$adminUser = moderation_require_admin();
$adminPageTitle = 'Training & Help';
$adminPageEyebrow = 'Internal reference';
$adminActiveNav = 'training';
header('Cache-Control: private, no-store');

require __DIR__ . '/_header.php';
?>

<div class="admin-training-guide">
<section class="admin-panel" aria-labelledby="commerce-guide">
    <header class="admin-panel-header">
        <div>
            <p>Operator guide · Updated December 30, 2026</p>
            <h2 id="commerce-guide">Commerce and membership</h2>
        </div>
    </header>
    <p>Use this guide to practice in the Stripe test environment before handling customer transactions. The shop and membership billing are separate workflows. <strong>Do not use a real payment method or submit a real fulfillment while practicing.</strong></p>
    <nav aria-label="Guide contents">
        <ol class="admin-training-contents">
            <li><a href="#section-1">Where to work</a></li>
            <li><a href="#section-2">Know the order states</a></li>
            <li><a href="#section-3">Review a paid merchandise order</a></li>
            <li><a href="#section-4">Handle customer cancellation requests</a></li>
            <li><a href="#section-5">Handle shipped-item returns and refunds</a></li>
            <li><a href="#section-6">Full-order refunds</a></li>
            <li><a href="#section-7">Membership billing</a></li>
            <li><a href="#section-8">Email and troubleshooting</a></li>
            <li><a href="#section-9">Sandbox training checklist</a></li>
            <li><a href="#section-10">Owner-only launch checks</a></li>
        </ol>
    </nav>
</section>
<section class="admin-panel" aria-labelledby="section-1">
    <header class="admin-panel-header">
        <h2 id="section-1">1. Where to work</h2>
    </header>
    <ul>
        <li><strong>Shop orders:</strong> <a href="/orders.php">Admin → Commerce → Orders</a></li>
        <li><strong>Printful:</strong> <a href="/printful-orders.php">Admin → Commerce → Printful Orders</a></li>
        <li><strong>Printify:</strong> <a href="/printify-orders.php">Admin → Commerce → Printify Orders</a></li>
        <li><strong>Membership administration:</strong> <a href="/memberships.php">Admin → Commerce → Pricing &amp; Promotions</a></li>
        <li><strong>Email templates:</strong> <a href="/emails.php">Admin → Emails</a></li>
        <li><strong>Customer order history:</strong> <a href="<?= moderation_e($accountUrl . '/orders.php') ?>">Account → Orders &amp; tracking</a></li>
        <li><strong>Customer membership and billing:</strong> <a href="<?= moderation_e($accountUrl . '/billing.php') ?>">Account → Membership &amp; billing</a></li>
    </ul>
    <p>Only authorized staff should have administrative access. Use your own account, a unique strong password, and the required MFA or passkey. Never share login credentials, recovery codes, API keys, or customer payment details.</p>
</section>

<section class="admin-panel" aria-labelledby="section-2">
    <header class="admin-panel-header">
        <h2 id="section-2">2. Know the order states</h2>
    </header>
    <p>Payment and fulfillment are different. Payment <strong>Paid</strong> means Stripe has confirmed the charge. It does not mean the merchandise has been shipped.</p>
    <ul>
        <li><strong>Pending payment:</strong> wait for confirmation; do not collect another payment.</li>
        <li><strong>Paid / pending fulfillment:</strong> payment confirmed; supplier has not necessarily started work.</li>
        <li><strong>Processing / submitted:</strong> the provider has accepted work or is preparing it. Check the provider before changing the order.</li>
        <li><strong>Shipped / delivered:</strong> merchandise has entered the delivery process. Record verified tracking and shipment information only.</li>
        <li><strong>Problem:</strong> stop and review. Do not send to a provider or refund until the issue is understood.</li>
        <li><strong>Refunded / partially refunded:</strong> see the original order, confirmed refund amounts and net paid. A partially refunded order may still have other merchandise to fulfill.</li>
    </ul>
</section>

<section class="admin-panel" aria-labelledby="section-3">
    <header class="admin-panel-header">
        <h2 id="section-3">3. Review a paid merchandise order</h2>
    </header>
    <ol>
        <li>Open Orders and select the order number.</li>
        <li>Verify payment, items and quantities, delivery address, shipping amount and fulfillment provider.</li>
        <li>Check for <strong>Customer requests</strong>, any shipping discrepancy, and a Problem status.</li>
        <li>A pending cancellation request places supplier submission on hold. Do not circumvent it by opening the provider dashboard.</li>
        <li>For Printful and Printify orders, inspect the matching provider fulfillment. If a provider order ID exists, verify its actual remote status before changing anything.</li>
        <li>Submit to production only when authorized. Keep automatic supplier confirmation/submission disabled during testing and initial launch review.</li>
    </ol>
    <p>Supplier shipping estimates are calculated for the actual items and destination. Items from the same provider are quoted together; different providers can involve separate packages. A quote is not a label purchase or a production order.</p>
</section>

<section class="admin-panel" aria-labelledby="section-4">
    <header class="admin-panel-header">
        <h2 id="section-4">4. Handle customer cancellation requests</h2>
    </header>
    <p>Customers signed in to their order history can select eligible items and quantities under <strong>Cancellation &amp; returns</strong>. A cancellation request can be made before supplier fulfillment starts. It does not issue a refund.</p>
    <ol>
        <li>In Admin Orders, locate the order flagged <strong>Request pending</strong>.</li>
        <li>Read the selected items, quantity and any reason in <strong>Customer requests</strong>.</li>
        <li>For an unsubmitted order, choose <strong>Verify cancellation quote</strong>.</li>
        <li>Review the exact paid merchandise amount, original shipping, new shipping for the remaining items, and any positive shipping difference. The original purchase record must remain unchanged.</li>
        <li>If every item is being canceled, use the existing full-order refund workflow, after verifying that supplier fulfillment is stopped.</li>
        <li>For an eligible single-provider, untracked print-on-demand test order, review the verified total and use <strong>Confirm test cancellation and refund</strong>. Stripe must confirm success before remaining fulfillment quantities change. If a refund is unresolved, use Recheck Stripe cancellation refund and keep the supplier hold. Live orders, repeat cancellations, and unresolved shipping tax require manual review.</li>
        <li><strong>Mark handled</strong> closes the request and releases any cancellation hold. It does not refund, remove an item, or alter stock. Use it only after the request has actually been resolved. <strong>Decline</strong> closes the request without refunding it and releases the hold.</li>
    </ol>
    <p>Do not mark merchandise returned when it was never shipped. Do not submit a held order merely to make the return workflow available.</p>
</section>

<section class="admin-panel" aria-labelledby="section-5">
    <header class="admin-panel-header">
        <h2 id="section-5">5. Handle shipped-item returns and refunds</h2>
    </header>
    <p>A customer can request a return of eligible shipped quantities. A request is not physical receipt and is not permission to issue a duplicate refund.</p>
    <ol>
        <li>Review the request in Admin Orders. Confirm return eligibility and that the merchandise has actually been received.</li>
        <li>On the order, find <strong>Customer payment → Receive return</strong>.</li>
        <li>Select quantities from the dropdowns (zero for items not received). Check ordered, shipped, already returned and returnable quantities.</li>
        <li>Enter the reason and useful internal notes, including condition. Select <strong>Record received return</strong>.</li>
        <li>Return receipt restores only eligible tracked sellable inventory. Do not manually restock again.</li>
        <li>Back on the order, choose <strong>Refund returned items</strong>.</li>
        <li>Select the returned item and quantity, then <strong>Verify refund amount</strong>.</li>
        <li>Review the exact paid item amount including allocated tax and discounts. Outbound shipping is not refunded by this shipped-item workflow.</li>
        <li>Confirm the item refund only after checking the amount and authorization. Wait for Stripe status <strong>succeeded</strong>, and verify the refund history.</li>
        <li>Close the customer request as handled after the work is completed. The customer sees the item's refunded quantity and amount, original order total, refund and net paid.</li>
    </ol>
    <p><strong>Example:</strong> A two-item test order was $48.35 including $7.35 combined shipping. One $13.00 scrunchie was recorded returned and refunded. The scrunchie was struck through, the other item remained, and net paid became $35.35. No extra inventory was restored for print-on-demand merchandise.</p>
</section>

<section class="admin-panel" aria-labelledby="section-6">
    <header class="admin-panel-header">
        <h2 id="section-6">6. Full-order refunds</h2>
    </header>
    <ol>
        <li>Open the paid order, review fulfillment and stop the supplier order if it has been submitted. A supplier draft or archived order is not necessarily canceled.</li>
        <li>If the merchandise shipped, follow the return process first. Existing refund blockers protect shipped quantities and previous refunds.</li>
        <li>Choose <strong>Refund customer</strong> / the full refund action. Review the amount and choose the appropriate reason.</li>
        <li>Wait for Stripe to confirm success. Do not repeat a pending refund; follow its existing record.</li>
        <li>A verified full refund updates the order and payment status. Tracked sellable inventory restocks once through the ledger.</li>
    </ol>
    <p>The collapsed <strong>Already refunded directly in Stripe</strong> option is for reconciliation only when a refund really occurred in the Stripe Dashboard. Never select it to create a new refund.</p>
</section>

<section class="admin-panel" aria-labelledby="section-7">
    <header class="admin-panel-header">
        <h2 id="section-7">7. Membership billing</h2>
    </header>
    <ul>
        <li>A customer opens Membership, chooses monthly or annual, signs in, and completes Stripe checkout. Stripe confirms membership activation; Llama Scout updates access from that state.</li>
        <li><strong>Membership &amp; billing</strong> shows the current plan and invoices/receipts. Billing changes use the Stripe customer portal.</li>
        <li>When changing monthly to annual (or the reverse), read Stripe's displayed adjustment and new billing period before confirming. The membership record syncs after Stripe confirms. A membership-change email records the previous and new interval.</li>
        <li><strong>Cancel membership</strong> schedules the end of access. The current plan stays active through the paid period; the page should show <strong>Your membership is scheduled to end</strong> and the scheduled end date.</li>
        <li><strong>Keep membership</strong> removes the scheduled cancellation and restores automatic renewal. Verify the new renewal state.</li>
    </ul>
    <p>Do not assume cancelling removes access immediately or generates a refund. Never change a customer's billing or membership on your own without authorization.</p>
</section>

<section class="admin-panel" aria-labelledby="section-8">
    <header class="admin-panel-header">
        <h2 id="section-8">8. Email and troubleshooting</h2>
    </header>
    <p>The Emails screen contains editable Commerce and Membership templates. Preview and test a template rather than altering a live transaction just to see an email.</p>
    <p>Expected messages include order confirmation, shipment/delivery, full and item refund confirmations, cancellation/return request updates, membership activation and membership changes.</p>
    <p>Shop email retries use the notification ledger (normally checked every five minutes; failed attempts wait an hour). Membership email maintenance uses its own worker. A sent payment event and an email delivery are separate; check the email log if a message is missing. Never repeat a refund or charge just because an email has not arrived.</p>
    <p>If an error appears, record its <code>LS-...</code> reference, page and action. Do not share the customer's address or private data in public support channels.</p>
</section>

<section class="admin-panel" aria-labelledby="section-9">
    <header class="admin-panel-header">
        <h2 id="section-9">9. Sandbox training checklist</h2>
    </header>
    <p>With the owner supervising, use a test account and verify that both Stripe and supplier settings are safe:</p>
    <ul>
        <li>Add two items from the same supplier and verify combined shipping.</li>
        <li>Complete test checkout; confirmation updates automatically and matches amount paid.</li>
        <li>Before supplier submission, request an item cancellation; confirm the admin hold and quote.</li>
        <li>On a separate test-only order, practice recording a shipment and an item return. Never assign fake tracking to a real order, or submit a test order to a supplier.</li>
        <li>Verify and confirm an item refund, check the struck-out refunded line and net paid, and confirm its email.</li>
        <li>Submit a customer return request, review it in admin, and verify the customer sees the result.</li>
        <li>Purchase a monthly test membership, upgrade to annual, verify invoice/proration and current access.</li>
        <li>Schedule cancellation; verify the end date, then restore renewal with Keep membership.</li>
        <li>Verify applicable emails. Record any discrepancies for review.</li>
    </ul>
</section>

<section class="admin-panel" aria-labelledby="section-10">
    <header class="admin-panel-header">
        <h2 id="section-10">10. Owner-only launch checks</h2>
    </header>
    <p>Paid launch requires approved Stripe account activation, the correct legal business identity and tax registrations/classifications. Memberships are configured for Stripe Managed Payments for eligible digital services; physical merchandise uses standard Stripe and Stripe Tax. Shop automatic tax was off in sandbox testing and must be properly configured and verified before accepting taxable live sales. Do not treat a sandbox success as production readiness.</p>
    <p>Before switching modes, back up and explicitly verify the relevant database, isolate test transactions and subscriptions from real reports, reconcile inventory and fulfillment records, and verify live Stripe prices and webhook settings. Keep supplier auto-submission off until approved. Never reset order IDs or delete records without a reviewed, backed-up cleanup plan.</p>
    <p>Outstanding as of this revision: end-to-end partial cancellation testing, broader cancellation eligibility, exact shipping-tax adjustment, and live activation. Keep this manual updated when those change.</p>
</section>
</div>

<?php require __DIR__ . '/_footer.php'; ?>
