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

The SaaS platform (Rufus) has had test orders for years, built around the platform's shop status:

* While the shop is not live, every order is a test order.
* In a live shop, an admin gets a one-week JWT in a cookie on the canonical domain.
  Custom domains fetch that cookie through a hidden iframe and the Storage Access API.
* A detector reads the request stack, checks the cookie and the route name, and decides per request.
* The order number comes from a separate `test_order` number range, smuggled into the converter through the recalculation extension.
* A subscriber writes the custom field `saas_test_order` in a second write after the order exists, and skips the revenue share.
* PayPal is pinned to a shared sandbox merchant for such orders.

Everything else treats test orders as real: flows, mails, documents, stock, statistics.
The admin cannot filter them, and the token is part of the HTTP cache key, so every admin login gets a private cache namespace and never warms the shared one.

The core already has the pieces a cleaner version needs: states on the sales channel context, the storefront session, the shared JWT configuration, and Flow Builder rules on orders.

## Decision

A test order is a property of the order, not of the request.
`order.isTest` becomes a persisted boolean, API aware, written by the order converter in the same write as the order.
No custom field, no second write.
The field is write-protected to the system scope, so the Admin API and the Sync API can flip it in neither direction: through them, a test order never becomes a live one, and a live order never hides as a test order.

The converter does not look at the request.
It reads a `test-mode` state on the sales channel context, and so do payment handlers and the templates of uncached pages.
Cached pages and their ESI fragments must not depend on it, because neither the HTTP cache key nor the cache cookie contains it.
It writes `isTest` only for a test order: write protection is checked on the key, not the value, so a live order carries no key and its writers stay untouched.
Every writer of converted data that carries the key writes in the system scope, as the order persister and the recalculation already do.
Cart calculation does not read it: a test checkout runs exactly like the live one, otherwise it tests nothing.
Should a test-only cart behaviour ever be needed, it is a checkout permission granted next to the state, not a check on the state.
There are two ways to get the state:

* **Test session in a live shop.** An admin action issues a signed token, bound to one sales channel, and for a storefront a start URL per domain.
  The token is reusable until it expires; its lifetime is the config parameter `shopware.checkout.test_session_token_ttl`, an ISO 8601 duration, 15 minutes by default.
  The Administration posts the token to the storefront route in a form, like the customer imitation does, so the token never ends up in a URL, the browser history or access logs.
  The route verifies the token, marks the visitor's storefront session with the sales channel's ID, sets a plain marker cookie for the bar, and redirects home.
  The session is the carrier, not the sales channel context, so the mark never travels with a customer account: login migrates the session and keeps the mark, a customer's logout removes it and tells the visitor, "end test mode" removes it.
  Logout has to remove it explicitly, because the storefront logout keeps the session's attributes and clearing the site data on logout is opt-in.
  A guest's logout keeps it: with `core.cart.logoutGuestAfterCheckout` the finish page logs every guest out, and a tester placing several guest orders would otherwise have to start a new test session after each one.
  No iframe, no third-party cookie, works on custom domains.
  Headless frontends send the token in a `sw-test-session` header on every request, so their test session lasts as long as the token and the frontend fetches a new one when it expires.
  An invalid or expired header token fails the request instead of being ignored, so a headless checkout never silently turns into a live order.
  For the same reason the cart hash covers the test session: a confirm page rendered before the test session started or ended, for example in another tab, fails with a hash mismatch instead of placing the order in the other mode.
* **Admin order creation.** The create order screen gets a "test order" toggle that the proxy order route turns into the state, after checking the permission itself.
  No route name sniffing.

Both need a dedicated ACL permission.
A listener on context creation turns the session mark of the same sales channel or the header token into the state once per request.
Assembling a context for an existing order sets the state from `order.isTest`, adding it for a test order and removing a caller's state for a live one, so recalculation, admin edits and payment finalization see the order's mode and the converter keeps writing the flag consistently.
A payment that starts after the order, for example a retry from the customer account, runs in the request's context, so the payment processor aligns the state with the transaction's order while the handler runs.

Apps decide about the payment environment before the order exists, for example when they render a payment button.
Every sales channel context that core serializes for an app, in the payment validation, the checkout gateway, the context gateway and the tax provider payloads, carries `testMode: true` while the state is set, and the token for app storefront requests carries the same claim.
Apps should not rely on how the context's states serialize.
These signals describe the visitor's session, so they decide only until the order exists: on pages after the order, such as paying a placed order again, the session can differ from the order, and apps and templates read `order.isTest` there.

The HTTP cache never sees the test session.
Nothing about it is part of the cache key or the cache cookie, because cached pages do not depend on it.
Checkout, account and finish are not cached anyway.
The "test mode" bar on cached pages is rendered client-side from a plain, session-scoped marker cookie that the exchange route sets next to the session.
The server session can expire before the browser session ends, so every uncached storefront response sets or clears the marker to match the session; cached responses never carry the cookie.

What a test order changes, all keyed on `order.isTest`:

* **Order number.** A normal number from the regular range.
  The flag, the badge and the admin marking are the only distinction.
* **Documents.** Allowed, because merchants need to test them.
  The number is derived from the order number, `TEST-{orderNumber}`, with a suffix when the order gets another document, of any type: `TEST-{orderNumber}-2`, `-3` and so on.
  Counting across types also keeps the numbers unique for renderers that take their number from another type's renderer, such as the embedded e-invoices.
  An order number that already starts with `TEST-`, like the ones Rufus gave its test orders, is used as it is.
  Document number ranges stay untouched and the unique index on number and type still holds.
  Core prints no other marker; the number is the hint.
* **Stock.** Stock and sales counters are not touched.
* **Promotions.** A test order redeems nothing.
  It does not count towards a promotion's global or per-customer limit and does not use up an individual code.
  The cart still applies promotions and checks the limits against real orders, so a test checkout calculates like the live one.
* **Customer statistics.** The customer's order count, order total and last order date ignore test orders, so rules on them keep matching.
* **Payment.** Core only exposes the flag.
  Plugin handlers reach it through the transaction's order, apps through the order in the payment payload, and before the order exists through the state and the app signal described above.
  Each provider decides what sandbox means for it.
  The PayPal plugin uses its configured sandbox credentials.
* **Flows and mails.** A new rule "order is a test order".
  Default flows stay as they are, so test mails go out and merchants can test them.
  Mails of a test order get a `[TEST]` prefix in the subject, also with customized templates, and templates can read the flag.
* **Admin.** A badge in the order list, shown by default, with a filter to hide them.
  A badge, a banner and a "TEST ORDER" stamp in the detail, the dashboard statistics exclude test orders, and sales channels get an "open storefront in test mode" button.
* **Analytics and GMV.** Usage data collection, Shopware Analytics and Commercial's licensing turnover report, the GMV collection, the order telemetry metrics and the storefront's Google Analytics purchase tracking skip test orders.
  The GMV collectors filter on the column instead of the SaaS custom field they check today.

Deferred to later iterations: a sales channel setting that marks every order in the channel as a test order and lets a test session pass maintenance mode, and a cleanup action that deletes all test orders before go-live.
While that setting is on, the "test order" toggle on the create order screen is on and locked.

## Consequences

* Downstream code has one source of truth and gets it at the same time as the order.
  Flow listeners no longer race a second write, apps and webhooks get the flag with the order entity for free.
* Test orders are never filtered out automatically.
  API consumers and integrations see them like any other order, flagged, because an ERP sync is part of what a test order is there to test.
  The places that leave them out are the ones named above, each with an explicit filter.
* The redemption and customer counters are counted in SQL, so each gets its own condition on the column.
  The promotion recount counts all redemptions as before and subtracts those of test orders, which a new index on the column finds; with 300,000 orders it takes about as long as the previous recount.
* A new column with an index and a migration, a new ACL permission, an Admin API route that issues the token, storefront routes to start and end a test session, a Store API header, a config parameter for the token lifetime, and a session attribute in the storefront.
* Commercial follows in companion PRs.
  The GMV collectors and the B2B budget subscriber skip flagged orders.
  Subscriptions inherit the flag through the stored converted order, so renewals are test orders too; the subscription gets a badge and a filter in the list, and a badge, a banner and a "TEST SUBSCRIPTION" stamp in the detail.
  Pending orders and quotes store the flag when they are requested, and the context restored to place them adds the state, like order assembly does.
* The epic's acceptance criteria change in one point: test orders consume normal order numbers, only document numbers stay out of the productive ranges.
* A test session on a shared browser marks orders as test orders until the session ends.
  The visible bar and "end test mode" limit that.
* A leaked token starts test sessions until it expires.
  The default lifetime of 15 minutes bounds that, and operators can shorten it.
* Test document numbers cannot collide with real ones unless a merchant uses a `TEST-` pattern themselves.
  No store extension uses that prefix for number ranges or documents.
  The generator skips every number that any document already uses, so a clash moves on to the next free suffix.
  That also covers an old Rufus test order `TEST-10001` next to a new test order `10001`, which share one sequence.
* Rufus switches over together with core.
  It drops the detector and the test number range.
  The cookie iframe keeps its other jobs, such as access to shops that are not live, but no longer decides which orders are test orders.
  Every order of a shop that is not live stays a test order; a small persister decorator enforces that until the sales channel setting lands and can replace it.
  Rufus keeps the revenue share exclusion and the BI field, both reading `order.isTest`, and backfills the custom field into the column.
  The PayPal sandbox override stays in Rufus until the plugin reads the flag.

## Example

The exchange route marks the visitor's session; the Administration posts the token in a form:

```php
#[Route(path: '/test-session/start', name: 'frontend.test-session.start', methods: ['POST'])]
public function start(Request $request, SalesChannelContext $context): RedirectResponse
{
    $this->tokens->verify($request->request->getString('token'), $context->getSalesChannelId());
    $request->getSession()->set(CheckoutTestMode::SESSION_KEY, $context->getSalesChannelId());

    $response = $this->redirectToRoute('frontend.home.page');
    $response->headers->setCookie(Cookie::create(CheckoutTestMode::MARKER_COOKIE, '1', httpOnly: false));

    return $response;
}
```

A listener turns the session mark or the header token into the state, once per request:

```php
public function __invoke(SalesChannelContextCreatedEvent $event): void
{
    $context = $event->getSalesChannelContext();
    $request = $this->requestStack->getMainRequest();

    if ($request?->hasSession(true) && $request->getSession()->get(CheckoutTestMode::SESSION_KEY) === $context->getSalesChannelId()) {
        $context->addState(CheckoutTestMode::STATE);

        return;
    }

    $token = $request?->headers->get(CheckoutTestMode::HEADER);
    if ($token !== null) {
        // throws for an invalid or expired token
        $this->tokens->verify($token, $context->getSalesChannelId());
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

The converter writes the flag for test orders only:

```php
if ($context->hasState(CheckoutTestMode::STATE)) {
    $data['isTest'] = true;
}
```

Document numbers for test orders never touch a number range:

```php
if ($order->isTest()) {
    $number = $this->testOrderDocumentNumberGenerator->generate($order, $context);
} else {
    $number = $this->numberRangeValueGenerator->getValue('document_' . $type, $context, $salesChannelId);
}
```
