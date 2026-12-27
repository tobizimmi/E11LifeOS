# Finanzen

UI: `resources/views/livewire/finance/index.blade.php` (Tabs) + `resources/views/finance/partials/*`
(`report`, `transactions`, `accounts`). Logik: `app/Support/Finance/*`. Models: `Transaction`, `BankAccount`,
`FinanceCategory`.

## Report (`app/Support/Finance/FinanceReport.php`)
- `FinanceReport::build($transactions, $from, $to, $options)` liefert `income`, `expenses`, `categories`,
  `byAccount`, 50/30/20-Gruppen (`needs`/`wants`/`savings`), `savingsTransfers`, Vergleichsperiode (`compare`).
- **Umbuchungen** (`category === 'transfer'`) zählen standardmäßig **nicht** in Einnahmen/Ausgaben
  (`includeTransfers` zum Einschließen). **Sparen** (Gruppe `savings`) ebenso optional (`includeSavings`).
- `byAccount`: Aufschlüsselung je Konto über `data_get($group->first(), 'account.name')` (Larastan-sicher statt
  Nullsafe links von `??`).
- Perioden/Bereiche: `app/Support/Finance/FinancePeriod.php` (`range('6m')`, `CUSTOM`, `customRange`,
  `previousRange`).

## Kategorien (`app/Support/Finance/FinanceCategories.php`)
- `all()` = feste (`fixed()`, jeweils `custom=false`) + eigene (`custom()`). `group($key)` ordnet
  `needs/wants/savings/income/transfer`. `isCustom()`, `label()`, `exists()`, `flush()` (Cache leeren – in Tests im
  `setUp`).
- Eigene Kategorien: Model `FinanceCategory` (household_id, user_id, key `cat_…`, label, icon, group). Haushalt wird
  über `Auth::user()->currentHousehold()?->id` aufgelöst und memoisiert. Löschen verschiebt Buchungen auf `other`.

## Buchungen & Import
- `Transaction`: u. a. `bank_account_id`, `amount`, `booked_on`, `counterparty`, `purpose`, `category`,
  `duplicate_of_id`, `review_ignored_at`. Beziehung `account` (BankAccount).
- Inline bearbeiten/löschen in `index.blade.php`: `editTransaction/updateTransaction/deleteTransaction`
  (`txEdit`-Array). Konto-Tab: `setBalance($accountId,$value)` setzt `balance`+`balance_on`.
- Import: `app/Support/Finance/BankCsvImporter.php` `importBookings()` – Within-Batch-Dedup (`$seen`) +
  per-Buchung try/catch (`Throwable`), damit eine kaputte Zeile nicht den ganzen Lauf kippt.
- **Umbuchungs-/Duplikaterkennung**: `app/Support/Finance/TransactionReview.php` (`transfers(...)` findet Paare
  gegenläufiger Beträge zwischen eigenen Konten). Bulk-Bestätigung `confirmAllTransfers()` in `index.blade.php`
  setzt beide Seiten auf `category='transfer'`.

## Monatsabschluss, Bankstatus, frei bis zum Gehalt
- `MonthClosing` (Seite `finance.closing`, API `finance/closing*`): offene Buchungen = Kategorie leer/`other`/`other_income` und nicht gesperrt.
  `assign()` lernt je `payeeKey` (alle offenen Buchungen + `FinanceRule`) und liefert Undo-Daten. Abgeschlossener Monat steht in
  `nav_preferences['finance_closed']` (`Y-m`).
- `BankStatus::for($user)` fasst `BankLink` (Zugang 90 Tage) und `BankConnection` (FinTS) zusammen; Erinnerung 7 Tage vorher in `banking:sync-links`.
- `SalaryPlan` („Mein Netto“, Seite `finance.net-pay`, API `finance/net-pay`, Karte `net_pay`): Ziele in % vom Netto (`users.salary_plan`, verschlüsselt). Übliches Netto = Median der letzten sechs
  Gehaltsmonate; jeder Monat wird an seinem eigenen Gehalt gemessen (fehlt es, am üblichen). Wohnen ist Teil des Alltags.
- `UntilSalary` baut auf `BalanceForecast` auf und zählt nur Konten mit regelmäßigen Abbuchungen bzw. Gehaltseingang.
- `WageCertificateAi` liest nur aus; gespeichert wird erst nach Bestätigung über `TaxReturnInput::setEntry`.

## Hinweise
- Kontostände/Netto: Finance-Konten (BankAccount) speisen `net-worth`/`wealth-plan`. Bank-synchronisierte Konten
  aktualisieren `balance` automatisch (siehe `app/Support/Banking/BankSync::storeBalances`).

## Kredite & Leasing (`financing.index`)
- Model `Financing` (persönlich, `user_id`); Immobilienkredite bleiben `RealEstateLoan`. Rechnung nur in
  `LoanSchedule` (Restschuld-Angabe der Bank `balance`/`balance_on` übersteuert, Sondertilgungen in `extra_payments`),
  Summen in `FinancingOverview`. Leasing ist **keine** Schuld im Nettovermögen (`remainingDebt()` = 0).
- Raten stecken meist schon in den Bankbuchungen → in `CashflowStatement` nur ohne Buchungen zu den Ausgaben addieren.

## Versicherungen (`insurance.index`)
- Policen sind Einträge der Vertragslisten; Zusatzfelder in `item.content['insurance']` (`Insurances`). Erkennung und
  Lücken-Check bleiben in `InsuranceCheck` (`provision.index`). `insurances:roll-dates` schiebt Fristen täglich weiter.

## Steuererklärung (`tax-return.index`) & Rente (`retirement.index`)
- Eingaben teilen sich Web und App: `TaxReturnInput` (Regeln, Personendaten, eigene Zahlen) und `PlanInputs`; API: `TaxReturnController`, `RetirementController`.
- `App\Support\Tax\*`: `TaxReturnFields` = alle Felder mit Zeile/Kennzahl (Schlüssel `n.gross`, `v.{id}.rent`, `kind.1.care`),
  `TaxReturnData` sammelt automatisch, `tax_returns.entries` enthält **nur** eigene Eingaben (überschreiben die gesammelten),
  `TaxReturnResult` schätzt, `TaxTips` = Tipps + Neuerungen, `TaxReturnPdf` = amtliche Formulare/ELSTER-Übersicht/Betrieb.
- **Jedes Jahr pflegen:** `TaxParameters::YEARS` (Tarif, Pauschalen), `deadlines()`, `TaxTips::news()`. Formulare liegen je Jahr in
  `resources/tax-forms/{Jahr}` (Seitenbilder + `fields.json` mit Kästen in pt); `FORM_YEAR` nennt das enthaltene Jahr.
- Person und Zahlen sind verschlüsselt und persönlich: nie in Haushalts-Exporte (`HouseholdAdmin::PERSONAL_TABLES`).
- `BusinessTax`: Rechtsform + `tax_mode` am `BusinessProfile`. Gewinn von Einzelunternehmen/Freiberuflern zählt immer in der
  eigenen Erklärung; Personengesellschaft nur mit Anteil; Kapitalgesellschaft gar nicht.
- `App\Support\Retirement\*`: Regeln des Altersvorsorgedepots in `PensionDepot`, Texte in `lang/de/pension-depot.php`,
  Eingaben in `users.pension_plan`.

## Finanz-Überblick & Berichte
- Dashboards: Model `FinanceDashboard`, Karten in `DashboardCards::all()` + `DashboardData::card()` + Blade
  `finance/cards/{key}`. Nur gespeicherte Kurse (`rows(..., storedOnly: true)`).
- **`FinanceScope`** bestimmt für Dashboards **und** Berichte, was zählt (leere Liste = alles). Formular: `ScopeChoices` +
  `finance/scope-fields`. Verlauf immer über `WealthHistory` (Portfolio aus `PortfolioSnapshot`, nicht aus dem Breakdown).
- `FinanceCoach` = Hinweise + laufender Monat (`finance:coach` täglich), `TaxSuggestions` = Steuererkennung (lernt je Empfänger).
- Berichte: `app/Support/Finance/Reports/*`. Neuer Abschnitt = Eintrag in `ReportSections::all()` + Methode in
  `ReportBuilder` (liefert Blöcke `kpis/table/bars/pairs/line/text/note/tip`, gezeichnet in `finance/reports/body`).
  `ReportRunner` meldet den Nutzer für Scheduler-Läufe an (Kategorien hängen an `Auth`). `finance:run-reports` alle 5 min.
- `Portfolio::snapshots()` ist aufsteigend sortiert → neuester Wert nur mit `reorder('taken_at', 'desc')`.
