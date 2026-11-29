#!/usr/bin/env python3
"""يضيف مسارات webhook تليجرام لاستثناءات حماية المنصة (تشفير، حظر IP/الدولة/الجهاز، VPN/datacenter، فحص المحتوى، حد المعدل).
التشغيل من جذر مشروع Laravel:  python3 apply-telegram-exemptions.py
آمن لو اتشغّل أكتر من مرة (بيتخطّى اللي اتعدّل)."""
import re, sys, io

W = ["api/v1/bot/telegram/webhook", "api/v1/bot/telegram/chat-webhook"]
done = []

def edit(path, fn, marker):
    try:
        s = io.open(path, encoding="utf-8").read()
    except FileNotFoundError:
        print("!! مش لاقي", path); sys.exit(1)
    if marker in s:
        print("= متعدّل قبل كده:", path); return
    n = fn(s)
    if n == s:
        print("!! ماقدرتش أعدّل (شكل الملف مختلف):", path); sys.exit(1)
    io.open(path, "w", encoding="utf-8").write(n)
    print("+ اتعدّل:", path)

q = lambda xs: ", ".join("'%s'" % x for x in xs)

# 1) التشفير
edit("config/secure_transport.php",
     lambda s: s.replace("'api/dev/*', 'api/oauth/*']", "'api/dev/*', 'api/oauth/*', " + q(W) + "]", 1), W[0])

# 2) حظر VPN / Proxy / datacenter (تليجرام بيبعت من داتا سنتر)
edit("config/security.php",
     lambda s: s.replace("            'api/v1/mail/webhooks/*',\n", "            'api/v1/mail/webhooks/*',\n            '" + W[0] + "',\n            '" + W[1] + "',\n", 1), W[0])

# 3) فحص المحتوى
edit("config/content_safety.php",
     lambda s: s.replace("'skip_paths' => [\n", "'skip_paths' => [\n        " + q(W) + ",\n", 1), W[0])

# 4) قيود الجهاز + قيود IP/الدولة
for f in ("app/Http/Middleware/UipDeviceRestrictionMiddleware.php", "app/Http/Middleware/UipNetworkRestrictionMiddleware.php"):
    edit(f, lambda s: s.replace("'api/v1/mail/webhooks/*')", "'api/v1/mail/webhooks/*', " + q(W) + ")", 1), W[0])

# 5) حد المعدل العام (البوت ليه حد معدل خاص بكل محادثة)
def rl(s):
    return re.sub(r"(public function handle\(Request \$request, Closure \$next\): Response\s*\{\n)",
                  r"\1        if ($request->is(" + q(W) + ")) { // تليجرام (سيرفر→سيرفر، محمي بالسر في الهيدر، وليه حد معدل لكل محادثة)\n            return $next($request);\n        }\n\n", s, count=1)
edit("app/Http/Middleware/UipRateLimitMiddleware.php", rl, W[0])

print("\nخلاص. بعدها:  php artisan config:cache && php artisan route:cache && systemctl reload php-fpm")
