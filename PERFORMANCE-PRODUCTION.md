# Production checklist for ~10k concurrent users

1. Add a Redis service and set CACHE_STORE=redis (see .env.production.example). Phase-1 caches depend on a shared store.
2. Run at least 2-3 API replicas; keep Reverb (`php artisan reverb:start`) as its own service.
3. Run a queue worker and `php artisan schedule:work` as separate services (none is defined in the repo today).
4. On deploy: `bash deploy.sh` (or by hand, in this order: `php artisan migrate --force && php artisan config:cache && php artisan event:cache && php artisan route:cache`, then confirm `bootstrap/cache/routes-v7.php` exists). Run them as the web user (`sudo -u apache …`). Route cache goes LAST: any artisan command that boots the app after it will crash if the file disappears.
5. MySQL: enable slow query log (>200ms), watch connections (max_connections vs replicas x workers), consider a read replica later.
6. Load-test before launch (k6 or Artillery) on login, /app/summary, messaging inbox, exam attempt save.

Not changed yet (needs a worker first, otherwise data would be lost):
- UipActivityLogMiddleware already writes after the response (terminating); moving it to a queue is optional.
- RealtimePing uses ShouldBroadcastNow; switch to ShouldBroadcast only once a queue worker is running.

## Services to run (one process each, same code + same .env on all of them)
| Service | Command | Replicas |
|---|---|---|
| API | your web server / `php artisan serve` equivalent | 2-3+ |
| Queue worker | `php artisan queue:work redis --sleep=1 --tries=3 --max-time=3600 --queue=default` | 1+ (more under load) |
| Scheduler | `php artisan schedule:work` | exactly 1 |
| Reverb (websockets) | `php artisan reverb:start --host=0.0.0.0 --port=8081` | 1 |

Set the variables in `.env.production.example` on all of them. With `QUEUE_CONNECTION=redis` and no worker running, queued jobs
(mail, notifications) pile up and are never sent, so start the worker first, then switch the variable.
The worker must be restarted on every deploy (`php artisan queue:restart`).
Report / export files are private (storage/app/private/uploads/reports): with more than one API replica put that folder on a
shared volume (or the S3 mirror), otherwise a download can land on a replica that does not have the file.
