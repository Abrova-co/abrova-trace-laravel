# Changelog

## 0.4.0 - 2026-12-22

- Report a caught exception as a warning: `AbrovaTrace::captureException($e, ['level' => 'warning'])`. It shows under the Console's Warnings instead of Errors. The default stays `error`.
- Every error report says what it is (error or warning), so the Console sorts it into the right list.

## 0.3.2 - 2026-11-30

- A request never waits for Abrova Trace: what it reports is sent after the response. When Abrova Trace does not answer, one quick second try, then nothing is sent for 30 seconds.
- A queue worker sends the logs and spans of a job when the job is done.

## 0.3.1 - 2026-11-30

- One process serving many requests (Octane) or jobs (`queue:work`) no longer keeps the user, the request context and the
  breadcrumbs of the one before.
- No release is sent when none is set (it was always `0.1.0`).

## 0.3.0 - 2026-11-02

- API tracing: a share of requests (`traces_sample_rate`, 0.1 by default) is sent as a transaction with its spans: middleware, controller, every database query (text only, never values), cache calls, Redis commands (off by default) and outbound HTTP requests. The Console shows each route's slowest requests, one request as a timeline, and N+1 queries.
- Slow and repeated queries carry the file and line in your code they came from (`tracing.sql_origin`).
- Outbound requests carry the standard `traceparent` header; an incoming `traceparent` continues its trace.
- The transaction is sent after the response, so users never wait for it.
- Laravel 13 and Guzzle 8 are supported. Tested on PHP 8.1, 8.2, 8.3, 8.4 and 8.5.
- A wrong key in the settings turns tracking off and writes why to the PHP error log, instead of failing every request of the app.
- With tracing on, a request is no longer also timed as a separate span. Set `ABROVATRACE_TRACES_SAMPLE_RATE=0` to keep the earlier one-span-per-request timing.

## 0.2.4 - 2026-10-06

- A report that is sent again is counted once: every error carries an `event_id` that stays the same on each attempt.

## 0.2.3 - 2026-10-05

- Exceptions are written to your application's own log again; the SDK used to stop Laravel's default logging.
- An exception captured more than once is sent as one error.

## 0.2.2 - 2026-10-05

First public release.

- Automatic reporting of unhandled exceptions through Laravel's exception handler.
- Request middleware for the `web` and `api` groups: request context, signed-in user, breadcrumbs and request timing.
- Manual `captureException` and `captureMessage`, with user, breadcrumbs, extra data and tags.
- Logging through a Laravel log channel or the `AbrovaTrace` facade, sent in batches.
- Performance monitoring: HTTP requests, slow database queries and `trackOperation` for your own code.
- `before_send` hook to change or drop an event before it is sent.
- Sample rate, rate limiting and ignored exceptions to control what is sent.
