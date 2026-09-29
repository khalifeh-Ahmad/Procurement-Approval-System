# الدرس 8: Quality و CI

ما تثبته اختبارات MySQL، وما لا تثبته، وكيف يفحص GitHub Actions بيئة نظيفة، وما سيحتاجه الـ CD لاحقاً.

## 1. المشكلة الحقيقية

مطوّر جديد يضيف الـ forward بعد شهر. يريد أن يعرف، **قبل الـ merge**:
- هل كسر قاعدة موجودة (مثلاً صار الموظف يرى `quotation_revision`)؟
- هل الـ migration الجديد يعمل على قاعدة نظيفة؟
- هل الكود يعمل على جهاز غير جهازه، بدون `.env` الخاص به ولا الحزم المثبّتة محلياً؟

ونحتاج أن نعرف بصدق **ماذا لا تغطيه** الاختبارات، لأن "كل الاختبارات خضراء" تعني فقط "ما اختبرناه يعمل".

## 2. حل بسيط يبدو معقولاً لكنه يفشل

### اختبارات على SQLite in-memory (افتراضي Laravel)

- أسرع، وبلا إعداد.
- **الفشل:** SQLite لا يطبّق ما نعتمد عليه:
  - `CHECK` في migrations تُضاف فقط لـ `mysql` (`DB::getDriverName() === 'mysql'`)، فلا تُنفَّذ.
  - `storedAs` (generated column لـ `step`) وسلوك الـ enum والـ composite FK تختلف.
  - `SELECT … FOR UPDATE` لا معنى له في SQLite.
  - مقارنة `'57abc' = 57` تختلف.
- النتيجة: اختبارات خضراء، وإنتاج يتصرف بشكل مختلف. الـ backstops (الدرس 3) غير مُختبرة إطلاقاً.

### "يعمل على جهازي"

- **الفشل:** الـ migration يعتمد على جدول أنشأه المطوّر يدوياً. `composer.lock` قديم. `.env` فيه قيمة لم تُوثَّق. Pint لم يُشغَّل. كله يظهر في الإنتاج.

### اختبارات بـ mocks للـ actions وقاعدة البيانات

- **الفشل:** تثبت أن الكود "يستدعي" `lockForUpdate`، لا أن الـ transaction ترجع فعلاً، ولا أن الـ constraint يرفض.

## 3. التصميم المختار: خطوة بخطوة

### 3.1 الاختبارات: Feature tests على MySQL حقيقي

- **83 test، 789 assertion** (آخر تشغيل قبل commit `9560e3a`). كلها Feature tests. لا Unit tests (المجلد فارغ).
- `phpunit.xml`: `DB_CONNECTION=mysql`، `DB_DATABASE=procurement_test`، `SESSION_DRIVER=array`، `CACHE_STORE=array`، `BCRYPT_ROUNDS=4`.
- كل اختبار يمرّ عبر HTTP كاملاً (`postJson`، `actingAs`)، أي عبر الـ routes والـ middleware والـ validation والـ actions والـ resources الحقيقية.
- `assertApiError($response, $status, $code)` في `TestCase` يتحقق من الـ status و `code` معاً، فتغيير رمز خطأ يكسر الاختبار.

**التوزيع:**

| الملف | العدد | يغطي |
|---|---|---|
| `Auth/SessionAuthTest` | 9 | الدخول والخروج، الـ origin، الـ throttle، bearer tokens، 419 |
| `Requests/DraftTest` | 17 | إنشاء وتعديل المسودة، الملكية، الرؤية، 403 قبل الـ lookup، cache headers، CHECK الكمية |
| `Requests/SubmitTest` | 8 | الاكتمال، الـ submit المكرّر، الـ rollback، الـ audit |
| `Requests/EmployeeConfidentialityTest` | 5 | مجموعة مفاتيح الموظف بالضبط، لا quotations، تواريخ ISO-8601 UTC |
| `Audit/AuditBackstopTest` | 5 | `step` و `UNIQUE` مباشرة على MySQL |
| `Suppliers/SupplierTest` | 9 | CRUD، البحث، الأدوار، الـ snapshot بعد إعادة التسمية |
| `Quotations/QuotationTest` | 25 | الحالات، الـ revision، المال، العملة، الـ snapshot، الـ scoping، الـ lock، الـ rollback |
| `Quotations/QuotationBackstopTest` | 5 | CHECK و composite FK و RESTRICT مباشرة على MySQL |

**أنواع الأدلة** (تفصيلها في الدرس 6):
- **سلوك API:** request → status + code + body.
- **حالة القاعدة بعد الفشل:** "لم يتغيّر شيء": نفس الصفوف، نفس الـ revision، نفس `updated_at` (مع `travel(5)->seconds()` لكشف أي كتابة).
- **SQL assertions:** query log لترتيب الـ lock والكتابة.
- **Backstops:** `DB::table(...)->insert(...)` مباشر يتجاوز الكود، ويتوقع `QueryException`.
- **Simulations:** Eloquent events لحقن حذف أو فشل في لحظة محددة.

### 3.2 ما تثبته الاختبارات

- عقد الـ API: الـ status و الـ `code` و شكل الـ body لكل endpoint منفَّذ.
- ترتيب الأخطاء (401 → 403 → 404 → 422 → 409 → 422) في الحالات المختبرة.
- قواعد الحالة لكل status.
- السرّية: مجموعة مفاتيح الموظف **بالضبط**، في كل رد قراءة وكتابة.
- الـ atomicity: الفشل في منتصف الـ transaction لا يترك شيئاً.
- الـ constraints في MySQL 8.4 تعمل كما صُمِّمت.

### 3.3 ما لا تثبته الاختبارات (بصراحة)

1. **تزامن حقيقي.** `RefreshDatabase` مع MySQL يشغّل الـ migrations مرة واحدة، ثم **يلفّ كل اختبار في transaction** ويعمل rollback في النهاية. النتائج:
   - `DB::transaction` داخل الـ actions يصير **savepoint** داخل transaction الاختبار، لا transaction حقيقية.
   - لا شيء يُلتزَم (commit) فعلاً أبداً.
   - اتصال واحد، فالـ locks لا تتنافس مع أحد.
   - لذلك الـ lock والـ isolation **غير مختبرين تحت تنافس**.
2. **الـ CSRF middleware** معطّل في الاختبارات (الدرس 7). نختبر شكل 419 فقط.
3. **CORS و cookies حقيقية في browser**: لا E2E، ولا واجهة بعد.
4. **الأداء والـ indexes**: لا اختبار حِمل، ولا `EXPLAIN`.
5. **الـ migrations**: `down()` لا يُختبر، ولا الترحيل على بيانات موجودة.
6. **إعدادات الإنتاج**: `APP_ENV=production`، `APP_DEBUG=false`، `SESSION_SECURE_COOKIE` لا تُختبر. و `shouldBeStrict` مفعّل في الاختبارات ومعطّل في الإنتاج: الاختبارات تلتقط أي lazy loading، لكن في الإنتاج lazy loading غير مقصود لن يرمي exception، بل سيعمل بصمت.
7. **Coverage**: لا قياس (`coverage: none` في CI). لا نعرف نسبة الأسطر المغطاة، فقط السيناريوهات.
8. **الحالات المستقبلية**: PENDING_APPROVAL و APPROVED و REJECTED تُصنع بالـ factory (`requestIn()`)، لا عبر الـ API. والـ quotations عليها بـ `quotationOn()` الذي يتجاوز الـ actions والـ revision.
9. **إصدار واحد**: PHP 8.4 و MySQL 8.4 فقط، لا matrix.

### 3.4 CI: GitHub Actions في بيئة نظيفة

`.github/workflows/backend-ci.yml`:

```
on: push, pull_request
permissions: contents: read              ← least privilege: no writes, no packages, no deployments
concurrency: backend-ci-<ref>, cancel-in-progress  ← a new push cancels the old run on the same branch
job "Pint + PHPUnit (MySQL)", ubuntu-latest, timeout 15 min, working-directory: backend

services:
  mysql:8.4  (throwaway DB, CI-only password, random root password)
  health check: mysqladmin ping -h 127.0.0.1   ← over TCP, because the init server listens only on the socket

env: APP_ENV=testing, DB_* → 127.0.0.1:3306/procurement_test   ← config lives in the workflow, not in .env

steps:
  1. actions/checkout (persist-credentials: false)   ← the git token does not stay on disk
  2. setup-php 8.4 (mbstring, pdo_mysql, coverage none, composer v2)   ← minimum supported version (^8.4.1)
  3. composer install --prefer-dist                  ← from composer.lock exactly
  4. touch .env + generate APP_KEY into GITHUB_ENV   ← empty .env: everything comes from env; avoids a Dotenv warning
  5. vendor/bin/pint --test                           ← formatting fails the build, does not auto-fix
  6. php artisan migrate --force                      ← migrations run on an EMPTY database
  7. php artisan test
```

**ماذا تلتقط البيئة النظيفة:**
- migration يعتمد على شيء غير موجود في الـ repo.
- حزمة مثبّتة محلياً وغير موجودة في `composer.lock`.
- قيمة `.env` محلية غير موثّقة.
- ملف نسيت إضافته لـ git (الـ CI يرى الـ commit فقط).
- اختلاف تنسيق الكود.
- كود يحتاج PHP أحدث من الحد الأدنى المعلن.

**ملاحظة:** الخطوة 6 (migrate) منفصلة عن الاختبارات عمداً. `RefreshDatabase` كان سيشغّلها أيضاً، لكن الخطوة المنفصلة تجعل فشل الـ migration واضحاً في سجل الـ CI كخطوة مستقلة.

### 3.5 ما سيحتاجه الـ CD لاحقاً (غير موجود اليوم)

الـ CI يجيب "هل الكود سليم؟". الـ CD يجيب "كيف يصل للمستخدمين بأمان؟". قبل بنائه نحتاج قرارات:

1. **قرارات الـ deployment المفتوحة (العقد §6):** الدومينات، هل Next.js و API على نفس الـ site (شرط لـ cookie sessions)، subdomain أم path، هل Next.js SSR يستدعي الـ API، مخزن الـ session ومدته.
2. **البيئات:** staging و production على الأقل، وإعدادات منفصلة لكل منها.
3. **الأسرار:** `APP_KEY`، بيانات القاعدة، في secret manager أو GitHub Environments secrets. لا شيء في الـ repo. `APP_KEY` ثابت (تغييره يبطل الـ sessions والبيانات المشفّرة).
4. **إعدادات الإنتاج:** `APP_ENV=production`، `APP_DEBUG=false`، `SESSION_SECURE_COOKIE=true`، HTTPS، `SANCTUM_STATEFUL_DOMAINS` و `SESSION_DOMAIN` و `FRONTEND_URL` الحقيقية، `php artisan config:cache` و `route:cache`.
5. **الـ migrations:** `migrate --force` كخطوة مستقلة قبل تبديل الكود، بتصميم متوافق للخلف (expand/contract): إضافة column أولاً، ثم استخدامه، ثم حذف القديم في deploy لاحق. و backup قبل كل migration.
6. **لا seed في الإنتاج:** `DevUserSeeder` يرفض أصلاً. نحتاج قراراً لإنشاء المستخدمين الحقيقيين (خارج الـ MVP اليوم).
7. **حماية الفرع:** CI إلزامي قبل الـ merge إلى `main`، و review.
8. **Rollback:** إصدار سابق قابل للنشر بسرعة، مع مراعاة أن الـ migrations لا ترجع تلقائياً.
9. **المراقبة:** logs، وتنبيه على 500 (خصوصاً `QueryException` من الـ backstops، لأنها تعني bug في الكود)، و health check (`/up` موجود).
10. **صلاحيات الـ workflow:** الـ CD يحتاج صلاحيات أكثر من `contents: read`، فيجب أن يكون workflow منفصلاً ومقيّداً بـ environment وموافقة.

## 4. لماذا هذا الخيار، والبدائل

**لماذا MySQL في الاختبارات:** الـ backstops والـ locks جزء من التصميم، وليست تفاصيل تنفيذ. اختبارها على قاعدة أخرى لا يثبت شيئاً.
- **الـ tradeoff:** الاختبارات أبطأ، وتحتاج MySQL محلياً (`procurement_test`) وفي CI.

**البديل 1: SQLite للسرعة + MySQL في CI فقط.**
- الميزة: تشغيل محلي أسرع.
- العيب: الـ constraint tests يجب تخطّيها محلياً، وتظهر الأخطاء متأخرة. مع 83 اختباراً، السرعة ليست مشكلة بعد.

**البديل 2: `DatabaseMigrations` بدل `RefreshDatabase`.**
- يسمح بـ commits حقيقية، وبالتالي اختبارات تزامن حقيقية.
- العيب: migrate:fresh لكل اختبار، أبطأ بكثير.
- **اقتراح (غير منفَّذ):** مجموعة صغيرة منفصلة من اختبارات التزامن بـ `DatabaseMigrations` واتصالين، عند إضافة الـ forward.

**البديل 3: Docker Compose للـ CI بدل service container.**
- يطابق البيئة المحلية أكثر، لكنه إعداد إضافي. الـ service container كافٍ لقاعدة بيانات واحدة.

## 5. الملفات المسؤولة

- `.github/workflows/backend-ci.yml`
- `backend/phpunit.xml`
- `backend/tests/TestCase.php` (helpers: `employee()`، `procurement()`، `manager()`، `draftFor()`، `requestIn()`، `supplier()`، `quotationOn()`، `assertApiError()`، `allKeys()`)
- `backend/tests/Feature/**`
- `backend/database/factories/*` (للاختبارات فقط؛ تتجاوز الـ actions عمداً)
- `backend/composer.json` و `composer.lock` (PHP `^8.4.1`)
- `backend/README.md` (جدول خطوات CI والأوامر المحلية المقابلة)

## 6. ما تثبته الاختبارات، وما لم يُثبت (ملخص)

| مُثبت | غير مُثبت |
|---|---|
| عقد الـ API للـ endpoints المنفّذة | forward و approve و reject (غير منفّذة) |
| ترتيب الأخطاء في الحالات المختبرة | الـ CSRF middleware الفعلي |
| السرّية بمجموعة مفاتيح دقيقة | CORS و cookies في browser |
| الـ atomicity والـ rollback | تزامن حقيقي بين اتصالين |
| الـ constraints على MySQL 8.4 | الأداء، `down()` migrations، إعدادات الإنتاج |
| وجود الـ lock قبل الكتابة (quotations) | وجوده في `SubmitRequest` و `ReplaceDraft` (موجود في الكود، بلا اختبار) |

## 7. أسئلة لك

1. `RefreshDatabase` يلفّ كل اختبار في transaction. لماذا يعني هذا أن اختباراتنا لا تستطيع إثبات أن `lockForUpdate` يمنع الـ submit المزدوج؟
2. لماذا يعمل الـ CI بـ `.env` فارغ و `env:` في الـ workflow، بدل نسخ `.env.example`؟
3. اذكر ثلاثة أشياء يجب حسمها قبل كتابة أول workflow للـ CD.

<details>
<summary>إجابة مرجعية</summary>

1. كل الاختبار يعمل على اتصال واحد داخل transaction واحدة، و `DB::transaction` في الـ action يصير savepoint. لا يوجد اتصال ثانٍ يحاول أخذ نفس الـ lock، ولا commit حقيقي يراه أحد. فالاختبار يثبت المنطق (الحالة تُفحص، والثاني يحصل على 409 بالتتابع)، لا سلوك الـ lock تحت تنافس.
2. لأن كل إعداد يجب أن يكون صريحاً في مكان واحد مرئي في الـ review. نسخ `.env.example` كان سيُدخل قيماً مخصصة للتطوير المحلي (مثل `SESSION_DRIVER=database`) دون أن يلاحظها أحد، وقد يخفي اعتماداً على قيمة غير موثّقة. الـ `.env` الفارغ موجود فقط لإسكات تحذير Dotenv.
3. أمثلة: (أ) الدومينات و same-site بين Next.js والـ API (شرط الـ cookie sessions). (ب) إدارة الأسرار و `APP_KEY` لكل بيئة. (ج) استراتيجية الـ migrations (متوافقة للخلف، و backup، و rollback). وأيضاً: مخزن الـ session، وحماية الفرع، والمراقبة.

</details>
