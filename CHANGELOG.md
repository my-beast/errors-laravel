# Changelog

## 0.2.0 - unreleased

Nothing changes until one of the new lines is written.

- `MYBEAST_ERRORS_SENDS` says what leaves the server: `full` (as before), `no_person` (what broke, without who it
  happened to and without the ids in its texts and its path) or `nothing` (no call to My Beast at all).
- `MYBEAST_ERRORS_RECORD_CHANNEL` names a log channel every report is written to, whole, before anything is sent.
- `MYBEAST_ERRORS_RECEIVE=true` adds a route that takes the pages' errors at this app's own address
  (`mybeast/errors/v1/browser-errors`), reads who it was from the client token, and passes each on with the server
  secret. `clientConfig()` and `guestConfig()` then give the page this app's address. A visitor's address no longer
  reaches My Beast.
- After a send that got no answer, a request doesn't try again for a minute: with the line to My Beast cut, each
  error held a PHP worker for three seconds.
- `mybeast:errors-test` says what is sent, where the record is kept and whether receiving is on, and why not.
- README: "Receive at your own address".

## 0.1.1 - 2026-11-01

- A signed-in person's error on a page without the `auth` middleware names them. Nothing had loaded the user when
  the error was reported, so it went without anyone, and its issue said "0 customers hit". The id now comes from the
  session, still without a query. The token route (`token_url`) gets it the same way.
- The README's `identifyUsing` and browser config examples start from the id alone. `account` and `internal` are
  for users that have them: a fresh app's `is_staff` is null, and null is no `internal`.
- `mybeast:errors-release`'s description names My Beast Errors, not an old host.

## 0.1.0 - 2026-11-01

The first release.
