# العضو العام — الخطوة 4: الدفع (الباك إند)

## تركيب
فك الـ ZIP فوق جذر مشروع Laravel (نفس المسارات)، بعدين:
1. `php artisan migrate` (ميجريشن `2029_07_04_000000_create_member_billing`، والمايجريشنين المصلّحين `2029_07_02_000100/000200` جوه الـ ZIP كمان).
2. الـ cron بتاع `schedule:run` لازم شغّال: أمر `member:expire-subscriptions` كل ساعة.
3. (اختياري) Paymob: في `.env`
   ```
   MEMBER_PAYMOB_ENABLED=true
   PAYMOB_API_KEY=...
   PAYMOB_HMAC_SECRET=...
   PAYMOB_INTEGRATION_ID=...
   PAYMOB_IFRAME_ID=...
   ```
   وفي لوحة Paymob حط الـ Transaction processed callback: `https://<دومينك>/api/v1/billing/paymob/webhook`
   (الدومين لازم يكون نفس دومين المنصة/العميل اللي فيه العضو). بعدين `php artisan config:cache`.

## الـ API
**العضو** (`uip.auth`، تحت `account/billing`):
| | |
|---|---|
| GET `/catalog` | الخطط الفعّالة + طرق الدفع اليدوي + هل Paymob متاح |
| POST `/pay` | `request_id` + (`gateway=manual` + `method_id` + `proof` إيصال إجباري + `reference`) أو `gateway=paymob` (بيرجّع `redirect_url`) |
| GET `/payments` · `/payments/{id}` | السجل / حالة دفعة (للـ polling بعد Paymob) |
| POST `/payments/{id}/cancel` | إلغاء دفعة معلّقة |
| GET `/payments/{id}/receipt` | بيانات الإيصال (للمدفوعة بس) |
| GET `/payments/{id}/proof` | صورة الإيصال اللي رفعه |

**الأدمن** (`admin/member-billing`): `plans` (CRUD، الحذف = تعطيل)، `methods` (CRUD)، `payments?status=&gateway=`، `payments/{id}/proof`، `payments/{id}/confirm`، `payments/{id}/reject {reason}`.

**قرار الأدمن على الطلب** (`POST admin/member-requests/{id}`): `action=price` دلوقتي بياخد `plan_id` (السعر والنوع والمدة من الخطة) أو `price` + `billing` (`once|monthly`).

## السلوك
- الطلب بعد التسعير بيبقى `awaiting_payment`. تأكيد الدفع (أدمن أو Paymob) بيخليه `approved`: once = من غير انتهاء، monthly = لمدة الخطة (الافتراضي 30 يوم).
- التجديد الشهري بيتضاف على آخر انتهاء لو لسه ساري (يقدر يجدد قبل الانتهاء بـ 7 أيام). الاشتراك المنتهي بيبقى `expired` ويتجدد بنفس `/pay`.
- الانتهاء بيقفل الخدمة لحظيًا (`MemberAccess` بتفحص `expires_at`) حتى لو الأمر الدوري اتأخر. وإشعار قبل الانتهاء بـ 3 أيام وإشعار عند الانتهاء.
- الدفع اليدوي: إيصال إجباري (jpg/png/webp/pdf حتى 5MB، تخزين خاص)، دفعة يدوية معلّقة واحدة لكل طلب، الأدمن يأكد أو يرفض بسبب. رقم الإيصال `MR-YYYY-000123`.
- Paymob: التأكيد من الـ webhook بس، بعد فحص توقيع HMAC-SHA512 ومطابقة المبلغ والعملة، وبيتجاهل التكرار.
- مسار الـ webhook مستثنى من حظر الـ VPN/داتا سنتر وقيود الجهاز/الشبكة (config/security.php + الـ middleware).
- كل عمليات الأدمن بتتسجل في سجل التدقيق.

## ملاحظات
- لم أشغّل ولم أختبر الكود (PHP lint فقط). جرّب `migrate` ودفعة يدوية تجريبية الأول.
- Paymob مكتوب على الـ API الحالي (`/api/auth/tokens` → `ecommerce/orders` → `payment_keys` → iframe) ومتجرّبش مع حساب حقيقي؛ جرّبه بحساب Test الأول.
