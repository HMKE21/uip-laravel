<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ServesDeenFiles;
use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenHomeService;
use App\Services\Deen\DeenQuizService;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 11: الاختبارات والسؤال اليومي. /api/v1/deen/quiz/*
 *   GET /quiz/catalog          مجموعات الأسئلة المتاحة (المعتمدة لو require_approval شغّال) + العدد + الدليل المرتبط + المصدر والترخيص
 *   GET /quiz/daily[?date=]    سؤال اليوم (نفس السؤال لكل المستخدمين في نفس اليوم؛ التاريخ من جهاز المستخدم ±2 يوم)
 *   GET /quiz/{set}            كل أسئلة المجموعة (الإجابة والتعليل مع كل سؤال — التصحيح على الجهاز، فبيشتغل أوفلاين)
 * مفيش درجات ولا نتائج بتتخزّن على السيرفر: نتيجة المستخدم على جهازه (ومزامنتها اختيارية عبر F5). ملفات ثابتة: صفر استعلام داتا بيز.
 */
class DeenQuizController extends Controller
{
    use ServesDeenFiles;

    public function __construct(private DeenStore $store, private DeenQuizService $quiz)
    {
    }

    public function catalog(Request $request): Response
    {
        $items = [];
        foreach ($this->quiz->servable() as $s) {
            $items[] = [
                'code' => $s['code'], 'key' => $s['key'], 'name_ar' => $s['name_ar'] ?? null, 'name_en' => $s['name_en'] ?? null,
                'icon' => $s['icon'] ?? null, 'order' => (int) ($s['order'] ?? 99), 'questions' => (int) ($s['items'] ?? 0),
                'guide' => $s['guide'] ?? null,
                'license' => $s['license'] ?? null, 'license_url' => $s['license_url'] ?? null,
                'attribution' => $s['attribution'] ?? null, 'source_url' => $s['source_url'] ?? null,
            ];
        }
        $res = $this->apiSuccess(['ready' => $this->store->domainReady(DeenDomains::QUIZ), 'items' => $items]);
        $res->header('Cache-Control', $this->deenCacheControl());
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::QUIZ) . '|' . $this->store->domainReviewRev(DeenDomains::QUIZ) . '|catalog'));
        $res->isNotModified($request);

        return $res;
    }

    public function daily(Request $request): Response
    {
        if (!$this->store->domainReady(DeenDomains::QUIZ)) {
            return $this->apiError('This content is not available yet.', ['code' => 'deen_not_ready'], 503);
        }
        $date = DeenHomeService::resolveDate($request->query('date') !== null ? (string) $request->query('date') : null);
        $q = $this->quiz->daily($date);
        if ($q === null) {
            return $this->apiError('No quiz is available.', ['code' => 'deen_source_unavailable'], 404);
        }
        $res = $this->apiSuccess(['date' => $date] + $q);
        $res->header('Cache-Control', 'private, max-age=3600');
        $res->setEtag(md5($this->store->domainVersion(DeenDomains::QUIZ) . '|' . $this->store->domainReviewRev(DeenDomains::QUIZ) . "|daily|{$date}"));
        $res->isNotModified($request);

        return $res;
    }

    public function set(Request $request, string $set): Response
    {
        if (!DeenDomains::validContentCode($set)) {
            return $this->apiError('Not found.', null, 404);
        }

        return $this->serveDeenFile($request, $this->store, DeenDomains::QUIZ, "quiz/{$set}/questions.json", DeenDomains::quizKey($set));
    }
}
