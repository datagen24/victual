| Case | Clause | Expected | Observed | Verdict |
|---|---|---|---|---|
| U0 | plan 43: apply to an empty instance | exit 0, nothing left unapplied | exit 0; 34 changes; unapplied [] | pass |
| B1 | ADR-0058 d3: a unique upstream identity creates and links one Keycloak user | token issued; erin has one federated identity at upstream | token 200; federated ["upstream"] | pass |
| U1 | ADR-0055 q18: upgrade version 1 to version 5 | exit 0, nothing left unapplied | exit 0; 112 changes in 2904 ms, including the read-back pass; unapplied [] | pass |
| U2 | plan 43: version 5 holds after the upgrade | --check exit 0, no changes | exit 0; 0 changes | pass |
| U3 | ADR-0055 q18: an upgrade removes what the new version dropped and changes what it changed | legacy client and victual:write gone; SSO max 28800; direct grant bound to victual-direct-grant, which has the local-only gate; no gate in the browser flow, because no upstream is configured; a password policy; realm records version 5 | {"legacyClient":false,"writeScope":false,"ssoMax":28800,"directGrant":"victual-direct-grant","gate":false,"grantGate":true,"policy":"length(15) and notUsername(undefined) and notEmail(undefined)","version":"5"} | pass |
| U4 | ADR-0055 q18, q32; ADR-0058 d6: a client registered under recipe 2 is upgraded | client stamped recipe 4 and holding a slot; its own grant scope deleted; offline_access no longer optional | client recipe 4; slot slot-01; own grant scope deleted; optional victual:read,victual:catalog,victual:shopping,victual:stock | pass |
| U5 | issue 1139: reapplying preserves users, credentials, sessions, SCIM users, links | no user, credential, federated identity, group membership, upstream id or session count changes | 5 users identical | pass |
| U6 | issue 1139: a session from before the upgrade keeps working | its refresh token refreshes; the break-glass password still logs in | refresh 200; password login code issued | pass |
| U7 | ADR-0055 d5, q31: the upgrade puts the bundles on an existing realm's consent screen | version 1's screen did not name the read bundle; after the upgrade the same user and client are asked again, and the screen names it | version 1: ["User profile","Email address"]; version 5: ["View the household data you can see in Victual, without changing it"] | pass |
| M1 | plan 43: a second apply changes nothing | exit 0, zero changes, Keycloak's partial export unchanged | exit 0; 0 changes; export 354cd64d5fdac98a -> 354cd64d5fdac98a | pass |
| M2 | plan 43: a third apply changes nothing | exit 0, zero changes | exit 0; 0 changes | pass |
| D1 | plan 43: --check reports every drift without writing | exit 2; names all 23 drifts | exit 2; 24 changes; not named: none | pass |
| D2 | plan 43: apply repairs the drift | exit 0, nothing left unapplied | exit 0; 25 changes; unapplied [] | pass |
| D3 | plan 43: the repaired realm is in sync | --check exit 0 | exit 0; 0 changes | pass |
| D4 | issue 1139: drift repair preserves users, credentials, sessions, SCIM users, links | no difference from the snapshot after U6 | identical | pass |
| D5 | issue 1139: the session survives the repair (including the secret being reset) | refresh 200 | refresh 200  | pass |
| N1a | ADR-0058 d5: the SCIM sender reaches the SCIM API | 200 | 200; 5 users | pass |
| N1b | ADR-0058 d5: a manage-users token without the SCIM audience is refused | 401 | 401 {"schemas":["urn:ietf:params:scim:api:messages:2.0:Error"],"status":"401","detai | pass |
| N1c | ADR-0058 d5: an end user's token is refused at SCIM | 401 or 403 | 401 | pass |
| N1d | ADR-0058 d5: externalId is stored and searchable | one user for the filter | 200; 1 result(s) | pass |
| N2a | ADR-0058 d6: no offline token for Victual's client | no Offline refresh token | {"error":"invalid_scope Invalid scopes: openid offline_access"} | pass |
| N2b | ADR-0058 d6: no offline token for an adapter-registered MCP client | no Offline refresh token | {"error":"invalid_scope Invalid scopes: openid offline_access"} | pass |
| N2c | ADR-0058 d6: no offline token at the exempt admin console client | refused or not Offline | {"error":"400 not_allowed Offline tokens not allowed for the user or client"} | pass |
| N2d | ADR-0058 d6: no offline token through admin-cli's password grant | no Offline refresh token | 400 invalid_scope | pass |
| N3a | ADR-0067 d7: with no upstream configured, an ordinary account signs in with its password | code issued and redeemed, with a 10-character password set before the policy; the token's subject is olive; olive does not hold victual-local-login | code issued; token 200; subject olive; local-login role not held | pass |
| N3b | ADR-0058 d7: a break-glass account's password login works | code issued | code issued | pass |
| N3c | ADR-0058 d7: an ordinary account's password grant (admin-cli) is refused | not 200 | 401 {} | pass |
| N3d | ADR-0058 d7: a break-glass account's password grant (admin-cli) works | 200 | 200 | pass |
| N3e | ADR-0055 d6: no password grant at Victual's client | 400 unauthorized_client | 400 unauthorized_client | pass |
| N3f | ADR-0058 d7: an ordinary account's wrong password is still counted by brute-force protection | observation | numFailures 2, disabled true | obs |
| N4a | ADR-0058 d3: an email collision at first broker login is refused and links nothing | no code; 'already exists'; carol keeps zero federated identities; no user created | Sign in to Victual Victual We are sorry... User with email carol&#64;example.invalid already exists. Please login to acc; federated 0; users 5 -> 5 | pass |
| N5a | ADR-0055 d6: an authorization request without PKCE is refused | error | invalid_request Missing parameter: code_challenge_method | pass |
| N5b | ADR-0055 d6: plain PKCE is refused | error | invalid_request Invalid parameter: code challenge method is not matching the configured one | pass |
| N6a | ADR-0055 d7, ADR-0057 q6: the sidecar exchanges with its service-account token | 200; aud is /api; same sub | 200; subject aud ["victual-mcp","http://localhost:3000/mcp"]; exchanged aud "http://localhost:8080/api"; azp victual-mcp; same sub true | pass |
| N6b | ADR-0055 d7: an exchange that widens scope is refused | 400 invalid_scope | 400 invalid_scope | pass |
| N6c | ADR-0057 q6: another namespace's service-account token is refused | 401 | 401 invalid_client | pass |
| N6d | ADR-0057 q6: a client secret is refused for the federated-jwt sidecar | 401 | 401 invalid_client | pass |
| N6e | ADR-0055 d3: the MCP client's token carries the MCP audience | aud includes the MCP resource URI | ["victual-mcp","http://localhost:3000/mcp"] | pass |
| N11a | ADR-0055 d5, q31: the first consent names the read bundle | the screen lists Keycloak's profile entries and the read text, and no write bundle, audience, groups or grant scope; the token holds victual:read only | screen ["User profile","View the household data you can see in Victual, without changing it","Email address"]; token bundles victual:read | pass |
| N11b | ADR-0055 d5: a repeat request for a consented bundle shows no screen | code issued with no login and no screen | screen null; token bundles victual:read | pass |
| N11c | ADR-0055 d5, q31: refusing a step-up in an existing session grants nothing | no login; the screen lists the stock text only; access_denied; the recorded consent stays victual:read | screen ["Record stock purchases, consumption, openings, transfers and counts, undo them, and change due dates"]; access_denied; recorded victual:read | pass |
| N11d | ADR-0055 d5, q31: a step-up to victual:stock in an existing session asks first | no login; the screen lists that bundle's text only; after Yes the token holds it | screen ["Record stock purchases, consumption, openings, transfers and counts, undo them, and change due dates"]; token bundles victual:read,victual:stock | pass |
| N11e | ADR-0055 d5, q31: a step-up to victual:shopping in an existing session asks first | no login; the screen lists that bundle's text only; after Yes the token holds it | screen ["Add, change and remove shopping list items"]; token bundles victual:read,victual:shopping,victual:stock | pass |
| N11f | ADR-0055 d5, q31: a step-up to victual:catalog in an existing session asks first | no login; the screen lists that bundle's text only; after Yes the token holds it | screen ["Create and edit master data, such as products and locations"]; token bundles victual:catalog,victual:read,victual:shopping,victual:stock | pass |
| N7 | ADR-0055 d8: anonymous dynamic registration is refused | 403 | 403 {"error":"insufficient_scope","error_description":"invalid_client_metadata"} | pass |
| N8 | ADR-0055 d6, ADR-0058 d6: five-minute access tokens, 30-minute idle, 8-hour SSO maximum | access ttl 300; refresh ttl <= 1800; realm SSO max 28800 | access 300 s; refresh 1800 s; SSO max 28800 s (read back; not waited out) | pass |
| N9 | ADR-0058 d4: Victual's tokens carry Keycloak group membership | groups contains household in access and ID token | access ["household"]; id ["household"] | pass |
| N10a | ADR-0057 q6: the label worker gets a token with its service-account token | 200; aud is /api | 200 aud http://localhost:8080/api | pass |
| N10b | ADR-0057 q6: the renderer's token cannot act as the worker | refused | 400 invalid_client | pass |
| G1 | ADR-0055 q32: the pinned recipe registers a client with the create-client credential | registration token returned; consent, PKCE, public; stamped with recipe and slot | slot slot-02; token returned; consent true; pkce S256; public true; recipe 4 | pass |
| G2 | ADR-0055 prerequisites 10, 11: the exchanged token names the slot and targets only /api | 200; aud /api; victual_client slot-02 | 200; aud "http://localhost:8080/api"; victual_client slot-02 | pass |
| G3 | ADR-0055 q18: a registered client is at the recipe, so a reconcile changes nothing | --check exit 0 | exit 0; [] | pass |
| G4 | ADR-0055 prerequisite 12: the credential is refused outside registration | every call 401 or 403 | 13 calls; not refused: none | pass |
| G5 | ADR-0055 prerequisite 12: registrations outside the recipe are refused | every request refused | the /api audience 403, the roles scope 403, offline_access 403, a hardcoded sub mapper 403, a user-attribute mapper 403, a plain-HTTP remote redirect 403, a wildcard redirect 403 | pass |
| G6 | ADR-0055 decision 8: unsafe settings are corrected or refused | consent and PKCE on; full scope, password and implicit grants off, or refused | created with consent true, pkce S256, full scope false, password grant false, implicit false | pass |
| G7 | ADR-0055 prerequisite 12: a registration token cannot widen its client or reach another | every request refused | own client read 200, unchanged update 200; reach another client 401, add the /api audience 403, add a mapper 403, use a remote plain-HTTP redirect 403 | pass |
| G8 | ADR-0055 q18: an existing registration is brought to a later recipe version | exit 0; client at the new version without victual:catalog; its session still refreshes | exit 0; recipe 5; optional victual:read,victual:shopping,victual:stock; refresh 200 | pass |
| G9 | ADR-0055 q32: shrinking the pool below a slot in use is refused | exit 4 naming slot-02 | exit 4; refused: adapter recipe 4 has 1 slots, but registered clients hold slot-02 | pass |
| G10 | ADR-0055 prerequisite 12: the stored registration token deletes the client, after the reconciler has changed it | deleted; its refresh token refused | client deleted; refresh 401 invalid_client | pass |
| G11 | ADR-0055 q32: a deleted client's unexpired access token at the exchange | observation | 400 invalid_request Invalid token | obs |
| G12 | ADR-0055 prerequisite 12: a freed slot is quarantined, then reused | not offered for 360 s; then a new client registers in it and its token names it | offered during quarantine slot-03, after slot-02; registered in slot-02; claim slot-02 | pass |
| G13 | ADR-0055 prerequisite 12: no registration when every slot is held | no slot offered | 32 held; offered null | pass |
| G14 | plan 43: the realm is in sync after registrations and deletions | --check exit 0 | exit 0; [] | pass |
| W1 | ADR-0067 d7: setting ENTRA_TENANT_ID configures the upstream and limits the form in one apply | exit 0; gate and provider present; the gate is written before the provider | exit 0; {"gate":true,"provider":true}; gate is change 1, provider change 2 of 3 | pass |
| W2 | ADR-0058 d7, ADR-0067 d7: with an upstream configured, an ordinary account is refused at the form | olive refused with the right password, the page names provider sign-in; breakglass gets a code | olive stopped at 401: "Sign in with your organisation&#39;s identity provider."; breakglass code issued | pass |
| W3 | ADR-0067 d7: a Keycloak session that olive's password opened before the upstream was configured | observation | sign-in with the session's cookie: code issued | obs |
| W4 | plan 43: with an upstream, a disabled gate is drift | --check exit 2 naming the browser flow; repaired; olive refused | check exit 2 ["flow victual-browser: rebuild (tree or description differs)"]; apply exit 0; olive stopped at 401: "Sign in with your organisation&#39;s identity provider." | pass |
| W5 | ADR-0067 d7: --check without the variable shows that an apply would open the form and delete the provider | exit 2; both changes named; nothing written | exit 2; ["flow victual-browser: rebuild (tree or description differs)","identity provider entra-id: delete (no longer declared)","realm: record victual.config-digest"]; gate true, provider true | pass |
| W6 | ADR-0067 d7: removing the upstream opens the form again | exit 0; no gate and no provider; olive gets a code | exit 0; {"gate":false,"provider":false}; olive code issued | pass |
| W7 | issue 1139: switching the upstream on and off preserves users, credentials and links | no difference apart from session counts | identical | pass |
| W8 | ADR-0067 d7: the password policy | a 14-character password, the username and the email are refused; 15 characters are accepted | 14 characters refused, username refused, email refused, 15 characters accepted | pass |
| W9 | ADR-0067 d7: lockout at the open form | after ten wrong passwords, more than a second apart, the right one is refused; it works once the lockout is cleared | after 9: disabled false; after 10: disabled true; right password refused; after clearing code issued | pass |
| W10 | plan 43: the realm is in sync after the switches | --check exit 0 | exit 0; [] | pass |
| F1 | ADR-0058 d11: an unset secret refuses the whole configuration | exit 1 naming SCIM_CLIENT_SECRET; nothing written | exit 1; configuration refused: unset variables: SCIM_CLIENT_SECRET; export unchanged; secrets in output false | pass |
| F2 | plan 43: an unknown key is refused, so a typo is not ignored | exit 1; nothing written | exit 1; configuration refused: unknown top-level keys: realmSettings; export unchanged; secrets in output false | pass |
| F3 | plan 43: a CHANGE-ME placeholder is refused | exit 1; nothing written | exit 1; configuration refused: CHANGE-ME placeholders at: /clients/0/secret; export unchanged; secrets in output false | pass |
| F4 | plan 43: a pinned Keycloak version that differs is refused | exit 4; nothing written | exit 4; Keycloak is 26.8.1; the configuration is pinned to 26.8.0; export unchanged; secrets in output false | pass |
| F5 | plan 43: an unowned object holding a declared name is refused | exit 4 naming victual-extra; nothing written | exit 4; refused: unowned objects hold declared names (use --adopt to take them over); client victual-extra: exists and is not owned by victual-realm-config; export unchanged; secrets in output false | pass |
| F6 | plan 43: --adopt takes an unowned object over explicitly | exit 0; client stamped | exit 0; owner victual-realm-config | pass |
| F7 | plan 43: an owned object the configuration drops is deleted | exit 0; victual-extra deleted | exit 0; victual-extra deleted | pass |
| F8 | plan 43: a write Keycloak refuses stops the run with the refusal | exit 1 naming the client-policies call | exit 1; Keycloak refused a write: PUT /admin/realms/victual/client-policies/profiles -> 400 {"errorMessage":"proposed client profile contains the executor, which does not have valid provider, or has invalid configuration."}; export unchanged; secrets in output false | pass |
| F9 | plan 43: after a refused run, the next apply converges | exit 0; --check exit 0 | apply exit 0 (0 changes); check exit 0 | pass |
| F10 | ADR-0058 d6: an adapter recipe that lists a forbidden scope is refused | exit 4; nothing written | exit 4; refused: adapter recipe 2 lists forbidden client scopes: offline_access; export unchanged; secrets in output false | pass |
| F11 | ADR-0058 q1, q2: the Entra ID template applies only with its variables, idempotently, and is pruned without them | exit 0 three times; created; second run zero changes; deleted when ENTRA_TENANT_ID is unset | exits 0/0/0; created true (first broker flow victual-first-broker-login); second run 0 changes; after unset deleted | pass |
| P1 | issue 1139: after every refusal, adoption and template run, users are untouched | no difference from the snapshot taken before F1 | identical | pass |
| I1 | plan 43 comparison: partial import OVERWRITE of one client | observation | overwritten 1; client id replaced; session refresh 401 unauthorized_client; secret replaced by the export's mask or a new value | obs |
| I4 | plan 43 comparison: partial import of a flow, a client scope and a client policy | observation | response added 0, skipped 0; created {"flow":false,"scope":false,"policy":false} | obs |
| I2 | plan 43 comparison: kc.sh import --override false on an existing realm | observation | import log: already exists; accessTokenLifespan 300 (file said 1234); users 5 | obs |
| I3 | plan 43 comparison: kc.sh import --override true on an existing realm | observation | accessTokenLifespan 1234; users 5 -> 0; break-glass session refresh 401 unauthorized_client | obs |

89 cases, 0 FAIL; {"started":"2026-12-28T19:22:56.585Z","finished":"2026-12-28T19:25:39.804Z","keycloak":"26.8.1","node":"v22.24.0","base":"01384991"}
