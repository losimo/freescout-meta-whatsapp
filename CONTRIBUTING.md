# Contributing Guide

[Català](CONTRIBUTING.ca.md) · [English](CONTRIBUTING.md) · [Castellano](CONTRIBUTING.es.md) · [Slovenčina](CONTRIBUTING.sk.md)

MetaWhatsApp is an open project with responsible maintenance. Good faith is the starting point, but openness does not mean accepting any change without criteria. The project has a defined architecture, a clear MVP scope and a set of red lines that must be respected.

## Philosophy

We want useful, well-argued and easily maintainable contributions. Small, obvious changes are welcome; changes affecting architecture, security, core UX or functional scope must be discussed first.

The worst experience for everyone is a large, well-crafted PR that has to be rejected over a decision that could have been settled in an issue.

## Before you start

Pick the right channel:

| You have... | Do... |
|---|---|
| A reproducible bug | Open a bug issue. |
| A usage question | Open a question issue. |
| A change or feature proposal | Open a proposal issue. |
| A vulnerability | Never a public issue; use the private security channel. |

For small, obvious bugs, a direct PR is welcome. For anything that may touch architecture, security, core UX or scope, open an issue before working on the PR.

## What is welcome

- Bug fixes with a regression test.
- Documentation improvements and translations.
- Additional tests for existing behavior.
- UX improvements within the current scope.
- Compatibility with new FreeScout versions, as long as it does not alter the module's model.

## What requires prior discussion

Mandatory prior discussion is required for:

- New features, however small.
- Database schema changes.
- New dependencies.
- Refactors touching more than one component.
- Any change to the sensitive paths described below.

## Red lines

These are not negotiable through a direct PR:

1. Zero-core: the FreeScout core is never modified.
2. Security is never relaxed to simplify UX.
3. The fail-closed model of the webhook is never broken.
4. No functionality outside the MVP is added without prior agreement.
5. No premature dependencies or abstractions are introduced without strong justification.

## Sensitive changes

These areas always require prior discussion, however small the modification may seem:

- The webhook and the HMAC verification.
- Credential and secret handling.
- The jobs and the queue.
- Anything depending on FreeScout core semantics, such as hooks, the undo window, conversation types or `customer_channel`.

Direct PRs on these paths without a linked issue may be closed without merging. It is not distrust; in these areas mistakes are not always visible in the diff, they show up in production.

## Minimum PR requirements

Any PR should include:

- A clear description of the change.
- Motivation.
- Functional impact.
- Security impact, where applicable.
- Tests covering the change, or an explicit justification if there are none.
- Updated documentation, where needed.
- Code consistent with the existing style.

If the change alters any documented limitation or expectation, the documentation must be updated too.

## Language

**English is the working language of this codebase**: commit messages, code comments, test names, log messages and issue discussion. Only user-facing strings are translated, and those live in `Resources/lang/` (English, Catalan, Castellano, Dutch and Slovak), never hardcoded.

**Your language is welcome, and you do not need to write PHP for it.** FreeScout has a translation screen built in, and it reads community modules too: go to Manage » Translate, click Import Translations, pick the MetaWhatsApp group and translate in the browser. FreeScout's own [step-by-step guide](https://github.com/freescout-help-desk/freescout/wiki/Translate) walks through it. Send us the result however suits you, an issue, a pull request or an email, and it ships with the next release.

New strings land in English first, and a language that does not have them yet falls back to English on screen, never to a raw key. So a translation is never blocking and never broken, only less complete than it could be.

**Who keeps each language.** English, Catalan, Castellano and Slovak are maintained by the module's authors, Slovak with [@MarkoD](https://github.com/MarkoD)'s review. Dutch is maintained by [@jeroenedig](https://github.com/jeroenedig). We do not write translations for a language somebody else maintains, not even a single string while we are in the file: the person who speaks it decides how it reads. If you take on a language, you get named here.

Earlier code carries Catalan comments and test names, from before the project had outside contributors. Those are being replaced as files are touched rather than in one sweep, so you will find both for a while. New code should be English throughout.

## Discussion policy

Always keep these cases separate:

- Bug.
- Question.
- Proposal.
- Vulnerability.

This keeps conversations tidy and speeds up decision-making.

## Maintenance tone

Reviews will be clear, frank and product-oriented. Proposals are accepted on impact, not on effort invested. Disagreements can be discussed, but new and concrete arguments are required.

## Version numbers

This module follows [semantic versioning](https://semver.org): the first number changes when something you depend on stops working the way it did, the second when functionality is added without breaking what was there, the third for backwards-compatible fixes.

Semver leaves room in the middle, and the question we use to settle it is what the number tells somebody deciding whether to update: *if I update, what happens to me?* Nothing you will notice goes in the third, something that will look or behave differently goes in the second, and something you rely on possibly being gone goes in the first. A fix can earn the second number that way. If a bug made the wrong name appear on screen, removing it is a fix, and you will still see the difference.

## Tests

The suite can be run with:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Tests run against the installation database with per-test rollback and leave no persistent data.

### The guards

Most of the suite tests behaviour. One file does not: `Tests/RegressionGuardsTest.php` reads the module's own source and fails when a rule about its shape is broken. One rule per thing that was reported, and nearly all of them say the same thing in different words, which is that one place decides something and every other place asks it. The same outbound check once sat copied in three jobs and was fixed one job at a time, which is how it came back reported four times (#18, #25, #28, #29).

If one of them fails on your pull request, it is not a style complaint. The docblock above the failing test names the report that paid for the rule. If the rule itself is wrong, say so in the pull request and we will change it or drop it; what should not happen is the assertion being weakened until it passes.

The ones you are most likely to meet:

- a new cURL call site: no `curl_close()` anywhere in the module (#69);
- a new outbound job: it delegates the account check, the contact-route check, the failure handling and the notification flush instead of carrying its own copy;
- a note on a conversation: `Support/ConversationNote` writes it and nothing else does (#43, #55);
- a refusal to deliver: logged at error level and not at warning, so it survives a `log_level` above warning (#18);
- user-visible text, translations included: no em dashes (#20).

Two further rules are checked in a file we do not publish, because your work cannot break either one: Catalan text reaching a log line, which is a list of Catalan words, and a table of Graph API expiry dates, which goes stale by the calendar rather than by anybody's change.

## Final note

If you are unsure whether an idea fits the MVP, touches a sensitive path or may have security implications, open an issue before coding.
