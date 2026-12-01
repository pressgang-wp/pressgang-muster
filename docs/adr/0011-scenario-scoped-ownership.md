# ADR 0011: Scenario-scoped ownership

- Status: Accepted
- Date: 2026-12-01
- Supersedes: the ownership scope in ADR 0001 (per concrete Muster class)

## Context

ADR 0001 scoped ownership to the concrete Muster class that declared a
resource. That made the class name part of every resource's identity, and it
broke down as soon as a seed grew past one class:

- **Splitting a seed orphaned what it owned.** Moving declarations from a
  `SiteMuster` into `PagesMuster`, `MenusMuster` and so on (the composition
  `call()` exists for) left every existing resource owned by the old class. The
  new classes hit ownership conflicts, and `adopt()` rightly refuses to take a
  resource another owner holds. Renaming a class did the same.
- **Refs had to name the declaring class.** A menu in `MenusMuster` linking to a
  page in `PagesMuster` needed `ref('page:about', PagesMuster::class)`,
  coupling each child to the internal layout of the others.
- **Rollback missed called Musters.** `--fresh` and `resetOwned()` reset the
  class they ran in. A root that only calls children owns nothing itself, so
  `wp capstan seed --fresh` rolled back nothing.

`acfFor()` had already worked around the same problem: its supporting `acf:*`
resources were attributed to the run's root Muster so chained Musters would
share one placeholder instead of colliding.

## Decision

**Ownership is scoped to the run's scenario.** A scenario is named by the root
Muster's static `scenario()`, which defaults to its class name. Every Muster
reached through `call()` declares into the root's scenario; a called Muster's
own `scenario()` is not consulted.

- Builders, `ref()`, `resetOwned()`, `pruneOwned()`, `acfFor()` support
  resources and CLI `--fresh` all use the scenario.
- `ref('key')` resolves within the scenario. An explicit second argument names
  another scenario, or that scenario's root Muster class.
- Logical keys are unique per scenario rather than per class. A collision is
  an ownership conflict, as before.
- A seed that wants ownership independent of class names, or wants each child
  runnable on its own with `wp capstan muster`, overrides `scenario()` with a
  stable name (for example in a shared base class).

Adoption, conflicts, merge persistence and plan/apply are unchanged.

## Consequences

- A seed can be split, reorganised and renamed without touching ownership.
- `wp capstan seed --fresh` rolls back the whole seed, whichever class declared
  each resource.
- A standalone Muster (a test scenario, or `wp capstan muster SomeMuster`) is
  still isolated under its own class name unless it opts into a shared
  scenario name.
- Not backwards compatible: registries written under per-class scopes need
  their entries moved to the scenario's scope once.
