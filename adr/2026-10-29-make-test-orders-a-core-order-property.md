---
title: Make test orders a core order property
date: 2026-10-29
area: checkout
tags: [order, checkout, http-cache, storefront, store-api, sales-channel]
---

## Context

Merchants want to run through their checkout without producing real orders.
Self-hosted shops have no way to do that today.
Every test run reduces stock, shows up in the dashboard and, once an invoice is generated, burns a real invoice number.

The SaaS platform has had test orders for years, built around the platform's shop status:

* While the shop is not live, every order is a test order.
* In a live shop, an admin gets a one-week JWT in a cookie on the canonical domain.
  Custom domains fetch that cookie through a hidden iframe and the Storage Access API.
* A detector reads the request stack, checks the cookie and the route name, and decides per request.
* The order number comes from a separate `test_order` number range, smuggled into the converter through the recalculation extension.
* A subscriber writes the custom field `saas_test_order` in a second write after the order exists, and skips the revenue share.
* PayPal is pinned to a shared sandbox merchant for such orders.

Everything else treats test orders as real: flows, mails, documents, stock, statistics.
The admin cannot filter them, and the token is part of the HTTP cache key, so every admin login gets a private cache namespace and never warms the shared one.

The core already has the pieces a cleaner version needs: states on the sales channel context, the storefront session, a signer for short-lived tokens, and Flow Builder rules on orders.

## Decision

A test order is a property of the order, not of the request.
`order.isTest` becomes a persisted boolean, API aware, written by the order converter in the same write as the order.
No custom field, no second write.
The field is write-protected to the system scope, so the Admin API and the Sync API can flip it in neither direction: through them, a test order never becomes a live one, and a live order never hides as a test order.

The converter does not look at the request.
It reads a `test-mode` state on the sales channel context, and so do payment handlers and the templates of uncached pages; cached pages and their ESI fragments must not, as neither the HTTP cache key nor the cache cookie contains it.
It writes `isTest` only for a test order, so the writers of live orders stay untouched: write protection checks the key, not the value.
Writers of a test order's converted data write in the system scope, as the order persister and the recalculation already do.
Cart processors and rules do not read it: a test checkout runs exactly like the live one, otherwise it tests nothing.
Should a test-only cart behaviour ever be needed, it is a checkout permission granted next to the state, not a check on the state.
There are two ways to get the state:

* **Test session in a live shop.** An admin action issues a signed token bound to one active sales channel.
  The token is reusable until it expires; its lifetime is the config parameter `shopware.checkout.test_session_token_ttl`, 15 minutes by default.
  The Administration posts it to a storefront route in a form, like the customer imitation, so it never ends up in a URL, the browser history or access logs.
  The route verifies it, marks the visitor's storefront session and redirects home.
  The mark covers every sales channel on the host, because they share the session and the marker cookie, so the bar and the orders always agree.
  The session is the carrier, not the sales channel context, so the mark never travels with a customer account: login migrates the session and keeps the mark, a customer's logout removes it with a notice, "End test session" removes it.
  Logout removes it explicitly, because the storefront logout keeps the session's attributes and clears the site data only when configured.
  A guest's logout keeps it, because with `core.cart.logoutGuestAfterCheckout` the finish page logs every guest out, which would end the test session after each guest order.
  The customer imitation keeps it too, although it logs the current customer out first.
  No iframe, no third-party cookie, works on custom domains.
  Headless frontends send the token in a `sw-test-session` header on every request, so their test session lasts as long as the token; a new one comes from the Admin API.
  An invalid or expired header token fails the request, so a headless checkout never silently places a live order.
  For the same reason the cart hash covers the test session: a confirm page rendered before it started or ended, for example in another tab, fails instead of placing the order in the other mode.
* **Admin order creation.** The create order screen gets a "Test order" toggle that the proxy order route turns into the state, after checking the permission itself.
  No route name sniffing.

Both need a dedicated ACL permission.
A listener on context creation turns the session mark or the header token into the state once per request.
Assembling a context for an existing order adds or removes the state to match `order.isTest`, so recalculation, admin edits and payment finalization see the order's mode and the converter keeps writing the flag consistently.
A payment that starts after the order, for example a retry from the customer account, runs in the request's context, so the payment processor aligns the state with the order while the handler's `pay()` runs.
Recurring payments and refunds keep the caller's context.

Apps decide about the payment environment before the order exists, for example when they render a payment button.
Every sales channel context core sends to an app, in the payment validation, checkout gateway, context gateway and tax provider payloads, carries `testMode: true` while the state is set, as does the token for app storefront requests; apps should not rely on how the states serialize.
These signals describe the visitor's session, which can differ from the order, so once the order exists, for example when it is paid again, apps and templates read `order.isTest`.

The HTTP cache never sees the test session.
Nothing about it is part of the cache key or the cache cookie, because cached pages do not depend on it.
Checkout, account and finish are not cached anyway.
The test session bar on cached pages is rendered client-side from a plain, session-scoped marker cookie.
Every uncached storefront response sets or clears it to match the server session, which can expire before the browser session; cached responses never carry the cookie.

What a test order changes, all keyed on `order.isTest`:

* **Order number.** A normal number from the regular range.
  The flag, the badge and the admin marking are the only distinction.
* **Documents.** Allowed, because merchants need to test them.
  The number is derived from the order number, `TEST-{orderNumber}`, with a suffix for every further document of any type: `TEST-{orderNumber}-2`, `-3` and so on.
  Counting across types keeps the numbers unique even for renderers that take their number from another type's renderer, such as the embedded e-invoices.
  An order number that already starts with `TEST-`, like those of the SaaS platform's earlier test orders, is used as it is.
  Document number ranges stay untouched and the unique index on number and type still holds.
  Core prints no other marker; the number is the hint.
* **Stock.** Stock and sales counters are not touched.
* **Promotions.** A test order redeems nothing.
  It does not count towards a promotion's global or per-customer limit and does not use up an individual code.
  The cart still applies promotions and checks the limits against real orders, so a test checkout calculates like the live one.
* **Customer statistics.** The customer's order count, order total and last order date ignore test orders, so rules on them keep matching.
* **Payment.** Core only exposes the flag.
  Plugin handlers reach it through the transaction's order, apps through the order in the payment payload, and before the order exists through the state and `testMode`.
  Each provider decides what sandbox means for it.
  The PayPal plugin uses its configured sandbox credentials.
* **Flows and mails.** A new rule "Test order".
  Default flows stay as they are, so test mails go out and merchants can test them.
  Mail subjects of a test order get a `[TEST]` prefix, also with customized templates, and templates can read the flag.
* **Admin.** A badge in the order list, shown by default, with a filter to hide them.
  A badge, a banner and a "TEST ORDER" stamp in the detail, and Storefront sales channels get a "Start test session" button.
  The dashboard statistics, the customer card's order count and the statistics of Agentic Commerce sales channels leave test orders out.
* **Analytics and GMV.** Usage data collection, the order telemetry metrics, the storefront's Google Analytics purchase tracking and Commercial's licensing turnover report, the GMV collection, skip test orders.
  Usage data also skips records of other entities whose own `isTest` is true.
  The GMV collectors filter on the column instead of the SaaS custom field they check today.

Deferred to later iterations: a sales channel setting that marks every order in the channel as a test order and lets a test session pass maintenance mode, and a cleanup action that deletes all test orders before go-live.
With that setting on, the create order screen's "Test order" toggle is on and locked.

## Consequences

* Downstream code has one source of truth and gets it at the same time as the order.
  Flow listeners no longer race a second write, apps and webhooks get the flag with the order entity for free.
* Test orders are never filtered out automatically.
  API consumers and integrations see them like any other order, flagged, because an ERP sync is part of what a test order is there to test.
  The places that leave them out are the ones named above, each with an explicit filter.
* The redemption and customer counters are counted in SQL, so each gets its own condition on the column.
  The promotion recount subtracts the redemptions of test orders, which a new index on the column finds; with 300,000 orders it takes about as long as before.
* A new column with an index and a migration, a new ACL permission, an Admin API route that issues the token, storefront routes to start and end a test session, a Store API header, a config parameter for the token lifetime, and a session attribute in the storefront.
* Commercial follows in companion PRs.
  The GMV collectors and the B2B budget subscriber skip flagged orders.
  Subscriptions inherit the flag through the stored converted order, so renewals are test orders too; the subscription gets a badge and a filter in the list, and a badge, a banner and a "TEST SUBSCRIPTION" stamp in the detail.
  Pending orders and quotes store the flag when they are requested, and the context restored to place them adds the state, like order assembly does.
* The epic's acceptance criteria change in two points: test orders consume normal order numbers, only document numbers stay out of the productive ranges, and Shopware Analytics still counts test orders.
* A test session on a shared browser marks orders as test orders until the session ends.
  The visible bar and "End test session" limit that.
* A leaked token starts test sessions until it expires.
  The default lifetime of 15 minutes bounds that, and operators can shorten it.
* Test document numbers cannot collide with real ones unless a merchant uses a `TEST-` pattern themselves.
  No store extension uses that prefix for number ranges or documents.
  The generator skips every number any document already uses, so a clash takes the next free suffix, even between an old SaaS test order `TEST-10001` and a new test order `10001`, which share one sequence.
* The SaaS platform switches over together with core: it drops the per-request detection and no longer uses the test number range.
  It keeps the revenue share exclusion and the BI field, both reading `order.isTest`, and backfills the custom field into the column.
  The cookie iframe keeps its other jobs, such as access to shops that are not live, but no longer decides which orders are test orders.
  Until the sales channel setting lands, a shop that is not live is in the test mode from the first request, so every order placed in it is a test order.
  The platform keeps supplying its PayPal accounts, and decides between live and sandbox itself only until the plugin reads the flag.

## Example

The exchange route marks the visitor's session:

```php
#[Route(path: '/test-session/start', name: 'frontend.test-session.start', methods: ['POST'])]
public function start(Request $request, SalesChannelContext $context): Response
{
    $this->tokenGenerator->verify($request->request->getString('token'), $context->getSalesChannelId());
    $request->getSession()->set(CheckoutTestMode::SESSION_KEY, true);

    return $this->redirectToRoute('frontend.home.page');
}
```

A listener turns the session mark or the header token into the state, once per request:

```php
public function onContextCreated(SalesChannelContextCreatedEvent $event): void
{
    $context = $event->getSalesChannelContext();
    $request = $this->requestStack->getMainRequest();
    // a session is never created for this: the Store API stays stateless
    $session = $request?->hasSession(true) ? $request->getSession() : null;

    if ($session?->isStarted() && $session->has(CheckoutTestMode::SESSION_KEY)) {
        $context->addState(CheckoutTestMode::STATE);

        return;
    }

    $token = $request?->headers->get(PlatformRequest::HEADER_TEST_SESSION);
    if ($token !== null) {
        // throws for an invalid or expired token
        $this->tokenGenerator->verify($token, $context->getSalesChannelId());
        $context->addState(CheckoutTestMode::STATE);
    }
}
```

Assembling a context for an existing order takes the state from the order:

```php
if ($order->isTest()) {
    $salesChannelContext->addState(CheckoutTestMode::STATE);
} else {
    $salesChannelContext->removeState(CheckoutTestMode::STATE);
}
```

The converter writes the flag:

```php
if ($context->hasState(CheckoutTestMode::STATE)) {
    $data['isTest'] = true;
}
```

Document numbers for test orders never touch a number range; the document generator sets them:

```php
if ($order->isTest() && ($config['documentNumber'] ?? '') === '') {
    $config['documentNumber'] = $this->testOrderDocumentNumberGenerator->generate($order, $context);
}
```
