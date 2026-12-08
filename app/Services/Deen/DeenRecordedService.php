<?php

namespace App\Services\Deen;

use App\Services\AuditLogService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * قسم الدين — الحلقات المسجّلة: سلاسل دروس من فيديوهات يوتيوب بتتعرض جوه المنصة كأنها محتوى المنصة نفسها.
 *
 * - الأدمن (deen.manage): إنشاء سلسلة، إضافة دروس من روابط يوتيوب (أو استيراد قائمة تشغيل كاملة)، ترتيب، إخفاء، نشر، أرشفة.
 * - المستخدم (deen.use): تصفّح المنشور فقط، مشاهدة، وحفظ التقدّم ("كمّل من حيث وقفت").
 * - يوتيوب بيتكلّم معاه السيرفر عبر عناوين ثابتة بس (oEmbed + YouTube Data API لو في مفتاح) والمعرّف بيتحقق منه قبل أي طلب.
 *   لو يوتيوب مش متاح مؤقتًا، الفيديو بيتحسب "غير متحقَّق منه" وبيتضاف لو الأدمن كتب عنوانه بنفسه.
 * - كل تغيير بيتسجّل في deen_recorded_revisions (append-only) وفي audit_logs.
 * الأخطاء المتوقعة بتترمي DeenReviewException (code + status) والكنترولر بيحوّلها لـ apiError.
 */
class DeenRecordedService
{
    private const S = 'deen_recorded_series';
    private const L = 'deen_recorded_lessons';
    private const P = 'deen_recorded_progress';
    private const V = 'deen_recorded_revisions';

    public function __construct(private AuditLogService $audit)
    {
    }

    // ------------------------------------------------------------------ عام

    /** للمستخدم: مفتاح التشغيل + الجداول. */
    private function guard(): void
    {
        if (!DeenRecorded::enabled()) {
            throw new DeenReviewException('recorded_disabled', 'Recorded study circles are switched off right now.', 503);
        }
        $this->guardAdmin();
    }

    /** للأدمن: الجداول بس (يقدر يجهّز المحتوى حتى لو العرض للمستخدمين مقفول). */
    private function guardAdmin(): void
    {
        if (!DeenRecorded::tablesReady()) {
            throw new DeenReviewException('recorded_not_ready', 'Recorded study circles tables are missing. Run php artisan migrate.', 503);
        }
    }

    private function iso($v): ?string
    {
        return $v ? Carbon::parse($v)->toIso8601String() : null;
    }

    private function clean(?string $s, int $max): ?string
    {
        return DeenHalaqat::clean($s, $max);
    }

    private function categoryName(string $id): string
    {
        return (string) (DeenHalaqat::categories()[$id]['name_ar'] ?? $id);
    }

    private function page(array $f): array
    {
        $per = max(1, min((int) ($f['per_page'] ?? DeenRecorded::limit('list_page', 20)), (int) DeenRecorded::limit('list_max_page', 50)));
        $page = max(1, (int) ($f['page'] ?? 1));

        return [$page, $per];
    }

    /** سجل التغييرات (append-only) + الـ audit log. */
    private function log(string $subjectType, int $subjectId, string $action, ?string $from, ?string $to, ?int $actorId, ?string $note = null, ?string $ip = null): void
    {
        DB::table(self::V)->insert([
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'action' => $action,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actorId,
            'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'ip_address' => $ip, 'created_at' => now(),
        ]);
        try {
            $this->audit->record($actorId, 'deen.recorded.' . $subjectType . '.' . $action, 'deen_recorded_' . $subjectType, $subjectId,
                $from !== null ? ['status' => $from] : null, $to !== null ? ['status' => $to] : null, $ip);
        } catch (\Throwable $e) {
            report($e); // الـ audit مبيكسرش العملية
        }
    }

    private function seriesRow(int $id): object
    {
        $r = DB::table(self::S)->where('id', $id)->first();
        if (!$r) {
            throw new DeenReviewException('series_not_found', 'This series was not found.', 404);
        }

        return $r;
    }

    /** مدة الدرس الفعلية بالثواني (بعد القص). null لو المدة مش معروفة. */
    private function effective(object $l): ?int
    {
        $start = (int) $l->start_seconds;
        if ($l->end_seconds !== null) {
            return max(0, (int) $l->end_seconds - $start);
        }
        if ($l->duration_seconds !== null) {
            return max(0, (int) $l->duration_seconds - $start);
        }

        return null;
    }

    /** يعيد حساب عدّاد الدروس المنشورة ومجموع المدة للسلسلة. */
    private function recount(int $seriesId): void
    {
        $rows = DB::table(self::L)->where('series_id', $seriesId)->where('status', DeenRecorded::L_PUBLISHED)
            ->get(['start_seconds', 'end_seconds', 'duration_seconds']);
        $total = 0;
        foreach ($rows as $l) {
            $total += $this->effective($l) ?? 0;
        }
        DB::table(self::S)->where('id', $seriesId)->update(['lessons_count' => $rows->count(), 'total_seconds' => $total, 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ يوتيوب (عناوين ثابتة بس)

    /**
     * بيانات مجموعة فيديوهات. state: ok | unverified (يوتيوب مردّش) | not_found (محذوف/خاص) | not_embeddable (التضمين مقفول).
     *
     * @param list<string> $ids
     * @return array<string,array{state:string,title:?string,author:?string,duration:?int}>
     */
    private function fetchMeta(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $unverified = ['state' => 'unverified', 'title' => null, 'author' => null, 'duration' => null];
        $timeout = max(2, (int) config('deen_halaqat.recorded.http_timeout', 8));
        $key = (string) config('deen_halaqat.recorded.youtube_api_key', '');

        if ($key !== '') {
            foreach (array_chunk($ids, 50) as $chunk) {
                $found = [];
                try {
                    $r = Http::acceptJson()->timeout($timeout)->get('https://www.googleapis.com/youtube/v3/videos', [
                        'part' => 'snippet,contentDetails,status', 'id' => implode(',', $chunk), 'maxResults' => 50, 'key' => $key,
                    ]);
                    if (!$r->successful()) {
                        Log::warning('deen recorded: youtube api answered', ['status' => $r->status()]);
                        foreach ($chunk as $id) {
                            $out[$id] = $unverified;
                        }
                        continue;
                    }
                    foreach ((array) $r->json('items', []) as $it) {
                        $id = (string) ($it['id'] ?? '');
                        $embeddable = (bool) ($it['status']['embeddable'] ?? true);
                        $private = ($it['status']['privacyStatus'] ?? 'public') === 'private';
                        $found[$id] = [
                            'state'    => $private ? 'not_found' : ($embeddable ? 'ok' : 'not_embeddable'),
                            'title'    => $this->clean((string) ($it['snippet']['title'] ?? ''), 200),
                            'author'   => $this->clean((string) ($it['snippet']['channelTitle'] ?? ''), 120),
                            'duration' => DeenRecorded::isoDurationSeconds($it['contentDetails']['duration'] ?? null),
                        ];
                    }
                } catch (\Throwable $e) {
                    Log::warning('deen recorded: youtube api unreachable', ['error' => class_basename($e)]);
                    foreach ($chunk as $id) {
                        $out[$id] = $unverified;
                    }
                    continue;
                }
                foreach ($chunk as $id) {
                    $out[$id] = $found[$id] ?? ['state' => 'not_found', 'title' => null, 'author' => null, 'duration' => null];
                }
            }

            return $out;
        }

        // بدون مفتاح: oEmbed (عنوان + اسم القناة). 401 = التضمين مقفول ، 404 = محذوف/خاص.
        try {
            $responses = Http::pool(function ($pool) use ($ids, $timeout) {
                $reqs = [];
                foreach ($ids as $id) {
                    $reqs[] = $pool->as($id)->timeout($timeout)->acceptJson()->get('https://www.youtube.com/oembed', [
                        'url' => 'https://www.youtube.com/watch?v=' . $id, 'format' => 'json',
                    ]);
                }

                return $reqs;
            });
        } catch (\Throwable $e) {
            Log::warning('deen recorded: oembed pool failed', ['error' => class_basename($e)]);
            $responses = [];
        }
        foreach ($ids as $id) {
            $r = $responses[$id] ?? null;
            if (!$r instanceof Response) {
                $out[$id] = $unverified;
                continue;
            }
            if ($r->successful()) {
                $out[$id] = [
                    'state' => 'ok', 'title' => $this->clean((string) $r->json('title', ''), 200),
                    'author' => $this->clean((string) $r->json('author_name', ''), 120), 'duration' => null,
                ];
            } elseif ($r->status() === 401 || $r->status() === 403) {
                $out[$id] = ['state' => 'not_embeddable', 'title' => null, 'author' => null, 'duration' => null];
            } elseif ($r->status() === 404) {
                $out[$id] = ['state' => 'not_found', 'title' => null, 'author' => null, 'duration' => null];
            } else {
                $out[$id] = $unverified;
            }
        }

        return $out;
    }

    private function stateMessage(string $state): string
    {
        return match ($state) {
            'not_found'      => 'The video was not found (deleted or private).',
            'not_embeddable' => 'The video owner disabled embedding, so it cannot be played inside the platform.',
            'already_in_series' => 'This video is already in the series.',
            'series_full'    => 'The series reached the maximum number of lessons.',
            'title_required' => 'The title is required.',
            'invalid_time_range' => 'The start/end time is not valid (end must be after start).',
            default          => 'The video could not be verified right now.',
        };
    }

    /**
     * قائمة تشغيل: معرّفات الفيديوهات بالترتيب + عنوان القائمة واسم القناة. بيحتاج مفتاح YouTube API.
     *
     * @return array{ids:list<string>,title:?string,channel:?string}
     */
    private function fetchPlaylist(string $playlistId): array
    {
        $key = (string) config('deen_halaqat.recorded.youtube_api_key', '');
        if ($key === '') {
            throw new DeenReviewException('youtube_api_key_missing', 'Importing a whole playlist needs a YouTube API key (DEEN_YOUTUBE_API_KEY). You can still paste the video links.', 422);
        }
        $timeout = max(2, (int) config('deen_halaqat.recorded.http_timeout', 8));
        $max = (int) DeenRecorded::limit('playlist_max_items', 200);
        $ids = [];
        $title = null;
        $channel = null;
        try {
            $info = Http::acceptJson()->timeout($timeout)->get('https://www.googleapis.com/youtube/v3/playlists', ['part' => 'snippet', 'id' => $playlistId, 'key' => $key]);
            if ($info->successful() && ($item = $info->json('items.0'))) {
                $title = $this->clean((string) ($item['snippet']['title'] ?? ''), 160);
                $channel = $this->clean((string) ($item['snippet']['channelTitle'] ?? ''), 120);
            } elseif ($info->successful()) {
                throw new DeenReviewException('playlist_not_found', 'The playlist was not found or is private.', 404);
            }
            $token = null;
            do {
                $q = ['part' => 'snippet', 'playlistId' => $playlistId, 'maxResults' => 50, 'key' => $key];
                if ($token) {
                    $q['pageToken'] = $token;
                }
                $r = Http::acceptJson()->timeout($timeout)->get('https://www.googleapis.com/youtube/v3/playlistItems', $q);
                if (!$r->successful()) {
                    Log::warning('deen recorded: playlistItems answered', ['status' => $r->status()]);
                    throw new DeenReviewException('playlist_fetch_failed', 'Could not read the playlist from YouTube right now.', 502);
                }
                foreach ((array) $r->json('items', []) as $it) {
                    $vid = (string) ($it['snippet']['resourceId']['videoId'] ?? '');
                    $t = (string) ($it['snippet']['title'] ?? '');
                    if ($t === 'Private video' || $t === 'Deleted video' || !preg_match('/^[A-Za-z0-9_-]{11}$/', $vid)) {
                        continue;
                    }
                    $ids[$vid] = true;
                }
                $token = $r->json('nextPageToken');
            } while ($token && count($ids) < $max);
        } catch (DeenReviewException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('deen recorded: playlist unreachable', ['error' => class_basename($e)]);
            throw new DeenReviewException('playlist_fetch_failed', 'Could not read the playlist from YouTube right now.', 502);
        }

        return ['ids' => array_slice(array_keys($ids), 0, $max), 'title' => $title, 'channel' => $channel];
    }

    // ------------------------------------------------------------------ مخرجات

    private function lessonAdminOut(object $l): array
    {
        return [
            'id' => (int) $l->id, 'series_id' => (int) $l->series_id, 'position' => (int) $l->position,
            'title' => $l->title, 'description' => $l->description,
            'youtube_id' => $l->youtube_id, 'watch_url' => 'https://www.youtube.com/watch?v=' . $l->youtube_id,
            'thumbnail' => DeenRecorded::thumb($l->youtube_id, 'mqdefault'),
            'embed_url' => DeenRecorded::embedUrl($l->youtube_id, (int) $l->start_seconds, $l->end_seconds !== null ? (int) $l->end_seconds : null),
            'duration_seconds' => $l->duration_seconds !== null ? (int) $l->duration_seconds : null,
            'start_seconds' => (int) $l->start_seconds,
            'end_seconds' => $l->end_seconds !== null ? (int) $l->end_seconds : null,
            'effective_seconds' => $this->effective($l),
            'status' => $l->status, 'created_at' => $this->iso($l->created_at),
        ];
    }

    private function seriesAdminRow(object $s): array
    {
        return [
            'id' => (int) $s->id, 'uuid' => $s->uuid, 'title' => $s->title,
            'speaker_name' => $s->speaker_name, 'speaker_bio' => $s->speaker_bio, 'description' => $s->description,
            'category' => $s->category, 'category_name' => $this->categoryName((string) $s->category),
            'level' => $s->level, 'language' => $s->language,
            'cover_url' => $s->cover_url, 'cover' => $s->cover_url ?: DeenRecorded::thumb($s->first_video ?? null),
            'featured' => (bool) $s->featured, 'sort_order' => (int) $s->sort_order,
            'status' => $s->status, 'source_playlist_id' => $s->source_playlist_id,
            'lessons_count' => (int) $s->lessons_count, 'lessons_total' => (int) ($s->lessons_total ?? $s->lessons_count),
            'total_seconds' => (int) $s->total_seconds,
            'published_at' => $this->iso($s->published_at), 'created_at' => $this->iso($s->created_at), 'updated_at' => $this->iso($s->updated_at),
        ];
    }

    /** استعلام السلسلة مع عدد كل الدروس وأول فيديو (للغلاف). */
    private function seriesQuery()
    {
        $first = DB::table(self::L)->select('youtube_id')->whereColumn('series_id', 's.id')
            ->where('status', DeenRecorded::L_PUBLISHED)->orderBy('position')->limit(1);
        $total = DB::table(self::L)->selectRaw('COUNT(*)')->whereColumn('series_id', 's.id');

        return DB::table(self::S . ' as s')->select('s.*')->selectSub($first, 'first_video')->selectSub($total, 'lessons_total');
    }

    // ------------------------------------------------------------------ الأدمن: عرض

    public function overview(): array
    {
        $this->guardAdmin();
        $st = DB::table(self::S)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $series = [];
        foreach (DeenRecorded::SERIES_STATUSES as $s) {
            $series[$s] = (int) ($st[$s] ?? 0);
        }

        return [
            'enabled'          => DeenRecorded::enabled(),
            'series'           => $series,
            'lessons'          => (int) DB::table(self::L)->count(),
            'hidden_lessons'   => (int) DB::table(self::L)->where('status', DeenRecorded::L_HIDDEN)->count(),
            'learners'         => (int) DB::table(self::P)->distinct()->count('user_id'),
            'completed_lessons' => (int) DB::table(self::P)->whereNotNull('completed_at')->count(),
            'playlist_import'  => (string) config('deen_halaqat.recorded.youtube_api_key', '') !== '',
        ];
    }

    /** @param array{filter?:?string,q?:?string,category?:?string,page?:int,per_page?:int} $f */
    public function listAdmin(array $f): array
    {
        $this->guardAdmin();
        [$page, $per] = $this->page($f);
        $q = $this->seriesQuery();
        $filter = (string) ($f['filter'] ?? 'all');
        if (in_array($filter, DeenRecorded::SERIES_STATUSES, true)) {
            $q->where('s.status', $filter);
        } elseif ($filter === 'featured') {
            $q->where('s.featured', true)->where('s.status', '!=', DeenRecorded::S_ARCHIVED);
        } elseif ($filter !== 'all') {
            $q->where('s.status', '!=', DeenRecorded::S_ARCHIVED);
        }
        if (!empty($f['category']) && isset(DeenHalaqat::categories()[$f['category']])) {
            $q->where('s.category', $f['category']);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . DeenHalaqat::likeEscape(mb_substr($term, 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('s.title', 'like', $like)->orWhere('s.speaker_name', 'like', $like)->orWhere('s.description', 'like', $like);
            });
        }
        $total = (int) (clone $q)->count();
        $rows = $q->orderByDesc('s.updated_at')->orderByDesc('s.id')->offset(($page - 1) * $per)->limit($per)->get()->all();

        return [
            'items' => array_map(fn ($r) => $this->seriesAdminRow($r), $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    public function showAdmin(int $id): array
    {
        $this->guardAdmin();
        $s = $this->seriesQuery()->where('s.id', $id)->first();
        if (!$s) {
            throw new DeenReviewException('series_not_found', 'This series was not found.', 404);
        }
        $lessons = DB::table(self::L)->where('series_id', $id)->orderBy('position')->orderBy('id')->get()->all();
        $revs = DB::table(self::V)->where('subject_type', 'series')->where('subject_id', $id)->orderByDesc('id')->limit(30)->get()->all();

        return $this->seriesAdminRow($s) + [
            'lessons' => array_map(fn ($l) => $this->lessonAdminOut($l), $lessons),
            'learners' => (int) DB::table(self::P)->where('series_id', $id)->distinct()->count('user_id'),
            'revisions' => array_map(fn ($r) => [
                'id' => (int) $r->id, 'subject_type' => $r->subject_type, 'action' => $r->action,
                'from_status' => $r->from_status, 'to_status' => $r->to_status, 'actor_id' => $r->actor_id ? (int) $r->actor_id : null,
                'note' => $r->note, 'created_at' => $this->iso($r->created_at),
            ], $revs),
        ];
    }

    public function meta(): array
    {
        $cats = [];
        foreach (DeenHalaqat::categories() as $id => $c) {
            $cats[] = ['id' => $id, 'order' => (int) ($c['order'] ?? 99), 'name_ar' => $c['name_ar'] ?? $id, 'name_en' => $c['name_en'] ?? $id];
        }
        usort($cats, fn ($a, $b) => $a['order'] <=> $b['order']);

        return [
            'enabled' => DeenRecorded::enabled(),
            'categories' => $cats,
            'levels' => (array) config('deen_halaqat.levels', []),
            'languages' => (array) config('deen_halaqat.languages', []),
            'playlist_import' => (string) config('deen_halaqat.recorded.youtube_api_key', '') !== '',
            'limits' => array_intersect_key((array) config('deen_halaqat.recorded.limits', []), array_flip([
                'title_max', 'speaker_max', 'speaker_bio_max', 'description_max', 'lesson_title_max', 'lesson_description_max',
                'max_lessons_per_series', 'max_urls_per_request',
            ])),
        ];
    }

    // ------------------------------------------------------------------ الأدمن: السلسلة

    /** يتحقق من حقول السلسلة وينضّفها. $create = إجباري العنوان. بيرجّع الأعمدة اللي اتبعتت بس. */
    private function seriesFields(array $in, bool $create): array
    {
        $out = [];
        if ($create || array_key_exists('title', $in)) {
            $t = $this->clean(isset($in['title']) ? (string) $in['title'] : null, (int) DeenRecorded::limit('title_max', 160));
            if ($t === null) {
                throw new DeenReviewException('title_required', 'The title is required.', 422);
            }
            $out['title'] = $t;
        }
        foreach (['speaker_name' => 'speaker_max', 'speaker_bio' => 'speaker_bio_max', 'description' => 'description_max'] as $col => $lim) {
            if (array_key_exists($col, $in)) {
                $out[$col] = $this->clean($in[$col] === null ? null : (string) $in[$col], (int) DeenRecorded::limit($lim, 1000));
            }
        }
        if ($create || array_key_exists('category', $in)) {
            $c = (string) ($in['category'] ?? 'general');
            if (!isset(DeenHalaqat::categories()[$c])) {
                throw new DeenReviewException('invalid_category', 'The category is not valid.', 422);
            }
            $out['category'] = $c;
        }
        if ($create || array_key_exists('level', $in)) {
            $v = (string) ($in['level'] ?? 'all');
            if (!in_array($v, (array) config('deen_halaqat.levels'), true)) {
                throw new DeenReviewException('invalid_level', 'The level is not valid.', 422);
            }
            $out['level'] = $v;
        }
        if ($create || array_key_exists('language', $in)) {
            $v = (string) ($in['language'] ?? 'ar');
            if (!in_array($v, (array) config('deen_halaqat.languages'), true)) {
                throw new DeenReviewException('invalid_language', 'The language is not valid.', 422);
            }
            $out['language'] = $v;
        }
        if (array_key_exists('cover_url', $in)) {
            $raw = trim((string) ($in['cover_url'] ?? ''));
            if ($raw === '') {
                $out['cover_url'] = null;
            } else {
                $u = DeenRecorded::coverUrl($raw);
                if ($u === null) {
                    throw new DeenReviewException('invalid_cover', 'The cover must be a valid https link.', 422);
                }
                $out['cover_url'] = $u;
            }
        }
        if (array_key_exists('featured', $in)) {
            $out['featured'] = filter_var($in['featured'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('sort_order', $in)) {
            $out['sort_order'] = max(0, min(100000, (int) $in['sort_order']));
        }

        return $out;
    }

    public function createSeries(array $in, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $f = $this->seriesFields($in, true);
        $id = (int) DB::table(self::S)->insertGetId($f + [
            'uuid' => (string) Str::uuid(), 'status' => DeenRecorded::S_DRAFT,
            'created_by' => $actorId, 'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log('series', $id, 'create', null, DeenRecorded::S_DRAFT, $actorId, $f['title'], $ip);

        return $this->showAdmin($id);
    }

    public function updateSeries(int $id, array $in, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $s = $this->seriesRow($id);
        $f = $this->seriesFields($in, false);
        if ($f !== []) {
            DB::table(self::S)->where('id', $id)->update($f + ['updated_by' => $actorId, 'updated_at' => now()]);
            $this->log('series', $id, 'edit', $s->status, $s->status, $actorId, implode(',', array_keys($f)), $ip);
        }

        return $this->showAdmin($id);
    }

    /** publish | unpublish | archive | restore */
    public function transitionSeries(int $id, string $action, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        DB::transaction(function () use ($id, $action, $actorId, $ip) {
            $s = DB::table(self::S)->where('id', $id)->lockForUpdate()->first();
            if (!$s) {
                throw new DeenReviewException('series_not_found', 'This series was not found.', 404);
            }
            $from = $s->status;
            $upd = ['updated_by' => $actorId, 'updated_at' => now()];
            switch ($action) {
                case 'publish':
                    if ($from === DeenRecorded::S_PUBLISHED) {
                        return;
                    }
                    if ($from !== DeenRecorded::S_DRAFT) {
                        throw new DeenReviewException('invalid_transition', 'Restore the series first.', 422);
                    }
                    if (trim((string) $s->title) === '') {
                        throw new DeenReviewException('title_required', 'The title is required.', 422);
                    }
                    if (!DB::table(self::L)->where('series_id', $id)->where('status', DeenRecorded::L_PUBLISHED)->exists()) {
                        throw new DeenReviewException('no_lessons', 'Add at least one visible lesson before publishing.', 422);
                    }
                    $to = DeenRecorded::S_PUBLISHED;
                    $upd['published_at'] = $s->published_at ?: now();
                    break;
                case 'unpublish':
                    if ($from !== DeenRecorded::S_PUBLISHED) {
                        throw new DeenReviewException('invalid_transition', 'This action is not allowed in the current state.', 422);
                    }
                    $to = DeenRecorded::S_DRAFT;
                    break;
                case 'archive':
                    if ($from === DeenRecorded::S_ARCHIVED) {
                        return;
                    }
                    $to = DeenRecorded::S_ARCHIVED;
                    break;
                case 'restore':
                    if ($from !== DeenRecorded::S_ARCHIVED) {
                        throw new DeenReviewException('invalid_transition', 'This action is not allowed in the current state.', 422);
                    }
                    $to = DeenRecorded::S_DRAFT;
                    break;
                default:
                    throw new DeenReviewException('invalid_transition', 'Unknown action.', 422);
            }
            DB::table(self::S)->where('id', $id)->update($upd + ['status' => $to]);
            $this->log('series', $id, $action, $from, $to, $actorId, null, $ip);
        });

        return $this->showAdmin($id);
    }

    // ------------------------------------------------------------------ الأدمن: الدروس

    /**
     * معاينة روابط قبل الحفظ: كل رابط → صالح ولا لأ + العنوان + اسم القناة (+ المدة لو في مفتاح) + اتضاف قبل كده ولا لأ.
     *
     * @param list<string> $urls
     */
    public function previewVideos(array $urls, ?int $seriesId): array
    {
        $this->guardAdmin();
        $max = (int) DeenRecorded::limit('max_urls_per_request', 50);
        if (count($urls) > $max) {
            throw new DeenReviewException('too_many_urls', "You can add up to {$max} links at a time.", 422);
        }
        $existing = $seriesId ? DB::table(self::L)->where('series_id', $seriesId)->pluck('id', 'youtube_id')->all() : [];
        $parsed = [];
        foreach ($urls as $u) {
            $parsed[] = [(string) $u, DeenRecorded::videoId((string) $u)];
        }
        $meta = $this->fetchMeta(array_values(array_filter(array_column($parsed, 1))));
        $seen = [];
        $items = [];
        foreach ($parsed as [$url, $vid]) {
            if ($vid === null) {
                $items[] = ['url' => $url, 'valid' => false, 'reason' => 'invalid_url'];
                continue;
            }
            $m = $meta[$vid] ?? ['state' => 'unverified', 'title' => null, 'author' => null, 'duration' => null];
            $dup = isset($seen[$vid]) ? 'duplicate_in_request' : (isset($existing[$vid]) ? 'already_in_series' : null);
            $seen[$vid] = true;
            $ok = in_array($m['state'], ['ok', 'unverified'], true) && $dup === null;
            $items[] = [
                'url' => $url, 'youtube_id' => $vid, 'valid' => $ok, 'state' => $m['state'],
                'reason' => $dup ?? ($m['state'] === 'ok' ? null : $m['state']),
                'message' => $m['state'] === 'ok' ? null : $this->stateMessage($m['state']),
                'title' => $m['title'], 'author' => $m['author'], 'duration_seconds' => $m['duration'],
                'thumbnail' => DeenRecorded::thumb($vid, 'mqdefault'),
            ];
        }

        return ['items' => $items];
    }

    /** @return array{0:?int,1:?int} [start, end] بعد التحقق */
    private function timeRange($start, $end, ?int $duration): array
    {
        $s = ($start === null || $start === '') ? 0 : (int) $start;
        $e = ($end === null || $end === '') ? null : (int) $end;
        if ($s < 0 || $s > 172800 || ($e !== null && ($e <= $s || $e > 172800))) {
            throw new DeenReviewException('invalid_time_range', 'The start/end time is not valid (end must be after start).', 422);
        }
        if ($duration !== null && ($s >= $duration || ($e !== null && $e > $duration))) {
            throw new DeenReviewException('invalid_time_range', 'The start/end time is outside the video length.', 422);
        }

        return [$s, $e];
    }

    /**
     * إضافة دروس لسلسلة من روابط. كل عنصر: url (إجباري) + title/description/start_seconds/end_seconds/status اختياري.
     * الفيديو اللي مش متاح أو متكرر بيتجاوز ويتبلّغ عنه، والباقي بيتضاف (مش كله-أو-ولا حاجة).
     *
     * @param list<array<string,mixed>> $items
     */
    public function addLessons(int $seriesId, array $items, ?int $actorId, ?string $ip, string $logAction = 'add_lessons'): array
    {
        $this->guardAdmin();
        $this->seriesRow($seriesId);
        $maxUrls = (int) DeenRecorded::limit('max_urls_per_request', 50);
        if ($items === []) {
            throw new DeenReviewException('no_urls', 'Paste at least one YouTube link.', 422);
        }
        if (count($items) > max($maxUrls, (int) DeenRecorded::limit('playlist_max_items', 200))) {
            throw new DeenReviewException('too_many_urls', "You can add up to {$maxUrls} links at a time.", 422);
        }

        $ids = [];
        foreach ($items as $it) {
            $vid = DeenRecorded::videoId((string) ($it['url'] ?? ''));
            if ($vid) {
                $ids[] = $vid;
            }
        }
        $meta = $this->fetchMeta($ids);
        $added = [];
        $skipped = [];

        DB::transaction(function () use ($seriesId, $items, $meta, &$added, &$skipped) {
            DB::table(self::S)->where('id', $seriesId)->lockForUpdate()->first();
            $have = DB::table(self::L)->where('series_id', $seriesId)->pluck('id', 'youtube_id')->all();
            $room = (int) DeenRecorded::limit('max_lessons_per_series', 300) - count($have);
            $pos = (int) DB::table(self::L)->where('series_id', $seriesId)->max('position');
            $maxTitle = (int) DeenRecorded::limit('lesson_title_max', 200);
            $maxDesc = (int) DeenRecorded::limit('lesson_description_max', 2000);

            foreach ($items as $it) {
                $url = (string) ($it['url'] ?? '');
                $vid = DeenRecorded::videoId($url);
                if ($vid === null) {
                    $skipped[] = ['url' => $url, 'reason' => 'invalid_url'];
                    continue;
                }
                if (isset($have[$vid])) {
                    $skipped[] = ['url' => $url, 'youtube_id' => $vid, 'reason' => 'already_in_series'];
                    continue;
                }
                if ($room <= 0) {
                    $skipped[] = ['url' => $url, 'youtube_id' => $vid, 'reason' => 'series_full'];
                    continue;
                }
                $m = $meta[$vid] ?? ['state' => 'unverified', 'title' => null, 'author' => null, 'duration' => null];
                if (in_array($m['state'], ['not_found', 'not_embeddable'], true)) {
                    $skipped[] = ['url' => $url, 'youtube_id' => $vid, 'reason' => $m['state']];
                    continue;
                }
                $title = $this->clean(isset($it['title']) ? (string) $it['title'] : null, $maxTitle) ?? $m['title'];
                if ($title === null) {
                    $skipped[] = ['url' => $url, 'youtube_id' => $vid, 'reason' => 'title_required'];
                    continue;
                }
                try {
                    [$s, $e] = $this->timeRange($it['start_seconds'] ?? null, $it['end_seconds'] ?? null, $m['duration']);
                } catch (DeenReviewException $ex) {
                    $skipped[] = ['url' => $url, 'youtube_id' => $vid, 'reason' => $ex->errorCode];
                    continue;
                }
                $status = ($it['status'] ?? DeenRecorded::L_PUBLISHED) === DeenRecorded::L_HIDDEN ? DeenRecorded::L_HIDDEN : DeenRecorded::L_PUBLISHED;
                $pos++;
                $room--;
                $have[$vid] = true;
                $id = (int) DB::table(self::L)->insertGetId([
                    'series_id' => $seriesId, 'position' => $pos, 'title' => $title,
                    'description' => $this->clean(isset($it['description']) ? (string) $it['description'] : null, $maxDesc),
                    'youtube_id' => $vid, 'duration_seconds' => $m['duration'], 'start_seconds' => $s, 'end_seconds' => $e,
                    'status' => $status, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $added[] = $id;
            }
            $this->recount($seriesId);
        });

        if ($added !== []) {
            DB::table(self::S)->where('id', $seriesId)->update(['updated_by' => $actorId, 'updated_at' => now()]);
            $this->log('series', $seriesId, $logAction, null, null, $actorId, count($added) . ' lesson(s)', $ip);
        }
        $lessons = $added === [] ? [] : DB::table(self::L)->whereIn('id', $added)->orderBy('position')->get()->all();

        return [
            'added' => count($added), 'skipped' => $skipped,
            'lessons' => array_map(fn ($l) => $this->lessonAdminOut($l), $lessons),
            'series' => $this->showAdmin($seriesId),
        ];
    }

    /**
     * استيراد قائمة تشغيل. seriesId = سلسلة موجودة، أو null لإنشاء سلسلة جديدة (draft) بعنوان القائمة واسم القناة كقيم مبدئية.
     *
     * @param array<string,mixed> $seriesData حقول السلسلة الجديدة (بتغلب على قيم يوتيوب)
     */
    public function importPlaylist(?int $seriesId, string $playlistUrl, array $seriesData, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $pid = DeenRecorded::playlistId($playlistUrl);
        if ($pid === null) {
            throw new DeenReviewException('invalid_playlist', 'This is not a valid YouTube playlist link.', 422);
        }
        if ($seriesId !== null) {
            $this->seriesRow($seriesId);
        }
        $pl = $this->fetchPlaylist($pid);
        if ($pl['ids'] === []) {
            throw new DeenReviewException('playlist_empty', 'The playlist has no public videos.', 422);
        }
        if ($seriesId === null) {
            $seriesData += ['title' => $pl['title'], 'speaker_name' => $pl['channel']];
            $created = $this->createSeries($seriesData, $actorId, $ip);
            $seriesId = (int) $created['id'];
        }
        DB::table(self::S)->where('id', $seriesId)->update(['source_playlist_id' => $pid]);
        $res = $this->addLessons($seriesId, array_map(fn ($id) => ['url' => $id], $pl['ids']), $actorId, $ip, 'import');
        $res['playlist'] = ['id' => $pid, 'title' => $pl['title'], 'channel' => $pl['channel'], 'videos' => count($pl['ids'])];

        return $res;
    }

    /**
     * إضافة حلقة (فيديو واحد) مباشرة — من غير ما الأدمن يعمل سلسلة الأول.
     *
     * - series_id موجود  → الحلقة بتتضاف كدرس في السلسلة دي (زي addLessons بس لرابط واحد).
     * - series_id مفيش   → بتتعمل سلسلة جديدة من حلقة واحدة (عنوانها = عنوان الحلقة، واسم الشيخ من القناة لو مكتبش)، وبتتنشر فورًا
     *   إلا لو publish=false. لو الفيديو مش صالح مبنسيبش سلسلة فاضية وراه.
     *
     * @param array<string,mixed> $in url (إجباري) + title/description/speaker_name/speaker_bio/category/level/language/cover_url/featured/
     *                                start_seconds/end_seconds/series_id/publish
     */
    public function quickAddLesson(array $in, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $url = trim((string) ($in['url'] ?? ''));
        $vid = DeenRecorded::videoId($url);
        if ($vid === null) {
            throw new DeenReviewException('invalid_url', 'This is not a valid YouTube link.', 422);
        }
        $maxTitle = (int) DeenRecorded::limit('lesson_title_max', 200);
        $title = $this->clean(isset($in['title']) ? (string) $in['title'] : null, $maxTitle);
        $item = [
            'url' => $url, 'title' => $title, 'description' => $in['description'] ?? null,
            'start_seconds' => $in['start_seconds'] ?? null, 'end_seconds' => $in['end_seconds'] ?? null,
        ];

        // (أ) داخل سلسلة موجودة
        $seriesId = !empty($in['series_id']) ? (int) $in['series_id'] : null;
        if ($seriesId !== null) {
            $this->seriesRow($seriesId);
            $res = $this->addLessons($seriesId, [$item], $actorId, $ip);
            if ($res['added'] < 1) {
                $why = (string) ($res['skipped'][0]['reason'] ?? 'unverified');
                throw new DeenReviewException($why, $this->stateMessage($why), 422);
            }

            return $res + ['created_series' => false];
        }

        // (ب) حلقة مستقلة: نتأكد من الفيديو الأول عشان منسيبش سلسلة فاضية
        $m = $this->fetchMeta([$vid])[$vid] ?? ['state' => 'unverified', 'title' => null, 'author' => null, 'duration' => null];
        if (in_array($m['state'], ['not_found', 'not_embeddable'], true)) {
            throw new DeenReviewException($m['state'], $this->stateMessage($m['state']), 422);
        }
        $title = $title ?? $m['title'];
        if ($title === null) {
            throw new DeenReviewException('title_required', 'The title is required.', 422);
        }
        $item['title'] = $title;

        $seriesData = ['title' => $title, 'category' => (string) ($in['category'] ?? 'general')];
        foreach (['speaker_name', 'speaker_bio', 'description', 'level', 'language', 'cover_url', 'featured', 'sort_order'] as $k) {
            if (array_key_exists($k, $in) && $in[$k] !== null && $in[$k] !== '') {
                $seriesData[$k] = $in[$k];
            }
        }
        if (!isset($seriesData['speaker_name']) && !empty($m['author'])) {
            $seriesData['speaker_name'] = $m['author'];
        }

        $created = $this->createSeries($seriesData, $actorId, $ip);
        $newId = (int) $created['id'];
        try {
            $res = $this->addLessons($newId, [$item], $actorId, $ip);
        } catch (\Throwable $e) {
            DB::table(self::S)->where('id', $newId)->delete();
            throw $e;
        }
        if ($res['added'] < 1) {
            DB::table(self::S)->where('id', $newId)->delete();
            $why = (string) ($res['skipped'][0]['reason'] ?? 'unverified');
            throw new DeenReviewException($why, $this->stateMessage($why), 422);
        }
        if (filter_var($in['publish'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $this->transitionSeries($newId, 'publish', $actorId, $ip);
        }
        $res['series'] = $this->showAdmin($newId);

        return $res + ['created_series' => true];
    }

    public function updateLesson(int $seriesId, int $lessonId, array $in, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $this->seriesRow($seriesId);
        $l = DB::table(self::L)->where('id', $lessonId)->where('series_id', $seriesId)->first();
        if (!$l) {
            throw new DeenReviewException('lesson_not_found', 'This lesson was not found.', 404);
        }
        $f = [];
        if (array_key_exists('title', $in)) {
            $t = $this->clean($in['title'] === null ? null : (string) $in['title'], (int) DeenRecorded::limit('lesson_title_max', 200));
            if ($t === null) {
                throw new DeenReviewException('title_required', 'The title is required.', 422);
            }
            $f['title'] = $t;
        }
        if (array_key_exists('description', $in)) {
            $f['description'] = $this->clean($in['description'] === null ? null : (string) $in['description'], (int) DeenRecorded::limit('lesson_description_max', 2000));
        }
        if (array_key_exists('status', $in)) {
            if (!in_array($in['status'], DeenRecorded::LESSON_STATUSES, true)) {
                throw new DeenReviewException('invalid_status', 'The status is not valid.', 422);
            }
            $f['status'] = $in['status'];
        }
        $duration = $l->duration_seconds !== null ? (int) $l->duration_seconds : null;
        if (array_key_exists('duration_seconds', $in)) {
            $d = ($in['duration_seconds'] === null || $in['duration_seconds'] === '') ? null : (int) $in['duration_seconds'];
            if ($d !== null && ($d < 1 || $d > 172800)) {
                throw new DeenReviewException('invalid_time_range', 'The duration is not valid.', 422);
            }
            $f['duration_seconds'] = $d;
            $duration = $d;
        }
        if (array_key_exists('start_seconds', $in) || array_key_exists('end_seconds', $in) || array_key_exists('duration_seconds', $in)) {
            [$s, $e] = $this->timeRange(
                array_key_exists('start_seconds', $in) ? $in['start_seconds'] : $l->start_seconds,
                array_key_exists('end_seconds', $in) ? $in['end_seconds'] : $l->end_seconds,
                $duration,
            );
            $f['start_seconds'] = $s;
            $f['end_seconds'] = $e;
        }
        if ($f !== []) {
            DB::transaction(function () use ($lessonId, $seriesId, $f, $actorId) {
                DB::table(self::L)->where('id', $lessonId)->update($f + ['updated_at' => now()]);
                DB::table(self::S)->where('id', $seriesId)->update(['updated_by' => $actorId, 'updated_at' => now()]);
                $this->recount($seriesId);
            });
            $this->log('lesson', $lessonId, 'edit_lesson', $l->status, $f['status'] ?? $l->status, $actorId, implode(',', array_keys($f)), $ip);
        }

        return $this->lessonAdminOut(DB::table(self::L)->where('id', $lessonId)->first());
    }

    public function removeLesson(int $seriesId, int $lessonId, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $this->seriesRow($seriesId);
        $l = DB::table(self::L)->where('id', $lessonId)->where('series_id', $seriesId)->first();
        if (!$l) {
            throw new DeenReviewException('lesson_not_found', 'This lesson was not found.', 404);
        }
        DB::transaction(function () use ($seriesId, $lessonId, $actorId) {
            DB::table(self::P)->where('lesson_id', $lessonId)->delete();
            DB::table(self::L)->where('id', $lessonId)->delete();
            $n = 0;
            foreach (DB::table(self::L)->where('series_id', $seriesId)->orderBy('position')->orderBy('id')->pluck('id') as $id) {
                DB::table(self::L)->where('id', $id)->update(['position' => ++$n]);
            }
            DB::table(self::S)->where('id', $seriesId)->update(['updated_by' => $actorId, 'updated_at' => now()]);
            $this->recount($seriesId);
        });
        $this->log('lesson', $lessonId, 'remove_lesson', $l->status, null, $actorId, mb_substr($l->title, 0, 120) . ' [' . $l->youtube_id . ']', $ip);

        return $this->showAdmin($seriesId);
    }

    /** @param list<int> $order معرّفات كل دروس السلسلة بالترتيب الجديد (لازم تكون كلها بالظبط). */
    public function reorderLessons(int $seriesId, array $order, ?int $actorId, ?string $ip): array
    {
        $this->guardAdmin();
        $this->seriesRow($seriesId);
        $order = array_values(array_map('intval', $order));
        DB::transaction(function () use ($seriesId, $order, $actorId) {
            $have = DB::table(self::L)->where('series_id', $seriesId)->lockForUpdate()->pluck('id')->map(fn ($v) => (int) $v)->all();
            $a = $have;
            $b = $order;
            sort($a);
            sort($b);
            if ($a !== $b || count(array_unique($order)) !== count($order)) {
                throw new DeenReviewException('invalid_order', 'The order must list every lesson of the series exactly once.', 422);
            }
            foreach ($order as $i => $id) {
                DB::table(self::L)->where('id', $id)->update(['position' => $i + 1]);
            }
            DB::table(self::S)->where('id', $seriesId)->update(['updated_by' => $actorId, 'updated_at' => now()]);
        });
        $this->log('series', $seriesId, 'reorder', null, null, $actorId, count($order) . ' lesson(s)', $ip);

        return $this->showAdmin($seriesId);
    }

    // ------------------------------------------------------------------ المستخدم

    private function lessonUserOut(object $l, ?object $p): array
    {
        $eff = $this->effective($l);
        $pos = $p ? (int) $p->position_seconds : 0;
        $done = $p && $p->completed_at !== null;

        return [
            'id' => (int) $l->id, 'position' => (int) $l->position, 'title' => $l->title, 'description' => $l->description,
            'thumbnail' => DeenRecorded::thumb($l->youtube_id, 'mqdefault'),
            'embed_url' => DeenRecorded::embedUrl($l->youtube_id, (int) $l->start_seconds, $l->end_seconds !== null ? (int) $l->end_seconds : null),
            'video_id' => $l->youtube_id,
            'duration_seconds' => $eff, 'start_seconds' => (int) $l->start_seconds,
            'end_seconds' => $l->end_seconds !== null ? (int) $l->end_seconds : null,
            'progress' => [
                'position_seconds' => $pos, 'completed' => $done,
                'percent' => $done ? 100 : ($eff ? max(0, min(99, (int) floor((max(0, $pos - (int) $l->start_seconds)) * 100 / $eff))) : 0),
                'last_watched_at' => $p ? $this->iso($p->last_watched_at) : null,
            ],
        ];
    }

    /** ملخّص تقدّم المستخدم لكل سلسلة: [series_id => [completed, last_watched_at]] (الدروس المنشورة بس). */
    private function progressSummary(int $userId, array $seriesIds): array
    {
        if ($seriesIds === []) {
            return [];
        }
        $rows = DB::table(self::P . ' as p')->join(self::L . ' as l', 'l.id', '=', 'p.lesson_id')
            ->where('p.user_id', $userId)->whereIn('p.series_id', $seriesIds)->where('l.status', DeenRecorded::L_PUBLISHED)
            ->groupBy('p.series_id')
            ->selectRaw('p.series_id as sid, SUM(CASE WHEN p.completed_at IS NOT NULL THEN 1 ELSE 0 END) as done, MAX(p.last_watched_at) as last_at')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->sid] = ['completed' => (int) $r->done, 'last_watched_at' => $this->iso($r->last_at)];
        }

        return $out;
    }

    private function cardOut(object $s, array $prog): array
    {
        $total = (int) $s->lessons_count;
        $done = min($total, (int) ($prog[(int) $s->id]['completed'] ?? 0));

        return [
            'id' => (int) $s->id, 'uuid' => $s->uuid, 'title' => $s->title,
            'speaker_name' => $s->speaker_name, 'description' => $s->description !== null ? mb_substr($s->description, 0, 280) : null,
            'category' => $s->category, 'category_name' => $this->categoryName((string) $s->category),
            'level' => $s->level, 'language' => $s->language,
            'cover' => $s->cover_url ?: DeenRecorded::thumb($s->first_video ?? null, 'hqdefault'),
            'featured' => (bool) $s->featured,
            'lessons_count' => $total, 'total_seconds' => (int) $s->total_seconds,
            'published_at' => $this->iso($s->published_at),
            'progress' => [
                'completed' => $done, 'total' => $total, 'percent' => $total > 0 ? (int) floor($done * 100 / $total) : 0,
                'last_watched_at' => $prog[(int) $s->id]['last_watched_at'] ?? null,
            ],
        ];
    }

    /** @param array{q?:?string,category?:?string,level?:?string,language?:?string,page?:int,per_page?:int} $f */
    public function listPublic(int $userId, array $f): array
    {
        $this->guard();
        [$page, $per] = $this->page($f);
        $q = $this->seriesQuery()->where('s.status', DeenRecorded::S_PUBLISHED)->where('s.lessons_count', '>', 0);
        if (!empty($f['category']) && isset(DeenHalaqat::categories()[$f['category']])) {
            $q->where('s.category', $f['category']);
        }
        if (!empty($f['level']) && in_array($f['level'], (array) config('deen_halaqat.levels'), true)) {
            $q->where('s.level', $f['level']);
        }
        if (!empty($f['language']) && in_array($f['language'], (array) config('deen_halaqat.languages'), true)) {
            $q->where('s.language', $f['language']);
        }
        $term = trim((string) ($f['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . DeenHalaqat::likeEscape(mb_substr($term, 0, 80)) . '%';
            $q->where(function ($w) use ($like) {
                $w->where('s.title', 'like', $like)->orWhere('s.speaker_name', 'like', $like)->orWhere('s.description', 'like', $like);
            });
        }
        $total = (int) (clone $q)->count();
        $rows = $q->orderByDesc('s.featured')->orderBy('s.sort_order')->orderByDesc('s.published_at')->orderByDesc('s.id')
            ->offset(($page - 1) * $per)->limit($per)->get()->all();
        $prog = $this->progressSummary($userId, array_map(fn ($r) => (int) $r->id, $rows));

        return [
            'items' => array_map(fn ($r) => $this->cardOut($r, $prog), $rows),
            'page' => $page, 'per_page' => $per, 'total' => $total, 'has_more' => $page * $per < $total,
        ];
    }

    /** سلسلة واحدة منشورة + دروسها المنشورة + تقدّم المستخدم + الدرس اللي يكمّل منه. */
    public function show(int $userId, int $id): array
    {
        $this->guard();
        $s = $this->seriesQuery()->where('s.id', $id)->where('s.status', DeenRecorded::S_PUBLISHED)->first();
        if (!$s) {
            throw new DeenReviewException('series_not_found', 'This series was not found or is not available.', 404);
        }
        $lessons = DB::table(self::L)->where('series_id', $id)->where('status', DeenRecorded::L_PUBLISHED)->orderBy('position')->orderBy('id')->get()->all();
        $progress = DB::table(self::P)->where('user_id', $userId)->where('series_id', $id)->get()->keyBy('lesson_id')->all();

        $out = [];
        $lastAt = null;
        $lastIdx = null;
        foreach ($lessons as $i => $l) {
            $p = $progress[$l->id] ?? null;
            $out[] = $this->lessonUserOut($l, $p);
            if ($p && $p->last_watched_at && ($lastAt === null || $p->last_watched_at > $lastAt)) {
                $lastAt = $p->last_watched_at;
                $lastIdx = $i;
            }
        }
        // الدرس اللي يكمّل منه: آخر مشاهدة لو لسه ما خلصش، وإلا أول درس ما اكتملش بعده، وإلا أول درس (كله خلص).
        $resume = ['lesson_id' => $out[0]['id'] ?? null, 'all_completed' => false, 'started' => $lastIdx !== null];
        if ($lastIdx !== null) {
            if (!$out[$lastIdx]['progress']['completed']) {
                $resume['lesson_id'] = $out[$lastIdx]['id'];
            } else {
                $next = null;
                for ($j = 1; $j <= count($out); $j++) {
                    $c = $out[($lastIdx + $j) % count($out)];
                    if (!$c['progress']['completed']) {
                        $next = $c['id'];
                        break;
                    }
                }
                $resume['lesson_id'] = $next ?? $out[0]['id'];
                $resume['all_completed'] = $next === null;
            }
        }
        $prog = $this->progressSummary($userId, [$id]);

        return $this->cardOut($s, $prog) + [
            'speaker_bio' => $s->speaker_bio, 'description' => $s->description,
            'lessons' => $out, 'resume' => $resume,
        ];
    }

    /** آخر سلاسل بدأ فيها المستخدم ولسه ما خلّصهاش، مع الدرس اللي يكمّل منه. */
    public function continueWatching(int $userId, int $limit = 6): array
    {
        $this->guard();
        $rows = DB::table(self::P . ' as p')
            ->join(self::L . ' as l', 'l.id', '=', 'p.lesson_id')->join(self::S . ' as s', 's.id', '=', 'p.series_id')
            ->where('p.user_id', $userId)->where('l.status', DeenRecorded::L_PUBLISHED)->where('s.status', DeenRecorded::S_PUBLISHED)
            ->orderByDesc('p.last_watched_at')->limit(80)
            ->get(['p.series_id', 'p.lesson_id', 'p.position_seconds', 'p.completed_at', 'p.last_watched_at', 'l.title as lesson_title']);
        $latest = [];
        foreach ($rows as $r) {
            $latest[(int) $r->series_id] ??= $r; // أحدث درس لكل سلسلة
        }
        $ids = array_slice(array_keys($latest), 0, 20);
        if ($ids === []) {
            return ['items' => []];
        }
        $series = $this->seriesQuery()->whereIn('s.id', $ids)->get()->keyBy('id');
        $prog = $this->progressSummary($userId, $ids);
        $items = [];
        foreach ($ids as $sid) {
            $s = $series[$sid] ?? null;
            if (!$s) {
                continue;
            }
            $card = $this->cardOut($s, $prog);
            if ($card['progress']['total'] > 0 && $card['progress']['completed'] >= $card['progress']['total']) {
                continue; // خلّصها كلها
            }
            $r = $latest[$sid];
            $card['last_lesson'] = ['id' => (int) $r->lesson_id, 'title' => $r->lesson_title, 'position_seconds' => (int) $r->position_seconds, 'completed' => $r->completed_at !== null];
            $items[] = $card;
            if (count($items) >= $limit) {
                break;
            }
        }

        return ['items' => $items];
    }

    /**
     * حفظ تقدّم المشاهدة (بيتنادى كل كام ثانية من المشغّل). الاكتمال مبيترجعش لـ "لأ" لو المستخدم رجّع الفيديو.
     * position بالثواني من بداية فيديو يوتيوب الأصلي (مش من بداية القص).
     */
    public function saveProgress(int $userId, int $lessonId, int $position, ?int $clientDuration, bool $completed): array
    {
        $this->guard();
        $l = DB::table(self::L . ' as l')->join(self::S . ' as s', 's.id', '=', 'l.series_id')
            ->where('l.id', $lessonId)->where('l.status', DeenRecorded::L_PUBLISHED)->where('s.status', DeenRecorded::S_PUBLISHED)
            ->first(['l.*']);
        if (!$l) {
            throw new DeenReviewException('lesson_not_found', 'This lesson was not found or is not available.', 404);
        }
        $position = max(0, min($position, 172800));
        $cap = $l->end_seconds !== null ? (int) $l->end_seconds : ($l->duration_seconds !== null ? (int) $l->duration_seconds : null);
        if ($cap !== null) {
            $position = min($position, $cap);
        }
        $len = $this->effective($l);
        if ($len === null && $clientDuration !== null && $clientDuration > 0 && $clientDuration <= 172800) {
            $len = max(1, $clientDuration - (int) $l->start_seconds); // مدة من المشغّل: للحساب بس، مبتتخزّنش في الدرس
        }
        $pct = (int) DeenRecorded::limit('resume_completed_pct', 92);
        if (!$completed && $len !== null && $len > 0 && (($position - (int) $l->start_seconds) * 100 / $len) >= $pct) {
            $completed = true;
        }

        $now = now();
        $row = DB::table(self::P)->where('user_id', $userId)->where('lesson_id', $lessonId)->first();
        if ($row) {
            $upd = ['position_seconds' => $position, 'last_watched_at' => $now, 'updated_at' => $now];
            if ($clientDuration !== null && $clientDuration > 0 && $clientDuration <= 172800) {
                $upd['duration_seconds'] = $clientDuration;
            }
            if ($completed && $row->completed_at === null) {
                $upd['completed_at'] = $now;
            }
            DB::table(self::P)->where('id', $row->id)->update($upd);
        } else {
            try {
                DB::table(self::P)->insert([
                    'user_id' => $userId, 'series_id' => (int) $l->series_id, 'lesson_id' => $lessonId,
                    'position_seconds' => $position, 'duration_seconds' => $clientDuration && $clientDuration <= 172800 ? $clientDuration : null,
                    'completed_at' => $completed ? $now : null, 'last_watched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                // طلبين متزامنين لنفس الدرس: التاني بيحدّث الصف اللي اتعمل.
                DB::table(self::P)->where('user_id', $userId)->where('lesson_id', $lessonId)->update([
                    'position_seconds' => $position, 'last_watched_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $fresh = DB::table(self::P)->where('user_id', $userId)->where('lesson_id', $lessonId)->first();
        $summary = $this->progressSummary($userId, [(int) $l->series_id])[(int) $l->series_id] ?? ['completed' => 0];
        $total = (int) DB::table(self::L)->where('series_id', $l->series_id)->where('status', DeenRecorded::L_PUBLISHED)->count();

        return [
            'lesson' => $this->lessonUserOut($l, $fresh)['progress'] + ['lesson_id' => $lessonId],
            'series' => ['id' => (int) $l->series_id, 'completed' => min($total, (int) $summary['completed']), 'total' => $total],
        ];
    }
}
