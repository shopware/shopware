# Behaviour specs

This directory holds the behaviour specs of Shopware: what merchants, shoppers and integrators can do, the business rules behind it, and concrete examples.
A spec is the handover from discovery to development, and the record of what we decided and why.

How to write, change and verify a spec is described in [coding-guidelines/core/spec-driven-development.md](../coding-guidelines/core/spec-driven-development.md).

The decision to work this way is recorded in [the ADR](../adr/2026-12-02-spec-driven-development.md).

## Layout

```
specs/
├── README.md                  # this file, the list of domains
├── _template.md               # starting point for a new spec
└── <domain>/                  # a product domain, e.g. content
    ├── README.md              # registers the domain: title, areas
    └── <area>/                # an area listed in the domain README, e.g. experience-studio
        ├── README.md          # optional: what the area covers
        └── <feature>.md       # one spec per feature, e.g. layout-presets.md
```

- **Domain** is a product domain a merchant would recognise, not a team, a `#[Package]` or a code namespace.
  Domains stay stable when teams or code are reorganised.
- **Area** is a coherent part of a domain, usually what a product team works on.
- **Feature** is one capability that a user would name, for example "category page presets".
- All names are kebab-case.
- A domain exists once `specs/<domain>/README.md` registers it.
  Its front matter names the domain and lists the areas a spec may sit in:

  ```yaml
  ---
  title: Content
  areas:
    experience-studio: Building pages in the Experience Studio from layouts, presets and elements
  ---
  ```

- Adding a domain or an area changes how specs are organised for everyone, so it needs the same review as a spec change.
- `composer spec:check` fails on a spec at another depth, under an unregistered domain, or in an area its domain does not list.

## Domains

Registered domains have a link.
The others are the proposed taxonomy and get registered with their first spec.

| Domain | Covers |
|---|---|
| [`content`](content/README.md) | Pages, layouts, the Experience Studio, media, landing pages, SEO |
| `catalog` | Products, variants, categories, properties, prices, search and listing |
| `checkout` | Cart, shipping, payment, taxes and order placement |
| `customers` | Accounts, registration, customer groups, addresses |
| `orders` | Order management, documents, returns and refunds after checkout |
| `marketing` | Promotions, newsletter, product exports |
| `platform` | Sales channels, languages, apps and extensions, APIs, Flow Builder, rules, users and permissions |

## Reading and checking the specs

```bash
composer spec:reader              # the specs in the browser, updated while they are edited
composer spec:check               # coverage summary, fails on errors
composer spec:check -- --verbose  # every example with the tests that verify it
```

How to run the reader inside the container is described in [its README](../src/Core/DevOps/Spec/README.md#running-the-reader).
