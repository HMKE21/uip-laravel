# UIP performance - phase 3 (scale: many people at the same time)

Copy each folder's contents over the matching project (same relative paths), then run `php artisan migrate --force`
(adds the roster indexes, safe to re-run).

## Backend (Laravel)
- `StudentsApiController::index` + `StudentRepository::paginateWithStats`: the student roster is searched, filtered, sorted,
  counted and paged in SQL. Before, every request loaded all students of the university (with their project counts) and
  filtered / sorted / sliced them in PHP. Same query params and same response shape.
- `ExamAttemptRepository::upsertAnswer`: two saves of the same answer at the same moment (double click, auto-save racing a retry)
  no longer end in a 500 from the unique (attempt, question) key - the second one updates the row.
- `ExamAttemptRepository::eachExpiredInProgress` + `ExamAttemptService::autoSubmitAllExpired`: the auto-submit sweep works in
  chunks of 200 instead of loading every expired attempt at once (a big exam ends for thousands of students in the same minute).
- Migration `2028_03_26_100000_add_scale_indexes_phase3`: indexes for the roster (students by university/faculty/group/department,
  projects by owner+status, users by status). Skips anything already covered; a failure on one index never stops the deploy.

## Frontend (React)
- `api/scheduler.js` (new) + `api/client.js`: this browser can only have a limited number of requests in flight
  (writes/auth/exams 10, normal reads 6, background reads 2). On 429 / 502 / 503 / 504 the background reads pause and the normal
  reads slow down for a few seconds, so a struggling server is not hammered by the requests that would make it worse.
- `lib/idbCache.js` (new) + `api/client.js`: read-mostly lookups (roles, universities, ranks, create-meta, site-info...) are kept in
  IndexedDB for a few minutes, and the last good answer (<= 24 h) is served if the server is overloaded/unreachable.
  Writes drop the entries of the same resource; sign-out wipes everything.
- `SearchField` (umUi): the request starts when the person pauses typing (350 ms), on Enter, or when the box is cleared -
  one request per search instead of one per keystroke. `UniversityStudents` / `FacultyStudents`: a slow older answer can no
  longer overwrite a newer one.

## Not changed (needs its own pass, and a test run)
- Lists that still filter in PHP after loading (projects, courses, meetings, groups, faculty, academic staff): they already
  paginate the response, but not the query. Same recipe as the roster.
- ~130 other search boxes still request on every keystroke (the scheduler now caps what reaches the server). Use `SearchField`
  or `useDebounced` on the busiest ones.
- Queue worker + Redis (see PERFORMANCE-PRODUCTION.md) are still required for real multi-replica scale.
