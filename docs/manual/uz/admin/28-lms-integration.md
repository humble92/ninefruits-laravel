# 28. LMS integratsiyasi

Menyu: **LMS integratsiyasi > LMS platformalari**, **Kurs bogʻlanishlari**, **Sinxronlash jurnallari** (`LMS platformalari, bogʻlanishlar va sinxronlashni boshqarish` ruxsati; standart: Tizim administratori va Registratordan tashqari Oʻquv-uslubiy boshqarma). Oʻqituvchilar **Mening darslarim** va fan guruhi tafsilotlaridagi LMS havolalaridan hamda baho kiritish ekranidagi **Ballarni LMS dan yuklash** dan foydalanadi. Yuklash baho kiritish bilan bir xil shartlarga boʻysunadi (oʻqituvchilar baho kiritish muddati ichida, xodimlar oʻzlarining **Baholar** boshqaruv qamrovi doirasida).

Dasturchilar uchun tafsilotlar [LMS integratsiyasi qoʻllanmasi](../../../lms-integration-guide.md) da.

## Nima qayerga uzatiladi

| SIS → LMS | Qachon |
|---|---|
| Fan guruhi (kurs yaratish) + oʻqituvchilar | Fan guruhi **eʼlon qilinganda** va `lms:sync` bilan |
| Tasdiqlangan fanga yozilish → kursga yozish | Fanga yozilish, kutish roʻyxatidan oʻtkazish yoki xodim tomonidan fanga yozishda darhol |
| Fandan chiqish yoki voz kechish → kursdan chiqarish | Darhol |
| Toʻliq solishtirish | Har kuni soat 02:30 da (`lms:reconcile`) |

| LMS → SIS | Qachon |
|---|---|
| Yakuniy ballar (qoralama) | Oʻqituvchi baho kiritish ekranida **Ballarni LMS dan yuklash** tugmasini bosganda. Saqlash va topshirishni oʻqituvchi bajaradi |

Yakunlangan baholar LMS ga yuborilmaydi. Kurs materiallari, topshiriqlar va testlar LMS da joylashadi.

## Platformalar

**LMS platformalari** quyidagi maydonlarga ega.

- Kod, nomi, drayver, asosiy URL.
- Kirish maʼlumotlari: kalit/qiymat. Shifrlangan holda saqlanadi; tahrirlashda boʻsh qoldirilsa, avvalgi qiymatlar saqlanib qoladi.
- Sozlamalar: kalit/qiymat. Drayver sozlamalari.
- Faol, talabalar roʻyxatini sinxronlash, yakuniy ballarni olish.

| Drayver | Kirish maʼlumotlari | Majburiy sozlamalar |
|---|---|---|
| **Yoʻq (faqat qayd etadi)** | Yoʻq | Yoʻq |
| **Moodle** | `token` (veb-xizmat tokeni) | Yoʻq (`category_id` va boshqalar ixtiyoriy) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (RSA maxfiy kalitining PEM fayli), ixtiyoriy `key_id` | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Yoʻq (`data_source_id` tavsiya etiladi) |
| **Canvas LMS** | `token` (administratorning kirish tokeni) | Yoʻq (`account_id` tavsiya etiladi) |

- **Yoʻq (faqat qayd etadi)**: hech narsani chaqirmaydi va nima yuborilishi kerakligini qayd etadi. Integratsiyadan oldin jarayonni tekshirish yoki namoyish uchun foydalaning. Demo maʼlumotlardagi `DEMO` platformasi undan foydalanadi.
- Boshqa drayverlar tegishli LMS ning REST API sini bevosita chaqiradi. Kurslar `{semestr}-{fan}-{guruh}` kodi bilan yaratiladi. Foydalanuvchilar avval muassasa elektron pochtasi orqali mavjud hisoblar orasidan qidiriladi va topilmasagina yaratiladi.
- Har bir LMS da qilinadigan tayyorgarlik (xizmat hisobi, ruxsatlar, token berish) va sozlamalarning toʻliq roʻyxati [LMS integratsiyasi qoʻllanmasi](../../../lms-integration-guide.md) ning 4-boʻlimida. Rol sozlamalari `role_student` kabi pastki chiziq bilan yoziladi.
- **D2L Brightspace** maxfiy kalit bilan imzolab autentifikatsiyadan oʻtadi. `private_key` ga PEM fayl mazmunini oʻzgartirmasdan joylashtiring. Bitta qatorga tushib qolsa ham, qator uzilishlarini tizim tiklaydi. Brightspace da ilovani roʻyxatdan oʻtkazishda JWKS URL sifatida `https://{ushbu tizim manzili}/lms/{platforma kodi}/jwks.json` ni kiriting. Bu manzil platforma saqlangandan keyingina ochiladi.
- **Faol** yoqilsa, shundan boshlab fan guruhlarini eʼlon qilish va fanlarga yozilishdagi oʻzgarishlar darhol uzatiladi va platforma tungi solishtirishga kiritiladi. Yoqishdan oldin sinov nusxasida bitta fan guruhi bilan **Qayta sinxronlash** ni sinab koʻrish tavsiya etiladi.

## Kurs bogʻlanishlari va sinxronlash jurnallari

- **Kurs bogʻlanishlari**: qaysi fan guruhi qaysi platforma kursiga bogʻlangani (ID, URL), holat (Kutilmoqda/Bogʻlangan/Muvaffaqiyatsiz), oxirgi sinxronlash va xato. **Qayta sinxronlash** fan guruhi, oʻqituvchilar va talabalar roʻyxatini qaytadan yuboradi.
- **Sinxronlash jurnallari**: har bir qadam (kurs, aʼzo qoʻshish va olib tashlash, ballarni olish, solishtirish) boʻyicha natija va xabar. Muvaffaqiyatsizlik sababini shu yerdan qidiring.
- Buyruqlar: `lms:sync {platform} --term={term}` (toʻliq yuborish, `--dry-run`), `lms:reconcile` (solishtirish).

## Portal

- Platforma kursi havolasi talabalar va oʻqituvchilar uchun fan tafsilotlarida hamda oʻqituvchining **Mening darslarim** roʻyxatida (faqat bogʻlangan fan guruhlari) koʻrsatiladi.
- Baho kiritish: platformada **Yakuniy ballarni olish** yoqilgan va fan guruhi bogʻlangan boʻlsa, **Ballarni LMS dan yuklash** tugmasi paydo boʻladi. U faqat ball ustunini toʻldiradi va saqlamaydi.

## Koʻp beriladigan savollar

- **LMS da talaba yoʻq.** Talaba sinxronlanishi uchun uning hisobi (foydalanuvchisi) boʻlishi kerak. Hisobi boʻlmasa, uni taklif qiling ([14-bob](14-merge-and-invitations.md)); keyingi solishtirish uni qoʻshadi.
- **Sinxronlash muvaffaqiyatsizligicha qolmoqda.** Sinxronlash jurnalidagi xabarni oʻqing.
  - `Credential [...] is missing` yoki `Option [...] is missing` boʻlsa, oʻsha kirish maʼlumotini yoki sozlamani kiriting.
  - `HTTP 401`·`403` boʻlsa, token muddati oʻtgan yoki ruxsat yetarli emas.
  - Qiymatlarni tuzatgach, **Qayta sinxronlash**.
- **Talabaning fanga yozilishi bekor qilindi, lekin u Canvas da qolgan.** Canvas sukut boʻyicha yozilishni "yakunlaydi" (conclude) va ballarni saqlab qoladi. Yozilishi yakunlangan talabalar kurs roʻyxatidan chiqadi. Butunlay oʻchirish uchun `unenroll_task=delete` sozlamasidan foydalaning.
- **Platformani almashtirdik.** Yangi platformani yarating va eskisining Faol sozlamasini oʻchiring. Bogʻlanishlar har bir platforma uchun alohida yaratiladi.
