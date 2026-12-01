# صفحة تفاصيل الدفع (أدمن) — النسخة المصرية

كل الطلبات **GET** وتحتاج توكن الأدمن:

```
Authorization: Bearer <admin token>
Accept: application/json
```

الرابط الأساسي: `https://nartaqi.net/nartaqi-eg/public/api/admin/payments`

كل ضغطة "ادفع" من الطالب تسجَّل كمحاولة دفع (فواتيرك). الصفحة تجمع المحاولات وتربطها بالطالب والدورة والاشتراك والتحويل البنكي.
لا يوجد أي تغيير في طلبات الطالب.

## حالة المحاولة الواحدة — `status_group`

| القيمة | `status_label` | المعنى |
|---|---|---|
| `paid` | تم الدفع | الدفع نجح |
| `pending` | جاري الدفع الآن | بدأ الدفع منذ أقل من 30 دقيقة ولم تصل نتيجة بعد |
| `abandoned` | دخل ولم يكمل الدفع | بدأ الدفع منذ أكثر من 30 دقيقة ولم يكمله (أغلق الصفحة مثلاً) |
| `failed` | فشل الدفع | البوابة رفضت أو انتهت الفاتورة أو أُلغيت (`status` فيه قيمة البوابة الأصلية: failed / expired / canceled …) |
| `refunded` | تم استرداد المبلغ | |

`failure_reason`: سبب الفشل كما أرسلته بوابة الدفع (مثل `Insufficient funds`، `Do not honor`، `Card expired`). إن لم ترسل البوابة سبباً يظهر وصف حالتها (مثل `expired`) أو `null`.
ردود البوابة الكاملة موجودة في `transactionDetails` ← `gateway_responses`.

## حالة الطالب في الدورة — `category` (في `students`)

| القيمة | `category_label` | المعنى |
|---|---|---|
| `paid` | دفع | دفع (من أول مرة أو بعد محاولات — انظر `attempts` و `retried`) |
| `failed` | حاول وفشل الدفع | لم يدفع، وعنده محاولة فاشلة واحدة على الأقل |
| `abandoned` | دخل ولم يكمل الدفع | لم يدفع، وكل محاولاته لم تكتمل |
| `in_progress` | جاري الدفع الآن | لم يدفع، وآخر محاولة منذ أقل من 30 دقيقة |
| `refunded` | تم استرداد المبلغ | |

ملاحظات:
- التواريخ بصيغة ISO بتوقيت UTC (مثل `2026-12-01T05:30:34.000000Z`).
- المبالغ أرقام، والعملة في `currency` لكل محاولة.
- شراء السلة (`type: "cart"`) ليس له دورة: `round` يكون `null`.
- `paid_not_enrolled: true` معناها: دفع ولكن **ليس مشتركاً** في الدورة — تحتاج مراجعة.

---

## 1) الأرقام العامة — `summary`

```
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/summary
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/summary?from=2026-11-01&to=2026-11-30&round_id=600
```

| باراميتر | اختياري | الوصف |
|---|---|---|
| `from`, `to` | ✓ | من/إلى تاريخ (Y-m-d) |
| `round_id` | ✓ | دورة معينة |

| الحقل | الوصف |
|---|---|
| `online.attempts` | عدد كل محاولات الدفع |
| `online.by_status` | عدد المحاولات لكل حالة |
| `online.students_attempted` | عدد الطلاب الذين حاولوا الدفع |
| `online.students_paid` / `students_never_paid` | دفعوا / لم يدفعوا أبداً |
| `online.students_paid_after_retry` | دفعوا بعد محاولة فاشلة أو غير مكتملة |
| `online.conversion_rate` | نسبة من دفع من الذين حاولوا (%) |
| `online.revenue` | الإيراد لكل عملة |
| `online.paid_not_enrolled` | عدد من دفع ولم يُسجَّل في الدورة |
| `online.top_failure_reasons` | أكثر أسباب الفشل تكراراً |
| `online.by_round` | المحاولات والمدفوع والإيراد لكل دورة (أعلى 15) |
| `bank_transfers` | التحويلات البنكية: قيد المراجعة / مقبولة / مرفوضة / مبلغ المقبول |

```json
{
    "statusCode": 200,
    "status": "success",
    "message": {
        "online": {
            "attempts": 13,
            "by_status": {
                "paid": 4,
                "pending": 1,
                "abandoned": 2,
                "failed": 6,
                "refunded": 0
            },
            "students_attempted": 9,
            "students_paid": 4,
            "students_never_paid": 5,
            "students_paid_after_retry": 1,
            "conversion_rate": 44.4,
            "revenue": [
                {
                    "currency": "EGP",
                    "amount": 1350,
                    "payments": 4
                }
            ],
            "paid_not_enrolled": 1,
            "top_failure_reasons": [
                {
                    "reason": "expired",
                    "count": 1
                },
                {
                    "reason": "لم توضح بوابة الدفع السبب",
                    "count": 1
                },
                {
                    "reason": "unpaid",
                    "count": 1
                },
                {
                    "reason": "Card expired",
                    "count": 1
                },
                {
                    "reason": "Do not honor",
                    "count": 1
                },
                {
                    "reason": "Insufficient funds",
                    "count": 1
                }
            ],
            "by_round": [
                {
                    "round_id": 600,
                    "round_name": "دورة القدرات",
                    "attempts": 7,
                    "paid": 1,
                    "revenue": 300
                },
                {
                    "round_id": 601,
                    "round_name": "دورة التحصيلي",
                    "attempts": 5,
                    "paid": 2,
                    "revenue": 600
                }
            ]
        },
        "bank_transfers": {
            "pending": 1,
            "approved": 1,
            "rejected": 0,
            "approved_amount": 300
        },
        "abandon_after_minutes": 30
    }
}
```

---

## 2) كل محاولات الدفع — `transactions`

```
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?status=failed&per_page=20&page=1
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?search=551234503   ← جزء من الرقم أو الاسم أو رقم الفاتورة
```

| باراميتر | اختياري | الوصف |
|---|---|---|
| `status` | ✓ | `paid` / `pending` / `abandoned` / `failed` / `refunded` |
| `round_id`, `student_id` | ✓ | |
| `type` | ✓ | `single` (دورة) / `cart` (سلة) |
| `coupon_code` | ✓ | |
| `search` | ✓ | اسم الطالب أو رقمه أو رقم الفاتورة |
| `from`, `to` | ✓ | |
| `per_page`, `page` | ✓ | الافتراضي 20 (حد أقصى 100) |

| الحقل | الوصف |
|---|---|
| `invoice_id` | رقم الفاتورة في فواتيرك |
| `status` | الحالة كما سجلتها البوابة |
| `status_group`, `status_label` | الحالة الموحدة (الجدول أعلاه) |
| `failure_reason` | سبب الفشل من البوابة |
| `gateway_payment_method` | وسيلة الدفع التي جربها (Visa / MADA / Apple Pay …) إن عُرفت |
| `coupon_code` | الكوبون المستخدم |
| `attempt_number` / `attempts_total` | رقم هذه المحاولة من محاولات الطالب لنفس الدورة (مثلاً 3 من 3) |
| `enrolled` | هل الطالب مشترك في الدورة |
| `paid_not_enrolled` | دفع ولم يُسجَّل |

الرد مقسّم صفحات (`data` + `current_page` + `last_page` + `total` …):

```json
{
    "statusCode": 200,
    "status": "success",
    "message": {
        "current_page": 1,
        "data": [
            {
                "id": 13,
                "invoice_id": "8013",
                "student": {
                    "id": 9,
                    "name": "تركي سالم العنزي",
                    "phone": "966551234509"
                },
                "round": {
                    "id": 601,
                    "name": "دورة التحصيلي"
                },
                "type": "single",
                "amount": 300,
                "currency": "EGP",
                "status": "expired",
                "status_group": "failed",
                "status_label": "فشل الدفع",
                "failure_reason": "expired",
                "gateway": "Fawaterak",
                "gateway_payment_method": null,
                "coupon_code": null,
                "attempt_number": 1,
                "attempts_total": 1,
                "enrolled": false,
                "paid_not_enrolled": false,
                "created_at": "2026-12-01T10:10:34.000000Z",
                "updated_at": "2026-12-01T10:11:34.000000Z"
            },
            {
                "id": 12,
                "invoice_id": "8012",
                "student": {
                    "id": 8,
                    "name": "لمى يوسف الغامدي",
                    "phone": "966551234508"
                },
                "round": {
                    "id": 600,
                    "name": "دورة القدرات"
                },
                "type": "single",
                "amount": 300,
                "currency": "EGP",
                "status": "failed",
                "status_group": "failed",
                "status_label": "فشل الدفع",
                "failure_reason": null,
                "gateway": "Fawaterak",
                "gateway_payment_method": null,
                "coupon_code": null,
                "attempt_number": 1,
                "attempts_total": 1,
                "enrolled": false,
                "paid_not_enrolled": false,
                "created_at": "2026-12-01T10:00:34.000000Z",
                "updated_at": "2026-12-01T10:01:34.000000Z"
            }
        ],
        "first_page_url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=1",
        "from": 1,
        "last_page": 3,
        "last_page_url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=3",
        "links": [
            {
                "url": null,
                "label": "&laquo; Previous",
                "active": false
            },
            {
                "url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=1",
                "label": "1",
                "active": true
            },
            {
                "url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=2",
                "label": "2",
                "active": false
            },
            {
                "url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=3",
                "label": "3",
                "active": false
            },
            {
                "url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=2",
                "label": "Next &raquo;",
                "active": false
            }
        ],
        "next_page_url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions?page=2",
        "path": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactions",
        "per_page": 2,
        "prev_page_url": null,
        "to": 2,
        "total": 6
    }
}
```

---

## 3) الطلاب (صف لكل طالب في كل دورة) — `students`

```
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students?category=abandoned            ← دخل ولم يكمل
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students?category=paid                 ← دفع
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students?category=failed&min_attempts=2 ← حاول أكثر من مرة والدفع يفشل
```

| باراميتر | اختياري | الوصف |
|---|---|---|
| `category` | ✓ | `paid` / `failed` / `abandoned` / `in_progress` / `refunded` |
| `min_attempts` | ✓ | أقل عدد محاولات |
| `round_id`, `student_id`, `search`, `from`, `to` | ✓ | |
| `per_page`, `page` | ✓ | |

| الحقل | الوصف |
|---|---|
| `attempts` | عدد المحاولات |
| `paid_count`, `failed_count`, `not_finished_count` | كم مرة دفع / فشل / لم يكمل |
| `retried` | حاول أكثر من مرة |
| `first_attempt_at`, `last_attempt_at`, `paid_at` | أول محاولة / آخر محاولة / وقت الدفع |
| `paid_amount`, `currency` | |
| `last_status`, `last_failure_reason`, `last_coupon_code` | من آخر محاولة |
| `enrolled`, `paid_not_enrolled` | |
| `bank_transfer_status` | حالة تحويل بنكي لنفس الدورة إن وجد (`pending` / `approved` / `rejected`) — مثلاً فشل أونلاين ثم حوّل |

```json
{
    "statusCode": 200,
    "status": "success",
    "message": {
        "current_page": 1,
        "data": [
            {
                "student": {
                    "id": 4,
                    "name": "نورة سعد الدوسري",
                    "phone": "966551234504"
                },
                "round": {
                    "id": 601,
                    "name": "دورة التحصيلي"
                },
                "type": "single",
                "category": "paid",
                "category_label": "دفع",
                "attempts": 3,
                "paid_count": 1,
                "failed_count": 1,
                "not_finished_count": 1,
                "retried": true,
                "first_attempt_at": "2026-12-01T05:30:34.000000Z",
                "last_attempt_at": "2026-12-01T08:50:34.000000Z",
                "paid_at": "2026-12-01T08:51:34.000000Z",
                "paid_amount": 300,
                "currency": "EGP",
                "last_status": "paid",
                "last_failure_reason": null,
                "last_coupon_code": null,
                "enrolled": true,
                "paid_not_enrolled": false,
                "bank_transfer_status": null
            },
            {
                "student": {
                    "id": 3,
                    "name": "عبدالله فهد الشمري",
                    "phone": "966551234503"
                },
                "round": {
                    "id": 600,
                    "name": "دورة القدرات"
                },
                "type": "single",
                "category": "failed",
                "category_label": "حاول وفشل الدفع",
                "attempts": 3,
                "paid_count": 0,
                "failed_count": 3,
                "not_finished_count": 0,
                "retried": true,
                "first_attempt_at": "2026-12-01T00:30:34.000000Z",
                "last_attempt_at": "2026-12-01T03:50:34.000000Z",
                "paid_at": null,
                "paid_amount": 0,
                "currency": "EGP",
                "last_status": "failed",
                "last_failure_reason": "Card expired",
                "last_coupon_code": null,
                "enrolled": false,
                "paid_not_enrolled": false,
                "bank_transfer_status": null
            }
        ],
        "first_page_url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students?page=1",
        "from": 1,
        "last_page": 1,
        "last_page_url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students?page=1",
        "links": [
            {
                "url": null,
                "label": "&laquo; Previous",
                "active": false
            },
            {
                "url": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students?page=1",
                "label": "1",
                "active": true
            },
            {
                "url": null,
                "label": "Next &raquo;",
                "active": false
            }
        ],
        "next_page_url": null,
        "path": "https://nartaqi.net/nartaqi-eg/public/api/admin/payments/students",
        "per_page": 2,
        "prev_page_url": null,
        "to": 2,
        "total": 2
    }
}
```

---

## 4) تفاصيل طالب — `studentDetails`

```
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/studentDetails?student_id=4
```

يرجع: بيانات الطالب، الإجماليات، كل محاولات الدفع (نفس شكل `transactions`)، تحويلاته البنكية، واشتراكاته.
`subscriptions[].source`: `online_payment` (اشترك بالدفع أونلاين) أو `admin_or_free_or_transfer` (أضافه الأدمن / دورة مجانية / تحويل بنكي).

```json
{
    "statusCode": 200,
    "status": "success",
    "message": {
        "student": {
            "id": 4,
            "name": "نورة سعد الدوسري",
            "phone": "966551234504"
        },
        "totals": {
            "attempts": 3,
            "paid": 1,
            "failed": 1,
            "not_finished": 1
        },
        "transactions": [
            {
                "id": 8,
                "invoice_id": "8008",
                "student": {
                    "id": 4,
                    "name": "نورة سعد الدوسري",
                    "phone": "966551234504"
                },
                "round": {
                    "id": 601,
                    "name": "دورة التحصيلي"
                },
                "type": "single",
                "amount": 300,
                "currency": "EGP",
                "status": "paid",
                "status_group": "paid",
                "status_label": "تم الدفع",
                "failure_reason": null,
                "gateway": "Fawaterak",
                "gateway_payment_method": "Apple Pay",
                "coupon_code": null,
                "attempt_number": 3,
                "attempts_total": 3,
                "enrolled": true,
                "paid_not_enrolled": false,
                "created_at": "2026-12-01T08:50:34.000000Z",
                "updated_at": "2026-12-01T08:51:34.000000Z"
            },
            {
                "id": 7,
                "invoice_id": "8007",
                "student": {
                    "id": 4,
                    "name": "نورة سعد الدوسري",
                    "phone": "966551234504"
                },
                "round": {
                    "id": 601,
                    "name": "دورة التحصيلي"
                },
                "type": "single",
                "amount": 300,
                "currency": "EGP",
                "status": "pending",
                "status_group": "abandoned",
                "status_label": "دخل ولم يكمل الدفع",
                "failure_reason": null,
                "gateway": "Fawaterak",
                "gateway_payment_method": null,
                "coupon_code": null,
                "attempt_number": 2,
                "attempts_total": 3,
                "enrolled": true,
                "paid_not_enrolled": false,
                "created_at": "2026-12-01T07:10:34.000000Z",
                "updated_at": "2026-12-01T07:11:34.000000Z"
            },
            {
                "id": 6,
                "invoice_id": "8006",
                "student": {
                    "id": 4,
                    "name": "نورة سعد الدوسري",
                    "phone": "966551234504"
                },
                "round": {
                    "id": 601,
                    "name": "دورة التحصيلي"
                },
                "type": "single",
                "amount": 300,
                "currency": "EGP",
                "status": "failed",
                "status_group": "failed",
                "status_label": "فشل الدفع",
                "failure_reason": "unpaid",
                "gateway": "Fawaterak",
                "gateway_payment_method": null,
                "coupon_code": null,
                "attempt_number": 1,
                "attempts_total": 3,
                "enrolled": true,
                "paid_not_enrolled": false,
                "created_at": "2026-12-01T05:30:34.000000Z",
                "updated_at": "2026-12-01T05:31:34.000000Z"
            }
        ],
        "bank_transfers": [],
        "subscriptions": [
            {
                "id": 2,
                "round": {
                    "id": 601,
                    "name": "دورة التحصيلي"
                },
                "status": "active",
                "end_date": "2027-12-01",
                "payment_id": "8008",
                "source": "online_payment",
                "created_at": "2026-12-01T08:51:34.000000Z"
            }
        ]
    }
}
```

---

## 5) تفاصيل محاولة دفع — `transactionDetails`

```
GET https://nartaqi.net/nartaqi-eg/public/api/admin/payments/transactionDetails?id=5
```

| الحقل | الوصف |
|---|---|
| `transaction` | نفس شكل `transactions` + `pay_load` + `invoice_url` (رابط الفاتورة في فواتيرك) |
| `gateway_responses` | ردود بوابة الدفع كما وصلت، الأحدث أولاً: `failed_redirect`، `payment_failed`، `webhook_update`، `payment_callback`، `invoice_created` |
| `other_attempts` | باقي محاولات الطالب لنفس الدورة وسبب فشل كل منها |
| `subscription` | اشتراك الطالب في الدورة (أو `null`) |

```json
{
    "statusCode": 200,
    "status": "success",
    "message": {
        "transaction": {
            "id": 5,
            "invoice_id": "8005",
            "student": {
                "id": 3,
                "name": "عبدالله فهد الشمري",
                "phone": "966551234503"
            },
            "round": {
                "id": 600,
                "name": "دورة القدرات"
            },
            "type": "single",
            "amount": 300,
            "currency": "EGP",
            "status": "failed",
            "status_group": "failed",
            "status_label": "فشل الدفع",
            "failure_reason": "Card expired",
            "gateway": "Fawaterak",
            "gateway_payment_method": null,
            "coupon_code": null,
            "attempt_number": 3,
            "attempts_total": 3,
            "enrolled": false,
            "paid_not_enrolled": false,
            "created_at": "2026-12-01T03:50:34.000000Z",
            "updated_at": "2026-12-01T03:51:34.000000Z",
            "pay_load": {
                "student_id": 3,
                "round_id": 600,
                "coupon_code": null
            },
            "invoice_url": "https://app.fawaterk.com/invoice/k5"
        },
        "gateway_responses": {
            "failed_redirect": {
                "invoice_id": "8005",
                "error": "Card expired"
            },
            "payment_failed": {
                "status": "success",
                "data": {
                    "status_text": "unpaid"
                }
            },
            "invoice_created": {
                "status": "success",
                "data": {
                    "invoice_id": 5,
                    "invoice_key": "k5",
                    "url": "https://app.fawaterk.com/invoice/k5"
                }
            }
        },
        "other_attempts": [
            {
                "id": 4,
                "invoice_id": "8004",
                "amount": 300,
                "status": "failed",
                "status_group": "failed",
                "status_label": "فشل الدفع",
                "failure_reason": "Do not honor",
                "created_at": "2026-12-01T02:10:34.000000Z"
            },
            {
                "id": 3,
                "invoice_id": "8003",
                "amount": 300,
                "status": "failed",
                "status_group": "failed",
                "status_label": "فشل الدفع",
                "failure_reason": "Insufficient funds",
                "created_at": "2026-12-01T00:30:34.000000Z"
            }
        ],
        "subscription": null
    }
}
```
