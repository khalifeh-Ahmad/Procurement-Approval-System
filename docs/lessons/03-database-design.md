# الدرس 3: Database Design

لماذا يوجد كل جدول، والعلاقات، والـ constraints، والحالة الحالية مقابل الـ audit history، وما لم يُنفَّذ بعد.

## 1. المشكلة الحقيقية

بعد ستة أشهر، يسأل المدقّق المالي: "طلب اللابتوبات رقم 100: من قدّمه؟ متى؟ من وافق؟ وبأي سعر؟".

نحتاج قاعدة بيانات تجيب عن سؤالين مختلفين:
- **ما الحالة الآن؟** (سريع، لكل شاشة وكل قاعدة عمل)
- **كيف وصلنا إلى هنا؟** (تاريخ لا يُعدَّل، للتدقيق)

ونحتاج أن تبقى البيانات صحيحة **حتى لو كان في الكود bug**: لا quotation بعملة مختلفة عن الطلب، لا مبلغ سالب، لا قرارَين متناقضين.

## 2. حل بسيط يبدو معقولاً لكنه يفشل

**جدول واحد `requests`** فيه كل شيء:
- `status`، و `items` كـ JSON، و `quotations` كـ JSON، و `approved_by`، و `approved_at`، و `supplier_name` مأخوذ بـ join من جدول الموردين عند العرض.

**سيناريوهات الفشل:**

1. **التاريخ يضيع:** `status` يُكتب فوقه. لا تعرف متى صار SUBMITTED، ولا من قدّمه، إلا إن أضفت column لكل حدث (`submitted_at`, `submitted_by`, `forwarded_at`, …) وهذا ينمو بلا حدود.
2. **الماضي يتغيّر:** المورّد "Supplier B" يغيّر اسمه إلى "B Holdings". كل الطلبات القديمة تعرض الآن اسماً لم يكن موجوداً عندما اتُّخذ القرار.
3. **لا constraints على JSON:** quotation بـ `"total_amount": -50` أو بعملة USD على طلب EUR يُحفظ بلا اعتراض.
4. **floats للمال:** `0.1 + 0.2 = 0.30000000000000004`. مجموع العروض لا يطابق الفاتورة.
5. **قراران:** bug في الكود يكتب APPROVED ثم REJECTED. لا شيء في القاعدة يمنع ذلك.

## 3. التصميم المختار: جدول بجدول

### `users`

- `role` enum (`EMPLOYEE`, `PROCUREMENT`, `MANAGER`): دور واحد لكل مستخدم (D7). القيم تطابق `App\Enums\Role`.
- `email` unique.
- المستخدمون seeded للتطوير فقط، ولا يوجد endpoint لإدارتهم.

### `purchase_requests`: **الحالة الحالية**

| column | لماذا |
|---|---|
| `owner_id` FK → users, `RESTRICT` | الطلبات لا تُحذف (D10)، فلا يمكن حذف مالكها من تحتها |
| `title` (200)، `justification` (text)، `currency` (char 3) | **nullable**: المسودة يمكن أن تكون فارغة. الاكتمال يُفحص عند الـ submit |
| `status` enum، default DRAFT | الحالة الحالية، سريعة للفلترة |
| `quotation_revision` unsigned int، default 0 | عدّاد تغييرات الـ quotations (الدرس 5) |
| `timestamps` | `updated_at` يتحرك مع كل تغيير، بما فيه تغيير الـ quotations |

**Indexes:**
- `(owner_id, status)`: قائمة الموظف، مع فلتر الحالة.
- `(status)`: قائمة الـ staff (`status != DRAFT`) والفلترة.
- `UNIQUE(id, currency)`: ليس للبحث. هو **هدف الـ composite FK** من `quotations`. (`id` وحده unique أصلاً، فهذا الـ unique لا يقيّد شيئاً جديداً، لكن MySQL يحتاج index على الأعمدة المُشار إليها.)

### `requested_items`

- `purchase_request_id` FK، `RESTRICT`.
- `description` (500) و `quantity` **nullable**: عناصر المسودة يمكن أن تكون ناقصة.
- `CHECK (quantity IS NULL OR quantity >= 1)`: حتى في المسودة، الكمية إن وُجدت لا تكون صفراً أو سالبة.
- بلا timestamps: العناصر تُستبدل بالكامل مع كل PUT (الدرس 4).

### `audit_entries`: **التاريخ الذي لا يتغيّر**

| column | لماذا |
|---|---|
| `event` enum (5 أحداث) | ما حدث |
| `from_status` (nullable، لأن CREATED بلا حالة سابقة) و `to_status` | الانتقال بالضبط |
| `actor_id` FK → users، `RESTRICT` | من فعلها. المستخدم لا يُحذف طالما له تاريخ |
| `actor_role` enum | **snapshot** لدور الفاعل وقت الحدث. لو تغيّر دوره لاحقاً، التاريخ يبقى صحيحاً |
| `note` | نص آمن للموظف فقط (سبب الرفض أو تعليق الموافقة لاحقاً 📐) |
| `occurred_at` | وقت الحدث (`CREATED_AT` في الـ model، ولا `updated_at`) |
| `step` **stored generated column** | CREATED=0، SUBMITTED=1، FORWARDED=2، APPROVED=3، REJECTED=3 |
| `UNIQUE(purchase_request_id, step)` | **backstop** |

**فكرة `step`:** التطبيق لا يكتبه أبداً، MySQL يحسبه من `event`. و APPROVED و REJECTED يتشاركان الرقم 3 عمداً. النتيجة:
- لا يتكرر أي حدث لنفس الطلب (لا SUBMITTED مرتين).
- لا يمكن أن يملك طلب APPROVED **و** REJECTED معاً.

**ما لا يضمنه الـ backstop** (مكتوب صراحة في العقد §7):
- ترتيب الأحداث (يمكن تقنياً إدراج FORWARDED قبل SUBMITTED).
- تطابق `from_status`/`to_status` مع الحدث.
- تطابق التاريخ مع `purchase_requests.status`.

هذه تعتمد على الـ row lock والـ actions.

**عدم القابلية للتعديل:** `AuditEntry` يرمي `LogicException` في `updating` و `deleting`. هذا حماية على مستوى Eloquent فقط؛ `DB::table('audit_entries')->update(...)` المباشر لا يمرّ عليها. لا يوجد trigger أو صلاحيات DB تمنع ذلك (⚠️ يمكن التفكير فيها عند الـ deployment).

### `suppliers`

- `name` (200)، indexed للترتيب والبحث.
- `contact_details` text nullable.
- لا يوجد endpoint لحذف مورّد.

### `quotations`

| column | لماذا |
|---|---|
| `purchase_request_id` | الطلب |
| `supplier_id` FK → suppliers، `RESTRICT` | المورّد لا يُحذف طالما له عروض |
| `supplier_name` (200) | **snapshot** لاسم المورّد وقت اختياره |
| `total_amount` `DECIMAL(12,2)` | مال دقيق. أقصى قيمة 9,999,999,999.99 |
| `currency` char 3 | يجب أن تطابق عملة الطلب |
| `CHECK (total_amount > 0)` | لا مبلغ صفري أو سالب |
| composite FK `(purchase_request_id, currency)` → `purchase_requests(id, currency)`، RESTRICT on delete و update | **الزوج يجب أن يوجد** في الطلبات، أي عملة الـ quotation = عملة طلبه. ويغطي أيضاً الـ FK العادي للطلب |

**أثر جانبي مفيد للـ composite FK:** مع `restrictOnUpdate`، لا يمكن تغيير عملة طلب له quotations. (اليوم مستحيل من الـ API أصلاً، لأن الـ quotations موجودة فقط على SUBMITTED والعملة تُعدَّل فقط في DRAFT. لكن القاعدة تحمي حتى من SQL مباشر.) الاختبار: `test_database_refuses_changing_the_request_currency_under_existing_quotations`.

### جداول الإطار

- `sessions`: مخزن الـ session في `.env.example` (`SESSION_DRIVER=database`).
- `cache` و `jobs`: من Laravel الافتراضي، غير مستخدمة في منطق العمل.
- `personal_access_tokens`: أنشأه تثبيت Sanctum. **غير مستخدم**، ولا يُقبل أي token (الدرس 7).

### الحالة الحالية مقابل الـ audit history

| | `purchase_requests.status` | `audit_entries` |
|---|---|---|
| السؤال | "أين الطلب الآن؟" | "كيف وصل؟ من؟ متى؟" |
| يتغيّر؟ | نعم، مع كل انتقال | لا، insert فقط |
| يُستخدم لـ | قواعد العمل، الفلترة، الرؤية | الـ history في الرد، و `decision`، والتدقيق |
| مصدر الحقيقة لـ | القرار التالي | ما حدث |

**لماذا الاثنان وليس واحداً؟** يمكن حساب الحالة من آخر audit entry (event sourcing)، لكن كل استعلام قائمة وكل فحص تحت lock سيحتاج subquery. الـ column أبسط وأسرع. الثمن: يجب أن يبقى الاثنان متسقين، وهذا يضمنه أن كل انتقال يكتب الاثنين **في نفس الـ transaction**.

**`decision` في الرد** يُشتق اليوم من الـ audit entry (APPROVED/REJECTED) في الـ resources. لا يوجد column للقرار على الطلب.

### المخطط والتنفيذ: ما لم يُنفَّذ بعد 📐

تعليقات الـ migrations الحالية تذكر ما تتوقعه الـ slices القادمة (لم يُكتب منه شيء):

- على `purchase_requests`: `selected_quotation_id` و `recommendation_reason` (forward)، و `decision_note` (Manager slice).
- على `audit_entries`: `restricted_details` (JSON) لحفظ `forwarding_snapshot` في حدث FORWARDED.

⚠️ هذه نوايا مكتوبة في تعليقات، وليست تصميماً نهائياً. مثلاً `decision_note` قد لا يلزم لأن `note` في الـ audit entry يحمل النص نفسه. يُحسم هذا عند تصميم تلك الـ slices.

### كل الـ migrations إضافية

- Slice 2 أضاف `quotation_revision` و `UNIQUE(id, currency)` بـ `ALTER TABLE` في migration جديد، ولم يعدّل migration الـ Slice 1.
- السبب: الـ migration الذي شُغّل على أي بيئة لا يُعدَّل أبداً. التعديل عليه لن يصل للبيئات الموجودة.

## 4. لماذا هذا الخيار، والبدائل

**لماذا:**
- جداول منفصلة لكل مفهوم تسمح بـ constraints حقيقية (FK، CHECK، UNIQUE) لا يوفّرها JSON.
- الـ snapshots (`supplier_name`، `actor_role`) تحفظ الماضي كما كان.
- الـ backstops في القاعدة تلتقط bugs الكود بدلاً من أن تحفظ بيانات خاطئة بصمت.

**البديل 1: Event sourcing كامل** (الحالة = مجموع الأحداث).
- الميزة: تاريخ كامل لكل شيء، بما فيه تعديلات المسودة والـ quotations.
- العيب: تعقيد كبير (projections، إعادة بناء) لـ MVP بخمسة أحداث. والعقد يحدد صراحةً أن الـ audit خمسة أحداث فقط.

**البديل 2: CHECK constraint للعملة بدلاً من composite FK.**
- MySQL لا يسمح لـ CHECK بالإشارة لجدول آخر. البديل الوحيد trigger، وهو أصعب للاختبار والمراجعة.
- **الـ tradeoff:** composite FK يحتاج `UNIQUE(id, currency)` إضافياً على الطلبات (index إضافي صغير).

**البديل 3: `ON DELETE CASCADE` بدل `RESTRICT`.**
- CASCADE يعني أن حذف مورّد أو مستخدم يمحو تاريخاً. RESTRICT يجعل الحذف خطأً صريحاً.
- لا يوجد endpoint حذف أصلاً، فـ RESTRICT هنا حماية من العمليات اليدوية.

**الـ tradeoff العام:** CHECK constraints و generated columns تحتاج MySQL ≥ 8.0.16، فالاختبارات لا تعمل على SQLite. نقبل ذلك (الدرس 8).

## 5. الملفات المسؤولة

- `database/migrations/0001_01_01_000000_create_users_table.php` (users + sessions)
- `2026_09_28_100000_create_purchase_requests_table.php`
- `2026_09_28_100100_create_requested_items_table.php`
- `2026_09_28_100200_create_audit_entries_table.php`
- `2026_09_28_110000_create_suppliers_table.php`
- `2026_09_28_110100_add_quotation_revision_to_purchase_requests_table.php`
- `2026_09_28_110200_create_quotations_table.php`
- الـ models: `User`، `PurchaseRequest`، `RequestedItem`، `AuditEntry`، `Supplier`، `Quotation` (كلها `$guarded = ['*']` أو `$fillable` ضيّق: لا mass assignment من الـ input).

## 6. ما تثبته الاختبارات، وما لم يُثبت

**يثبت (مباشرة على MySQL، متجاوزاً الـ API):**
- `AuditBackstopTest`: رفض APPROVED+REJECTED بالترتيبين، رفض تكرار الحدث، قبول كل تاريخ شرعي مع قيم `step` الصحيحة، واستحالة كتابة `step` مباشرة.
- `QuotationBackstopTest`: رفض عملة مختلفة، رفض تغيير عملة الطلب تحت quotations، رفض 0 والسالب، رفض حذف مورّد له quotations.
- `test_quantity_check_constraint_is_enforced_by_mysql`.
- `test_audit_entries_cannot_be_updated_or_deleted` (على مستوى Eloquent).

**لم يُثبت:**
- دوال `down()` في الـ migrations لا تُختبر (لا rollback في CI).
- لا اختبار لـ migrations على بيانات موجودة (مثلاً إضافة `UNIQUE(id, currency)` على جدول كبير).
- لا اختبار أداء للـ indexes.
- الحماية من `UPDATE` مباشر على `audit_entries` غير موجودة على مستوى القاعدة.

## 7. أسئلة لك

1. لماذا `step` generated column بدل `UNIQUE(purchase_request_id, event)`؟ (تلميح: العقد v1.1 سحب الثاني.)
2. المورّد "Supplier B" غيّر اسمه. ماذا يعرض الطلب القديم، ولماذا هذا صحيح تجارياً؟
3. أعطِ مثالاً على bug في الكود يلتقطه الـ composite FK، ومثالاً آخر **لا** يلتقطه أي constraint حالياً.

<details>
<summary>إجابة مرجعية</summary>

1. `UNIQUE(request, event)` يمنع تكرار نفس الحدث، لكنه يسمح بـ APPROVED **و** REJECTED معاً لأنهما حدثان مختلفان. `step` يعطيهما نفس الرقم (3)، فالـ unique يمنع وجود الاثنين.
2. يعرض "Supplier B"، الاسم المحفوظ في `quotations.supplier_name`. القرار اتُّخذ على عرض من "Supplier B"، والتدقيق يجب أن يرى ما رآه صاحب القرار، لا الاسم الحالي.
3. يلتقطه: action تنسى `ensureCurrencyMatches` وتحفظ quotation بـ USD على طلب EUR، فيرفض MySQL الـ insert. لا يلتقطه: action تغيّر `status` إلى PENDING_APPROVAL دون كتابة audit FORWARDED، أو تكتب FORWARDED قبل SUBMITTED. هذه تعتمد على الكود والاختبارات فقط.

</details>
