# LinkedIn API Memory

## Scope
- Package role: Communication (SDKs)
- Purpose: Typed PHP SDK for LinkedIn versioned REST APIs (`https://api.linkedin.com/rest/`), supporting Restli 2.0 protocol, OAuth 2.0 token lifecycle, error classification, and loop-guarded pagination.
- Dependency stance: Consumes `anibalealvarezs/api-client-skeleton`; serves `linkedin-hub-driver` and `apis-hub-facade`.

## Current notes
- Default API version header (`Linkedin-Version`): `202601` (overridable via constructor or `setApiVersion()`).
- Always sends `X-Restli-Protocol-Version: 2.0.0`.
- Restli 2.0 tuples (`timeIntervals=(...)`) and lists (`shares=List(...)`, `ids=List(...)`) are constructed via `LinkedInQueryBuilder` so structural delimiters are preserved while URN values are percent-encoded.
- Organization share statistics enforce a rolling 12-month lookback window; per-post lifetime stats are queried via `shares=List(...)` (for `urn:li:share:*`) and `ugcPosts=List(...)` (for `urn:li:ugcPost:*`) in batches of up to 20 URNs.
