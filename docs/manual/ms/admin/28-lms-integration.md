# 28. Integrasi LMS

Menu: **Integrasi LMS > Platform LMS**, **Pautan kursus**, **Log penyegerakan** (kebenaran `Urus platform LMS, pautan dan penyegerakan`; lalai: Pegawai Hal Ehwal Akademik, selain Pentadbir Sistem dan Pegawai Pendaftar). Pensyarah menggunakan pautan LMS di bawah **Pengajaran saya** dan dalam butiran seksyen, serta **Muatkan markah daripada LMS** pada skrin kemasukan gred. Pemuatan mengikut syarat yang sama seperti kemasukan gred (pensyarah dalam tempoh kemasukan gred, kakitangan dalam skop pengurusan `Gred` mereka).

Butiran untuk pembangun terdapat dalam [panduan integrasi LMS](../../../lms-integration-guide.md).

## Apa yang pergi ke mana

| SIS → LMS | Bila |
|---|---|
| Seksyen (penciptaan kursus) + pensyarah | Apabila seksyen **diterbitkan**, dan dengan `lms:sync` |
| Pendaftaran yang disahkan → pendaftaran dalam LMS | Serta-merta semasa pendaftaran kursus, kenaikan senarai menunggu atau pendaftaran oleh kakitangan |
| Gugur atau tarik diri → nyahdaftar | Serta-merta |
| Penyelarasan penuh | Setiap hari pada 02:30 (`lms:reconcile`) |

| LMS → SIS | Bila |
|---|---|
| Markah akhir (draf) | Apabila pensyarah mengklik **Muatkan markah daripada LMS** pada skrin kemasukan gred. Penyimpanan dan penghantaran dilakukan oleh pensyarah |

Gred muktamad tidak dihantar ke LMS. Bahan kursus, tugasan dan kuiz berada dalam LMS.

## Platform

**Platform LMS** mempunyai medan berikut.

- Kod, nama, pemacu, URL asas.
- Kelayakan akses: kunci/nilai. Disimpan dalam bentuk tersulit; jika dibiarkan kosong semasa suntingan, nilai sedia ada dikekalkan.
- Pilihan: kunci/nilai. Tetapan pemacu.
- Aktif, segerakkan senarai pelajar, tarik markah akhir.

| Pemacu | Kelayakan akses | Pilihan wajib |
|---|---|---|
| **Tiada (rekod sahaja)** | Tiada | Tiada |
| **Moodle** | `token` (token perkhidmatan web) | Tiada (`category_id` dan lain-lain adalah pilihan) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (PEM kunci persendirian RSA), `key_id` pilihan | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Tiada (`data_source_id` disyorkan) |
| **Canvas LMS** | `token` (token akses pentadbir) | Tiada (`account_id` disyorkan) |

- **Tiada (rekod sahaja)**: tidak memanggil apa-apa dan merekod apa yang akan dihantar. Gunakannya untuk menyemak aliran atau untuk demonstrasi sebelum integrasi. Platform `DEMO` dalam data demo menggunakannya.
- Pemacu lain memanggil REST API LMS berkenaan secara terus. Kursus dicipta dengan kod `{semester}-{kursus}-{seksyen}`. Pengguna dicari dahulu dalam akaun sedia ada melalui e-mel institusi, dan hanya dicipta jika tidak ditemui.
- Persediaan dalam setiap LMS (akaun perkhidmatan, kebenaran, pengeluaran token) dan senarai penuh pilihan terdapat dalam bahagian 4 [panduan integrasi LMS](../../../lms-integration-guide.md). Pilihan peranan ditulis dengan garis bawah, seperti `role_student`.
- **D2L Brightspace** mengesahkan diri dengan tandatangan menggunakan kunci persendirian. Tampal kandungan fail PEM ke dalam `private_key` sebagaimana adanya. Walaupun ia masuk dalam satu baris, sistem memulihkan pemisah barisnya. Semasa mendaftarkan aplikasi dalam Brightspace, masukkan `https://{alamat sistem ini}/lms/{kod platform}/jwks.json` sebagai URL JWKS. Alamat ini hanya boleh dibuka selepas platform disimpan.
- Menghidupkan **Aktif** menjadikan penerbitan seksyen dan perubahan pendaftaran mengalir serta-merta mulai saat itu dan memasukkan platform ke dalam penyelarasan setiap malam. Sebaiknya cuba **Segerakkan semula** dengan satu seksyen pada instans ujian dahulu sebelum menghidupkannya.

## Pautan kursus dan log penyegerakan

- **Pautan kursus**: seksyen mana dipautkan kepada kursus platform mana (id, URL), status (Menunggu/Dipautkan/Gagal), penyegerakan terakhir dan ralat. **Segerakkan semula** menolak seksyen, pensyarah dan senarai pelajar sekali lagi.
- **Log penyegerakan**: hasil dan mesej bagi setiap langkah (kursus, tambah dan buang ahli, tarik markah, penyelarasan). Lihat di sini untuk punca kegagalan.
- Arahan: `lms:sync {platform} --term={term}` (tolakan penuh, `--dry-run`), `lms:reconcile` (penyelarasan).

## Portal

- Pautan kursus platform dipaparkan dalam butiran kursus bagi pelajar dan pensyarah serta dalam senarai **Pengajaran saya** pensyarah (seksyen yang dipautkan sahaja).
- Kemasukan gred: apabila **Tarik markah akhir** dihidupkan bagi platform dan seksyen telah dipautkan, butang **Muatkan markah daripada LMS** muncul. Ia hanya mengisi lajur markah dan tidak menyimpan.

## Soalan lazim

- **Seorang pelajar tiada dalam LMS.** Pelajar memerlukan akaun (pengguna) untuk disegerakkan. Jika tiada, jemput mereka ([bab 14](14-merge-and-invitations.md)); penyelarasan seterusnya akan menambah mereka.
- **Penyegerakan kekal gagal.** Baca mesej dalam log penyegerakan.
  - Jika `Credential [...] is missing` atau `Option [...] is missing`, masukkan kelayakan akses atau pilihan tersebut.
  - Jika `HTTP 401` atau `403`, token telah luput atau kebenaran tidak mencukupi.
  - Selepas membetulkan nilai, **Segerakkan semula**.
- **Pendaftaran pelajar telah dibatalkan tetapi pelajar masih ada dalam Canvas.** Secara lalai Canvas "menamatkan" (conclude) pendaftaran dan menyimpan markah. Pelajar yang ditamatkan tidak lagi muncul dalam senarai kursus. Untuk memadamkannya sepenuhnya, gunakan pilihan `unenroll_task=delete`.
- **Kami telah menukar platform.** Cipta platform baharu dan matikan Aktif bagi platform lama. Pautan dicipta secara berasingan bagi setiap platform.
