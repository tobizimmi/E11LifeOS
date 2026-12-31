# Konventionen & Fallen (immer gültig)

Stack: Laravel (PHP 8.5 lokal/CI, **Cloud-Container nur 8.3**), Livewire **Volt** (Single-File-Components),
Tailwind **v4** (kein `tailwind.config.js`, Auto-Content-Detection, `@source` in `app.css`), Alpine.js.

**Look:** neutrale Grautöne (dunkel = Anthrazit) und Rundungen stehen als `--color-gray-*` / `--radius-*` im `@theme` von
`app.css`; Indigo ist die einzige Akzentfarbe. Kein `slate-*`, keine farbigen Hintergründe für normale Karten/Hinweise
(`bg-white dark:bg-gray-800 shadow-xs`). Knöpfe werden zentral in `app.css` zu Pillen (`rounded-lg` + `px-*` genügt).
**Symbole:** Emojis in Templates werden beim Blade-Kompilieren zu Linien-Icons (`App\Support\Symbols`, Tabelle
`resources/icons/symbols.php`, Lucide). Einfach weiter Emojis im Text schreiben; `$x['icon']` geht automatisch, sonst
`{!! Symbols::html($text) !!}` (escaped selbst). Selbst gewählte Emojis (`->icon`) bleiben bunt. Neues Emoji → Tabelle ergänzen,
danach `php artisan view:clear`.
**Formulare:** Einheit ins Feld: `{!! Unit::label(__('Price (€)')) !!}<span class="e11-unit" data-unit="€"><input …></span>` bzw.
`<x-input-label unit …>` + `<x-text-input unit="€" …>`. Knopfzeile langer Formulare: Klasse `e11-actions` (bleibt unten sichtbar),
unter mehreren Karten zusätzlich `e11-actions-bar`; in Fenstern der `footer` von `<x-sheet>`.

## Deploy-Flow (wichtig!)
- Branches: Feature-Branch → `develop` (**Staging**) → `main` (**Live**). Entwicklungs-Branch dieser Session:
  `claude/e11lifeos-second-brain-re5ulu`.
- **Standing Order des Users:** erst **nur auf Staging** (`develop`), Live (`main`) **nur nach ausdrücklicher Freigabe**.
- Merge je mit `git merge --no-ff --no-edit`, jeder Push einzeln (Netzwerk-Retries mit Backoff). Nach Release
  `main → Feature-Branch` zurückmergen. Feature-Branch nach jedem develop-Merge zurück-synchen.
- CI-Status: `gh api repos/tobizimmi/E11LifeOS/commits/<sha>/check-runs`. Checks: `tests / tests`,
  `tests / tests-mysql`, `tests / security` (= composer/npm audit + **PHPStan/Larastan**).
- **Deploy-Job (`.github/workflows/deploy.yml`)**: läuft nach grünen Tests auf dem Plesk-Server (SSH). Deploy-Zeit-
  Artisan-Befehle nutzen das Server-Standard-PHP mit **128 MB memory_limit** → `backup:run` (Live-DB-Sicherung vor
  Migrationen) und `app:install` (Migrationen) laufen daher mit `php -d memory_limit=-1`, sonst „Allowed memory size
  exhausted" (DB wächst). Backup-Fehler **stoppt** den Deploy bewusst (kein Migrieren ohne Backup) – dann ist neuer
  Code schon ausgerollt, aber Migrationen fehlen → Hotfix nötig. Laufzeit-PHP (pm2) = `/opt/plesk/php/8.4/bin/php`.
  Der **geplante** `backup:run` (Scheduler, nicht Deploy) läuft ohne `-d`-Flag → `App\Console\Commands\RunBackup`
  setzt deshalb selbst `ini_set('memory_limit', '-1')` (gleiche OOM-Falle beim DB-Dump).
- Version: oberster Eintrag in `CHANGELOG.md` ist die aktuelle Version (gelesen von `app/Support/AppVersion.php`).
  Jede nutzersichtbare Änderung bekommt einen CHANGELOG-Eintrag (deutsch, Abschnitt „Neu/Verbessert/Behoben (…)").
- Commit-Footer: `Co-Authored-By: Claude …` + `Claude-Session: …` (siehe Session-Reminder). Committer-E-Mail muss
  `noreply@anthropic.com` sein, sonst „Unverified".

## Tempo
- `User::currentHousehold()`, `hasPaperless()`, `Addons::allowed()` merken sich ihre Antwort pro Request (`App\Support\RequestMemo`); Schreibzugriffe auf
  `household*`/`paperless_instances` verwerfen sie automatisch. Neue „fragt jede Seite x-mal"-Antworten dort ablegen und die Tabelle in `TABLES` ergänzen.
- Die App läuft als `php -S` mit 4 Workern (PM2, `PHP_CLI_SERVER_WORKERS`). Langes (IMAP, KI) in Schritte teilen oder in die Queue.
- `set_time_limit()` nur mit `! app()->runningInConsole()`: Im Testlauf gilt es für den ganzen Prozess und bricht spätere Tests ab („Premature end of PHP process“).
- KI mit Fotos/PDFs (`StructuredAi::ask`): `effort: 'medium'` und Bilder über `RecipeImages::forAi` (bis 2576 px); mit `low` oder kleineren Bildern fehlen Zeilen und Mengen.

- Antworten werden in `App\Support\ResponseCompression` (letzter Listener auf `RequestHandled`) mit gzip gepackt – nicht als Middleware, sonst fehlt Livewires Skript.
- Graue Schrift: `text-gray-500 dark:text-gray-400` (nie `text-gray-400` im Hellen, Kontrast zu schwach).

## Volt / Livewire
- Bekommt ein Formular-Array (`public array $entry = ['name' => '', …]`) ein **neues Feld**, muss die Komponente `Concerns\KeepsFormsComplete` nutzen: Seiten, die beim Deploy offen waren, schicken es noch ohne das Feld (sonst „Undefined array key“).
- Komponenten sind Single-File: `new #[Layout('layouts.app')] class extends Component { … }` + Blade darunter.
- Daten an die View per `with()` **oder** `#[Computed]` – pro Komponente konsistent bleiben (bestehende prüfen).
- Household-Scope: Concern `InteractsWithHousehold` → `currentUser()`, `householdId`, `currentHousehold()`,
  `resolveHousehold()` (in `mount()`). Portfolio: `InteractsWithPortfolio` → `portfolios()`, `watchlist()`,
  `portfolioSettings()`. Immer über diese Helfer scopen (Mandantentrennung!).
- Neue Artisan-/Model-Dateien via `php artisan make:…` erzeugen (Konventionen). Modelle nutzen das
  `#[Fillable([...])]`-Attribut statt `$fillable`.

## Benachrichtigungen (Kurz; Details in notifications.md)
- Zentral: `WebPush::send($user, $title, $body, $url, urgent, pushover, actions, category)`. `category` ist eine
  `App\Enums\NotificationCategory` (`mail` / `important` / `general`). Default: urgent→important, sonst general.
- Immer auch In-App-Glocke (`InAppNotifications::record`). Mail-Pushes → `mail`-Spur, News/Alerts → `important`.

## Code-Stil / statische Analyse
- **Pint** vor Abschluss: `vendor/bin/pint --dirty --format agent` (im Cloud-Container oft nicht lauffähig →
  dann CI machen lassen). Importe nutzen statt voll-qualifizierter Namen (`\App\…`) – `fully_qualified_strict_types`
  schlägt sonst in Tests/Code zu. Importe alphabetisch (`ordered_imports`).
- **Larastan/PHPStan** (Level 5, Baseline `phpstan-baseline.neon`): Larastan liest **Migrationen**, um Model-
  Properties zu typen. Properties auf **untypisierten** Relations-Items (z. B. `foreach ($portfolio->transactions()…`
  → Items sind `Model`) lösen `property.notFound` aus → Baseline-Eintrag nötig (Format: siehe vorhandene Einträge,
  Tabs!). Generische Collections sind **invariant** (`Collection<string,float>` ≠ `Collection<non-falsy-string,float>`)
  → im Zweifel `array<...>` statt `Collection` übergeben. `$model->relation` (z. B. `$connection->user`) ist oft
  `Model|null` → vor Nutzung `instanceof` prüfen.

## UI-Feedback (Toast, Feier, Haptik)
- Kurzbestätigung: `$this->dispatch('toast', message: …, action: [...])` (Layout rendert es, optional „Undo"-Button).
- Löschen ohne Rückfrage: Trait `DeletesWithUndo` → `$this->deleteWithUndo($model, message, leaving: Seitenwechsel)`; `App\Support\UndoDelete` merkt sich Zeile,
  Kaskaden, Verweise und Verknüpfungen 10 Minuten (Cache, verschlüsselt), `layout/undo` stellt wieder her. `wire:confirm` nur über `UndoDelete::question()` (Dateien wären
  weg) oder bei wirklich Endgültigem (Konten, Verbindungen). Eigene Datei-Spalten (Beleg, Kartenfoto) kennt `UndoDelete::FILE_COLUMNS`; andere (Rezeptbild …) erst dort eintragen. Weiter mit Rückfrage: Zahlungen und Depot-Buchungen (Folgewerte werden neu gerechnet), Zugänge, Freigaben, Bewerberdaten.
- Listenzeile zum Wegwischen: `<x-swipe-delete call="delete(1)" inner="bg-… p-…">` (`call` null bei Dateien; für Listen `UndoDelete::withFiles($records)` einmal vorab).
- Zuweisen von Aufgaben: `ItemObserver` ordnet neue gemeinsame Aufgaben ohne Person über `Life/HouseholdAreas` zu und merkt sich in
  `content['assigned_by']`, von wem sie kommt; Antworten (annehmen, zurückgeben …) nur über `Today/TaskHandover` (signierte Links `push.task`).
- Marktreihenfolge: `Shopping/StoreRoute` lernt aus dem Abhaken und ändert die Reihenfolge nur zwischen zwei Einkäufen.
- Sortieren per Finger auf Zeilen, die auch wischen: `x-sort:config="E11LongPressSort"` und `x-on:row-picked-up="pickedUp()"` (gedrückt halten hebt an).
- Kochbuch-PDF: `CookbookPlan` (Kapitel, `parts()` zu je 60 Rezepten) aus `cookbooks.settings`, Oberfläche `recipes/cookbook`. Seitenzahlen in Verzeichnissen: `PdfTheme::render(…, pageNumbers: true)` + `data-page-of="id"` (`PdfPageNumbers`).
- dompdf bricht Tabellenzeilen nie um: lange Inhalte nicht nebeneinander in eine Tabelle setzen (siehe `recipes/partials/pdf-recipe`).
- Kalender-Abos (ICS): Seiten lesen nur `IcsCalendar::eventsBetween()` (Speicher `monitoring`, übersteht `cache:clear`); abgerufen wird ausschließlich im Hintergrund (`pages:warm`, Queue). Im Schlüssel nichts verwenden, was sich beim Abrufen ändert.
- Barcodes im Browser ohne `BarcodeDetector` (Safari): `resources/js/ean.js` (verträgt Unschärfe), ZXing nur noch für QR.
- Aufgaben verschieben immer über `App\Support\Today\Replan::move()` (zählt Verschiebungen, liefert Undo-Daten); Undo im Toast
  über das Browser-Event `task-move-undo`. Das Blatt „Neu einplanen“ (`tasks/replan`) liegt im Layout: `$dispatch('open-replan', {task?})`.
- Kleine Erfolge feiern: `$this->dispatch('celebrate')` → `app.js` (`window.Livewire.on('celebrate')`) löst `window.E11Celebrate()` aus (Konfetti + `E11Haptic`), respektiert `prefers-reduced-motion`. Nur für echte Mini-Erfolge (Aufgabe erledigt, erfasst), nicht inflationär.
- Feuerwerk (`resources/js/fireworks.js`, nachgeladen): am 1. Januar bei jedem Öffnen (5 Minuten Pause), danach bis 14.1. einmal, falls noch nicht gesehen, von Hand mit Alt+Umschalt+F oder langem Druck auf das Logo (`data-fireworks` in der Navigation).
- Globale Erfassung: Events `open-create` / `open-search` öffnen die `search-palette` (⌘K/Strg+K; Handy: untere Leiste „+"; Desktop: „+" oben in der Seitenleiste).

## Bedienung & Seitenaufbau (einheitlich halten)
- Detailseiten einheitlich: `<x-page-header :back="[url, label]">`, dann `<x-detail-head>` (EINE Zahl, EIN Satz, eine Hauptaktion, Rest als `<x-more-item>` unter „Mehr“, max. 4 Fakten), darunter `<x-detail-section title hint level>` zum Aufklappen.
- Seitenkopf: `<x-page-header title action|action-href>`; EINE Hauptaktion oben rechts, Nebenaktionen als `<x-header-link>` im Slot.
  Der Kopf liegt außerhalb der Komponente → Knopf sendet `page-primary`, die Seite hört mit `x-on:page-primary.window`.
- Filter: `<x-filter-panel count>` (am Handy eingeklappt). Leere Listen: `<x-empty-state icon title text>` mit nächstem Schritt.
  Mehrere Nebenseiten: `<x-header-more :links>` (Handy: ein Knopf). Ansichten umschalten: `<x-view-switch>`; Unterbereiche: `<x-section-nav>`. Linien-Icons (`<x-icon>`) statt Emojis in Knöpfen.
- Klassen, die auch statisch gesetzt sind, in Alpine nur mit Objekt-Syntax umschalten (`{ 'max-lg:hidden': ! open }`) –
  String-Syntax entfernt statische Klassen nicht.
- Kopfzeile (`<x-slot name="header">`) liegt **außerhalb** der Livewire-Komponente: dort kein `wire:click`/`$wire`, sondern `$dispatch('page-primary')`,
  und das Wurzel-`<div>` hört mit `x-on:page-primary.window="$wire.…"` zu (`TemplateTagsTest` prüft das).
- Navigation: `App\Support\Navigation` (Gruppen, Favoriten, ausgeblendet, `tabs()` = 2 freie Plätze der Handy-Leiste). Leiste,
  Kopfzeile und Seitenleiste in `livewire/layout/navigation`, „Alle Bereiche" + Anpassen in `livewire/navigation/settings`;
  Änderungen melden mit `navigation-changed`. Am Handy ist die Seitenleiste ein Einschub hinter ☰
  (`e11Drawer`, `sidebarOpen`), **zusätzlich** zur unteren Leiste – beides behalten.

## Anleitung & Einstieg
- `App\Support\Guide` (Texte: `resources/guide/de.php`, Kurzfassung `de-short.php`): „?“ im Seitenkopf kommt aus `layouts/app` (`<x-help-button>`), Karte und Hinweis für Neue aus `livewire/guide/panel`,
  Seite `guide.index`, PDF `guide.pdf`, globale Suche und API `guide*` (App). Seiten ohne `header`-Slot (Mail) setzen `<x-help-button>` selbst. Nur behaupten, was die Funktion wirklich kann.
- `StartSetup` = drei Fragen → sichtbare Bereiche, Handy-Leiste, erste Schritte (`nav_preferences['start']`). `PracticeData` = Übungsdaten; entfernt nur, was in `practice_records` steht.

## Dokumente (Paperless zuerst)
- Neue Dokument-Uploads **nie direkt ablegen**, sondern `PaperlessDocuments::attach()` (Datei wartet lokal, bis Paperless sie
  verarbeitet hat; `paperless:flush-uploads` sendet nach). Ohne Verbindung bleibt die Datei in der App. Bilder in Texten bleiben `Attachment`.
- Neuer Bereich: Typ in `ExternalLinks::TYPES` + `resolve()`, Trait `HasDocumentLinks` am Model, im Blade
  `<x-documents type="…" :id="…" />` (eingeklappt, lazy) oder `<livewire:documents-panel …>`.

## Übersetzungen `lang/de.json`
- **Insertion-Order, NICHT sortiert.** Neue Keys **anhängen** (nie das File neu sortieren/serialisieren – riesiger
  Diff). Sicher per kleinem Python-Skript mit `OrderedDict` und `json.dump(..., ensure_ascii=False, indent=4)` +
  Trailing-Newline. Danach `json.load` zur Validierung.
- Dynamische Tailwind-Klassennamen aus PHP brauchen ein verstecktes Safelist-`<span class="hidden …">` im Blade.

## Umfang der Ansicht (Einfach/Normal/Alles), Schrift, Kontrast
- `App\Support\ViewLevel`: neue Abschnitte einer Unternavigation, die nicht zum Wichtigsten gehören, dort in `SECTIONS` eintragen; `<x-section-nav area="…">`
  filtert (der offene Abschnitt bleibt). Teile einer Seite mit `data-level="normal|all"` markieren (CSS blendet aus; Bereich ohne Abschnitte zusätzlich in `MARKED`).
  Nur Aufräumen, **keine Berechtigung**. Bestand = „Alles“, neue Konten beginnen mit „Einfach“.
- `App\Support\DisplaySettings` setzt `data-text`/`data-contrast` am `<html>`. Schriftgrößen deshalb in rem (`text-[0.6875rem]`), nie `text-[11px]`.

## Tests
- PHPUnit (`php artisan test --compact`, `--filter=…`, Pfad). Feature-Tests bevorzugt, Factories nutzen (Default-
  Werte beachten – z. B. `fees` wird zufällig gesetzt → in Kaufwert-Tests explizit `'fees' => 0`). Verhaltens-/
  Logikänderungen brauchen Tests; reine Copy/Layout-Änderungen nicht.
- `vendor/bin/phpunit` geht auch. Vor Push: engste sinnvolle Test-Teilmenge grün.

## Cloud-Container-Fallen (diese Session-Umgebung)
- `vendor/` ist oft **unvollständig** (Composer-Install scheitert an GitHub-Auth), PHP ist **8.3** statt 8.5 →
  **lokale Testläufe oft unmöglich** → auf CI verlassen. `php -l` zur Syntaxprüfung geht immer.
- `nemiah/php-fints` liegt als Git-Mirror im Composer-Cache (`/root/.cache/composer/vcs/…phpFinTS.git`) – bei Bedarf
  per `git archive <sha> | tar -x` nach `vendor/nemiah/php-fints/` entpacken. Patch: `patches/nemiah-phpfints-hkwpd-v6.patch`.
- `git push` gelegentlich mit Backoff wiederholen. GitHub nur via `gh api` (REST), **nicht** `gh pr/issue` (GraphQL gesperrt).
- Einstellungen je Bereich: `App\Support\ModuleSettings` (Links, eingebettete Formulare in `FORMS`, Umfang der Ansicht) → Panels `settings/modules` auf der Profilseite, erreichbar über `ModuleSettings::url('recipes')` (`#tab-recipes`). Neue Einstellung eines Moduls dort eintragen (`shared` = gilt für den Haushalt).

## Kein stiller Datenverlust
- **API-Änderungen**: Was die App nicht mitschickt, bleibt. In `update*` nie `$data['x'] ?? null` speichern, sondern `$this->onlySent($request, $attributes)` (`ApiController`). Neuer bearbeitbarer Datensatz → Fall in `ApiKeepsUnsentFieldsTest::records()`.
- JSON-Spalten (`items.content` usw.) nie ganz ersetzen: `['body' => $text] + ($item->content ?? [])`. Seitentexte vorher mit `PageRevisions::record()` sichern.
- Zeilen löschen und neu anlegen nur in `DB::transaction()`.
- **Zwei Personen gleichzeitig**: `App\Support\Editing\OverwriteGuard` vergleicht über `WatchesForms` (Livewire-Hook) jedes Formular, das mit `edit…()` öffnet und mit `save…()`/`update…()` speichert; andere Namen oder Füllen in `mount()` → selbst `OverwriteGuard::opened($this->getId(), $model)`. Seiten: `TextMerge` + `knownBody`, `EditingNow` = wer schreibt. API: `_known` (geladene Werte) bzw. `known_body`, Widerspruch = 409. Tags/Kategorien: `OverwriteGuard::members()` (in `syncTagNames()` eingebaut), Zeilen, die als Ganzes ersetzt werden: `rows()`; beim Öffnen `openedList()` aufrufen. Direkt speichernde Felder geben den gezeigten Wert mit (`$event.target.defaultValue`). Ein einzelnes Feld, das beim Verlassen sofort speichert: der Letzte gewinnt, der alte Wert liegt unter „Geändert“.
- **Papierkorb**: `App\Support\Trash` sichert beim Löschen eines Models (Ereignis `deleting`, egal wo) Zeile, Abhängiges und Dateien für 30 Tage. Neue löschbare Datensätze in `Trash::KINDS` eintragen. Löschen per Query (`->where()->delete()`) umgeht ihn: Models einzeln löschen. Reines Aufräumen in `Trash::without()`.
- **Frühere Werte**: `App\Support\RecordHistory` notiert bei jedem `updated` eines Mitglieds die überschriebenen Felder aller Arten aus `Trash::KINDS` (30 Tage, Papierkorb › „Geändert“). Zähler, Markierungen und Berechnetes gehören in `TECHNICAL`.
- **Einzelnes aus Backups**: `Backup/BackupSearch` + `Backup/DumpReader` (liest Zeilen aus dem SQL, legt sie in Papierkorb bzw. frühere Versionen; nur Admin, nur eigene Sicht).
- **Fremde Datensätze**: `Item::visibleTo()` grenzt NICHT auf den Haushalt ein, immer mit `forHousehold()`. Nie `where('…_id', $x?->id)`: `null` findet alles ohne Zuordnung. `ForeignRecordsAreOutOfReachTest` ruft alle Aktionen und API-Adressen als fremde Person auf.
- **Dateien beim Löschen von Konto/Haushalt**: `OwnedFiles` findet sie über Spalten `*path`, `*photos`, `*images`; neue Dateispalten so nennen.
- **Mehrere Dateien wählen**: Trait `AddsUploads` statt `WithFileUploads`, sonst ersetzt die zweite Auswahl die erste (Handy!). Anzeige mit Entfernen-Knopf: `<x-chosen-files>`.
- **Rezeptentwürfe**: `RecipeDraft` (Import und neues Rezept, `keepDraft()` beim Tippen, `?draft=ID`); nie nur in der Sitzung ablegen.
- **Sicherungen**: `backup:run` (nachts, eine je Tag), `backup:database` (alle 2 Std., `Backup/DatabaseSnapshots`).
- App: `sync/changes.ts` schickt nur geänderte Felder (Spalte `synced` = letzter Stand des Servers). Formulare erst zeigen, wenn der gespeicherte Stand geladen ist. Felder, die die App nicht kennt, nicht senden.

## Geschützte Bereiche (Tresor)
- **Prozesse ohne root** (`APP_USER` in `deploy.yml`): PM2 läuft als root, die App-Prozesse als `e11live` bzw. `e11staging`. Schreibbar sind nur `storage/` und `bootstrap/cache` – nie woanders hin schreiben. Artisan im Deploy nur über `as_app`. Antwortet die App danach nicht, startet der Deploy sie wieder als root und schlägt fehl.
- **Von Mitgliedern eingegebene Adressen** (URL, Mailserver, WebSocket) nur über `App\Support\Security\PrivateNetwork` verbinden: `httpOptions($url, $householdId)` statt `Vpn::httpOptions()`,
  `address($host, $householdId)` bei Sockets, `rule($householdId)` in der Validierung. Heimnetz/VPN nur für Haushalte mit Administrator (`security.private_network`; in Tests `all`). Nur-öffentliche Adressen: `UrlGuard::isPublicHost()`.
- Noch nicht freigegebene Haushalte sperren `RequireApproval` (web) und `AuthenticateApiToken` (API). Testhaushalte brauchen `approved_at` (Factory und `memberWithHousehold()` setzen es).
- Automationen im Editor nur mit `Automation::change($attributes, $editor)` speichern (läuft danach mit den Rechten des Bearbeiters). Falsche 2FA-Codes: `TwoFactor::countWrongCode()/isLocked()`. Tests ohne DNS: `UrlGuard::resolveUsing()`.
- `App\Support\Security\Vault` entscheidet allein, was auf nicht freigegebenen Geräten oder ohne Face ID/Passwort (15 Minuten) zu ist; die Middleware `RequireVault`
  (web, API `vault`, Livewire-persistent) setzt es durch. **Neue Seite/Route/API in Finanzen, Gesundheit, Dokumente, Smart Home → Name muss in `Vault::AREAS` passen**
  (`VaultTest::test_every_page_of_the_areas_is_covered`; neue URL-Bereiche dort ergänzen).
- Zeigt eine andere Stelle Daten daraus: `Vault::hidesArea()/hides()/mask()` (in der App), `withholds()/outgoing()` (Push, Mail, Kalender-Feed). Jobs und Befehle sehen alles;
  Ergebnisse, die nicht angezeigt werden, in `Vault::unmasked()`.
- Heikle Einzelaktion: `Vault::demand($user)` (423 → Sperrblatt `x-vault-sheet` bzw. App fragt). Ausgesperrt ohne Codes: auf dem Server `php artisan vault:off {email}`.
- **Pflicht für alle** ist Standard (`security.require_vault`, Admin-Einstellung; in Tests aus): `Vault::on()` = eingerichtet oder Pflicht, `isSetUp()` = wirklich eingerichtet.
  Erste Einrichtung nur mit Code per Mail (`needsMailCode()`; kommt keine Mail: Admin › Nutzer „Code erzeugen“ oder `php artisan vault:code {email}`). Browser = `trusted_devices` (Cookie als Hash **und** eigener Schlüssel, `DeviceKey` + `resources/js/device-key.js`: Beweis je Sitzung und bei jedem Öffnen, `Vault::prove()`; Tests: Trait `SignsAsDevice`), App = `api_tokens.trusted_at`; die App gibt Browser frei (`VaultDeviceController`, jedes Mal mit dem Face-ID-Schlüssel).
- **Nur mit Passkey** (`users.vault_passkey_only`, `Vault::passkeyOnly()`): Dann zählt nur `Vault::confirm(strong: true)` (Passkey oder Passwort + Notfallcode), nicht `auth.password_confirmed_at`. Browser-Bestätigungen deshalb nur über `Vault::confirm()` setzen.
  Neue Stellen, die etwas mit dem Passwort öffnen, müssen `passkeyOnly()` bzw. in der API `appTakesPassword()` beachten (App: Passwort nur 15 Minuten nach der Freigabe, bis der Face-ID-Schlüssel steht).
- **Anmeldesperre**: `App\Support\Security\LoginLock` (je Konto, Web + App; freigegebene Browser zählen für sich, Passkeys ausgenommen; unbekannte Adressen gleich behandelt). Neue Anmeldewege: `minutesLeft()/fail()/succeed()` und ein Ereignis aus `SecurityLog::LOGINS`/`FAILED_LOGINS`, dann stehen sie unter Admin › Anmeldungen.
- Links aus Mails/Mitteilungen: immer absolutes `route()`, nie `url(route(…, false))` (Pfad von APP_URL stünde doppelt); signierte Links prüft `ValidatePublicSignature` gegen die öffentliche Adresse.
- Admin-Aktionen, die den Schutz anderer aufheben: nur nach `AdminSeal::isConfirmed()` (offenes freigegebenes Gerät + Mail-Code + YubiKey, 10 Minuten; Komponente `admin.seal`, Model `AdminKey` getrennt von den Passkeys). Beide Schlüssel verloren: `php artisan admin:forget-keys {email}`.
- Geschützte Livewire-Teile auf offenen Seiten (z. B. `documents-panel`) hören nicht auf den Haushalts-Broadcast (`getListeners()` ohne Echo): Sonst bringt jede Änderung die Sperre (423) hoch. `app.js` übergeht 423 bei Aktualisierungen ohne Antippen.
- **Unten angeheftete Leisten am Handy**: iOS verschiebt sie bei offener Tastatur und nach dem Drehen. `app.js` (`visualViewport`, `settleSoon()`) blendet die Tab-Leiste beim Tippen aus (`html.e11-typing`, Klasse `e11-tab-bar`) und ordnet danach neu an. Neue untere Leisten nicht selbst per `transform` ausgleichen; keine Eltern mit `transform`/`filter`, sonst haftet `fixed` nicht mehr am Bildschirm.
- **Kein `@include` innerhalb eines HTML-Tags** (`<input @include(…)>`): Livewire setzt um jedes `@if` einer Teilvorlage einen Kommentar, der das Tag beendet; der Rest steht dann als Text da. Attribute stattdessen als `ComponentAttributeBag` ausgeben (Beispiel `TitleColumn::inputAttributes()`). `TemplateTagsTest` prüft das.
- Seitenbaum im Menü: `E11TreeSort` (Finger hält die Zeile, Maus zieht am Anfasser; Ereignis `row-picked-up` stoppt das Wischen des Menüs). Verschieben mit Pfeilen läuft über die Leiste `#tree-moving`, nicht über ein Fenster, das den Baum verdeckt. Der Platz im Baum darf sich auch bei gesperrten geschützten Sammlungen ändern, Name und Inhalt nicht.
