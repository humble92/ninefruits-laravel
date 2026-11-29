# 28. Integrasyon ng LMS

Menu: **Integrasyon ng LMS > Mga platform ng LMS**, **Mga link ng asignatura**, **Mga log ng sync** (pahintulot na `Pamahalaan ang mga platform, link at pag-sync ng LMS`; default: Academic Affairs, bukod sa Administrator ng Sistema at Registrar). Ginagamit ng mga instruktor ang mga link ng LMS sa ilalim ng **Aking pagtuturo** at sa detalye ng seksiyon, at ang **Kunin ang mga iskor mula sa LMS** sa screen ng pagpasok ng marka. Sumusunod ang pagkuha sa parehong mga kondisyon ng pagpasok ng marka (mga instruktor sa loob ng takdang panahon ng pagpasok ng marka, mga kawani sa loob ng kanilang saklaw sa pamamahala ng `Mga marka`).

Nasa [gabay sa integrasyon ng LMS](../../../lms-integration-guide.md) ang mga detalye para sa developer.

## Ano ang napupunta saan

| SIS → LMS | Kailan |
|---|---|
| Seksiyon (paggawa ng course) + mga instruktor | Kapag **Nakalathala** na ang seksiyon, at gamit ang `lms:sync` |
| Kumpirmadong pagpapatala → enrollment | Agad sa pagpapatala, pag-akyat mula sa waitlist o pagpapatala ng kawani |
| Pag-drop o pag-withdraw → pag-unenroll | Agad |
| Buong reconcile | Araw-araw nang 02:30 (`lms:reconcile`) |

| LMS → SIS | Kailan |
|---|---|
| Mga pinal na iskor (draft) | Kapag kini-click ng instruktor ang **Kunin ang mga iskor mula sa LMS** sa screen ng pagpasok ng marka. Ang instruktor ang nagse-save at nagsusumite |

Hindi ipinapadala sa LMS ang mga pinal na marka. Nasa LMS ang mga materyales ng asignatura, takdang-aralin at quiz.

## Mga platform

May mga sumusunod na field ang **Mga platform ng LMS**.

- Code, pangalan, driver, base URL.
- Mga kredensyal: key/value. Naka-encrypt na iniimbak; kapag iniwang blangko sa pag-edit, pinananatili ang mga dating value.
- Mga opsyon: key/value. Mga setting ng driver.
- Aktibo, i-sync ang mga roster, kunin ang mga pinal na iskor.

| Driver | Mga kredensyal | Mga kinakailangang opsyon |
|---|---|---|
| **Wala (nagtatala lamang)** | Wala | Wala |
| **Moodle** | `token` (web service token) | Wala (opsiyonal ang `category_id` at iba pa) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (PEM ng RSA private key), opsiyonal na `key_id` | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Wala (inirerekomenda ang `data_source_id`) |
| **Canvas LMS** | `token` (access token ng administrator) | Wala (inirerekomenda ang `account_id`) |

- **Wala (nagtatala lamang)**: walang tinatawagan at itinatala ang ipadadala sana. Gamitin ito para suriin ang daloy o para sa mga demonstrasyon bago mag-integrate. Ginagamit ito ng platform na `DEMO` sa demo data.
- Direktang tinatawag ng ibang mga driver ang REST API ng LMS na iyon. Nililikha ang mga course gamit ang code na `{term}-{asignatura}-{seksiyon}`. Hinahanap muna ang mga user sa mga umiiral na account gamit ang email ng institusyon, at nililikha lamang kapag walang nahanap.
- Nasa seksiyon 4 ng [gabay sa integrasyon ng LMS](../../../lms-integration-guide.md) ang mga dapat ihanda sa bawat LMS (service account, mga pahintulot, pag-isyu ng token) at ang buong listahan ng mga opsyon. Isinusulat nang may underscore ang mga opsyon ng role, gaya ng `role_student`.
- Nag-a-authenticate ang **D2L Brightspace** sa pamamagitan ng paglagda gamit ang private key. I-paste nang buo sa `private_key` ang laman ng PEM file. Kahit mapunta ito sa iisang linya, ibinabalik ng sistema ang mga line break. Kapag nirerehistro ang app sa Brightspace, ilagay ang `https://{address ng sistemang ito}/lms/{code ng platform}/jwks.json` bilang JWKS URL. Gumagana lamang ang address na ito kapag nai-save na ang platform.
- Kapag in-on ang **Aktibo**, agad nang dumadaloy simula noon ang mga paglalathala ng seksiyon at mga pagbabago sa pagpapatala at isinasama ang platform sa gabi-gabing reconcile. Mainam na subukan muna ang **I-sync muli** sa isang seksiyon sa isang test instance bago ito i-on.

## Mga link ng asignatura at log ng sync

- **Mga link ng asignatura**: aling seksiyon ang naka-link sa aling course ng platform (id, URL), katayuan (Nakabinbin/Naka-link/Nabigo), huling sync at error. Muling itinutulak ng **I-sync muli** ang seksiyon, mga instruktor at roster.
- **Mga log ng sync**: resulta at mensahe bawat hakbang (course, pagdaragdag at pag-alis ng miyembro, pagkuha ng iskor, reconcile). Dito hanapin ang sanhi ng pagkabigo.
- Mga command: `lms:sync {platform} --term={term}` (buong pagtulak, `--dry-run`), `lms:reconcile` (reconcile).

## Portal

- Ipinapakita ang link sa course ng platform sa detalye ng asignatura para sa mga mag-aaral at instruktor at sa listahan ng **Aking pagtuturo** ng instruktor (mga naka-link na seksiyon lamang).
- Pagpasok ng marka: kapag naka-on ang **Kunin ang mga pinal na iskor** para sa platform at naka-link ang seksiyon, lumalabas ang button na **Kunin ang mga iskor mula sa LMS**. Pinupunan lamang nito ang column ng iskor at hindi nagse-save.

## Mga madalas itanong

- **May mag-aaral na wala sa LMS.** Kailangan ng mag-aaral ng account (user) para ma-sync. Kung wala, imbitahan siya ([kabanata 14](14-merge-and-invitations.md)); idaragdag siya ng susunod na reconcile.
- **Nananatiling nabigo ang isang sync.** Basahin ang mensahe sa log ng sync.
  - Kung `Credential [...] is missing` o `Option [...] is missing`, ilagay ang kredensyal o opsyong iyon.
  - Kung `HTTP 401` o `403`, nag-expire ang token o kulang ang mga pahintulot.
  - Pagkatapos itama ang mga value, **I-sync muli**.
- **Kinansela ang pagpapatala ng mag-aaral pero nasa Canvas pa rin siya.** Bilang default, "tinatapos" (conclude) ng Canvas ang enrollment at pinananatili ang mga iskor. Nawawala sa roster ng course ang mga mag-aaral na natapos na ang enrollment. Para tuluyang burahin, gamitin ang opsyong `unenroll_task=delete`.
- **Lumipat kami ng platform.** Gumawa ng bagong platform at i-off ang Aktibo ng luma. Hiwalay na ginagawa ang mga link bawat platform.
