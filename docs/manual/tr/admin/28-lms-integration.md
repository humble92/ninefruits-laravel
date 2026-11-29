# 28. LMS entegrasyonu

Menü: **LMS entegrasyonu > LMS platformları**, **Ders bağlantıları**, **Eşitleme günlükleri** (`LMS platformlarını, bağlantıları ve eşitlemeyi yönetme` yetkisi; varsayılan: Sistem Yöneticisi ve Öğrenci İşleri'nin yanı sıra Akademik İşler). Öğretim elemanları **Verdiğim dersler** altındaki ve şube ayrıntısındaki LMS bağlantılarını ve not girişi ekranındaki **Puanları LMS üzerinden yükle** düğmesini kullanır. Yükleme, not girişiyle aynı koşullara tabidir (öğretim elemanları not girişi aralığı içinde, personel `Notlar` yönetim kapsamı içinde).

Geliştirici ayrıntıları [LMS entegrasyon kılavuzunda](../../../lms-integration-guide.md) yer alır.

## Ne nereye gider

| SIS → LMS | Ne zaman |
|---|---|
| Şube (ders oluşturma) + öğretim elemanları | Şube **yayımlandığında** ve `lms:sync` ile |
| Onaylanmış ders kaydı → derse kayıt | Ders kaydında, bekleme listesinden kayda almada veya personel ders kaydında hemen |
| Bırakma veya dersten çekilme → kayıt silme | Hemen |
| Tam mutabakat | Her gün 02:30'da (`lms:reconcile`) |

| LMS → SIS | Ne zaman |
|---|---|
| Son puanlar (taslak) | Öğretim elemanı not girişi ekranında **Puanları LMS üzerinden yükle** düğmesine tıkladığında. Kaydetme ve gönderme öğretim elemanı tarafından yapılır |

Kesinleşmiş notlar LMS'e gönderilmez. Ders materyalleri, ödevler ve kısa sınavlar LMS'te bulunur.

## Platformlar

**LMS platformları** şu alanlara sahiptir.

- Kod, ad, sürücü, temel URL.
- Kimlik bilgileri: anahtar/değer. Şifrelenmiş olarak saklanır; düzenlemede boş bırakılırsa mevcut değerler korunur.
- Seçenekler: anahtar/değer. Sürücü ayarlarıdır.
- Etkin, sınıf listelerini eşitle, son puanları çek.

| Sürücü | Kimlik bilgileri | Zorunlu seçenekler |
|---|---|---|
| **Yok (yalnızca kayıt)** | Yok | Yok |
| **Moodle** | `token` (web hizmeti belirteci) | Yok (`category_id` ve diğerleri isteğe bağlı) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (RSA özel anahtarı, PEM), isteğe bağlı `key_id` | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Yok (`data_source_id` önerilir) |
| **Canvas LMS** | `token` (yönetici erişim belirteci) | Yok (`account_id` önerilir) |

- **Yok (yalnızca kayıt)**: hiçbir şey çağırmaz ve gönderilecek olanı kaydeder. Entegrasyondan önce akışı kontrol etmek veya tanıtım için kullanın. Demo verilerindeki `DEMO` platformu bunu kullanır.
- Diğer sürücüler ilgili LMS'in REST API'sini doğrudan çağırır. Dersler `{dönem}-{ders}-{şube}` koduyla oluşturulur. Kullanıcılar önce kurum e-postasıyla mevcut hesaplar arasında aranır ve yalnızca bulunamazsa oluşturulur.
- Her LMS'te yapılacak hazırlıklar (hizmet hesabı, yetkiler, belirteç verilmesi) ve seçeneklerin tam listesi [LMS entegrasyon kılavuzunun](../../../lms-integration-guide.md) 4. bölümündedir. Rol seçenekleri `role_student` gibi alt çizgiyle yazılır.
- **D2L Brightspace** özel anahtarla imzalayarak kimlik doğrular. `private_key` alanına PEM dosyasının içeriğini olduğu gibi yapıştırın. Tek satıra girse bile satır sonlarını sistem geri getirir. Uygulamayı Brightspace'e kaydederken JWKS URL olarak `https://{bu sistemin adresi}/lms/{platform kodu}/jwks.json` girin. Bu adres ancak platform kaydedildikten sonra açılır.
- **Etkin** açıldığında bundan sonra şube yayımlamaları ve ders kaydı değişiklikleri hemen aktarılır ve platform gece mutabakatına dahil edilir. Açmadan önce bir test ortamında tek bir şubeyle **Yeniden eşitle** işlemini denemeniz önerilir.

## Ders bağlantıları ve eşitleme günlükleri

- **Ders bağlantıları**: hangi şubenin hangi platform dersine (kimlik, URL) bağlı olduğu, durum (Beklemede/Bağlandı/Başarısız), son eşitleme ve hata. **Yeniden eşitle** şubeyi, öğretim elemanlarını ve sınıf listesini yeniden gönderir.
- **Eşitleme günlükleri**: adım başına sonuç ve mesaj (ders, üye ekleme ve çıkarma, puanları çekme, mutabakat). Bir hatanın nedenini burada arayın.
- Komutlar: `lms:sync {platform} --term={term}` (tam gönderim, `--dry-run`), `lms:reconcile` (mutabakat).

## Portal

- Platform ders bağlantısı, öğrenciler ve öğretim elemanları için ders ayrıntısında ve öğretim elemanının **Verdiğim dersler** listesinde gösterilir (yalnızca bağlı şubeler).
- Not girişi: platformda **Son puanları çek** açık ve şube bağlıysa **Puanları LMS üzerinden yükle** düğmesi görünür. Yalnızca puan sütununu doldurur ve kaydetmez.

## Sık sorulan sorular

- **Bir öğrenci LMS'te eksik.** Eşitlenebilmesi için öğrencinin bir hesabı (kullanıcı) olması gerekir. Hesabı yoksa davet edin ([bölüm 14](14-merge-and-invitations.md)); bir sonraki mutabakat onu ekler.
- **Bir eşitleme başarısız durumda kalıyor.** Eşitleme günlüğündeki mesajı okuyun.
  - `Credential [...] is missing` veya `Option [...] is missing` ise o kimlik bilgisini veya seçeneği girin.
  - `HTTP 401` veya `403` ise belirtecin süresi dolmuştur ya da yetki yetersizdir.
  - Değerleri düzelttikten sonra **Yeniden eşitle** işlemini yapın.
- **Öğrencinin ders kaydı iptal edildi ama Canvas'ta hâlâ duruyor.** Canvas varsayılan olarak kaydı "sonlandırır" (conclude) ve puanları saklar. Kaydı sonlandırılan öğrenciler ders listesinden çıkar. Kaydı tamamen silmek için `unenroll_task=delete` seçeneğini kullanın.
- **Platform değiştirdik.** Yeni platformu oluşturun ve eskisinin Etkin ayarını kapatın. Bağlantılar her platform için ayrı oluşturulur.
