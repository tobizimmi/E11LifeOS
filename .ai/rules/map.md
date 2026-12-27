# Modul-Landkarte (wo liegt was)

Große, modulare Laravel-App (Haushalts-/„Second-Brain"-OS). Muster überall gleich:
- **Logik**: `app/Support/<Bereich>/…` (Support-Klassen) + `app/Models/…`.
- **UI**: `resources/views/livewire/<modul>/*.blade.php` (Volt) + `resources/views/<modul>/partials/…`.
- **Routen**: `routes/web.php` (Web), `routes/api.php` (Mobile-API, versioniert `/api/v1/…`), `routes/console.php`,
  `routes/auth.php`, `routes/channels.php`.
- **Commands**: `app/Console/Commands/…` (geplante Jobs; Scheduler in `routes/console.php`).

So findet man ein Modul schnell: `resources/views/livewire/<modul>/` + `grep -ril <stichwort> app/Support`.

## Kern-Bereiche (eigene Regel-Datei)
- **Portfolio / Depot / Bank-Sync** → `portfolio.md`. Support: `app/Support/Portfolio/*`, `app/Support/Banking/*`.
  UI: `livewire/portfolio/*`. Models: `Portfolio*`, `Bank*`, `Security`, `WatchlistItem`, `NewsArticle`,
  `InstagramPost`, `PriceAlert`.
- **Finanzen** → `finance.md`. Support: `app/Support/Finance/*`. UI: `livewire/finance/*`, `livewire/cashflow/*`.
  Models: `Transaction`, `BankAccount`, `FinanceCategory`.
- **Mail** → `mail.md`. Support: `app/Support/Mail/*`. UI: `livewire/mail/*`. Models: `Mail*`.
- **Benachrichtigungen** → `notifications.md`. `app/Support/WebPush.php`, `InAppNotifications.php`,
  `app/Enums/NotificationCategory.php`, `public/service-worker.js`.

## Weitere Module (Support-Ordner ↔ Livewire-Ordner)
| Bereich | Support | Livewire-Views |
|---|---|---|
| Aufgaben/Fokus/Heute | `TaskInput`, `TaskLists`, `TaskPages`, `TodayView`, `Today/{Decisions,Replan,DayLoad,OpenTasks,DayPlan,Durations,Errands,FamilyDay,WeekReview,TravelTimes}` (TravelTimes: nur nach Einschalten, nur Adressen an die Kartendienste, Seiten lesen nur den Cache, `pages:warm` schlägt nach) (FamilyDay: Privates anderer nie mit Titel, höchstens „belegt“) (Entscheidungsliste, Wochenvorschlag, Tagesauslastung, „Mein Tag“: Tag einer Aufgabe = Fälligkeit, Sterne und Blöcke = `FocusEntry` mit `kind`; Baustein `tasks/day-plan`), `DeadlineTasks` (Life) | `tasks`, `focus`, `review`, `routine` (geführte Morgen-/Abend-Routine; nutzt `TodayView`, `HabitTracker`, Task-Due-Property) |
| Notizen/Wiki/Seiten | `PageTree`, `PageTemplates`, `PageRevisions`, `PageMover`, `NoteMarkdown`, `Mentions`, `Notes/{NoteHelper,NoteTidy}` (Vorschläge/Verwandtes ohne KI, Aufräumhilfe) | `notes`, `pages`, `spaces` |
| Sammlungen/DB | `Collections/*`, `CollectionTemplates`, `CollectionReport`, `InsertableLists` | `collections` |
| Einkauf/Vorrat/Rezepte | `Shopping/*` (`ShoppingTrip` = Einkauf als Aufgabe über `items.shopping_list_id`, hakt sich über den Observer ab; `ShoppingReminder` = Nachmittags-Push (`shopping:remind`, Knöpfe `push.shopping`), `PantryRefill` = Haken füllt den Vorrat (`shopping_lists.to_pantry`), `ShoppingNeeds` = Vorschläge aus Wochenplan, Vorrat und Kaufrhythmus, nur für die erste Liste; `ShoppingScan` = Serien-Scan, Stückzahl „2 × 500 g“), `ShoppingLists`, `Pantry`, `Recipe*` (`RecipeMeals` = passende Mahlzeit, gewählt oder aus Titel/Kategorie; `RecipePdfLayout` = PDF auf eine Seite; `RecipeNote` nur für den Autor), `MealPlan*`, `IngredientUnits` | `shopping-list`, `pantry`, `recipes` |
| Kalender | `Calendar/GoogleCalendar` (Abgleich `sync()`), `Calendar/GoogleExport` (eigene Termine nach Google, Tabelle `calendar_exports`, feste Event-ID, Merkmal `e11`), `CalendarEvents`, `CalendarFeed`, `IcsCalendar`, `Recurrence` | `calendar` |
| Wissen/Lernen | `Knowledge/*`, `BrainAi`, `BrainSearch`, `WeeklyInsights` | `knowledge`, `brain`, `learnings` |
| Suche (⌘K) | `Search/EntrySearch` (eigene Einträge je Bereich), `Search/SearchTerm` (Wörter, Phrasen, -Ausschluss, LIKE, Markierung), `Search/SearchFilter` (Zeitraum, Sortierung, nur Titel), `Search/DocumentSearch` (Paperless, Laufwerke, Google Drive, Mails – je Quelle eine eigene abbrechbare Anfrage `search.source` über Alpine `e11SourceSearch`; nicht als Livewire-Komponente, Livewire bündelt und reiht ein). App: `GET find`, `find/source/{source}` (`search` ist die Wertpapiersuche), `Drives/DriveIndexer` + `DriveFileText` (Suchindex `drive_files`, `drives:index` alle 10 min in Zeitscheiben; Inhalt je Laufwerk abschaltbar, PDF braucht `pdftotext`). MySQL: `MATCH … AGAINST`, sieht nur committete Zeilen → Test ohne Transaktion | `search-palette`, `search/index` |
| Dokumente/Paperless | `Paperless/*`, `Drives/*`, `Sharing` | `documents`, `drives`, `paperless-inbox` |
| Haushalt/Personen/Kinder | `Life/*` (`HouseholdAreas` = Zuständigkeiten, `WeekSync` = Wochenabsprache, PocketMoney, HabitTracker, GroupTrip, TripItinerary …) | `household`, `people`, `kids`, `groups` |
| Immobilien/Miete/Fahrzeuge | `RealEstate/*` (Helferzeiten: `HelperTime`; Überblick: `EstateTasks` = „Was ist zu tun?“ aller Bereiche, `EstateFigures` = Kennzahlen, `EstateReceipts` = Belegsuche, `EstateLedger` = Objektkonto, `EstateReport` = Jahresbericht und Belege-ZIP, `EstatePhotos` = Projektordner (Bilder verkleinert und verschlüsselt, ohne Ortsangabe), `EstateExpose` = Exposé je Zweck, `EstateBankFolder` = Unterlagen für die Bank, `EarningsValue` = Ertragswert nach ImmoWertV (Kostensätze jährlich anpassen), `Deposits` = Kautionsliste, `Landlord` = Vermieterdaten für alle, `BuildingParts` = Lebensdauer und Rücklage, `EstateMentor` = nächste Schritte, `StressTest` = Belastung über 24 Monate, `EstateEffect` = vorher/nachher beim Ändern, `TradesFile` = Gewerke-CSV; ob ein Objekt zählt, sagt `RealEstate::isOwned()`; `UtilityStatements::steps()/hints()` = Schritte und Umlage-Hinweise; Miete je Monat immer über `RealEstateTenant::owedIn()`/`coldRentIn()` (tageweise), Zahlungen: `RentPayments`; Steuer: `RealEstateTax::forYear()` rechnet, `BuildingDepreciation`, `RealEstateAsset`, `FifteenPercentLimit`, `TaxEntries` = Angaben je Jahr, `FiledYear` = abgegebener Stand, `TaxCatalogue` = „Was zählt wie?“, `TaxCase` = geerbt/geschenkt/verkauft/Gutachten (Besitzmonate immer über `monthsIn()`/`lastDayIn()`), `SaleGain` = § 23, `EstateTaxYear` = Prognose und Vorauszahlungen, `AnnexVDetails` = Rechenweg je Zeile und Vergleich, `AnnexV` = einzige Zuordnung zu Zeile/Kennzahl für Steuererklärung, PDF und Abtippen; Bescheid: `Tax/TaxAssessment`), `PropertyDisplay` | `real-estate`, `rental`, `vehicles` |
| Verträge/Briefe/Karten | `ContractAssistant`, `ContractOverview`, `LetterTemplates`, `CardCode`, `CardImages` | `contracts`, `letters`, `loyalty-cards` |
| Business/Karriere/Rechnungen | `Business/*`, `Career/*` | `business`, `career`, `work` |
| Odyssey-Plan (Lebensdesign, *Designing Your Life*) | Models `OdysseyPlan` / `OdysseySnapshot` / `OdysseyShare`; `Support/Life/OdysseyAssistant` (KI, Feature BRAIN); `OdysseyPlanPdfController` + View `odyssey.plan`; API `Api/V1/OdysseyController`; Command `odyssey:snapshot`; Kalender via `CalendarEvents` (Quelle LIFE); nächster Schritt → `QuickCapture::task` | `odyssey` |
| Steuererklärung & Rente | `Support/Tax`, `Support/Retirement` (→ `finance.md`) | `tax-return`, `retirement` |
| Vermögen/Netto/Cashflow | `wealth-plan`, `net-worth`, `cashflow`, `splits` (Modelle + Finance/Portfolio) | `wealth-plan`, `net-worth` |
| Smart Home / Wetter / VPN | `SmartHome/*` (`DeviceHealth` = stumme Geräte/Batterien, stündlich `smart-home:devices`, Ergebnis in `smart_home_connections.device_health`; `DeviceStory` + `Automation/RunStory` = „Warum?“; einfache Ansicht `smart-home.simple`), `ConnectionWatch`, `Weather` (Seiten nur `Weather::stored()`, geholt von `pages:warm`), `Vpn` | `smart-home`, `house` |
| Lesezeichen/Links | `Bookmark*`, `PageBookmarks`, `Links`, `LinkPreview`, `ExternalLinks` | `bookmarks`, `links-panel` |
| Reisen | `Life/TripItinerary`, `Life/TripPlanner` (Packlisten-Vorlagen, Mengen pro Teil skalieren mit Reiselänge = ceil(per7·Tage/7); `scaledQuantity`/`tripDays`), `GroupTrip`; Models `Trip`, `TripPackingItem` (`quantity`/`packed_count`), `ChecklistTemplate` (`packing` = [label, category, per7, scale]; Editor-View `trips.packing-templates`) | `trips` |
| Helpdesk/Admin/Betrieb | `Helpdesk/*`, `Admin/*`, `Operations/*`, `Onboarding`, `ActivityLog` | `admin`, `support`, `provision`, `emergency` |
| Scan/Barcode/QR | `Barcode`, `QrCode`, `CardCode`, `ProductLookup` (eigene Namen in `household_products`, dann Open Food Facts), `SmartCapture`, `QuickCapture` | `scan`, `quick-capture` |
| Journal/Zitate/Gewohnheiten | `Life/HabitTracker` (Hauptzahl `rate`), `HabitBreak` (Pausen; `Habit::isDueOn` = geplant und nicht pausiert, `isPlannedOn` = nur Zeitplan), `MorningBriefing`, `WeeklyDigest` | `journal`, `quotes` |
| Fokus & Zukunft (Nav-Gruppe `focus_future`, Reihenfolge: `focus_hub`, `odyssey`, `mandala`, `routine`, `focus`, `journal`, `reflect`, `impulses`) | `Life/FocusWay` (geführter Weg Tag/Woche/Ziele, Stationen mit erledigt-Status; `<x-focus-way module>` oben auf jeder Unterseite), View `focus.hub` (Schritte, Habits/Timeboxing heute, Werte in `users.focus_data['values']`); `mandala.index` (Mandala-Zielplan: Mitte + 8 Unterziele + je 8 Maßnahmen, `ReflectionEntry` kind=mandala); `reflect.index` (Aufreger, ABC, Rückblick/retro, 3 gute Dinge/gratitude – `ReflectionEntry` kinds, privat); `Support/Birkenbihl` (`methods()`/`impulseFor`/`extras()`/`diagram()`/`intro()`), View `impulses.index` (gelesen/gemerkt + `impulse_log` Streak + `notes` + `impulse_reminder` in `users.focus_data`, `User::addFocusNote`); `learn-tools.index` (ABC-/KaWa-Builder + Dekodieren → Notizen); tägliche Impuls-Erinnerung via Command `impulses:remind` (`SendImpulseReminders`, opt-in `focus_data['impulse_reminder']`); rotierende Reflexionsfrage im Tagebuch via `Support/Life/Journal::reflectionQuestion(Carbon)` → `journal_entries.reflection`; Dashboard-Widget `impulse` (in `DashboardWidgets::DEFAULT`) | `focus_hub`, `mandala`, `impulses`, `reflect` |
| Wunschliste | `WishlistPrices`, `PriceFinder` | `wishlist` |
| Geschützte Bereiche | `Security/Vault`, `RequireVault`, `VaultController`, `profile/vault-form`, `x-vault-lock`/`x-vault-sheet`, Model `TrustedDevice` (siehe `conventions.md`) |
| Profil/2FA/Einstellungen | `TwoFactor`, `AppSettings`, `Addons`, `Navigation`, `DashboardWidgets`, `Dashboards` (+ Model `Dashboard`: mehrere benannte Dashboards je Nutzer, Karten je Dashboard in `widgets`, `device` any/mobile/desktop; Auto-Wahl nach Gerät + Umschalter; legacy `users.dashboard_widgets` wird beim ersten Laden ins Default-Dashboard migriert) | `profile` (Reiter per `data-tab`, Anker `#tab-security` o. ä.), `modules`, `navigation`, `dashboard` |
| Inbox/Schnellerfassung | `InboxActions`, `QuickCapture`, `ConvertsToTask`, `TaskInput` | `inbox` |
| KI-Infrastruktur | `StructuredAi` (Basis), `AiFeatures`, `AiException`, diverse `*Ai` | — |

## Querschnitt
- **Concerns**: `app/Livewire/Concerns/` (`InteractsWithHousehold`, `InteractsWithPortfolio`,
  `InteractsWithBusiness`, `StoresAttachments`, `ProvidesLinkTargets`, `SuggestsTags`).
- **Anhänge/Uploads**: `StoresAttachments`, `PrefixAwareSignedUploadUrl`, `VideoPoster`.
- **Backups/DB**: `app/Support/Backup/*`, `DatabaseDump`, `DatabaseDump`.
- **Mobile-API**: `routes/api.php`, Tests `tests/Feature/Api*Test.php` (Muster für neue Endpunkte).
- **Suche**: globale Palette `livewire/search-palette.blade.php`, `BrainSearch`.
