# خريطة النظام

## المشكلة التي يحلّها المنتج

موظف يحتاج شراء شيء، مثلاً لابتوبين لموظفَين جديدين. بدون نظام، يمرّ الطلب عبر الإيميل والـ Excel:

- لا أحد يعرف في أي مرحلة هو الطلب.
- لا أحد يعرف من قرّر، ومتى.
- لا أحد يعرف على أي عرض سعر بُني القرار، ولا إن تغيّرت العروض بعد التوصية.

النظام يجعل الرحلة واضحة وقابلة للتدقيق:

1. الموظف يطلب.
2. المشتريات (Procurement) تجمع عروض أسعار (quotations) وتوصي بواحد.
3. المدير (Manager) يقرّر: موافقة أو رفض.

## حدود الـ MVP بالضبط

- **3 أدوار:** EMPLOYEE و PROCUREMENT و MANAGER. لكل مستخدم دور واحد فقط (قرار D7).
- **5 حالات:** DRAFT و SUBMITTED و PENDING_APPROVAL و APPROVED و REJECTED. الانتقال للأمام فقط.
- **عملات ثابتة:** EUR و USD و GBP (قرار D4).
- **قرار واحد نهائي** لكل طلب: APPROVED أو REJECTED، ولا يُعدَّل بعده شيء.
- **Audit لخمسة أحداث فقط:** CREATED و SUBMITTED و FORWARDED و APPROVED و REJECTED.
- **خارج النطاق صراحةً** حسب العقد:
  - cancel
  - send back (إرجاع الطلب لمرحلة سابقة)
  - حذف المسودات
  - تعديل أو حذف الـ audit
  - إدارة المستخدمين. المستخدمون seeded للتطوير فقط (`DevUserSeeder`)، ويرفض الـ seeder العمل خارج `local`/`testing`.

## من المسؤول عن ماذا

| الطبقة | المسؤولية | الحالة |
|---|---|---|
| **Next.js** | الواجهة، session cookies + CSRF header، عرض `allowed_actions` كـ hint فقط. **لا يفلتر أي حقل** ولا يقرّر أي صلاحية | مُخطَّط فقط |
| **Laravel API** | authentication (401)، الدور (403)، الرؤية (404)، شكل الـ input (422)، قواعد الحالة تحت الـ lock (409)، قواعد البيانات (422)، الـ transaction، الـ audit، شكل الرد حسب الدور | منفَّذ جزئياً |
| **MySQL** | التخزين، الـ row locks، والـ constraints كـ backstop: FK، CHECK، `UNIQUE(purchase_request_id, step)`، و composite FK للعملة | منفَّذ للجداول الحالية |

**القاعدة الذهبية:** الـ API هو حدّ الأمان الوحيد. الواجهة لا تحمي شيئاً، وقاعدة البيانات شبكة أمان أخيرة وليست خط الدفاع الأول.

## ما بُني، وما صُمِّم فقط، وما بقي

### ✅ مبني (Slice 1 + Slice 2)

- **Auth:** login و logout و me، مع throttle (5 محاولات في الدقيقة لكل email+IP)، ورفض الـ origin غير المسجَّل كـ stateful.
- **مسودات الموظف:** create، و PUT replace، و submit.
- **القراءة:** list و detail حسب الدور.
- **Audit:** للحدثين CREATED و SUBMITTED.
- **الموردون:** list مع `search`، و create، و edit.
- **الـ quotations:** create و edit و delete، مع `quotation_revision`.
- **CI:** Pint + migrations + PHPUnit على MySQL 8.4 في GitHub Actions.

### 📐 مُصمَّم في العقد فقط

- forward (T2) مع `expected_quotation_revision`.
- approve و reject (T3 و T4).
- بيانات `forwarding` و `decision` الكاملة، و `forwarding_snapshot` في الـ history.
- `GET /api/currencies` ⚠️ (مذكور في العقد، بلا route).

### ⏳ باقٍ

- كل ما في 📐.
- واجهة Next.js.
- قرارات الـ deployment (العقد §6 ما زال مفتوحاً: الدومينات، same-site، SSR، مخزن الـ session).
- الـ CD.

## دورة حياة الطلب

```
            Employee                Employee              Procurement             Manager
   (none) ──POST /requests──▶ DRAFT ──submit──▶ SUBMITTED ──forward──▶ PENDING_APPROVAL ──approve──▶ APPROVED
            T0 ✅ CREATED           T1 ✅ SUBMITTED  │       T2 📐 FORWARDED        │                T3 📐
                                    PUT (no audit)   │                              └────reject────▶ REJECTED
                                                     │                                               T4 📐
                                    quotations add/edit/delete ✅
                                    (no audit, quotation_revision +1)

   No backward arrows. No cancel, no send-back, no delete.   ✅ built   📐 designed only
```

## علاقات البيانات (الجداول الموجودة فعلاً)

```
 users ─1───N─ purchase_requests ─1───N─ requested_items
   │  (owner_id)   │  status, currency, quotation_revision
   │               │
   │               ├─1───N─ audit_entries   (actor_id → users, actor_role snapshot,
   └──(actor_id)───┘                         step generated, UNIQUE(request_id, step))
                   │
                   └─1───N─ quotations ─N───1─ suppliers
                            FK (request_id, currency) → purchase_requests(id, currency)
                            supplier_name = snapshot, total_amount DECIMAL(12,2) CHECK > 0
                            supplier FK: RESTRICT on delete

 Not yet: forwarding data, decision data, forwarding_snapshot (forward/approve slices).
```

جداول الإطار (framework) الموجودة أيضاً: `sessions` و `cache` و `jobs` و `personal_access_tokens`. الأخير أنشأه تثبيت Sanctum، **لكنه غير مستخدم**: `User` لا يستخدم `HasApiTokens`، فلا يُقبل أي bearer token (التفاصيل في الدرس 7).

## ترتيب فحص الأخطاء (يتكرر في كل الدروس)

```
401  no session              → auth:sanctum
403  wrong role for route    → EnsureRole (before any lookup)
404  not found / not visible → scoped route binding
422  malformed input         → FormRequest
409  state conflict          → domain action, under the row lock
422  data rules              → domain action (completeness, currency match)
419  CSRF mismatch           → session middleware (can come before everything above)
```

هذا ترتيب **منطقي**: ما يراه الـ client عندما تنطبق أكثر من حالة فشل. العقد (§2) لا يعد بترتيب تنفيذ الـ middleware الفعلي، لكن التنفيذ الحالي يطابقه.
