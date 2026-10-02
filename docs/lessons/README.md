# دروس النظام: Architecture و Business Logic

شرح بالعربية، مع المصطلحات التقنية بالإنجليزية، لكل ما بُني حتى الآن في Procurement & Approval System.
الشرح مبني على **الكود الحالي في `main`** (بعد دمج Slice 1 و Slice 2) وعلى `docs/api-contract.md` (v1.2).
أي شيء مُصمَّم في العقد لكنه غير منفَّذ (forward و approve و reject و `GET /api/currencies`) موسوم بوضوح بـ 📐.

الدرسان 9 و 10 يشرحان الـ forwarding وعزل قاعدة الاختبار (العقد v1.3)، وقد دُمجا في `main` (PR #3). علامة 📐 على الـ forward في الدروس 0–8 قديمة: الـ forward صار ✅.

الدرس 11 يشرح الفرع `feature/slice-4-manager-decisions` (العقد v1.4، غير مدموج بعد). عليه صار الـ approve والـ reject ✅، فعلامة 📐 عليهما في الدروس 0–9 لم تعد صحيحة على هذا الفرع.

## ترتيب القراءة

| # | الملف | الموضوع |
|---|---|---|
| 0 | [00-system-map.md](00-system-map.md) | خريطة النظام: المشكلة، حدود الـ MVP، من المسؤول عن ماذا، المبني والمُصمَّم، المخططات |
| 1 | [01-business-workflow.md](01-business-workflow.md) | الأدوار والصلاحيات والحالات والانتقالات |
| 2 | [02-backend-architecture.md](02-backend-architecture.md) | مسار الـ request من الـ route حتى الـ JSON، مع تتبّع request حقيقي |
| 3 | [03-database-design.md](03-database-design.md) | الجداول والعلاقات والـ constraints، والحالة الحالية مقابل الـ audit history |
| 4 | [04-drafts-and-submission.md](04-drafts-and-submission.md) | المسودات: الملكية، المسودة الناقصة، تحقق الـ submit، الـ audit الذري، الـ submit المكرّر |
| 5 | [05-suppliers-and-quotations.md](05-suppliers-and-quotations.md) | المورّد المشترك مقابل الـ snapshot، العملة، المبلغ العشري، `quotation_revision` |
| 6 | [06-concurrency.md](06-concurrency.md) | الـ locks والـ transactions والـ constraints والـ revision: ما يحلّه كلٌّ منها، وما اختُبر فعلاً |
| 7 | [07-security-and-api-boundaries.md](07-security-and-api-boundaries.md) | Sanctum و CSRF، رموز الحالة، الـ scoped lookups، سرّية بيانات الموظف |
| 8 | [08-quality-and-ci.md](08-quality-and-ci.md) | ما تثبته اختبارات MySQL وما لا تثبته، GitHub Actions، ومتطلبات الـ CD لاحقاً |
| 9 | [09-forwarding.md](09-forwarding.md) | الـ forward: الاختيار والسبب، الـ snapshot، الـ lock والـ revision، CHECK باتجاهين وفخ الـ NULL |
| 10 | [10-test-database-isolation.md](10-test-database-isolation.md) | حادثة مسح قاعدة التطوير، ولماذا لا يكفي `--env=testing`، وعزل قاعدة الاختبار بطبقات تفشل مغلقة |
| 11 | [11-manager-decisions.md](11-manager-decisions.md) | قرار المدير: approve/reject، `ALREADY_DECIDED`، الملاحظة المرئية للموظف، CHECK شكل القرار |

## بنية كل درس

1. المشكلة الحقيقية، مع مثال ملموس.
2. حلّ بسيط يبدو معقولاً لكنه يفشل، مع سيناريو فشل محدد.
3. التصميم المختار، خطوة بخطوة.
4. لماذا اخترناه، وبديل واحد على الأقل، والـ tradeoff.
5. الملفات المسؤولة (أسماء فقط).
6. ما تثبته الاختبارات، وما لم يُثبت بعد.
7. أسئلة قصيرة. أجب بكلماتك أولاً، ثم افتح "إجابة مرجعية" للمقارنة.

## رموز مستخدمة

- ✅ منفَّذ ومختبَر في الكود الحالي.
- 📐 مُصمَّم في العقد فقط، غير منفَّذ.
- ⚠️ غموض أو قرار مفتوح يحتاج حسماً منك.

## قرارات مفتوحة تتكرر عبر الدروس

1. ✅ `GET /api/currencies` (العقد §1 و §2.1) أُضيف له route على الفرع `feature/slice-5-employee-frontend`، لأن الواجهة تحتاج القائمة ولا يجوز أن تنسخها. المصدر ما زال `config/procurement.php`.
2. ⚠️ رمز الخطأ للطلب النهائي غير موحّد: تعديل المسودة أو الـ submit على طلب APPROVED/REJECTED يعيد `REQUEST_NOT_DRAFT` مع الرسالة "Request is final."، بينما عمليات الـ quotations تعيد `REQUEST_FINAL`.
3. ⚠️ لا يوجد اختبار تزامن حقيقي (اتصالان متوازيان بقاعدة البيانات). التفاصيل في الدرس 6 والدرس 8. على فرع الـ forward صار هناك اختبار باتصالين حقيقيين (lock wait)، لكن ليس forwardين متوازيين فعلاً (الدرس 9).
