# Mail-Modul

UI: `resources/views/livewire/mail/index.blade.php`. Logik: `app/Support/Mail/*`. Models: `MailAccount`,
`MailMessage` (`app/Models/Mail*`). Commands: `app/Console/Commands/SyncMailAccounts.php`.

## Sync & Senden
- `MailSync` zieht neue Mails per IMAP in `mail_messages` (Ordner, uid, is_read …). `MailSender` verschickt per SMTP
  (CC/BCC, Anhänge, Signatur, Entwürfe). HTML-Ansicht wird sanitisiert.
- Keine Verbindung zum Mailserver oder Antwort „gerade nicht“ (`[UNAVAILABLE]`, `[INUSE]`) = `MailboxUnreachable` (mit Host); `ErrorReporter` meldet sie erst nach 30 Minuten am Stück, dann höchstens stündlich.
- **OOM-Schutz** bei großen Anhängen: `app/Support/Mail/MimeMessage.php` – `ensureMemoryHeadroom()` (hebt
  `memory_limit` via `@ini_set` auf ≥512M), `MAX_PART_BYTES = 30 MiB`, überspringt zu große Parts.
- **Viele Mails auf einmal immer mit `withoutBody()` laden** (Mailtexte sind groß und verschlüsselt; geplante Befehle haben auf dem Server nur 128 MB).
- `MailIntake` triggert Automationen bei eingehender Mail; Anhänge können nach **Paperless** übernommen werden.

## Gemeinsamer Posteingang, Farben, Ordner
- `MailThreads` (Web **und** API): `list($accountIds, …)` = eine Zeile pro Konversation (nur Listenspalten, keine Mailtexte), `previews()`, `folders()` mit Ungelesen-Zahl. Es bekommt nur eigene Konto-IDs.
- Web: `selectedAccountId = null` bei ≥ 2 Konten = „Alle Posteingänge" (`isUnified`). Aktionen, Antworten und Anhänge laufen immer über das Konto **der Mail** (`accountOf($message)`, `ownedMessage()`), nie über `selectedAccount`. Schreiben: `composeAccountId`, Wechsel per `sendFrom()` (tauscht die Signatur).
- API: `GET mail/messages`, `GET mail/drafts` (alle Konten); `mail/accounts` liefert `color`, `folders`, `colors`. Ältere App-Versionen senden keine `color` → bleibt unverändert.
- `mail_accounts.color` immer `#rrggbb` (`MailAccount::COLOR_PATTERN`, landet in `style`); Ausgabe über `displayColor()`. Neue Konten bekommen `nextColor()`.
- Ordnerleiste: `resources/views/mail/folder-tree.blade.php` (ab `lg` Seitenleiste, darunter Popup).

## Sortieren, Archiv, Später
- `MailSorter` ordnet jede Mail beim Speichern ein (`category` = `App\Enums\MailCategory`, `category_reason` = Kurzcode, Text über `reason()`):
  eigene Regeln (`mail_rules`) → Kontakte/Unterhaltungen → Muster im Betreff. Ohne KI. Im Zweifel `personal`; `null` = noch nicht sortiert, zählt als persönlich.
- `sender_hash` = HMAC der Adresse (die Adresse selbst ist verschlüsselt) → alle Mails eines Absenders per SQL.
- `MailTidy` verschiebt ins **echte** Archiv (`MailAccount::archiveFolder()`, vom Server erkannt), nie in den Papierkorb. `tidy_mode`: off/suggest/auto; nur `auto`
  läuft stündlich (`mail:tidy`). Vor jedem Verschieben wird der Server nach den Flags gefragt. Immer
  **viele UIDs je Befehl** (`Mailbox::flagsOf()`, `uidMove([...])`), nie eine Mail pro Befehl; `tidyNow()` arbeitet in Schritten zu 100 und ruft sich über `$this->js()` selbst weiter. Jede Verschiebung → `mail_moves` (90 Tage, `undo()` über die Message-ID).
- `MailMark` (To-do, Für später, Unwichtig) = Entscheidung des Nutzers, `mail_messages.mark`; markierte Mails fallen aus den Gruppen (`inCategory`). Setzen nur über
  `MailMarks::set()` (To-do legt eine **private** Aufgabe an, `task_id`). Archiviert wird automatisch nur „Unwichtig“ (ab `marked_at`).
  Regeln können Markierungen setzen (`todo` erst nach dem Abgleich in `MailRuleActions`, sonst in `MailSorter::sort()`, nur bei neuen Mails). `MailHabits` zählt gleiche
  Entscheidungen pro Absender (`mail_habits`) und bietet beim 3. Mal eine Regel an.
- Eine Listenzeile = eine Unterhaltung: Markieren immer über `MailMarks::setConversation()`, Archivieren nimmt ältere Mails derselben Unterhaltung mit (Löschen einzelner Mails nicht).
- Regel-Aktion `forward` (`mail_rules.forward_to`, verschlüsselt) → `MailForwarder`: keine Codes/Sicherheitsmails (`MailSorter::isSecret()`), nie an eigene Postfächer oder den Absender, Tageslimit.
- Mehrere Mails auf einmal (API: `POST mail/messages/bulk`): Auswahl nur im Browser (Alpine `picked`), Trait `PicksMails` (`markMany`, `archiveMany`, `trashMany`, `readMany`); `MailThreads::conversations()`
  nimmt die ganze Unterhaltung mit. „Rückgängig“: `markUndo['items']` bzw. `lastMoves`.
- „Warte auf Antwort“: `mail_waits`, `MailWaits` (`expect()`, `check()` in `mail:sort`), Trait `WaitsForAnswers`. Antwort = `In-Reply-To`/`References` oder gleicher Betreff
  vom Empfänger; Abwesenheitsnotizen zählen nicht. `MailSender::send()` gibt dafür die Message-ID zurück.
- `MailSnooze`: `snoozed_until` blendet nur in der App aus; `mail:sort` (alle 5 min) weckt → `woken_at` (oben in der Liste, bis geöffnet).
- `MailSync::followOtherDevices()` entfernt nur, wenn der Server genau so viele UIDs nennt wie `EXISTS`.
- Weitere Aktionen von Regeln (`MailRuleActions`) laufen erst **nach** dem Abgleich, da sie das Postfach selbst öffnen. UI: Trait `SortsMail` + `resources/views/mail/partials/*`. API: `MailSortingController`, für Abos, Erledigt und Rückgängig `MailBatchController`.

## Lesefenster & Newsletter
- HTML-Ansicht im **iframe ohne Skripte** (`sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"`, kein `allow-scripts` → XSS-sicher). Mail in `<div id="e11mail">`; die **Elternseite (Alpine `fit()`/`boot()`)** misst `contentDocument` und skaliert zu breite Mails per `transform:scale` auf die Breite, setzt die Höhe exakt (iOS-zuverlässig, weil kein In-Frame-Skript). `MailHtml::render()` strippt `<style>`/aktives HTML, blockt Remote-Bilder bis `loadImages`.
- **Newsletter**: `List-Unsubscribe`-Header → `mail_messages.unsubscribe` (encrypted), `MailMessage::unsubscribeUrl()` (https bevorzugt, sonst mailto) → „Abbestellen"-Banner im Reader.

## Neue-Mail-Push
- `SyncMailAccounts::notifyNewMail()` sendet pro Konto eine Push mit `category: NotificationCategory::Mail->value`
  (→ Spur „Mails", getrennt vom Rest). Nur wenn `account->notify_new_mail`.

## Swipe & interne Nutzung
- `app/Support/Mail/MailSwipeActions.php`: `all()` → archive/trash/read/flag/none (je `method,label,icon,bg,leave`).
  Defaults: `DEFAULT_RIGHT='flag'`, `DEFAULT_LEFT='archive'`. Pro Nutzer in `users.mail_swipe_right/left`.
- `index.blade.php`: `#[Computed] swipe()` (aufgelöste Aktionen + rightKey/leftKey), `saveSwipe($side,$action)`,
  Swipe-Reihen via Alpine-Helfer `e11Swipe` (`resources/js/app.js`: `onRight/onLeft`, `leaveOnRight/Left`, armt bei
  35 % Breite, Haptik, Rubberband; bewegter Teil braucht `x-ref="content"` + Pointer-Handler).
- Interne Weiterverwendung: `toNote/toTask/toInbox($id)` delegieren an `createFromMail($message,$target,$withText,$withAttachments,$withLink)`. Chooser-UI via `startCreate($id,$target)`/`confirmCreate()` (+ Props `creatingFromId`, `createTarget`, `createWith{Text,Attachments,Link}`). `downloadAttachment($id,$index): ?StreamedResponse`.
- **Stabile Verlinkung**: `createWithLink` hängt `[📧 Open mail](route('mail.index',['ref'=>message_id]))` an den Body. `mount()` liest `?ref=` → `openByRef()` findet die Mail per `message_id` (bleibt beim Verschieben/Archivieren gültig, Sync legt die Zeile im neuen Ordner mit gleicher Message-ID neu an).
- **Anhänge intern**: `createWithAttachments` bzw. `importAttachmentsToItem()` holt Anhänge per `fetchAttachment()`, prüft `Attachment::EXTENSIONS`/`MAX_KILOBYTES` + VirusScanner, legt sie als `Attachment` (Disk `secure`, `item_id`) ab → überall weiterverwendbar. Paperless pro Anhang: `toPaperless($id,$index)`.
- Dynamische Swipe-Hintergrundfarben brauchen ein verstecktes Safelist-`<span class="hidden bg-… ">` im Blade.

- **Termine aus Mails**: `Mail/MailDates::in()` findet Daten/Fristen per Regex (ohne KI, nicht in Newslettern), `take()` legt die Aufgabe mit Fälligkeit an und teilt sie über `HouseholdAreas` zu.
- **KI nur auf Tipp**: `Mail/MailAdvisor` (Schalter `AiFeatures::MAIL`) bekommt genau die eine geöffnete Mail (`askAi`, API `mail/messages/{id}/ask`), nie aus Sync, Regeln, Befehlen oder für mehrere Mails. `isSecret()` ist ausgeschlossen. Antwort 1 Tag im Cache (`known()`), Termine daraus laufen über `MailDates::in()`; nichts wird automatisch übernommen.
