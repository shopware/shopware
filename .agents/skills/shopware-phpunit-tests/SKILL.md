---
name: shopware-phpunit-tests
description: >
  Write or update Shopware PHPUnit tests. Use when adding or changing tests under tests/
  (unit, integration, migration, BC) — including data providers, feature flags, and
  coverage annotations. Also use for issue-style requests whose fix needs a regression
  test, such as "fix #12345 and add a regression test", "this bug must not come back",
  or "cover the fixed entity definition with a unit test", even when no test file is
  named.
license: MIT
---

# Shopware PHPUnit Tests

Tests should read like executable examples.

## Test Shape

- Write test methods as clear executable examples of the behavior under test: scenario-specific setup, action, and assertions should be easy to follow in the test body.
- Prefer explicit scenario setup over hidden mutation in fixture factories. Helper methods should create entities, files, or value objects; the test body should perform meaningful scenario wiring when that wiring helps explain the behavior under test.
- Move stable boilerplate such as mock services, the class under test, command testers, and in integration tests the temporary project directories into `setUp()` / `tearDown()` when that lets concrete tests focus on the scenario-specific data and execution.
- In migration tests, prepare the pre-migration schema and fixture rows in `setUp()`. Remove the fixture rows and restore the schema in `tearDown()`. Keep fixture cleanup out of `try/finally` blocks in test methods.
- Put reusable fixture collaborators in `setUp()` when helper methods or getters may be called more than once in a test and callers should observe the same instance or state, for example registries, containers, command testers, shared filesystem roots, or other idempotent lookup objects. Keep per-scenario mutations in the test body or explicit helper parameters, but do not hide repeated construction in a getter when identity or accumulated setup matters.
- For unit tests around file access, keep the file content in the test: simple single-file reads/writes can use Symfony `Filesystem` injected into the class and stubbed with a path-to-content map; Flysystem code gets `new Filesystem(new InMemoryFilesystemAdapter())` with the content written inline. Do not read a committed fixture with `file_get_contents(__DIR__ . '/...')` only to copy it into an in-memory filesystem; the content then sits away from the assertions that depend on it. Use committed `_fixtures` only when the directory structure itself is the input, such as a bundle layout or a directory scanner, or when the content is too large to inline, such as a full API response or a long XML document: inlined, it bloats the test class and slows down static analysis.
- A unit test never touches the real filesystem, the PHPStan rule `shopware.realFilesystemInUnitTest` enforces this.
  Read "The filesystem in unit tests" in `coding-guidelines/core/unit-tests.md` when a unit test needs files.
- When an integration test must really write to disk, use the Symfony `Filesystem` component instead of raw `mkdir`/`file_put_contents`/`unlink`/`rmdir`.
- Keep test helpers smaller than the code they replace.
- Add individual traits to new integration tests only when the test needs their helpers or lifecycle hooks. Check what each trait provides before adding it. Use `KernelTestBehaviour` for container access and add `DatabaseTransactionBehaviour` when writes need rollback. Avoid the `IntegrationTestBehaviour` bundle.
- Name the arguments when calling a test data builder or helper with bare literals: `->review(title: 'a', content: 'b', points: 0, status: false, customerId: $id)` says what `0` and `false` mean, and lets you drop the defaults you only passed to reach a later parameter.
- Name every method, test helpers included, with a verb plus the thing it acts on: `createCategory()`, `loadNavigationTree()`, `convertToNestedIdArray()`, not `category()`, `tree()` or `toArray()`. Test methods read as a sentence after `test` (`testLooksUpEachParentIdOnlyOnce()`). Only fluent test data builder setters (`ProductBuilder->price(100)`) keep the field name.
- A dummy entity definition, stub subscriber, or other fixture class used by exactly one test file belongs in that file, below the test class. Move it into a shared `_fixtures` namespace once a second test needs it, so that namespace means "reused" rather than "test-only".
- Do not hide assertions or feature-flag toggling behind abstractions when direct assertions are just as readable.
- Prefer one focused test per distinct exception or behavior over broad data providers when each case has its own meaning.
- Do not invoke private or protected methods of Shopware classes via reflection (`->invoke()`, `->invokeArgs()`, `setAccessible()`). Test the behavior through the public API, or restructure the code (e.g. extract the logic into a collaborator with a public contract) so it is testable without reflection. Fix legacy usages when touching such a test. Reflecting into a third-party class stays acceptable when a vendor API leaves no other option, and reading metadata from a reflection object is always fine, for example asserting a declaring class, a signature, or an attribute. The PHPStan rule `shopware.reflectionOnNonPublicMethod` enforces this.
- A test method has no `if`, `switch`, `match` or early `return` on its input. When the tests behind a data provider branch on a provider value (`if ($era === Era::Legacy) { ...; return; }`), the cases do not belong together: split them into separate tests or providers. Restore global state the test changes in `tearDown()`, not with `try`/`finally` in every test.
- Explain why a value is expected in the assertion's message argument, where it shows on failure, not in a comment above the assertion. What a test covers is its method name, or `#[TestDox('...')]` when the name cannot say it, not a docblock above the method. Docblocks in tests name the scenario in plain words, without spec dates, issue numbers or notes for the next agent.
- Write test data as literals, as small as the case: a few written-out rows and expected values, not rows generated with `range()`, `array_map()` or `str_repeat()`. Generate data only when its size is the behavior under test, such as paging or a batch limit, and then use the smallest size that crosses the limit.

## Choosing The Test Level

- Unit tests prove the class: its branches, inputs and errors. Integration tests prove only what a unit test cannot: real DAL reads and writes, the container passing the right services, or a library working with our objects. DevOps tests prove static facts about the build, such as a service tag. Acceptance tests prove what the shopper or merchant sees.
- An integration test does not repeat cases the unit test of the same class already covers (an invalid id, a disabled sales channel, a missing config). Before adding an integration test, read the unit test and keep only the cases that need the real container, DAL or HTTP stack. Error paths, such as an expected exception, belong in unit tests: an integration test is too expensive for them.
- An integration test checks how components work together, not that every collaborator is real. Replacing a slow or external part, such as an HTTP client to a remote server, with a stub is fine; app tests do this through `GuzzleTestClientBehaviour` and its `MockHandler`.
- When a constructor argument becomes optional and the class falls back to something global without it (`?RequestStack $requestStack = null` that reads `$_SERVER`, a default clock, a static instance), every unit test still passes when a service definition forgets the argument. Add one integration test that gets the service from the container and shows it uses the injected service, for example two requests to different hosts through the test browser. One test covers all call sites.
- Integration tests use the shared test kernel through `KernelTestBehaviour`. Never boot a second kernel with `KernelLifecycleManager::createKernel()`, `KernelFactory::create()` or `new Kernel(...)`: both kernels share the Doctrine connection and every service exists twice, which makes other tests flaky. To reset services, call `services_resetter` on the shared container (see `ReplicaConnectionResetterTest`). A test that only checks container wiring, such as a service tag or an alias, and runs no behavior belongs in `tests/devops/`, next to `ServiceDefinitionTest`.
- Cover templates with acceptance tests, not with a unit test against the rendering or an integration test that recreates the rendering stack. Do not rebuild the framework in a test. A test that builds the Twig environment, the template finder, the router or the kernel by hand from stubs tests the stubs: it stays green when the real runtime behaves differently, and with `#[CoversNothing]` it adds no coverage. Do not swap it for a PHP integration test that renders through the container's `twig` service either: without a Storefront request it can cache empty request-dependent Twig globals in the shared test kernel (see the Twig-only rule in `AGENTS.md`). Besides acceptance tests, templates get the Storefront Twig lint; values a template needs are computed in PHP and unit tested there.

## Never Terminate The Test Process

- A test must never let production or framework code call `exit()`, `die()`, or `posix_kill()`. PHPUnit is gone before it can report anything, so the remaining tests silently do not run and no JUnit or coverage report is written. See [issue #18661](https://github.com/shopware/shopware/issues/18661).
- `Shopware\Core\Test\PHPUnit\CompletionGuard` (registered from `TestBootstrapper::bootstrap()`) now turns this into a loud failure instead of a green run. `PHPUnit terminated before the test runner finished the suite` on `STDERR` with exit code `1` and no failure summary means a test killed the process — find the last test that started, not a failing assertion.
- When testing a Symfony console `Application`, always call `$application->setAutoExit(false)` before running it. `Application::run()` ends in `exit($code)` otherwise. `CommandTester` is unaffected — it invokes the command directly — so prefer it over `ApplicationTester` unless the scenario genuinely needs the application layer (command resolution, aliases, global options).
- The same applies to any code path that reaches `exit()`: kernel shutdown handlers, `Process` wrappers configured to exit, and CLI entry-point scripts included in a test. Cover the callable underneath instead of the script.

## Assertions And Fixtures

- Prefer `expectExceptionObject()` over a broader `expectException`, build the expected exception through the same domain factory when one exists so class, code, and message stay aligned with production behavior.
- Use `Shopware\Core\Test\Assert\WriteViolations` to verify that the DAL accepts or rejects a write, instead of catching the `WriteException` and reading its violations by hand:
  - `assertRejectedAt($expectedCodesByPointer, $write)` when the field matters, which is the default: it asserts the exact violation codes per pointer, for example `['/0/name' => NotBlank::IS_BLANK_ERROR]`.
  - `assertRejected($expectedCodes, $write)` when only the codes matter.
  - `assertAccepted($write)` for the counter case, a write that must not be rejected.
- Do not behavior-mock Doctrine DBAL `Connection` in unit tests by asserting SQL calls or parameters. Stub DBAL-consuming collaborators when needed; isolate SQL/DBAL adapters and cover those adapters with integration tests.
- Exception, when the behaviour under test is a decision whose only observable effect is the write itself and the class offers no other seam: drive the public method, stub the read side for data only, capture the executed statements in one helper, and assert on the written values in domain terms, never on SQL text. Make the `Connection` double's `transactional()` actually invoke its closure, otherwise nothing executes and the tests pass vacuously. See "Asserting writes when there is no other seam" in `coding-guidelines/core/unit-tests.md`.
- Never add listeners to the shared `event_dispatcher` in a test. Observe an event in a unit test through a dispatcher the test owns, or in an integration test through `EventHookDispatcher::fromContainer()->on()`: capture in the hook, assert after the code under test ran, never inside the hook. See "Observing events in tests" in `coding-guidelines/core/unit-tests.md`.

## Stubbing DAL Repositories

- Stub DAL repositories with `Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository`, not with a mock of `EntityRepository`.
- Do not add a `/** @var StaticEntityRepository<FooCollection> */` annotation above the construction. The generic is inferred from the constructor when the searches contain a typed collection or `EntitySearchResult`.
- When no search carries the type — empty searches, plain id lists for `searchIds()`, callables — bind the generic with the factory instead: `StaticEntityRepository::of(FooCollection::class, $searches)`.
- Build search results with the concrete collection class the consumer expects (`new AppCollection([...])`, not `new EntityCollection([...])`); a generic `EntityCollection` infers the wrong type and fails against `EntityRepository<AppCollection>` parameters.
- Class properties holding the stub keep their `@var StaticEntityRepository<FooCollection>` docblock — that is the property's type declaration, not an inference crutch.

## Feature Flags And Coverage

- Keep legacy feature-flag behavior in dedicated tests that are easy to remove when the flag is removed.
- When a test explicitly verifies that a behavior throws while a major feature flag is active, mark that test method `@deprecated tag:vX.Y.0` and state that it is removed with the corresponding feature flag. This makes temporary major-mode assertions discoverable and removable with the deprecated behavior.
- In unit tests, current major feature flags are active by default. Test legacy/off behavior by disabling the flag with the `#[DisabledFeatures]` attribute; do not use `Feature::fake()` just to activate the current major flag. While two majors are in flight the unit bootstrap activates both, so a test asserting the older major's behaviour has to disable the newer one (`#[DisabledFeatures(['v6.9.0.0'])]`); an integration test pins itself with `Feature::skipTestIfActive('v6.9.0.0', $this)` instead.
- In integration tests, feature-flag state comes from the job configuration (the default integration job runs with flags off, integration-major runs with the upcoming version flag enabled), and the suite may run multiple times with flags on and off. `#[DisabledFeatures]` has no effect there and the test runner rejects it — a test carrying the attribute fails the run. Skip tests explicitly with `Feature::skipTestIfActive()` or `Feature::skipTestIfInActive()` when the current feature-flag value is not the one the scenario expects.
- If a class is intentionally covered only by integration tests, mark it with `@codeCoverageIgnore` on its own docblock line and add a separate `@see \Shopware\Tests\Integration\…\DedicatedIntegrationTest` line. Use the fully qualified class name with a leading `\`; do not import a test class solely for the annotation. The referenced class must be a dedicated integration test for that production class; incidental coverage from an unrelated test is not sufficient. Extract or add a focused test class before adding the annotation.
- Every new class should either have focused unit-test coverage or be explicitly marked with `@codeCoverageIgnore` and an integration-test `@see` when unit coverage does not make sense.
- Simple struct-style classes with only public properties do not need unit tests; mark them with `@codeCoverageIgnore` instead.
- `@codeCoverageIgnore` is for pass-through code only. A PHPStan rule (`CodeCoverageIgnoreEvaluationRule`) fails on annotated methods that branch, throw, mutate a value (`unset`, `+=`, `.=`, `++`, a second write to a local) call `$this->…()`/`self::…()` for its effect (access guards, hooks), call a method on a parameter for its effect (`$criteria->addFilter(...)`; entity extensions adding fields are exempt), or configure the parent constructor with a literal or a parameter default the parent does not share. Write a unit test for such a class instead, or point a `@see` at a dedicated integration or devops test.
- Do not add `#[CoversClass]`, `#[CoversFunction]`, or `#[CoversNothing]` to integration tests. Shopware's PHPStan rule allows those attributes only on unit and migration tests.
- Declare exactly one `#[CoversClass]` per test file: the covered class decides which domain owns the test. When a second class needs tests, create a second test file. A Danger rule fails every added or modified test file covering more than one class.
- Do not run unit or devops tests in a separate process (`#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]`, `#[RunClassInSeparateProcess]`); restore the global state the test changes instead. A Danger rule fails every added or modified unit or devops test file using them.
- Do not compose helpers into a unit test class through a trait; use a static fixture class or a stub under `Stub/`. Lifecycle behaviours (`EnvTestBehaviour`, `ClockSensitiveTrait`) are the only allowed traits; register listeners directly on the dispatcher the test owns instead of composing `EventDispatcherBehaviour`, a Danger rule fails new unit test files with any other.

## Meta-information of test classes

- Give every test class a `#[Package('…')]` attribute (import `Shopware\Core\Framework\Log\Package`) so failing CI jobs — especially the nightlies — can be routed to the owning domain team. A Danger rule fails PRs that add test classes without it.
- In unit and migration tests, copy the value from the `#[CoversClass]` target's `#[Package]`. A PHPStan rule (`TestPackageMatchRule`) fails on mismatches; `fundamentals@<area>` counts as equal to `<area>`.
- Integration tests carry no `#[CoversClass]`; use a `#[Package]` value that occurs in the `src/` directory the test path mirrors (e.g. `tests/integration/Core/Checkout/Cart/…` → `src/Core/Checkout/Cart`). The same PHPStan rule fails when the value matches none of the packages found there.
- When a change moves the covered class to another package, update the test's attribute in the same change so the two stay in sync.
- Every test class needs to be marked as internal with `@internal` PHPDoc class annotation.

## Data Providers

- Use named `yield` cases in unit-test data providers instead of returning arrays, even for small providers. This keeps cases readable and avoids materializing large arrays as providers grow.
- Do not use `yield from` with an inline array for providers. Prefer one explicit `yield 'human readable case description' => [...]` per scenario.
- Provider case names should explain the scenario and expected behavior, not mechanically restate raw input values. Good names mention the rule being proven, such as priority, normalization, timezone conversion, or boundary handling.
- Be conservative when deleting "duplicate" provider cases. Remove only exact semantic duplicates that add no coverage, and keep similar-looking cases when they cover distinct edge behavior.
- Fold two tests into one provider when they differ only in their input and their expectation; pass the discriminating value together with the expectation instead of copying the whole scenario. This does not override the rule above about keeping one focused test per distinct behavior: a case that carries its own meaning stays its own test.

## Detailed Guidelines

- Read `coding-guidelines/core/unit-tests.md` when writing or restructuring PHP unit tests.
- Read `coding-guidelines/core/writing-code-for-static-analysis.md` when test code interacts with PHPStan-sensitive types, assertions, or generics.
- Read `coding-guidelines/core/feature-flags.md` when testing feature-flagged current or legacy behavior.
