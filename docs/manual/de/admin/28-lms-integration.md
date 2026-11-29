# 28. LMS-Anbindung

Menü: **LMS-Anbindung > LMS-Plattformen**, **Kursverknüpfungen**, **Synchronisationsprotokolle** (Berechtigung `LMS-Plattformen, Verknüpfungen und Synchronisation verwalten`; Standard: Lehrplanung, neben Systemadministration und Studierendensekretariat). Lehrpersonen verwenden die LMS-Links unter **Meine Lehre** und in den Kursdetails sowie **Punkte aus dem LMS laden** auf dem Bildschirm der Noteneingabe. Das Laden unterliegt denselben Bedingungen wie die Noteneingabe (Lehrpersonen innerhalb des Zeitraums der Noteneingabe, Mitarbeitende innerhalb ihres Geltungsbereichs für die Verwaltung von `Noten`).

Details für Entwickler/innen stehen im [Leitfaden zur LMS-Anbindung](../../../lms-integration-guide.md).

## Was wohin geht

| SIS → LMS | Wann |
|---|---|
| Kurs (Anlegen des Kurses) + Lehrpersonen | Wenn der Kurs **veröffentlicht** wird, und mit `lms:sync` |
| Bestätigte Belegung → Einschreibung | Sofort bei Belegung, Nachrücken von der Warteliste oder Belegung durch Mitarbeitende |
| Abmeldung oder Rücktritt → Austragung | Sofort |
| Vollständiger Abgleich | Täglich um 02:30 Uhr (`lms:reconcile`) |

| LMS → SIS | Wann |
|---|---|
| Endpunktzahlen (Entwurf) | Wenn die Lehrperson auf dem Bildschirm der Noteneingabe auf **Punkte aus dem LMS laden** klickt. Speichern und Einreichen übernimmt die Lehrperson |

Endgültige Noten werden nicht an das LMS gesendet. Kursmaterialien, Aufgaben und Quizze liegen im LMS.

## Plattformen

**LMS-Plattformen** haben folgende Felder.

- Code, Name, Treiber, Basis-URL.
- Zugangsdaten: Schlüssel/Wert. Werden verschlüsselt gespeichert und bleiben erhalten, wenn sie beim Bearbeiten leer gelassen werden.
- Optionen: Schlüssel/Wert. Einstellungen des Treibers.
- Aktiv, Teilnehmerlisten synchronisieren, Endpunktzahlen abrufen.

| Treiber | Zugangsdaten | Erforderliche Optionen |
|---|---|---|
| **Keiner (nur protokollieren)** | Keine | Keine |
| **Moodle** | `token` (Webservice-Token) | Keine (`category_id` u. a. optional) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (privater RSA-Schlüssel als PEM), optional `key_id` | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Keine (`data_source_id` empfohlen) |
| **Canvas LMS** | `token` (Zugriffstoken eines Administrators) | Keine (`account_id` empfohlen) |

- **Keiner (nur protokollieren)**: ruft nichts auf und protokolliert, was gesendet würde. Verwenden Sie ihn, um den Ablauf zu prüfen oder für Vorführungen vor der Anbindung. Die Plattform `DEMO` in den Demodaten verwendet ihn.
- Die übrigen Treiber rufen die REST-API des jeweiligen LMS direkt auf. Kurse werden mit dem Code `{Semester}-{Fach}-{Kurs}` angelegt. Benutzer/innen werden zuerst über die E-Mail-Adresse der Hochschule unter den vorhandenen Konten gesucht und nur dann angelegt, wenn keines gefunden wird.
- Was im jeweiligen LMS vorzubereiten ist (Dienstkonto, Berechtigungen, Ausstellen von Tokens), und die vollständige Liste der Optionen stehen in Abschnitt 4 des [Leitfadens zur LMS-Anbindung](../../../lms-integration-guide.md). Rollenoptionen werden mit Unterstrich geschrieben, etwa `role_student`.
- **D2L Brightspace** authentifiziert sich mit einer Signatur über einen privaten Schlüssel. Fügen Sie den Inhalt der PEM-Datei unverändert in `private_key` ein. Auch wenn er in einer Zeile landet, stellt das System die Zeilenumbrüche wieder her. Tragen Sie bei der Registrierung der App in Brightspace als JWKS-URL `https://{Adresse dieses Systems}/lms/{Plattformcode}/jwks.json` ein. Diese Adresse ist erst erreichbar, wenn die Plattform gespeichert wurde.
- Wird **Aktiv** eingeschaltet, fließen Veröffentlichungen von Kursen und Belegungsänderungen ab dann sofort, und die Plattform wird in den nächtlichen Abgleich einbezogen. Probieren Sie vor dem Einschalten **Erneut synchronisieren** mit einem einzelnen Kurs auf einer Testinstanz aus.

## Kursverknüpfungen und Synchronisationsprotokolle

- **Kursverknüpfungen**: welcher Kurs mit welchem Kurs der Plattform verknüpft ist (ID, URL), Status (Ausstehend/Verknüpft/Fehlgeschlagen), letzte Synchronisation und Fehler. **Erneut synchronisieren** überträgt Kurs, Lehrpersonen und Teilnehmerliste erneut.
- **Synchronisationsprotokolle**: Ergebnis und Meldung pro Schritt (Kurs, Mitglied hinzufügen und entfernen, Punkte abrufen, Abgleich). Hier finden Sie die Ursache eines Fehlers.
- Befehle: `lms:sync {platform} --term={term}` (vollständige Übertragung, `--dry-run`), `lms:reconcile` (Abgleich).

## Portal

- Der Link zum Kurs auf der Plattform wird in den Kursdetails für Studierende und Lehrpersonen sowie in der Liste **Meine Lehre** der Lehrperson angezeigt (nur verknüpfte Kurse).
- Noteneingabe: Wenn bei der Plattform **Endpunktzahlen abrufen** eingeschaltet und der Kurs verknüpft ist, erscheint die Schaltfläche **Punkte aus dem LMS laden**. Sie füllt nur die Punktespalte und speichert nicht.

## Häufige Fragen

- **Ein/e Studierende/r fehlt im LMS.** Für die Synchronisation braucht die Person ein Konto (Benutzer). Fehlt es, laden Sie sie ein ([Kapitel 14](14-merge-and-invitations.md)); der nächste Abgleich fügt sie hinzu.
- **Eine Synchronisation bleibt fehlgeschlagen.** Lesen Sie die Meldung im Synchronisationsprotokoll.
  - Bei `Credential [...] is missing` oder `Option [...] is missing` tragen Sie die betreffenden Zugangsdaten bzw. die Option ein.
  - Bei `HTTP 401` oder `403` ist das Token abgelaufen oder es fehlen Berechtigungen.
  - Klicken Sie nach dem Korrigieren der Werte auf **Erneut synchronisieren**.
- **Die Belegung eines Studierenden wurde storniert, er ist aber noch in Canvas.** Canvas „beendet“ (conclude) die Einschreibung standardmäßig und behält die Punkte. Beendete Studierende verschwinden aus der Teilnehmerliste des Kurses. Um die Einschreibung ganz zu löschen, verwenden Sie die Option `unenroll_task=delete`.
- **Wir haben die Plattform gewechselt.** Legen Sie die neue Plattform an und schalten Sie bei der alten Aktiv aus. Verknüpfungen werden pro Plattform getrennt angelegt.
