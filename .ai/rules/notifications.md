# Benachrichtigungen (Web-Push, In-App, Pushover)

Zentrale Klasse: `app/Support/WebPush.php`. In-App-Glocke: `app/Support/InAppNotifications.php` (Laravel
`notifications`-Tabelle, `type='app'`, `data = {title, body, url, category}`). Kategorien:
`app/Enums/NotificationCategory.php` (`mail`/`important`/`general`, backed enum; `fromValue()`, `label()`,
`icon()`, `bundleTag()`, `bundleTitle()`). Service-Worker: `public/service-worker.js`. Models: `PushMessage`
(hat Spalte `category`), `PushSubscription`.

## `WebPush::send(user, title, body, url=null, urgent=false, pushover=true, actions=[], category=null, onTime=false)`
- `category ??= urgent ? 'important' : 'general'`. Immer zuerst `InAppNotifications::record(..., $lane)`; dann
  Pushover (falls `pushover_all`), dann Web-Push an alle `PushSubscription` (verschlüsselt wo möglich, sonst leere
  Push → SW holt Texte nach). `PushMessage` wird mit `category` angelegt.
- **Quiet Hours** (`push_quiet_from/until`): nicht-urgente Pushes warten und kommen gebündelt
  (`releaseQuiet()`, Command `ReleaseQuietPushes`). Urgent kommt sofort (Urgency `high`).

- **Feste Zeiten** (`notification_prefs['times']`, max. 3 Stunden, Standard aus; `NotificationTopics::times/saveTimes`):
  Nicht-Dringendes wartet und kommt über `releaseQuiet()` als **eine** Meldung je Zeit (`digest()`, Tag `e11-digest`),
  auch an App-Geräte und Pushover. Jede Zeit zählt einmal (Cache `push:slot:*`). Sofort kommen: `urgent`, `onTime: true`
  (vom Nutzer gewählter Zeitpunkt/Wert: Briefing, Wiedervorlage, Kursalarm) und Themen auf Stufe `now`.
- **Themen-Stufen** (`NotificationTopics`): `all`, `now`, `bell` (nur App), `off`. „Davon weniger“ = Stufe `bell`; im Push
  als signierter Link `push.less` (ohne Sitzung, CSRF-Ausnahme).

## Spuren/Bündelung (`present()`)
- Wartende Nachrichten werden **pro Kategorie** gruppiert; je Spur mit ≥3 Nachrichten eine Sammelmeldung mit
  eigenem `bundleTag()` (`e11-bundle-mail|important|general`) → auf dem Gerät getrennt. Einzelkarten via `card()`
  (Tag `e11-<id>`). Mail-Sammelmeldung verlinkt `mail.index`, sonst `notifications.index`.
- Krypto (VAPID ES256, RFC 8291 aes128gcm) ist in `WebPush` selbst implementiert (ohne Extra-Paket);
  `isConfigured()` braucht `services.webpush.public_key/private_key`.

## In-App-Center & Einstellungen
- `livewire/notifications/index.blade.php`: Filter **Alle / 📬 Mails / ❗ Wichtig** (`where('data->category', …)`,
  JSON-Pfad – geht in MySQL & SQLite), Kategorie-Label je Zeile.
- Profil: `livewire/profile/calm-notifications-form.blade.php` (feste Zeiten, Stufe je Thema);
  `livewire/profile/push-notifications-form.blade.php` (Geräte, Quiet Hours, Bündeln, Pushover, Testpush).

## Weiterleitungen
- Portfolio-Benachrichtigungen laufen über `app/Support/Portfolio/Notifier.php` `send(..., category=null)` →
  `WebPush::send(category:)` + Pushover. News/Alerts nutzen `important`.
- Tests: `tests/Feature/PushNotificationsTest.php`, `CalmNotificationsTest.php`, `NotificationCenterTest.php`. Achtung: ein Test-Stub, der
  `WebPush::send` überschreibt, muss die **volle Signatur** inkl. `?string $category = null, bool $onTime = false` tragen, sonst Fatal
  (inkompatible Signatur).
