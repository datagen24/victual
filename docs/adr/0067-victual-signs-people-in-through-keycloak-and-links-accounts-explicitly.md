# ADR-0067: Victual signs people in through Keycloak, links accounts explicitly and keeps local recovery

- **Status:** **Accepted 2026-12-28.** Accepted as merged at `49c9aeb1`, with all three acceptance
  prerequisites met; the accepting pull request states the evidence. Supersedes in part
  [ADR-0055](0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
  decision 3: the sentence that caches the signing keys in process memory, for Victual only.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-28, against `master` at `f0269b26`. Design only: it changes no code or
  realm configuration, and reserves no migration number.
- **Referenced by:** [plan 47](../plans/47-oauth-implementation.md) questions 1 and 4,
  [issue 771](https://github.com/datagen24/victual/issues/771).
- **Builds on:**
  [ADR-0055](0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
  (Keycloak issues every token; the identity mapping),
  [ADR-0007](0007-auth-state-outlives-the-process.md) and
  [ADR-0014](0014-administering-a-user-is-a-subset-question.md).
- **Relationship:** restates the parts of two Proposed records that need no upstream identity
  provider: decisions 2, 3, 7 and 13 of
  [ADR-0058](0058-upstream-identity-providers-federate-into-keycloak-and-provision-through-scim.md),
  and decisions 3, 5, 7 and 11 of
  [ADR-0056](0056-an-external-identity-provider-replaces-the-built-in-authorization-server.md).
  Once this record is accepted, it governs those subjects, and ADR-0058 keeps upstream
  providers, SCIM, groups and the session poller.

## Context

ADR-0055 is accepted and relies on two things it does not define. Its decision 4 links accounts
"following ADR-0056's linking rules", and its decision 7 records token exchanges in "the
authentication audit table that ADR-0056 decision 11 defines". ADR-0056 is Proposed and is to be
superseded by ADR-0058, which is also Proposed.

ADR-0058 cannot be accepted soon. Four of its seven prerequisites need an Entra ID tenant.
An install that uses only Keycloak's own accounts needs none of that, yet its linking, sign-in and
recovery rules wait for it. The maintainer accepted plan 47's recommendation on 2026-12-28 to
record those rules separately.

Three facts found while preparing plan 47 also need a decision:

- **Victual cannot disable a user.** `users` has no such flag. ADR-0055 decision 4 and its gate A
  both refuse a disabled user.
- **The realm shut out ordinary accounts when there was no upstream.** Up to realm configuration
  version 4, Keycloak's password form admitted only accounts with the role `victual-local-login`
  (`deploy/keycloak/realm.json`). Version 5 changes that for decision 7. ADR-0058 decision 7 set that rule so that people use
  their upstream. With no upstream, a household member had no way to sign in to Keycloak,
  so they could not approve an MCP client either.
- **PHP keeps nothing in memory between requests.** ADR-0055 decision 3 caches Keycloak's signing
  keys in process memory. Under php-fpm that would fetch them on every request.

## Decision (proposed)

### 1. Victual is a relying party of Keycloak

Browser sign-in runs the authorization code flow with PKCE from Victual, as the realm's
confidential client `victual`. Victual checks `state`, `nonce` and the ID token, resolves
`(issuer, subject)` through ADR-0055 decision 4's mapping, and creates the same server-side
session a password login creates. Everything after sign-in is unchanged.

An identity with no link is refused, with a message that points to account linking. Creating a
Victual user at first sign-in stays with ADR-0058, because it depends on group mapping.

Logging out ends the Victual session and sends the browser to Keycloak's end-session endpoint.
Back-channel logout stays with ADR-0058.

### 2. Links are explicit, and never made by email

- **By the user.** A signed-in user starts a link from their account page. They enter their
  current Victual password first, so that a stolen session cannot attach a lasting second way in
  (question 1). The authorization code flow then records the subject against that user.
- **By an administrator.** An administrator who holds everything the target holds (ADR-0014)
  may link an account by entering its Keycloak subject.
- **Unlinking** has the same two paths. It takes effect on the next request made with a token.
- An email match never links and never suggests a link. A subject already linked to another user
  is refused.

Linking changes no permission, password, key or session.

### 3. Two settings, moved separately

- **An issuer is configured.** Tokens are accepted, accounts can be linked, and the login page
  offers Keycloak beside the password form. Every local password still works. This is
  ADR-0055 decision 9's phase 1.
- **Provider sign-in is required.** The operator turns this on explicitly. Password login is then
  limited to the bootstrap administrator and accounts holding `ADMIN`. Any other account is
  refused with a message naming Keycloak sign-in, shown only after its password has been verified,
  so that the message does not reveal which accounts are administrators.

Before the second setting takes effect, Victual lists the enabled users who have no link. They
would lose browser access. Turning it on with such users present needs a second confirmation.

An install with no issuer configured is in Classic mode, and nothing here applies to it.

### 4. Recovery accounts are local

The bootstrap administrator is created by the first migration with a generated password, as today.
Keycloak never creates, replaces or promotes it, and configuration cannot name its subject. It may
be linked afterwards.

Password login for the accounts in decision 3 cannot be turned off, because a Keycloak outage would
then lock everyone out. ADR-0007's login throttle applies to it in every mode.

### 5. A forced password change governs the password only

`must_change_password` says that the local password may be known to others. A flagged account's
password login and API keys stay refused, as now. Its Keycloak sign-in and its tokens are accepted,
because they do not derive from that password. The browser is still sent to the password form.

### 6. A user can be disabled

`users` gains a nullable `disabled_at`. A disabled user is refused on the next request, whatever
the credential: session, password, API key, calendar key or token. Their records, links and
history stay.

- Disabling and enabling need the right to administer that user under ADR-0014.
- The last enabled account that holds `ADMIN` and has a usable local password cannot be disabled.
- Disabling in Victual changes nothing in Keycloak. The person can still sign in there, and
  Victual refuses the result.

### 7. Keycloak's password form is open when there is no upstream

With no upstream identity provider configured, every enabled Keycloak account in the realm may
sign in with its Keycloak password. With one configured, ADR-0058 decision 7's limit
applies. The realm configuration makes this choice from the same variable that configures the
upstream, so the two cannot disagree.

Keycloak's brute-force detection and password policy then protect ordinary accounts, so the
implementing change states the values the realm sets for both. The committed realm turns on
brute-force detection and sets no password policy. Realm configuration version 5 (2026-12-28)
states them: ten failures start a lockout of 60 seconds, which grows to 15 minutes at most, and a
password has at least 15 characters and is neither the username nor the email address.

### 8. Authentication events go to one append-only table

This is the table ADR-0055 decision 7 refers to.

| Event | Written when |
|---|---|
| `provider_login` | A Keycloak sign-in resolves to a Victual user |
| `provider_login_refused` | A Keycloak sign-in is refused: no link, or a disabled user |
| `link`, `unlink` | A mapping is created or removed, with the user who did it |
| `token_exchange_used` | Victual first sees an exchanged token whose signed claims establish the exchange |

Columns: `id`, `occurred_at`, `event`, `user_id`, `issuer`, `subject`, `actor_user_id`,
`client_id`, `exchanger`, `grant_id`, `attribution_source`, `act_subject`, `token_id`, `reason`
and `remote_address`. ADR-0056 decision 11 describes each one, and those descriptions apply here.
`token_id` is unique where present, so one exchanged token is one row however often it is
used. `act_subject` stays null when the token has no `act`.

A trigger refuses `UPDATE`, and refuses `DELETE` of a row younger than the retention period, which
defaults to 365 days. Reading needs a new permission leaf, `AUTH_AUDIT_VIEW`, under `USERS_READ`.
No OAuth scope grants it, and the generic objects API does not expose the table.

### 9. Victual caches Keycloak's signing keys in its database

One row per issuer holds the key set and the time it was fetched. All workers share it. An unknown
`kid` causes at most one refetch a minute for the whole install, held to that by a row lock. Losing
the row costs one refetch, so it stays a pure cache. The sidecar keeps its keys in process memory,
as ADR-0055 says.

## Options considered

| Option | Why not chosen |
|---|---|
| Wait for ADR-0058 | Installs with no upstream would wait for a tenant they will never use. |
| Accept ADR-0058 without its Entra ID evidence | Its prerequisites are gates, and its poller and SCIM design rest on them. |
| Treat ADR-0055's references as authorizing the Proposed rules | A record is not accepted by another record that cites it (constitution). |
| Read "disabled" as deleted or unlinked | Deleting loses the person's history, and unlinking leaves their password and keys working. |
| Grant `victual-local-login` to every account when there is no upstream | The role marks break-glass accounts. Every account would keep it after an upstream was added later. |

## Consequences

- Plan 47's first release can proceed without an Entra ID tenant.
- A household member on an install with no upstream holds two passwords, Victual's and
  Keycloak's, until the operator requires provider sign-in.
- Every authentication path must check `disabled_at`, including the calendar key's.
- The realm configuration needs a new version for decision 7, with cases for both settings.
  Version 5 is that version.
- A Keycloak session that a password opened before an upstream is configured lasts until it
  expires, at most 8 hours (harness case W3).
- If this record is accepted, ADR-0058 needs an edit that removes the restated decisions or points
  here. Both records are Proposed today, so that is an ordinary change and not a supersession.

## Acceptance prerequisites

1. **Question 1 is answered.** Met 2026-12-28.
2. **The superseded sentence is named.** Met: the Status line names it. The acceptance pull request
   adds the forward pointer to ADR-0055.
3. **The realm supports decision 7.** The realm harness shows an ordinary account signing in with a
   password when no upstream is configured, and refused when one is. Met 2026-12-28 on Keycloak
   26.8.1 by realm configuration version 5, from commit `01384991`: cases N3a and W1 to W7 of
   `node test.mjs` in `.devtools/keycloak-config/`
   ([results](../../.devtools/keycloak-config/results/results.md)). The upstream was the Entra ID
   template with made-up values, not a tenant.

Gate B of ADR-0055 tests linking and recovery against the real images after implementation.

## Open questions

1. **Does linking require the current password?** It is new here; ADR-0056 and ADR-0058 ask only
   for a signed-in session. Recommendation: yes. A link outlives the session that made it and
   survives a password change. The cost is one more prompt, once per account. (Decision 2.)

   > **Response:** datagen24, 2026-12-28: yes, linking requires the current password.
