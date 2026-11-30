<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ServesDeenFiles;
use App\Http\Controllers\Controller;
use App\Services\Deen\DeenDomains;
use App\Services\Deen\DeenStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 4 و5: الأدوات. /api/v1/deen/tools/*
 *   GET /tools/tasbih      صيغ السبحة + السبحة المتعددة المراحل + الأهداف السريعة
 *   GET /tools/prayer      طرق حساب المواقيت (زوايا الفجر والعشاء)، المذهب في العصر، العرض العالي، إحداثيات الكعبة، إعدادات الهجري
 *   GET /tools/occasions   المناسبات الهجرية وأسماء الشهور
 *   GET /tools/worship     (بند 7) كتالوج العبادات + الأهداف المقترحة + قوالب خطط الختمة (هيكل فقط؛ سجل المستخدم مش هنا)
 * حساب المواقيت والقبلة والتاريخ الهجري كله على جهاز المستخدم. السيرفر مبيستقبلش موقع ولا بيحسب حاجة (خصوصية — F6):
 * بيقدّم بس المعطيات اللي الحساب بيحتاجها، فتتعدّل من غير إصدار تطبيق جديد.
 */
class DeenToolsController extends Controller
{
    use ServesDeenFiles;

    public function __construct(private DeenStore $store)
    {
    }

    public function tasbih(Request $request): Response
    {
        return $this->serveDeenFile($request, $this->store, DeenDomains::TOOLS, 'tools/tasbih.json', DeenDomains::TOOLS_TASBIH);
    }

    public function prayer(Request $request): Response
    {
        return $this->serveDeenFile($request, $this->store, DeenDomains::TOOLS, 'tools/prayer-methods.json', DeenDomains::TOOLS_PRAYER);
    }

    public function occasions(Request $request): Response
    {
        return $this->serveDeenFile($request, $this->store, DeenDomains::TOOLS, 'tools/occasions.json', DeenDomains::TOOLS_OCCASIONS);
    }

    public function worship(Request $request): Response
    {
        return $this->serveDeenFile($request, $this->store, DeenDomains::TOOLS, 'tools/worship.json', DeenDomains::TOOLS_WORSHIP);
    }
}
