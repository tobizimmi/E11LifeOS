# Changelog

Alle wichtigen Änderungen an E11LifeOS. Die oberste Versionsnummer ist die aktuelle Version;
jeder Deploy bekommt zusätzlich eine fortlaufende Build-Nummer.

## [1.335.1] – 2027-01-02

### Behoben
- **Keine Fehlermeldung mehr bei kurzen Ausfällen des Mail-Anbieters**: Meldet er, dass das Postfach vorübergehend nicht erreichbar ist, kommt erst nach 30 Minuten am Stück ein Hinweis. Ein falsches Passwort wird weiter sofort gemeldet.

## [1.335.0] – 2027-01-02

### Neu
- **Vorbereitung für die App**: Der Familienbildschirm in der iPhone- und iPad-App kann ab Build 121 nach deinem Türschloss an- und ausgehen, im Dunkeln die Helligkeit senken und sich für Gäste sperren lassen.

## [1.334.0] – 2027-01-02

### Neu
- **Familienbildschirm nach deinen Regeln an und aus**: Nimm Türschloss, Lichtschalter, Lampen, Sensoren oder Personen und verknüpfe sie mit UND und ODER. Je Gerät wählst du, welcher Zustand zählt. Deine bisherige Auswahl bleibt erhalten.

### Behoben
- **Türschloss als Binärsensor** fehlte in der Auswahl, wenn Home Assistant nicht sagt, was der Sensor misst.

## [1.333.0] – 2027-01-01

### Neu
- **Familienbildschirm nur an, wenn jemand da ist**: Wähle hinter dem Zahnrad Geräte aus deinem Smart Home, zum Beispiel Bewegungsmelder, Geräuschsensor oder Türschloss. Ist niemand da, wird der Bildschirm dunkel, und bei Bewegung oder unverschlossener Haustür geht er wieder an. Kommt vom Smart Home keine Antwort, bleibt er an.
- **Dunklen Bildschirm wecken**: Nach einem Tipp bleibt er 20 Minuten an. Die Zeit ist hinter dem Zahnrad einstellbar und gilt auch für den Nachtplan.

## [1.332.0] – 2027-01-01

### Neu
- **Familienbildschirm für Gäste sperren**: Mit dem Schloss in der Leiste zeigt er weiter alles, nimmt aber keine Eingaben an. Entsperren, Beenden und die Einstellungen gehen nur mit deinem Code, mit Face ID oder dem Passwort. Die Sperre hält auch nach einem Neustart, und nach dem Entsperren sperrt er auf Wunsch von selbst wieder. Den Code legst du hinter dem Zahnrad fest.

### Behoben
- **Sicherheit beim Anmelden mit Passkey**: Ein Baustein wurde aktualisiert, den präparierte Daten hätten ausbremsen können.
- **Einsprechen auf dem iPad**: Der Familienbildschirm hört wieder direkt zu, auch als App auf dem Startbildschirm. Nur wenn das iPad dabei stumm bleibt, hilft die Tastatur aus. Das merkt er sich für das Gerät, und „Direkt zuhören versuchen“ probiert es erneut.
- **Akku, Uhrzeit und WLAN des Tablets verschwinden**: Ein Tipp auf den Familienbildschirm schaltet ins Vollbild. Nach der Tastatur oder einem Wisch nach unten holt es der nächste Tipp zurück.

## [1.331.0] – 2026-12-31

### Neu
- **Familienbildschirm wechselt die Ansichten von selbst**: Hinter dem Zahnrad wählst du die Ansichten, auch Smart-Home-Dashboards, ihre Reihenfolge und wie lange jede bleibt, dazu den Übergang und zu welchen Uhrzeiten gewechselt wird. Eine lange Liste läuft erst ganz durch.
- **Das Wetter von draußen bewegt sich mit**: Regnet es gerade, regnet es auch auf dem Familienbildschirm, dazu Schnee, Nebel, Wolken, Gewitter, Sonne und Sterne. Als Bildschirmschoner gibt es die Ansicht „Uhr und Wetter“. Feuerwerk und Geburtstagsballons kommen an ihren Tagen zusätzlich.
- **Nachts dunkel**: Nach Zeitplan wird der Familienbildschirm schwarz, als wäre das Tablet aus. Jeden Tag gleich, Montag bis Freitag und Wochenende getrennt oder jeder Tag für sich. Ein Tipp holt alles für eine Minute zurück, ohne Code. In der Silvesternacht bleibt er bis 1 Uhr an.

### Behoben
- **Einsprechen auf dem iPad**, wenn die Seite als App auf dem Startbildschirm liegt: iPadOS hört dort nicht zuverlässig direkt zu. Jetzt öffnet sich gleich die Tastatur, und du sprichst über deren Mikrofon. Das Fenster lässt sich immer schließen. In Safari auf dem iPhone klappt das Einsprechen auch beim zweiten Mal.
- **Kleine Tablets im Hochformat** bekommen jetzt auch die Ansicht auf einen Blick. Uhr und Datum bleiben stehen, lange Listen laufen von selbst.
- **Auf dem Handy** bleiben Uhr und Datum ebenfalls oben, die Karten verschwinden unscharf dahinter.

## [1.330.0] – 2026-12-31

### Neu
- **Familienbildschirm feiert mit**: An Silvester und Neujahr gibt es jede Minute ein kurzes Feuerwerk, an Geburtstagen Ballons und Konfetti mit Glückwunsch. Alles bleibt dabei bedienbar. Die Geburtstage kommen aus „Personen“ und von den Kindern. Abschalten und ausprobieren geht über das Zahnrad.
- **Lange Listen laufen von selbst durch**, ruhig wie ein Abspann. Mit dem Finger übernimmst du jederzeit.

### Geändert
- **Familienbildschirm neu gestaltet**: Alles passt auf einen Blick, mit großer Uhr, Wetter daneben, dem nächsten Termin hervorgehoben und der Einkaufsliste nach Abteilungen. Vergangenes tritt zurück.

## [1.329.0] – 2026-12-31

### Neu
- **Familienbildschirm: Termine und Einkauf einsprechen**. „Zahnarzt am Donnerstag um halb elf“ zeigt erst, was verstanden wurde, und kommt dann in den Kalender. „Zwei Liter Milch, Brot und Eier“ steht sofort einzeln auf der Einkaufsliste und lässt sich zurücknehmen. Eintippen geht auch.
- **Ansichten wechseln**: Ein Tipp auf den Bildschirm blendet eine Leiste ein, mit Familie, Woche, Einkauf zum Abhaken und euren Smart-Home-Dashboards zum Schalten. Nach drei Minuten ohne Berührung kommt der Tag zurück. Die Leiste kann auch immer stehen bleiben.
- **Mehr Informationen**: Wetter, die nächsten Tage, Essen der Woche, Geburtstage, Countdown bis zur nächsten Reise und ein Zettel für alle. Ihr wählt, was ihr sehen wollt.
- **Eigene Fotos im Hintergrund**, die sich abwechseln. Wie lange jedes bleibt und wie dunkel sie sind, stellt ihr ein. Der Bildschirm bleibt an, wo das Gerät es erlaubt.

### Behoben
- **Seite ohne Gestaltung**: Kommen Stile und Skripte einmal nicht an, wie auf einem iPad gesehen, lädt sich die Seite selbst neu, statt unbrauchbar stehen zu bleiben.

## [1.328.0] – 2026-12-31

### Neu
- **Feuerwerk zum neuen Jahr**: Am 1. Januar gibt es den ganzen Tag beim Öffnen ein Feuerwerk, und genau um Mitternacht, wenn die Seite gerade offen ist. Wer an dem Tag nicht da war, sieht es in den zwei Wochen danach einmal. Ein Tipp beendet es. Und wer das Logo etwas länger festhält, erlebt vielleicht auch unterm Jahr etwas.

## [1.327.2] – 2026-12-30

### Behoben
- **Vorräte und Orte**: Eine Seite, die während einer Aktualisierung offen war, meldete beim nächsten Tipp einen Fehler. Jetzt geht sie einfach weiter.

### Geändert
- **Fehlerliste**: Ist ein Mailserver kurz nicht erreichbar, kommt dafür keine Meldung mehr. Erst wenn es eine halbe Stunde anhält, steht es in der Liste. Am Mailkonto selbst siehst du den Grund weiterhin sofort.
- Sicherheitsupdate für ein Hilfspaket (`ws` 8.23.4).

## [1.327.1] – 2026-12-30

### Geändert
- **Verbrauchsdatum eintippen**: „15062028“ genügt, die Punkte setzt das Feld selbst. Steht auf der Packung nur Monat und Jahr, reicht „062028“, dann gilt der letzte Tag des Monats. In der iPhone-App geht das auch bei anderen Daten weit in der Zukunft, etwa bei Ausweisen, TÜV und Versicherungen, und jeder Kalender kann jahresweise springen.

### Behoben
- **Krisenvorrat in der iPhone-App**: Die Auswahl zwischen normalen Vorräten und Krisenvorrat bleibt nach dem Hinzufügen stehen.

## [1.327.0] – 2026-12-30

### Neu
- **Krisenvorrat**: Unter „Vorräte“ gibt es jetzt zwei Bereiche, normale Vorräte und Krisenvorrat. Der Krisenvorrat ist nach dem Monat sortiert, in dem etwas aufgebraucht sein muss. Dasselbe mit anderem Datum steht einzeln. Rezepte und Essensvorschläge rühren ihn nicht an, bis du auf „Jetzt verbrauchen“ tippst.
- **Monatliche Erinnerung**: Ab einem halben Jahr vor dem Verbrauchsdatum meldet sich die App einmal im Monat mit allem, was bald wegmuss.
- **Vorräte bearbeiten**: Ein Tipp auf den Namen öffnet den Eintrag. Bisher ging das nur in der Sammlung.
- **Orte auf der Karte**, nach dem Einschalten: Jeder Ort zeigt das Symbol seiner Kategorie. „In der Nähe“ sortiert die Liste nach Entfernung.
- **Eigene Kategorien für Orte** mit Name und Symbol. Löschst du eine, bleiben ihre Orte unter „Sonstiges“.
- **Kurzhinweis bei Orten**, zum Beispiel „Gutes Schnitzel“: Er steht direkt in der Liste und auf der Karte, und die Suche findet ihn.
- **Angebote beobachten**: Neben dem Einkaufswagen gibt es einen Stern. Er setzt das Produkt oder deine Suche auf die Merkliste, noch ein Tipp nimmt es wieder herunter.

## [1.326.1] – 2026-12-30

### Geändert
- **Alter auf einen Blick**: Es steht in der Personenliste neben dem Namen und oben bei der Person.
- **Geburtstage direkt eintippen**: „05011990“ oder „5.1.90“ genügt, die Punkte setzt das Feld selbst. Bei Personen geht es auch ohne Jahr. In der iPhone-App tippst du so auch alle anderen Daten in der Vergangenheit ein, den Kalender gibt es weiter daneben.

### Behoben
- **Personen: Geburtstag, Nummern, Adresse und Notizen** stehen wieder oben bei der Person. Seit dem Umbau waren sie unter den Verlauf gerutscht. Am Handy springt die Ansicht nach dem Antippen direkt zur Person.

## [1.326.0] – 2026-12-30

### Neu
- **Mit iPhone-Kontakten abgleichen** (mit der neuen iPhone-App, zu Beginn aus): Ändern sich Name, Nummern, E-Mail-Adressen, Geburtstag oder Adresse im iPhone, übernimmt E11LifeOS das bei Personen, die es hier schon gibt. Was du hier selbst geändert hast, bleibt. Bei Unterschieden auf beiden Seiten entscheidest du. Notizen und Geschenkideen bleiben unberührt.
- **Ins iPhone-Adressbuch übernehmen**: Änderst du hier Name, Nummern, E-Mail, Geburtstag oder Adresse, fragt die App, ob das auch im iPhone gelten soll. Du siehst jede Änderung vorher und wählst aus. Ohne dein Ja schreibt sie nichts. Den Knopf dafür gibt es auch bei jeder Person.

## [1.325.2] – 2026-12-30

### Geändert
- **Beim Klingeln steht nur noch die Anzahl**: Statt langer Texte zeigt das iPhone zum Beispiel „Anna Berg · 📌 2“ und bei einem nahen Geburtstag „🎂 05.01.“. Gezählt werden alle offenen Punkte unter „Nicht vergessen“, du musst nichts mehr einzeln freigeben. Den Text sieht dort niemand.
- **Personenliste**: Neben jedem Namen steht, wie viele Merkpunkte offen sind.
- **Erledigte Merkpunkte** lassen sich beim Bearbeiten wieder öffnen.

## [1.325.0] – 2026-12-30

### Neu
- **Personen: alles auf einen Blick**: Jede Person hat jetzt „Nicht vergessen“ für Merkpunkte, „Demnächst“ mit Geburtstag, Aufgaben und Terminen und einen Verlauf mit Anrufen, Treffen, Notizen und deinen Mails.
- **Notizen zu Personen**: Sie sind verschlüsselt und nur für dich sichtbar, außer du teilst sie mit dem Haushalt. Vertrauliche Notizen öffnen sich nur mit den geschützten Bereichen. Aus einer Notiz wird mit einem Tipp eine Aufgabe oder eine Geschenkidee, und sie kann dich an einem Tag erinnern.
- **Melde dich mal wieder**: Stelle je Person ein, nach wie vielen Tagen du erinnert werden willst.
- **Mehrere Nummern und E-Mail-Adressen** je Person, dazu Gruppen wie Familie, Freunde oder Arbeit.
- **Hinweis beim Klingeln** (mit der neuen iPhone-App): Ruft eine Nummer an, die du bei einer Person gespeichert hast, zeigt das iPhone den Namen, einen nahen Geburtstag und die Anzahl offener Merkpunkte.

### Behoben
- **Gelöschte Personen**: Wurde eine Person in der App gelöscht, fehlten nach dem Zurückholen ihre Geschenkideen.

## [1.324.3] – 2026-12-30

### Behoben
- **Lesezeichen: „Neuer Link“** öffnet wieder das Formular. Der Knopf oben auf der Seite hatte keine Wirkung.
- **PDF-Gestaltung: „Speichern“ oben** speichert jetzt auch. Bisher ging es nur mit dem Knopf weiter unten.

## [1.324.2] – 2026-12-30

### Behoben
- **Rezepte: „Auf welche Liste?“ ist jetzt immer zu sehen**: Bei Rezepten mit vielen Zutaten stand die Frage außerhalb des sichtbaren Bereichs, und die Zutaten landeten still auf der Standardliste. Jetzt steht sie direkt über dem Knopf, auch im Essensplan.

## [1.324.1] – 2026-12-29

### Behoben
- **Einkaufslisten oben in der Leiste** lassen sich am Handy wieder flüssig nach links und rechts wischen. Das Verschieben per Ziehen ist dafür weggefallen. Die geöffnete Liste rückt von selbst ins Bild.
- **Leiste unten am Handy**: „Bereiche“ sitzt auf schmalen Geräten und bei großer Schrift nicht mehr so nah am Rand.

## [1.324.0] – 2026-12-29

### Neu
- **Rezepte: Auf welche Liste?**: Bei „Auf die Einkaufsliste“ wählst du oben gut sichtbar die Liste, auch eine geteilte. Vorgewählt ist deine Standardliste, und der Knopf nennt die gewählte Liste. Dasselbe gilt im Essensplan, mit der neuen App auch auf dem iPhone.

## [1.323.3] – 2026-12-29

### Neu
- **Weitere Admins in Gruppen**: Als Admin machst du andere Mitglieder ebenfalls zum Admin. Auch sie laden dann Personen ein.

### Behoben
- **Einladen in Gruppen**: Wer kein Admin ist, sah vom Einladungslink nichts und auch keinen Grund dafür. Jetzt steht dort, wer einladen kann. Bei Admins steht dabei, dass der Link für beliebig viele Personen gilt.
- **Wer den Link sieht**: die Admins der Gruppe, immer auch die Person, die sie angelegt hat, und Admins von E11LifeOS in Gruppen, denen sie angehören. Die Person, die eine Gruppe angelegt hat, kann niemand entfernen.

## [1.323.1] – 2026-12-29

### Behoben
- **Geteilte Einkaufslisten fragen immer zuerst**: Auch wenn du sie über eine Gruppe öffnest, siehst du den Inhalt erst nach „Annehmen“. Deine eigene Liste bleibt so lange stehen.
- **Gleicher Name, verschiedene Listen**: Bei geteilten Listen steht dabei, von wem sie sind, zum Beispiel „Einkaufsliste · Anna“. So verwechselst du sie nicht mit deiner eigenen.
- **Wer sieht das?** nennt jetzt die Personen in deinem Haushalt beim Namen. Sie sehen gemeinsame Listen immer, egal welche Gruppe angehakt ist.

## [1.323.0] – 2026-12-29

### Neu
- **Geteilte Einkaufslisten annehmen**: Teilt jemand eine Einkaufsliste über eine Gruppe, bekommst du eine Einladung in der Glocke und auf der Einkaufsliste. Nach „Annehmen“ steht die Liste oben bei deinen eigenen.
- **Dieselbe Ansicht für alle**: Geteilte Listen zeigen jetzt auch Mengen, Notizen, Abteilungen und angeheftete Notizen. Alle in der Gruppe können Artikel hinzufügen, ändern, scannen, abhaken und entfernen. Umbenennen, teilen und löschen kann nur der Haushalt, dem die Liste gehört.
- **Wer hat es eingetragen?**: Auf geteilten Listen steht unter jedem Artikel, wer ihn wann eingetragen hat. Bei allen anderen Listen findest du es, wenn du den Artikel antippst.
- **Standardliste**: Lege fest, auf welcher Liste schnell hinzugefügte Artikel landen, zum Beispiel über „+“, die Suche, Siri, Rezepte oder Seiten. Das gilt nur für dich und geht auch mit einer geteilten Liste. Vorrat und Geschenkideen bleiben immer in deinem Haushalt.

## [1.322.1] – 2026-12-29

### Geändert
- **App freigeben**: Unter „Geschützte Bereiche“ steht bei jeder Anmeldung der App, wann sie zuletzt benutzt wurde. Das Handy, das du gerade benutzt, steht oben.

## [1.322.0] – 2026-12-29

### Neu
- **Seitenbaum am Handy ziehen**: Halte im Menü eine Seite oder Tabelle gedrückt und ziehe sie an ihre Stelle, auch in eine andere Seite.
- **Hoch oder runter verschieben**: Statt des Fensters, das den Baum verdeckt, erscheint unten eine kleine Leiste mit ↑ und ↓. Der Eintrag ist markiert und bleibt sichtbar, auch nach „Verschieben in“.

### Behoben
- **Geschützte Tabellen** wie „Verträge & Dokumente“ lassen sich im Baum verschieben, ohne sie vorher zu entsperren. Öffnen, umbenennen und löschen geht weiter nur entsperrt.

## [1.321.1] – 2026-12-29

### Behoben
- **Neuer Eintrag in einer Sammlung**: Statt des Titelfelds erschien im Browser Programmtext, und der Titel ließ sich nicht eingeben. Das Feld funktioniert wieder.

## [1.321.0] – 2026-12-29

### Neu
- **Tabellen in Seiten filtern, sortieren und berechnen**: Unter jeder einfachen Tabelle steht jetzt „Filtern, sortieren und rechnen“. Ein Tipp macht daraus an derselben Stelle eine Sammlung mit Filtern, Summen, Formeln und passenden Spalten, zum Beispiel für Datum, Betrag oder Bilder. Die Inhalte kommen mit, die frühere Tabelle bleibt unter „Versionen“.

### Behoben
- **Breite Tabellen in Seiten** lassen sich am Handy wieder nach rechts wischen, beim Lesen und beim Schreiben.

## [1.320.0] – 2026-12-29

### Neu
- **Befunde mit mehreren Dateien**: Beim Bearbeiten eines Befunds fügst du weitere Dokumente hinzu oder entfernst einzelne. Entferntes liegt 30 Tage im Papierkorb. Wählst du beim Hochladen mehrere Dateien, gehören sie jetzt zusammen zu einem Befund.

### Behoben
- **Menüleiste unten am Handy** wanderte nach dem Tippen manchmal mit nach oben. Sie blendet sich jetzt aus, solange die Tastatur offen ist, und rückt danach wieder an den Rand, auch nach der Rückkehr aus einer anderen App.

## [1.319.0] – 2026-12-29

### Neu
- **Original am Rezept**: Fotos und PDFs, aus denen du ein Rezept importierst, bleiben am Rezept erhalten. Beim Prüfen stehen sie gleich daneben, später am Ende des Rezepts unter „Original des Imports“. Fehlt etwas, siehst du dort nach. Sehen kann sie nur dein Haushalt, auch wenn du das Rezept teilst.

### Sicherheit
- Ein ungenutzter Zugang zu Dateien, den Laravel von sich aus anbietet, ist abgeschaltet.

## [1.318.0] – 2026-12-29

### Sicherheit
- **Vorrat**: Über die Schnittstelle der App konnte ein angemeldetes Mitglied eines anderen Haushalts auf demselben Server unter bestimmten Umständen gemeinsame Einträge ändern oder löschen. Das ist geschlossen. Zwei neue automatische Prüfungen rufen ab jetzt bei jeder Änderung alle Aktionen als fremde Person auf.
- **Belege und andere Fotos** gehen ohne Aufnahmeort und Kameradaten an die KI.
- **Konto oder Haushalt löschen** entfernt jetzt wirklich alle zugehörigen Dateien, auch Tagebuchfotos, Logos und angehängte Dokumente. Dateien gemeinsamer Seiten bleiben.

### Behoben
- **Übergabeprotokoll**: Nacheinander aufgenommene Fotos ersetzten sich gegenseitig. Jetzt kommen sie dazu und lassen sich einzeln entfernen. Ebenso bei Anfragen an den Support und in Tabellen.
- **Belege, Lohnsteuerbescheinigung, Depotauszüge und Dokumente für Tabellen** werden gründlicher ausgelesen, und auch sehr große Fotos funktionieren.

## [1.317.0] – 2026-12-29

### Verbessert
- **Gleichzeitig bearbeiten, letzte Lücken geschlossen**: Ändern zwei Personen zugleich Schlagwörter oder Kategorien, bleiben beide Änderungen erhalten. Rechnungszeilen, Miteigentümer und Vertragstexte werden nicht mehr ungefragt ersetzt. Auch Formulare, die schon mit der Seite gefüllt sind (Immobilien, Reisen, Fahrzeuge, Tabellen, Küchenregeln und weitere), behalten, was andere inzwischen geändert haben.

### Behoben
- Fragt die App nach, weil jemand dasselbe Feld geändert hat, und du speicherst noch einmal, wird nur dieses eine Feld überschrieben. Bisher gingen dabei auch andere Änderungen der zweiten Person verloren.

## [1.316.0] – 2026-12-29

### Neu
- **Befunde & Dokumente im Gesundheitsbereich**: Lade zu jeder Person Befunde, Laborwerte, Arztbriefe oder Bilder als PDF oder Foto hoch, mit Datum, Arzt und Notiz. Auf Wunsch gehört ein Dokument zu einem Termin oder einer Vorsorge. Dateien, Titel, Arzt und Dateiname sind verschlüsselt gespeichert. Nur du siehst sie, und nur solange der Bereich entsperrt ist. Nichts davon geht an Paperless oder die KI.
- **Entwürfe für Rezepte**: Ein importiertes oder begonnenes Rezept bleibt erhalten, auch wenn du die Seite neu lädst oder schließt. Es steht in der Rezeptliste oben unter „Entwürfe“, bis du es speicherst oder verwirfst.

### Behoben
- **Rezept aus mehreren Fotos**: Nacheinander ausgewählte Fotos ersetzten sich gegenseitig, sodass nur die letzte Seite gelesen wurde. Jetzt kommen sie dazu. Du siehst, wie viele Fotos gewählt sind, und kannst einzelne entfernen. Dasselbe gilt für Mail-Anhänge, weitere Rezeptfotos und „Tabelle oder Seite erstellen“.
- Fehlt auf den Fotos die Zutatenliste, sagt die App das deutlich.
- **Listen nach dem Löschen**: Ging es danach zurück zur Liste, stand das Gelöschte dort noch, bis man neu lud. Jetzt ist die Liste gleich aktuell.

## [1.315.0] – 2026-12-29

### Behoben
- **Rezepte aus Fotos und PDFs**: Zutaten und Mengen gingen verloren, weil Fotos vor dem Auslesen zu stark verkleinert wurden. Sie werden jetzt in höherer Auflösung und gründlicher gelesen, auch wenn die Zutaten in mehreren Spalten und Gruppen stehen. Das kann etwas länger dauern.

### Verbessert
- War etwas nicht eindeutig lesbar, steht beim Rezept, was du prüfen solltest.
- Auch Tabellen und Seiten aus Fotos werden genauer ausgelesen.

## [1.314.0] – 2026-12-29

### Neu
- **Einzelnes aus dem Backup holen** (für Administratoren): Im Papierkorb unter „Backup“ wählst du einen Stand, suchst einen Eintrag und holst nur diesen. Was es heute nicht mehr gibt, landet mit Dateien unter „Gelöscht“ und lässt sich von dort zurückholen. Was heute anders aussieht, bekommt die alten Werte als frühere Version. Überschrieben wird nichts. Gefunden wird nur, was du auch in der App sehen darfst.

## [1.313.0] – 2026-12-29

### Neu
- **Frühere Werte zurückholen**: Wird in einem Eintrag etwas überschrieben oder geleert, bleibt der alte Wert 30 Tage erhalten: bei Personen, Reisen, Immobilien, Verträgen und anderen Tabellen, Aufgaben, Finanzen, Gesundheit und vielem mehr. Im Papierkorb unter „Geändert“ siehst du, was vorher dort stand und was jetzt dort steht, und holst es zurück.
- **Datenbank-Sicherung alle zwei Stunden**: Zusätzlich zur nächtlichen Sicherung, zwei Tage lang aufbewahrt und verschlüsselt außer Haus kopiert, wenn das eingerichtet ist.

### Verbessert
- **Nächtliche Sicherungen** werden nach Tagen aufbewahrt. Bisher konnten viele Updates an einem Tag ältere Sicherungen verdrängen.
- Der Systemzustand sagt deutlich, wenn keine Kopie außerhalb des Servers eingerichtet ist.

## [1.312.0] – 2026-12-29

### Neu
- **Papierkorb**: Gelöschtes bleibt 30 Tage erhalten, egal ob im Browser oder in der App gelöscht: Seiten, Aufgaben, ganze Tabellen mit allen Einträgen, Rezepte, Reisen, Immobilien, Buchungen und vieles mehr, immer mit Bildern und Dateien. Du findest ihn unter „Profil & Einstellungen“ › „Deine Daten“. Was der ganze Haushalt sehen konnte, kann auch jeder daraus zurückholen. Geschütztes ist nur nach Face ID oder Passwort zu sehen.
- **Rückgängig auch mit Dateien**: Einträge mit Bildern oder Dateien lassen sich nach dem Löschen direkt zurückholen und fragen nicht mehr extra nach.

## [1.311.0] – 2026-12-29

### Neu
- **Gemeinsam an einer Seite schreiben**: Zwei Personen können gleichzeitig auf derselben Seite schreiben. Oben steht, wer gerade noch schreibt, und die Texte werden alle paar Sekunden zusammengeführt. Ändern beide genau dieselben Wörter, bleiben beide Fassungen untereinander stehen.
- **Gleichzeitig dasselbe Formular**: Hat jemand anderes inzwischen ein anderes Feld geändert, bleibt diese Änderung beim Speichern erhalten. Habt ihr dasselbe Feld geändert, sagt dir das Formular, was dort jetzt steht, bevor deine Fassung gilt. Längere Texte werden zusammengeführt.

### Neu (App 1.10, Build 92)
- Seiten, auf denen gerade noch jemand anderes schreibt, werden beim Speichern zusammengeführt, auch nach Änderungen ohne Internet.
- Bei Rezepten und vielen Listen (z. B. Personen, Karten, Orte) fragt die App nach, wenn jemand dasselbe Feld inzwischen geändert hat.

## [1.310.0] – 2026-12-29

### Neu
- **Frühere Versionen bei Rezepten**: Bei jeder Änderung bleiben die letzten drei Versionen erhalten, egal ob du im Browser oder in der App änderst. Im Rezept unter „…“ › „Frühere Versionen“ siehst du Zutaten und Schritte und holst eine Version zurück. Die jetzige bleibt dabei erhalten. Gehen Zutaten oder Schritte verloren, wird die Version davor immer gesichert, und die letzte vollständige wird nie verdrängt.

### Behoben (Schutz vor Datenverlust)
- **Bearbeiten in der App löscht nichts mehr nebenbei**: Was die App nicht mitschickt, bleibt jetzt überall unverändert. Verloren gingen bisher: Erinnerungszeit bei Gewohnheiten, Jahrestag bei Personen, Geburtsdatum bei Kindern, Name bei Sparplänen, Beschreibung bei Depots, Notiz bei geteilten Ausgaben, Daten bei Förderungen und Darlehens-Abrufen, Notizen bei Depot-Positionen.
- **Kaufkurs**: Wer in der App eine Position aus Buchungen änderte, fror damit den Kaufkurs ein. Er folgt jetzt weiter den Buchungen, bis du ihn selbst änderst.
- **Seiten**: Ein Häkchen setzen löscht nicht mehr Titelbild und Aussehen der Seite. Wird der ganze Text entfernt, bleibt die Fassung davor immer erhalten, auch bei Notizen und in Gruppen.
- **Rechnungen und Aufteilungen** werden ganz oder gar nicht gespeichert, auch wenn etwas dazwischenkommt.

### Behoben (App 1.10, Build 91)
- Offline geänderte Einträge, Seiten und Reisen überschreiben nur noch das Feld, das du geändert hast, nicht mehr den ganzen Eintrag.
- Bricht beim Laden einer Seite oder eines Rezepts die Verbindung ab, lässt sich nichts Leeres mehr darüber speichern.
- Frühere Versionen bei Rezepten im Menü „…“.

## [1.309.0] – 2026-12-29

### Behoben
- **Instagram-Import**: Instagram vergibt über „Teilen“ jetzt kürzere Links (`instagram.com/share/…`). Der Import findet den Beitrag dahinter wieder. Ist der Text gekürzt, sucht er in weiteren Quellen nach dem längeren. Klappt es nicht, steht da jetzt der Grund und was du tun kannst.
- **Zutaten aus der App**: Rezepte, die in der App angelegt oder bearbeitet wurden, zeigten im Browser keine Zutaten, und beim Speichern dort gingen sie verloren. Menge, Einheit und Name werden jetzt richtig übernommen. Bestehende Rezepte zeigen ihre Zutaten wieder.
- **Menü hinter den Rezepten**: Das Menü „…“ im Seitenkopf liegt jetzt vor dem Inhalt, auf allen Seiten.
- Mehr Rezeptseiten lassen sich ohne KI lesen, auch wenn ihre Daten kleine Fehler haben.

### Verbessert
- **Importieren** steht auf dem Handy oben direkt neben „+“, nicht mehr im Menü.

### Sicherheit
- Rezepte, die ein anderer Haushalt mit dir teilt, ließen sich über die App-Schnittstelle ändern und löschen. Das geht jetzt nicht mehr, wie im Browser.
- Der Import folgt Weiterleitungen nur zu geprüften öffentlichen Adressen, begrenzt die Größe von Seiten, Bildern und Archiven und nimmt nur echte Bilder an.

## [1.308.0] – 2026-12-28

### Neu
- **Rückgängig und Wiederholen in Tabellen**: Mit den Pfeilen ↶ und ↷ über der Tabelle oder mit Strg+Z und ⌘Z (mit Umschalttaste: wiederholen). Zurück gehen geänderte Werte, Titel und Notizen, verschobene Karten und Kalendereinträge und Änderungen an mehreren Einträgen auf einmal. Bis zu 50 Schritte, sieben Tage lang. Jeder nimmt nur die eigenen Änderungen zurück; was inzwischen jemand anders geändert hat, bleibt.
- **Gelöschte Spalten** lassen sich mit allen Werten zurückholen.

### Neu (App 1.10, Build 88)
- **Rückgängig in Tabellen**: Nach jeder Änderung erscheint kurz „Geändert · Rückgängig“. Über der Tabelle bleiben „Rückgängig“ und „Wiederholen“, solange die App läuft, auch ohne Internet.
- **Wiederholen auf Seiten**: Neben „Zurück“ gibt es beim Schreiben jetzt auch „Wiederholen“.

## [1.307.0] – 2026-12-28

### Neu
- **Überschriften und Trennlinien im Seitenbaum**: Sie gliedern Seiten und Tabellen, ohne selbst eine Seite zu sein. Du fügst sie über das Listen-Symbol neben „Geteilt“ oder „Privat“ ein oder über „…“ genau über einer Seite. Umbenennen, verschieben und löschen geht wie bei Seiten. Im geteilten Teil sehen sie alle im Haushalt.

### Neu (App 1.10, Build 87)
- **Überschriften und Trennlinien** auch im Seitenbaum der App: „…“ an einer Seite, dann „Überschrift darüber“ oder „Trennlinie darüber“.
- **Mitrollen beim Ziehen** auch in Fenstern, zum Beispiel in den Notizen eines Eintrags.

## [1.306.0] – 2026-12-28

### Neu
- **Tabellen und Listen beim Schreiben**: Eingebettete Sammlungen, Aufgaben, Einkaufslisten und Kalender sind jetzt auch beim Schreiben echt. Du siehst die Einträge und änderst sie direkt dort, auch die gewählte Ansicht bleibt an der Seite.

### Behoben
- Beim Löschen einer Seite erschien die Abfrage für die geschützten Bereiche. Grund war der Bereich „Dokumente“ unter der Seite, der sich von selbst neu lud. Die Sperre erscheint jetzt nur noch, wenn du etwas Geschütztes öffnest.

### Neu (App 1.10, Build 85)
- **Mitrollen beim Ziehen**: Hältst du einen Baustein an den Rand, rollt die Seite mit.
- **Farbe und volle Breite**: Unter „…“ einer Seite. Beides gilt auch im Browser.
- **Seitenbaum**: Umbenennen mit Symbol, duplizieren und löschen über „…“. „Abschnitte anordnen“ bestimmt, was du siehst und in welcher Reihenfolge.
- **Tabellen vergleichen**: Woran derselbe Eintrag erkannt wird, wählst du für beide Tabellen selbst, zum Beispiel an der Artikelnummer.
- **Kalender einer Sammlung**: Monat oder Woche. An ⠿ ziehst du einen Eintrag auf einen anderen Tag, Uhrzeit und Dauer bleiben.
- **Filter in eingebetteten Sammlungen**: Filtern und Sortieren direkt auf der Seite. Die Auswahl bleibt auf diesem iPhone.
- **Notizen eines Eintrags**: Schreiben wie auf einer Seite, mit Bildern mitten im Text. Gespeichert wird von selbst.
- **Erfolge ansehen**: Im Erfolgsjournal unter „Woche und Monat ansehen“.
- Eine wartende Änderung in einem geschützten Bereich fragt nur noch einmal nach Face ID und geht raus, sobald du den Bereich öffnest.

## [1.305.1] – 2026-12-28

### Neu
- **Bausteine am Handy ziehen**: Auch in der Webversion auf dem Handy steht ⠿ jetzt neben dem Absatz, in dem du schreibst. Ziehen verschiebt ihn, am Rand rollt die Seite mit. Tippen zeigt alles Weitere.

### Neu (App 1.10, Build 84)
- **Direkt schreiben**: Tippe in den Text einer Seite und schreib los. Return beginnt den nächsten Absatz und führt Listen fort, Löschen am Anfang verbindet zwei Absätze.
- **„/“ und „[[“**: Alle Bausteine und Seiten beim Tippen, auch eine neue Unterseite. „# “, „- “ und „[] “ wandeln die Zeile sofort um.
- **⠿ an jedem Baustein**: Halten und ziehen verschiebt ihn. Tippen wandelt um, dupliziert, lagert als Unterseite aus oder löscht. Der Pfeil in der Leiste nimmt die letzte Änderung zurück.

## [1.305.0] – 2026-12-28

### Neu
- **Tabelle oder Seite aus Foto, PDF, Text oder Webseite**: Bei „Second Brain fragen“ oder in einer Sammlung unter „…“. Aus jeder Liste wird eine Tabelle, zum Beispiel aus einem Kassenzettel, aus einem Artikel eine Seite. Du prüfst und änderst alles, bevor es gespeichert wird, und kannst Zeilen auch an eine bestehende Tabelle anhängen. Zum Lesen geht die Quelle an die Claude-API (Anthropic).
- **Direkt auf der Seite schreiben**: Tippe in den Text und schreib los, ohne Formular. Alles speichert sich von selbst, mit „Fertig“ liest du wieder.
- **Neue Seiten sofort**: „Neue Seite“ öffnet ein leeres Blatt. Gespeichert wird erst, wenn etwas darauf steht.
- **Bausteine anfassen**: Neben jedem Absatz erscheint ⠿. Ziehen verschiebt ihn. Tippen wandelt ihn um (Text, Überschrift, Liste, Checkliste, Zitat, Hinweis, Aufklapper), verdoppelt oder löscht ihn. Auf dem Handy steckt das hinter „¶“ in der Leiste.
- **Unterseiten beim Schreiben**: „[[Neuer Name“ legt die Seite gleich an, „/“ kennt „Neue Unterseite“, und ein Baustein oder ganzer Abschnitt wird mit einem Tipp zur eigenen Seite mit Link.
- **Aussehen**: Symbol antippen und auswählen, eine Farbe über die Seite legen oder sie in voller Breite zeigen.

### Behoben
- „Als Vorlage“ erscheint jetzt bei jeder Seite.

## [1.304.0] – 2026-12-28

### Neu
- **Seitenbaum im Menü**: Oben im Menü wechselst du zwischen „Bereiche“ und „Seiten“. Dort stehen Seiten und Tabellen zusammen in einem Baum, und eine Tabelle kann unter einer Seite liegen.
- **Baum anpassen**: Ziehen, umbenennen, Symbol ändern, verschieben, duplizieren, als Favorit merken und löschen, alles direkt im Baum über „…“. Welche Abschnitte du siehst und in welcher Reihenfolge, bestimmst du für dich allein.
- **Finden im Baum**: Ein Suchfeld zeigt passende Seiten und Tabellen mit ihrem Ort.
- **Art der ersten Spalte**: Text, Zahl, Datum, Telefon, E-Mail oder Web-Adresse. Sortieren, Filtern und die Summe darunter richten sich danach. Was nicht passt, bleibt als Text stehen.
- **Auf- und Abrunden** unter jeder Zahlenspalte, von zwei Nachkommastellen bis auf Tausender. In Formeln gibt es dafür AUFRUNDEN und ABRUNDEN.
- **Vergleichen** (in der Sammlung unter „…“): zwei Spalten mit Unterschied in Zahl und Prozent, bis zu fünf Einträge nebeneinander oder zwei ganze Tabellen. Der Unterschied lässt sich als Spalte behalten.
- **Eigene Vorlagen für Seiten**: Mit „Als Vorlage“ wird aus jeder Seite eine Vorlage. Platzhalter wie {{datum}}, {{woche}} oder {{ich}} füllen sich beim Anlegen, und Vorlagen lassen sich auch in eine bestehende Seite einfügen.

## [1.303.0] – 2026-12-28

### Neu
- **Erfolgsjournal**: Jeden Tag fünf gute Dinge und eine Sache, die du gelernt hast. Es steht bei „Routinen & Tagebuch“ ganz oben. Nur du siehst es, die Texte werden verschlüsselt gespeichert.
- **Erinnerung nach deiner Zeit**: Vorgabe ist 20:30 Uhr. Du änderst die Uhrzeit oder schaltest sie aus, direkt unter dem Erfolgsjournal. Sie kommt nur, solange etwas fehlt, und in einer eingetragenen Pause gar nicht.
- **Tage in Folge**: Auf der Startseite und in „Mein Tag“ siehst du, ob es für heute erledigt ist und wie viele Tage du in Folge geschafft hast.
- **Erfolge nachlesen**: Der neue Bereich „Erfolge“ zeigt eine Woche oder einen Monat auf einen Blick.
- **Gelerntes behalten**: Mit einem Tipp liegt es bei den „Erkenntnissen“ und kommt dort zum Wiederholen zurück.

### Geändert
- „Drei gute Dinge“ in der Reflexion ist im Erfolgsjournal aufgegangen. Alte Einträge bleiben dort lesbar.

### Sicherheit
- Drei mitgenutzte Pakete aktualisiert: die Prüfung von E-Mail-Adressen, das Lesen von HTML für PDFs und ein Hilfspaket für Texte. Alle hatten neu gemeldete Schwachstellen.

## [1.302.0] – 2026-12-28

### Neu (App 1.10, Sammlungen)
- **Erste Spalte umbenennen**: Steht jetzt auch in „Sammlung einrichten“ bei den Spalten.
- **Direkt in der Tabelle ändern**: Tippe auf ein Feld, um nur diesen Wert zu ändern. Haken setzt du mit einem Tipp, und langes Drücken auf den Namen benennt den Eintrag um.
- **Neue Auswahl beim Ausfüllen**: Fehlt bei einem Auswahlfeld etwas, legst du es gleich dort an.
- **Schon beim Anlegen verknüpfen**, und mit „Speichern und noch einen anlegen“ mehrere Einträge hintereinander eintragen.
- **Notizen lesbar**: Überschriften, Listen, Bilder und Checklisten erscheinen formatiert statt als Rohtext.
- **Als Tabelle für Excel** ausgeben, nach bis zu fünf Spalten sortieren und einzelne Einträge auf „Nur für mich“ stellen.
- **Sammlungen in Seiten** zeigen auch Formeln, Verknüpfungen und Zusammenfassungen.

## [1.301.0] – 2026-12-28

### Neu (Seiten)
- **Termine direkt in der Seite eintragen**: Der eingefügte Kalender nimmt jetzt Termine an, zum Beispiel „Zahnarzt 15 Uhr“ mit einem Tag daneben.
- **Link als Karte mit Vorschau**: Aus einer Webadresse wird eine Karte mit Titel, Text und Bild. Tippe „/“ und wähle „Link als Karte mit Vorschau“, oder füge die Adresse bei „Liste einfügen“ ein. Die Webseite wird nur beim Einfügen gelesen, das Bild liegt danach bei dir.

### Neu (Sammlungen)
- **Feed**: Zeigt Einträge untereinander zum Durchlesen, mit Bild, Feldern und Text. Das Neueste steht oben.
- **Filtern nach einer Verknüpfung**: Zum Beispiel nur, was mit einer bestimmten Person oder einem Fahrzeug verknüpft ist. Das geht auch bei „Einfärben nach Regel“.

### Neu (Finanzen)
- **Buchungen und Depot-Positionen verknüpfen**: Über „Verknüpfen mit …“ an Seiten, Aufgaben und Einträgen, bei einer Buchung über ihre Dokumente oder mit einer Spalte „Verknüpfung“ mit dem Ziel „Buchung“ oder „Depot-Position“. Nur du siehst sie, und nur, solange der geschützte Bereich offen ist. In der App erscheinen sie nicht.

### Neu (App 1.10)
- Feed, Karten mit Vorschau, Termine im eingefügten Kalender und Filter nach einer Verknüpfung gibt es auch in der App.

### Behoben
- **Uhrzeit an einem gewählten Tag**: „Zahnarzt 15 Uhr“ landet im Kalender jetzt am ausgewählten Tag statt heute oder morgen.
- **Mehrere Bausteine nacheinander einfügen**: Der zweite ersetzt nicht mehr den ersten.

## [1.300.1] – 2026-12-28

### Behoben
- **Aufgaben auf dem iPhone**: Die Seite passt wieder auf den Bildschirm und lässt sich nicht mehr in alle Richtungen verschieben. Das Antippen eines Feldes im Querformat und schnelles doppeltes Tippen vergrößern die Seite nicht mehr; mit zwei Fingern geht es weiterhin.
- **Listen bei den Aufgaben**: „Heute“, „Geplant“, „Alle“, „Meine“ und „Erledigt“ sind auf dem Handy alle auf einmal zu sehen, ohne seitliches Wischen.
- **Kalender einer Sammlung**: Die Knöpfe oben ragen auf dem Handy nicht mehr über den Rand.

## [1.300.0] – 2026-12-28

### Neu (Sammlungen)
- **Einzelne Zellen einfärben**: Eine Farbregel gilt auf Wunsch nur für die eine Zelle, zum Beispiel alle Preise über 200 € in Rot.
- **Neue Spaltenart „Dokumente & Mails“**: Zeigt, wie viel an einem Eintrag hängt. Titel erscheinen dort nicht, sie bleiben im geschützten Bereich.

### Neu (Seiten)
- **Wochenplan einfügen**: Was es heute und in den nächsten Tagen zu essen gibt.
- **Kalender mit wählbarem Zeitraum**: Heute, 7, 14 oder 30 Tage.
- **Smart Home einfügen**: Ein Licht oder Gerät schalten oder eine Szene starten, direkt in der Seite. Schlösser, Tore und die Alarmanlage gibt es dort nicht.

### Neu (App 1.10)
- **@ beim Tippen**: Beim Schreiben einer Seite schlägt @ und ein Name passende Seiten, Personen, Reisen und mehr vor.
- **Zeitstrahl**: Was zu früh beginnt, schiebst du jetzt auch in der App nach hinten.
- Alle neuen Bausteine, Farben und Spalten gibt es auch in der App.

## [1.299.0] – 2026-12-28

### Neu (Sammlungen)
- **Automationen für Sammlungen**: „Wenn ein Eintrag angelegt wird“ und „wenn sich ein Feld ändert“ sind neue Auslöser. Neu als Aktion: einen Eintrag anlegen oder ein Feld des Eintrags setzen, zum Beispiel bei Status „Fertig“ das Datum von heute. Private Einträge und geschützte Sammlungen bleiben außen vor, denn das Protokoll sieht der ganze Haushalt.
- **Wiederkehrende Einträge**: Eine Vorlage legt ihren Eintrag täglich, wöchentlich, monatlich oder jährlich von selbst an, zum Beispiel „Zählerstand ablesen“. Einzustellen neben „Neuer Eintrag“ unter „…“.
- **Standard-Vorlage**: Neue Einträge beginnen auf Wunsch immer mit derselben Vorlage.
- **Zeitstrahl mit Reihenfolge**: „Wartet auf“ zeigt mit Linien, was nach was kommt. Beginnt etwas zu früh, wird es rot, und mit einem Tipp rutscht alles dahinter nach hinten.
- **Fortschritt aus Untereinträgen**: Eine „Zusammenfassung“ kann jetzt auch die Untereinträge zählen, zum Beispiel wie viel Prozent erledigt sind.

### Neu (App 1.10)
- Alles davon gibt es auch in der App. Verschieben im Zeitstrahl geht vorerst nur im Web, die App zeigt zu frühe Einträge rot an.

## [1.298.0] – 2026-12-28

### Neu (Sammlungen)
- **Formeln können mehr**: Neben Zahlen rechnen sie jetzt mit Texten und Datumsangaben, zum Beispiel `WENN({Menge} > 10; "viel"; "wenig")` oder `{Fällig} - HEUTE()`. Spalten und Beispiele setzt du mit einem Tipp ein. Stimmt etwas nicht, steht darunter, was fehlt, sonst gleich das Ergebnis für den ersten Eintrag.
- **Neue Spaltenart „Knopf“**: Ein Tipp ändert mehrere Felder auf einmal, zum Beispiel „Bezahlt am“ auf heute und den Status auf „Fertig“. Auf Wunsch legt er dazu eine Aufgabe an oder fragt vorher nach.
- **Filtern nach Berechnetem**: Formeln, Zusammenfassungen und Werte aus Verknüpfungen lassen sich jetzt filtern und richtig sortieren.
- Diagramme lassen sich auch nach dem Ergebnis einer Formel aufteilen.

### Neu (App 1.10)
- Formeln, Knöpfe und die neuen Filter gibt es auch in der App. Zum Drücken eines Knopfs braucht sie Internet.

## [1.297.0] – 2026-12-28

### Neu (Sammlungen)
- **Diagramm**: Eine Sammlung zeigst du jetzt auch als Balken, Linie oder Anteile. Du wählst, wonach aufgeteilt wird und was zählt, zum Beispiel die Summe der Preise je Art oder die Einträge je Monat. Tippst du auf einen Balken, siehst du seine Einträge.
- **Galerie**: Sammlungen mit einer Bild-Spalte zeigst du als Bilder mit Titel.
- Beides geht auch in Seiten und lässt sich als Ansicht speichern.

### Neu (Seiten)
- **Vorlage „Startseite“**: Heutige Aufgaben, Termine, Demnächst und Unterseiten nebeneinander. Weitere Listen, Diagramme und Karten fügst du dazu.

### Behoben
- Beim Tippen in ein Textfeld bot der Browser Passkey und Passwort an, zum Beispiel beim Anlegen einer Spalte. Das Passwortfeld ist jetzt nur noch da, wenn ein geschützter Bereich wirklich danach fragt.
- Die Leiste unten blieb nach dem Drehen des iPhones mitten im Bild hängen. Sie rückt jetzt wieder an den Rand.
- Leere Zellen einer Tabelle in Seiten sind wieder so hoch wie eine Zeile.

### Neu (App 1.10)
- Diagramm und Galerie gibt es auch in der App, das Diagramm auch ohne Internet. Unter „Einfügen“ findest du neu „Zwei Spalten“.

## [1.296.0] – 2026-12-28

### Neu (alles mit allem verknüpfen)
- **@ findet alles**: Tippe in einer Seite @ und den Namen. Du findest Seiten, Aufgaben, Einträge, Rezepte, Personen, Orte, Reisen, Fahrzeuge, Immobilien und deine Mails. Mit @ und einem Tag legst du eine Erinnerung an.
- **„Verknüpft mit“ in mehr Bereichen**: Auch Personen, Orte, Reisen, Fahrzeuge und Immobilien zeigen, womit sie verbunden sind und welche Seiten sie erwähnen.
- **Verknüpfung mit festem Ziel**: Eine Spalte „Verknüpfung“ kann nur Personen, nur Aufgaben oder nur Einträge einer bestimmten Sammlung anbieten.
- **Neue Spaltenart „Wert aus Verknüpfung“**: Zeigt zum Beispiel die Telefonnummer der verknüpften Person oder den nächsten TÜV des Fahrzeugs. Ändert sich der Wert dort, ändert er sich auch hier.
- **Karte in Seiten**: Füge eine Person, einen Ort, eine Reise, ein Fahrzeug oder eine Immobilie als Karte mit den wichtigsten Angaben ein.
- Jeder sieht nur, was er im jeweiligen Bereich sehen darf. Löschst du etwas, verschwinden seine Verknüpfungen, „Rückgängig“ holt sie zurück.

### Neu (App 1.10)
- Alles davon gibt es auch in der App. „Link“ beim Bearbeiten einer Seite sucht jetzt im ganzen Tool statt nur in Seiten.

## [1.295.0] – 2026-12-28

### Neu (Sammlungen)
- **Formular für andere**: In den Einstellungen einer Sammlung schaltest du ein Formular per Link ein. Wer den Link hat, füllt es ohne Konto aus, daraus wird ein Eintrag. Von der Sammlung selbst ist nichts zu sehen. Das Formular hat immer ein Enddatum und eine Höchstzahl an Einträgen, und du bestimmst die Felder. Bei geschützten Sammlungen gibt es kein Formular.
- **Neue Spaltenart „Ort mit Adresse“**: Ein Tipp auf das Symbol öffnet die Adresse in Karten.
- **Karte**: Hat eine Sammlung Adressen, kannst du die Einträge auf einer Karte zeigen, auch in einer Seite. Die Karte ist aus, bis du sie für die Sammlung einschaltest, denn dafür gehen die Adressen an OpenStreetMap. Titel und andere Felder bleiben hier.

### Sicherheit
- Der Baustein, der Seitentext in HTML umwandelt, ist auf dem neuesten Stand (league/commonmark 2.12.0). Die gemeldete Lücke steckte in einer Funktion, die E11LifeOS nicht nutzt.

## [1.294.0] – 2026-12-28

### Sicherheit
- **Sammlungen mit Verträgen sind geschützt**: Sie öffnen sich erst nach Face ID oder Passwort, genau wie die Vertragsübersicht. Solange sie zu sind, fehlen ihre Einträge auch in Suche, Seiten und App, und Benachrichtigungen nennen keinen Namen. Im Kalender bleibt nur das Datum stehen.
- **Jede eigene Sammlung schützen**: In den Einstellungen der Sammlung unter „Geschützter Bereich“. Dort nimmst du den Schutz auch wieder weg.

### Neu (Seiten)
- **Finanzen, Depot und Gesundheit in Seiten**: Vermögen, Einnahmen und Ausgaben, Budgets, Depot, Verträge und Gesundheitstermine lassen sich einfügen. Das klappt nur in privaten Seiten ohne öffentlichen Link und nur, solange der geschützte Bereich entsperrt ist.

## [1.293.0] – 2026-12-28

### Neu (Seiten)
- **Sammlungen in Seiten bedienen**: Eine eingebettete Sammlung zeigst du jetzt als Tabelle, Liste, Karten, Board, Kalender oder Zeitstrahl. Werte ändern, Einträge anlegen, suchen und filtern geht direkt in der Seite. Die gewählte Ansicht merkt sich die Seite.
- **Aufgaben in Seiten**: Neben den Aufgaben der Seite kannst du auch heutige, kommende, deine oder alle offenen Aufgaben einfügen. Abhaken und Ergänzen klappt an Ort und Stelle.
- **Einkaufsliste in Seiten**: Abhaken und ergänzen, ohne die Seite zu verlassen.
- **Inhalt einer anderen Seite einfügen**: Einmal schreiben, auf mehreren Seiten zeigen. Eine Änderung erscheint überall, auch wenn du sie direkt im eingefügten Block machst.

### Neu (App 1.10)
- **„Einfügen“ beim Bearbeiten einer Seite**: Tabelle, Hinweis, Ausklapper, Aufgaben, Kalender, Sammlung, Einkaufsliste oder der Inhalt einer anderen Seite.
- **Tabellen in Seiten bearbeiten**: Zellen antippen und schreiben, Zeilen und Spalten hinzufügen oder löschen.
- Sammlungen, Aufgaben und Einkaufslisten in Seiten lassen sich auch in der App direkt bedienen.

## [1.292.0] – 2026-12-28

### Neu (Sammlungen)
- **Filter in Gruppen**: Fasse mehrere Filter zusammen, zum Beispiel „offen“ und dazu „heute fällig oder überfällig“. Je Gruppe wählst du, ob einer oder alle Filter zutreffen müssen.
- **Mehr unter der Tabelle**: Tippe unten in einer Spalte und wähle, was dort steht: Summe, Durchschnitt, Median, kleinster und größter Wert, wie viele ausgefüllt oder leer sind, Prozent, frühestes oder spätestes Datum. Geht jetzt bei jeder Spaltenart.
- **Summen je Gruppe**: Gruppierst du eine Tabelle, stehen die Summen neben jeder Gruppe.

### Neu (App 1.10)
- **Auswählen**: Mehrere Einträge anhaken, dann ein Feld ändern, kopieren oder löschen.
- **Gruppieren** in Liste, Tabelle und Karten. Gruppen und Untereinträge lassen sich zuklappen.
- **Einfärben nach Regel**, Filter in Gruppen und die Auswertungen unter der Tabelle lassen sich jetzt auch in der App einstellen.

### Behoben
- Eine in der App gespeicherte Ansicht vergisst die zweite Sortierung nicht mehr.

## [1.291.0] – 2026-12-28

### Neu (Sammlungen)
- **Neue Spaltenarten**: Telefon und E-Mail öffnen mit einem Tipp Anruf oder Mail. „Laufende Nummer“ zählt von selbst hoch, auf Wunsch mit Kürzel wie „RE-12“. „Angelegt am“, „Angelegt von“ und „Zuletzt geändert“ füllt die App aus.
- **Zeitraum**: Ein Datum kann ein Ende haben, zum Beispiel 28.12. bis 02.01. Im Kalender steht der Eintrag an jedem dieser Tage, im Zeitstrahl als Balken. Verschiebst du ihn, wandert das Ende mit.
- **Einfärben nach Regel**: Unter „…“ legst du fest, welche Einträge eine Farbe bekommen, zum Beispiel überfällige rot. Das gilt in Tabelle, Liste und Karten.
- **Spaltenbreite**: Am Computer ziehst du den rechten Rand einer Spalte, sonst wählst du die Breite bei der Spalte. Lange Texte zeigst du auf Wunsch ganz.

## [1.290.0] – 2026-12-28

### Neu (Sammlungen)
- **Untereinträge**: Ein Eintrag kann zu einem anderen gehören, zum Beispiel „Fliesen“ zu „Küche“. In der Tabelle stehen sie eingerückt darunter und lassen sich zuklappen. Löschst du den oberen, rücken die unteren auf und gehen nicht verloren.
- **Vorlagen für Einträge**: Speichere einen Eintrag als Vorlage. Neue Einträge beginnen dann mit seinen Feldern, Notizen und Checklisten.
- **Duplizieren**: Kopiert einen Eintrag mit Feldern, Notizen, Schlagwörtern und Untereinträgen. Dateien bleiben beim Original.
- **Mehrere Einträge zugleich ändern**: „Auswählen“ antippen, Einträge anhaken, dann ein Feld ändern, kopieren oder löschen. Das Löschen lässt sich rückgängig machen.
- **Nach mehreren Spalten sortieren**, zum Beispiel erst nach Stand, dann nach Datum. Gespeicherte Ansichten merken es sich.
- **Nach mehr gruppieren**: auch nach Person, Datum, Haken und Sternen. Gruppen lassen sich zuklappen.
- **Export für Excel** als CSV, genau mit den Einträgen, die du gerade siehst.

### Verbessert
- Das Suchfeld einer Sammlung findet jetzt auch Text in Feldern, Notizen und Schlagwörtern.
- „Kapitel 2“ steht beim Sortieren vor „Kapitel 10“.

## [1.289.0] – 2026-12-28

### Verbessert
- **Sammlungen am Handy**: Statt mehrerer Knopfreihen steht oben nur noch das Nötigste. Die Ansicht wählst du in einem Feld, Einstellungen, Import und Bericht liegen hinter „…“. Beim Wischen durch eine Tabelle bleibt die erste Spalte stehen.
- „Wer sieht diese Sammlung?“ steht jetzt in den Einstellungen der Sammlung.

## [1.288.0] – 2026-12-28

### Neu (Sammlungen & Seiten)
- **Spalten direkt in der Tabelle bearbeiten**: Tippe auf den Namen einer Spalte. Dort änderst du Name, Art, Darstellung, Sortierung und Reihenfolge, blendest sie aus oder löschst sie. „＋ Spalte“ steht am rechten Ende der Tabelle.
- **Zahlen so, wie sie gemeint sind**: Zahl, Zahl ohne Tausenderpunkt, Euro, Franken, Dollar, Pfund, Prozent oder eine eigene Einheit wie kg oder km, dazu die Nachkommastellen. Summen nutzen dieselbe Darstellung.
- **Datum nach Wahl**: kurz, mit Wochentag, ausgeschrieben, nur Monat und Jahr oder nur das Jahr. Auf Wunsch mit Uhrzeit.
- **Art einer Spalte ändern**: Aus Text wird eine Zahl, ein Datum oder eine Auswahl, die Werte ziehen mit um. Passt etwas nicht, sagt die App vorher, wie viele Werte das betrifft.
- **Umbenennen, wo es steht**: Die erste Spalte heißt nicht mehr zwingend „Titel“. Auch Namen von Sammlungen, Einträgen und Seiten änderst du durch Antippen.
- **Space direkt an der Seite wählen**, ohne die Seite erst zu bearbeiten.

### Verbessert
- Wird eine Spalte umbenannt, rechnen Formeln mit ihr weiter.

## [1.287.1] – 2026-12-28

### Behoben
- **Seiten warten nicht mehr auf abonnierte Kalender**: Antwortete ein Kalender langsam, luden Startseite und Menü jedes Mal mehrere Sekunden, besonders nach einem Update. Jetzt holt die App Kalender nur noch im Hintergrund, und der letzte Stand übersteht auch Updates.
- **Strichcodes scannen im Browser**: Die Erkennung kommt jetzt mit leicht unscharfen Bildern zurecht, wie sie aus der Hand entstehen, und nutzt die volle Auflösung der Kamera. Wird nichts erkannt, sagt ein Hinweis, was hilft.
- Nachts zwischen 0 und 5 Uhr steht auf der Startseite „Gute Nacht“ statt „Guten Morgen“.

## [1.287.0] – 2026-12-28

### Neu
- **Wochenrückblick**: Sonntags zeigt die App, was du geschafft hast und was du immer wieder verschiebst. Dazu schlägt sie einen Plan für die neue Woche vor: Liegengebliebenes und Wichtiges ohne Datum, verteilt auf Tage mit freier Zeit. Du änderst einzelne Tage oder lässt etwas, wie es ist. „Rückgängig“ nimmt alles zurück. Sonntags um 18 Uhr kommt eine Erinnerung, abschaltbar auf der Seite.
- **Wegzeiten zu Terminen**: „Mein Tag“ zeigt bei Kalenderterminen mit Adresse, wann du losmusst, und rechnet Hin- und Rückweg mit ein. Das ist zu Beginn aus. Schaltest du es ein, gehen deine Startadresse und die Adressen der Termine an die Kartendienste von OpenStreetMap, nie Titel oder Namen. Beim Ausschalten wird deine Adresse gelöscht.

## [1.286.0] – 2026-12-28

### Neu
- **Familien-Tag**: Die Tage aller im Haushalt nebeneinander, mit der freien Zeit von jedem. Aufgaben ohne Zuständigen vergibst du mit einem Tipp, deine eigenen gibst du genauso ab. Der andere kann annehmen oder zurückgeben. Zu finden in „Mein Tag“ oben rechts.
- **Privates bleibt privat**: Private Termine und Aufgaben der anderen siehst du dort nicht. Wer möchte, zeigt sie als „belegt“, nur mit Uhrzeit und Dauer. Das ist zu Beginn ausgeschaltet und gilt für jeden selbst.
- **Vorrat füllt sich selbst**: Beim Bearbeiten einer Liste schaltest du „Gekauftes in den Vorrat legen“ ein. Dann erhöht jeder Haken im Laden den Vorrat. Haken wieder weg, und der Vorrat stimmt wie vorher.

## [1.285.0] – 2026-12-28

### Neu
- **Nachmittags-Hinweis zum Einkauf**: Ist die Liste voll und noch kein Einkauf geplant, fragt die App um 16 Uhr per Mitteilung, wann du gehst. In der iPhone-App tippst du direkt auf „Heute“, „Morgen“ oder „Samstag“. Dieselbe Liste kommt frühestens nach drei Tagen wieder, sonntags und in deinen Ruhezeiten nie. Die Uhrzeit änderst du beim Bearbeiten der Liste, dort schaltest du den Hinweis auch aus.

## [1.284.0] – 2026-12-28

### Neu (Einkauf & Alltag)
- **Fehlt noch etwas?** Die Einkaufsseite schlägt vor, was fehlen könnte: Zutaten für die Gerichte der nächsten sieben Tage, Vorräte unter dem Mindestbestand und was ihr regelmäßig kauft. Einzeln oder alles zusammen übernehmen. „Nicht nötig“ blendet einen Vorschlag für eine Woche aus.
- **Besorgungen mitnehmen**: Steht ein Einkauf im Tag, bietet die App Aufgaben wie „Paket abgeben“ oder „Geschenk besorgen“ an, die auf dem Weg liegen. Ein Tipp plant sie für denselben Tag ein, „Rückgängig“ nimmt es zurück.
- **Gelernte Dauer**: Bei erledigten Aufgaben in „Mein Tag“ stellst du ein, wie lange es wirklich gedauert hat. Die nächste Aufgabe mit demselben Namen rechnet damit, genauso der nächste Einkauf.

### Verbessert
- **Kompakte Startseite am Handy**: „Das braucht dich heute“ zeigt eine Zeile pro Eintrag, die Knöpfe öffnen sich beim Antippen. Aufgaben hakst du direkt vorne ab.

### Behoben
- „Mein Tag“ nennt beim Vorschlag „Kochen“ keine Rezepte mehr, die ein anderes Mitglied als privat markiert hat.

## [1.283.0] – 2026-12-28

### Neu (Mein Tag)
- **Mein Tag**: Termine, Aufgaben, Einkauf und Pläne eines Tages an einem Ort, mit der Zeit, die verplant und noch frei ist. Zu finden auf der Startseite und unter Aufgaben, für heute und die nächsten sechs Tage.
- **Tag planen mit einem Tipp**: Die App schlägt bis zu drei wichtige Aufgaben und passende kleine vor, nie mehr, als in den Tag passt. Du tauschst oder streichst, was nicht passt, und übernimmst. „Rückgängig“ nimmt die Verschiebungen zurück.
- **Mehr als Aufgaben**: Kochen aus dem Wochenplan, Gewohnheiten wie Sport, Wege und Eigenes planst du mit einem Tipp ein, auf Wunsch mit Uhrzeit. Eine abgehakte Gewohnheit zählt auch dort.
- **Drei Wichtige**: Mit dem Stern markierst du höchstens drei Aufgaben am Tag. Es sind dieselben wie unter „Fokus & Time Boxing“.
- **Tagesroutine**: Morgens planst du darin den Tag, abends den nächsten.

## [1.282.0] – 2026-12-28

### Neu (Einkauf & Tagesplan)
- **Einkaufen einplanen**: Stehen genug Artikel auf der Liste, schlägt die Startseite vor, den Einkauf für heute, morgen oder Samstag einzuplanen. Ab wie vielen, stellst du beim Bearbeiten der Liste ein, voreingestellt sind 8. Auf der Einkaufsseite wählst du auch jeden anderen Tag.
- **Aufgabe, die mitdenkt**: „Einkaufen gehen“ zeigt die aktuelle Zahl der Artikel, führt direkt zur Liste, zählt mit 45 Minuten im Tag und hakt sich ab, sobald die Liste leer ist.
- **Artikel scannen**: Neuer Knopf auf der Startseite, unter „Anlegen“ und beim langen Druck auf das App-Symbol. Die Kamera bleibt offen, jeder Artikel landet sofort auf der Liste, noch einmal gescannt sind es zwei. Unbekanntes benennst du einmal, danach wird es erkannt. QR-Codes gehen, wenn eine Artikelnummer darin steckt.

## [1.281.2] – 2026-12-27

### Verbessert
- **Paperless-Ausfall bremst nicht mehr**: Antwortet Paperless nicht, fragt die App eine Minute lang nicht erneut und zeigt sofort einen Hinweis. Bisher wartete jede Suche und jede Dokumentenseite 10 Sekunden. Hochladen wird weiter jedes Mal versucht.

## [1.281.1] – 2026-12-27

### Verbessert
- **Startseite wartet nicht mehr auf den Wetterdienst**: Wetter und abonnierte Kalender holt die App alle 30 Minuten im Hintergrund. Antwortet ein Dienst nicht, bleibt der letzte Stand stehen.
- **Messung langsamer Seiten** (Admin, System): Sie nennt jetzt den Baustein und den Dienst, auf den gewartet wurde.

## [1.281.0] – 2026-12-27

### Neu (Sicherheit)
- **Browser mit der iPhone-App freigeben**: Ab App-Version 1.7 erlaubst du einen neuen Browser direkt in der App: Nummer vergleichen, mit Face ID bestätigen, fertig. So kommst du auch wieder hinein, wenn Safari seinen Schlüssel verloren hat. Zu finden unter Einstellungen, „Konto & Sicherheit“.
- Fragt ein Gerät nach einer Freigabe, kommt die Mitteilung sofort, auch in den Ruhezeiten.

## [1.280.0] – 2026-12-27

### Neu (Sicherheit)
- **Freigaben hängen fest am Browser**: Jedes freigegebene Gerät hat jetzt einen eigenen Schlüssel, den keine Seite auslesen kann, und beweist ihn bei jedem Öffnen neu. Ein kopiertes Cookie allein öffnet nichts mehr.
- **Einmal neu freigeben**: Das erste Gerät verknüpfst du mit deinem Passkey und einem Code per E-Mail. Das geht nur dieses eine Mal. Alle weiteren Browser erlaubst du von dort mit der vierstelligen Nummer oder mit einem Notfallcode. Die iPhone-App ist davon nicht betroffen.

## [1.279.0] – 2026-12-27

### Neu (Sicherheit)
- **Geschützte Bereiche nur mit Passkey**: Auf Wunsch öffnet dein Passwort Finanzen, Gesundheit und Dokumente nicht mehr, nur noch Face ID, Touch ID, Windows Hello oder ein YubiKey. Ein mitgelesenes Passwort ist dort dann wertlos. Einschalten: Profil, „Anmeldung & Sicherheit“, „Geschützte Bereiche“.
- **Passkey verloren?** Dann hilft ein Notfallcode zusammen mit deinem Passwort. Der letzte Passkey lässt sich nicht aus Versehen löschen.
- **iPhone-App**: Mit der Einstellung nimmt die App dein Passwort nur in den ersten 15 Minuten nach ihrer Freigabe, um Face ID einzurichten. Ab App-Version 1.7 bleibt die Anmeldung fest auf diesem iPhone und zieht nicht mehr mit einem Backup um.

### Neu (Administration)
- **Anmeldungen**: Unter Admin siehst du jede Anmeldung und jeden Fehlversuch aller Konten mit Zeit, Gerät und Adresse, dazu wer gerade gesperrt ist.
- **Sperre nach Fehlversuchen**: Nach fünf falschen Passwörtern ist die Anmeldung mit Passwort 15 Minuten gesperrt, danach 30 und 60, für Web und App zusammen. Passkeys und deine freigegebenen Browser gehen weiter, damit dich niemand aussperren kann. Unter „Anmeldungen“ hebst du eine Sperre sofort auf.

### Verbessert (Sicherheit)
- Einen Passkey zu entfernen braucht bei eingerichteten geschützten Bereichen jetzt eine Bestätigung.

## [1.278.0] – 2026-12-27

### Neu (Finanzen)
- **Mein Netto**: Was dein Gehalt für Alltag, Wohnen, Spaß und später hergeben sollte, was es wirklich war, und für die letzten zwölf Monate ein Haken oder Kreuz je Ziel. Dein übliches Netto kommt aus den Buchungen, eine Sonderzahlung verzerrt es nicht.
- **Eigene Ziele**: Starte mit 50/30/20 oder der strengeren Vorlage 50/5/20 und passe die Prozente an, auch über dein Profil. Ergänze bis zu acht eigene Ziele, zum Beispiel „Urlaub höchstens 10 %“ oder „Geschenke höchstens 50 €“. Notgroschen und die 300-fache Summe der 4-%-Regel stehen gleich dabei.
- Zu finden unter Finanzen oben neben „Monatsabschluss“, auf Wunsch auch als Karte im Finanz-Überblick.

## [1.277.6] – 2026-12-27

### Verbessert (Administration)
- **Fehlerliste leeren**: Unter Admin, System räumst du erledigte Fehler mit einem Klick weg. Die Log-Dateien auf dem Server bleiben erhalten.

### Behoben
- Aufgeklappte Listen auf der Seite „System“ klappten nach wenigen Sekunden von selbst wieder zu, solange ein Backup lief.

## [1.277.5] – 2026-12-27

### Behoben
- **Unterbrochenes Backup**: Nach einem Neustart des Servers blieb „Das Backup wird erstellt“ bis zu eine Stunde stehen. Jetzt steht dort sofort, dass es unterbrochen wurde, und du kannst es neu starten. Halb fertige Dateien werden beim nächsten Backup gelöscht.

## [1.277.4] – 2026-12-27

### Neu (Administration)
- **Namen mit fester Adresse im VPN**: Kennt der Router einen Namen nicht, trägst du ihn unter „Netze durch das VPN“ mit seiner Adresse ein, zum Beispiel `nas.example.de=192.168.1.20`. Der Verbindungstest sagt jetzt auch, wenn nur der Name nicht gefunden wird.

## [1.277.3] – 2026-12-27

### Verbessert (Administration)
- **VPN-Test und „Ordner testen“** sagen bei einer Zeitüberschreitung genauer, woran es hängt: Das Gerät antwortet gar nicht, nur langsam, oder die Verschlüsselung bleibt stecken.

## [1.277.2] – 2026-12-27

### Neu (Administration)
- **Backup-Ordner testen**: In den Servereinstellungen unter „Backups“ prüft ein Knopf sofort, ob sich in den WebDAV-Ordner schreiben lässt, und sagt sonst, woran es liegt.

### Verbessert
- **NAS zu Hause mit eigenem Zertifikat**: Durch das VPN wird es für die Backup-Kopie jetzt angenommen. Adressen im Internet brauchen weiterhin ein gültiges Zertifikat.

## [1.277.1] – 2026-12-27

### Behoben
- **Lange Aufgaben im Hintergrund**, etwa „Backup jetzt erstellen“ oder Importe, wurden nach 90 Sekunden als fehlgeschlagen gemeldet, obwohl sie noch liefen.
- **Backup auf ein NAS zu Hause**: Der WebDAV-Ordner darf mit `http://` beginnen, wenn die Adresse durch das VPN geht. Damit braucht das NAS kein eigenes Zertifikat. Das Backup selbst ist immer verschlüsselt.

## [1.277.0] – 2026-12-27

### Neu (Administration)
- **Backup jetzt erstellen**: Unter Admin, System startest du ein Backup von Hand und siehst danach, ob auch die Kopie außer Haus geklappt hat oder was dafür noch fehlt.

### Verbessert
- Beim Aufspielen einer neuen Version entsteht das Backup nur noch auf dem Server. Ein Problem mit der Kopie außer Haus hält die Aktualisierung nicht mehr auf.

## [1.276.1] – 2026-12-27

### Sicherheit
- **Live läuft jetzt auch ohne Administratorrechte** und hat auf dem Server einen eigenen Benutzer, getrennt von Staging. Die Zugangsdaten von Live kann dort sonst niemand mehr lesen, außer dem Administrator des Servers.

## [1.276.0] – 2026-12-27

### Neu
- **PDF-Dateien hochladen**: Unter „Dokument scannen oder hochladen“ wählst du jetzt auch PDF-Dateien aus oder ziehst sie am Computer hinein, bis zu zehn auf einmal und jede bis 50 MB. Jede wird ein eigenes Dokument in Paperless.

### Behoben
- **Fotos auswählen am Handy**: Der Knopf öffnet jetzt auch deine Fotos und Dateien, nicht nur die Kamera.
- **Große Dateien**: In der ganzen App brach das Hochladen über 12 MB ab. Jetzt gehen bis zu 50 MB, wo das Formular es erlaubt, zum Beispiel bei Dokumenten für Paperless.

## [1.275.2] – 2026-12-27

### Sicherheit
- **Staging läuft ohne Administratorrechte**: Die App hat auf dem Server einen eigenen Benutzer. Sie darf ihren Programmcode nur lesen und nur in ihrem Datenordner schreiben. Live folgt nach dem Test.
- **Live-Aktualisierungen auf Staging**: Der Dienst dafür ist nur noch auf dem Server selbst erreichbar.

### Behoben
- **Fehler „Scheduled command … failed“**: Sie entstanden, wenn eine Aufgabe genau in den Sekunden startete, in denen eine neue Version aufgespielt wurde. Solche Aufgaben warten jetzt bis zum nächsten Mal.
- **Paperless nicht erreichbar**: Das steht nur noch einmal pro Stunde in der Fehlerliste, nicht bei jedem Aufruf.

## [1.275.1] – 2026-12-27

### Verbessert
- **Geschützter Bereich**: Der Knopf zum Öffnen heißt jetzt je nach Gerät „Mit Face ID öffnen“, „Mit Touch ID öffnen“, „Mit Windows Hello öffnen“ oder „Mit Passkey öffnen“.

## [1.275.0] – 2026-12-27

### Sicherheit
Ergebnis eines Angriffstests an einer Kopie mit Testdaten:
- **Heimnetz nur noch für den Haushalt eines Administrators**: Andere Haushalte konnten über Laufwerke, Paperless, Smart Home, Webhooks, Kalender-Links und Mailkonten Adressen im Heimnetz oder auf dem Server erreichen. Sie erreichen jetzt nur noch öffentliche Adressen.
- **Nicht freigegebene Haushalte bleiben draußen**: Wer sich selbst registriert hat, kam über die App und mit Passkey schon vor der Freigabe hinein. Das ist jetzt überall gesperrt.
- **Automationen**: Wer ändert, was eine Automation tut, wird die Person, für die sie läuft. So lassen sich darüber keine privaten Termine oder Kontostände anderer lesen.
- **Codes der Zwei-Faktor-Anmeldung**: Nach zehn falschen Codes ist die Anmeldung 15 Minuten gesperrt, auf der Webseite und in der App zusammen.
- Strengere Prüfung von Rezept-Links, Einladungscodes und der Anmeldung in der App. Die Odyssey-Seite zeigt keine Namen fremder Nutzer mehr.

### Behoben
- **Live und Staging im selben Browser**: Sie haben sich gegenseitig die Freigabe des Geräts überschrieben. Einmal kann eine neue Freigabe nötig sein.
- Haushalte, die ein Administrator anlegt, sind gleich freigegeben.

## [1.274.0] – 2026-12-27

### Neu (Administration)
- **Schutz zurücksetzen**: Hat jemand alle freigegebenen Geräte und Notfall-Codes verloren, setzt du den Schutz unter Admin, Nutzer zurück. Danach richtet die Person ihn neu ein.
- **Nur mit YubiKey**: Code erzeugen und Schutz zurücksetzen gehen nur noch als Administrator mit deinem freigegebenen Gerät, einem Code per E-Mail und deinem Sicherheitsschlüssel. Die Bestätigung gilt zehn Minuten.
- **Zwei Schlüssel**: einer für den Alltag, einer als Ersatz. Passkeys aus Handy oder Computer werden dafür nicht angenommen.
- Ist ein Schlüssel hinterlegt, brauchst du ihn auch, um jemanden zum Administrator zu machen oder die Pflicht zum Schutz aufzuheben.

## [1.273.0] – 2026-12-27

### Neu (Administration)
- **Code für die geschützten Bereiche erzeugen**: Kommt die E-Mail mit dem Code bei jemandem nicht an, erzeugst du ihn unter Admin, Nutzer. Er gilt einmal und eine Stunde lang.
- Das geht nur mit deinem eigenen freigegebenen Gerät und Face ID oder Passwort. Der Nutzer bekommt eine Meldung darüber.

## [1.272.1] – 2026-12-27

### Behoben
- **Passwort zurücksetzen**: Der Link in der E-Mail führte zu „Nicht gefunden“. Er öffnet jetzt die richtige Seite.
- **E-Mail-Adresse bestätigen** und die Knöpfe in Mitteilungen wie „Erledigt“ oder „Weniger davon“ wurden aus demselben Grund abgelehnt und funktionieren wieder.

## [1.272.0] – 2026-12-27

### Neu (Sicherheit)
- **Geschützte Bereiche sind jetzt Pflicht für alle**: Finanzen, Portfolio, Gesundheit, Notfallordner, Paperless, Laufwerke und Smart Home bleiben für jeden zu, bis der Schutz im Profil eingerichtet ist. Aufgaben, Einkauf, Rezepte und Kalender gehen ohne.
- **Einrichten mit Code per E-Mail**: So reicht ein gestohlenes Passwort nicht, um sich selbst als erstes Gerät freizugeben. Wurde die E-Mail-Adresse gerade erst geändert, geht der Code an die alte.
- Administratoren sehen in der Nutzerliste, wer den Schutz noch nicht eingerichtet hat, und können die Pflicht in den Einstellungen aufheben. Das geht nur mit einem eigenen freigegebenen Gerät.

## [1.271.0] – 2026-12-27

### Neu (Sicherheit)
- **Geschützte Bereiche wie in einer Banking-App**: Finanzen, Portfolio, Gesundheit, Notfallordner, Paperless und Laufwerke öffnen sich nur auf Geräten, die du freigegeben hast, und bleiben nach Face ID oder Passwort 15 Minuten offen. Einschalten kannst du das im Profil unter „Anmeldung & Sicherheit“.
- **Smart Home**: Licht und Heizung gehen auf freigegebenen Geräten sofort. Türschlösser, Garagentor, Alarm und Kameras fragen nach Face ID.
- **Neues Gerät**: Du erlaubst es auf einem Gerät, das du schon benutzt, und vergleichst dabei eine Nummer.
- **Handy verloren**: Acht Notfall-Codes geben ein neues Gerät frei. Jeder gilt einmal.
- **Keine Umwege**: Suche, Startseite, Kalender, Mitteilungen, Zusammenfassungen und die App verraten nichts aus geschützten Bereichen.
- Geht die Zeit zu Ende, während du etwas eintippst, bleibt deine Eingabe erhalten.

## [1.270.1] – 2026-12-26

### Behoben (PDFs)
- **Fotos stehen richtig herum**: Handyfotos lagen im Sammlungs-Bericht und im Übergabeprotokoll teils auf der Seite oder auf dem Kopf. Die PDFs werden dadurch auch kleiner.
- **Keine leeren Kästchen mehr**: Bunte Symbole kann keine PDF-Schrift darstellen, sie fallen deshalb weg.
- **Sammlungs-Bericht**: Die Werte stehen jetzt bei allen Einträgen auf gleicher Höhe.

## [1.270.0] – 2026-12-26

### Neu (App: Sammlungen, Gruppen und Reisen)
- **Sammlungen in der iPhone-App**: Felder lassen sich vollständig einrichten, mit Vorgabewert, Erklärung, Erinnerung, Formel und Zusammenfassung verknüpfter Einträge. Einträge haben dort jetzt auch Schlagworte, Notizen, Verknüpfungsfelder, Dateien und Bilder.
- **Eintrag aus einem Dokument**: Foto oder PDF wählen, die KI füllt die leeren Felder aus. Die angezeigten Einträge gibt es außerdem als PDF-Bericht.
- **Geteiltes aus Gruppen**: Einkaufslisten, Seiten und Sammlungen anderer Haushalte öffnen sich jetzt direkt in der App.
- **Orte entdecken**: Sehenswertes, Restaurants und mehr am Reiseziel mit Bildern, Öffnungszeiten und Links. Ein Tipp nimmt einen Ort in den Reiseplan auf.
- **Depot**: Empfehlungen neu berechnen, filtern und beobachten, die Strategie mit den letzten zwei Jahren prüfen und Gewinnalarme für eine Position einrichten.

## [1.269.0] – 2026-12-26

### Neu (App: Smart Home, Depot und Dokumente)
- **Smart Home in der iPhone-App**: Dashboards zeigen jetzt Kamerabilder, Wetter, Termine, Szenen, Regler, Rundanzeigen und Verläufe. Karten lassen sich an Bedingungen knüpfen.
- **Wertpapier-Seite in der App** mit Kursverlauf, Kennzahlen, Punktesystem, Analysten und Nachrichten. Deine Anlage-These, Notizen und eigenen Punkte pflegst du dort auch unterwegs.
- **Paperless-Eingang in der App**: Neue Scans als Ausgabe, Immobilien-Rechnung, Beleg oder Aufgabe ablegen, auf Wunsch von der KI vorsortiert und ausgelesen.
- **Google Kalender**: In der App wählst du, welche Einträge in deinen Google Kalender geschrieben werden.

## [1.268.0] – 2026-12-26

### Neu (App: Reisen und PDFs)
- **Gruppenreisen in der iPhone-App**: Teilnehmende anlegen, Zusagen sehen und persönliche Links per WhatsApp verschicken. Auch die Reisemappe mit Passwort, Ablaufdatum, Seiten und Links lässt sich dort einrichten.
- **Buchungen** zeigt die App jetzt mit Zeiten, Preis und Währung. Bestätigungsmails liest sie aus eingefügtem Text oder einer Datei, und Buchungen aus deinem Mail-Eingang übernimmst du mit einem Tipp.
- **Farbe und Titelbild** einer Reise kannst du in der App wählen.
- **PDFs in der App**: Reiseplan, Rezept, Essensplan der Woche, Impfübersicht und Notfallordner. Dazu alle Rezepte als ZIP und die Helferzeiten einer Immobilie als Tabelle.

## [1.267.0] – 2026-12-26

### Neu (App: Sammlungen und gemeinsames Arbeiten)
- **Sammlungen in der iPhone-App** kennen jetzt auch Tabelle, Board, Karten, Kalender und Zeitachse, dazu Filter, Sortierung und die gespeicherten Ansichten aus der Web-Version. CSV- und Excel-Dateien lassen sich direkt am iPhone importieren.
- **Kommentare und Verlauf** gibt es in der App bei Aufgaben und Einträgen.
- **Verknüpfen**: Seiten, Aufgaben, Einträge und Rezepte lassen sich in der App miteinander verbinden.
- **Mit Gruppen teilen** geht in der App direkt an Reise, Seite, Einkaufsliste, Sammlung, Kostenteilung, Rezept und Ort.

## [1.266.0] – 2026-12-26

### Verbessert (Bedienung)
- **„Rückgängig“ statt „Wirklich?“** an weiteren Stellen: Buchungen, Kundenkarten, Lesezeichen-Bereiche, Geschäfte, Kunden, Artikel, Entwürfe, Automationen, Dashboards, Depot-Positionen, Einträge in Sammlungen sowie Rechnungen, Budget, Abrufe und Förderungen bei Immobilien.
- Hängt eine Datei daran, zum Beispiel ein Beleg, fragt die App weiter nach. Dateien lassen sich nicht zurückholen.

## [1.265.0] – 2026-12-26

### Neu (Kalender)
- **Google-Kalender in beide Richtungen**: Wähle unter Einstellungen, „Verbindungen“, was auch in Google stehen soll: Aufgaben, Fristen, Immobilien, Business oder Vorsorge.
- Verschiebst du eine Aufgabe in Google, verschiebt sie sich auch hier. Was du dort löschst, bleibt weg.
- Wer deinen Google-Kalender mitliest, sieht bei diesen Einträgen nur, dass du beschäftigt bist.
- Trennst du die Verbindung, verschwinden die Einträge wieder aus Google.

## [1.264.0] – 2026-12-26

### Verbessert (Übersicht)
- **Immobilien**: Statt 16 Punkten gibt es fünf Hauptbereiche: Überblick, Kauf, Umbau, Vermietung und Unterlagen. Darunter siehst du nur, was dazugehört.
- **Portfolio**: Genauso übersichtlich mit Depot, Prüfung, Im Blick, Ideen und Daten statt 19 Punkten.
- Es ist nichts weggefallen, alte Links und Lesezeichen funktionieren weiter.

## [1.263.0] – 2026-12-26

### Verbessert (Bedienung)
- **Besser lesbar**: Graue Texte sind überall deutlich kräftiger, hell wie dunkel.
- **Leichter zu treffen**: Kleine Textlinks reagieren am Handy auch, wenn der Finger etwas daneben liegt.
- **Kürzere Hinweise**: „Neu für dich“ ist nur noch eine Zeile. Die Erklärung öffnet sich auf Tipp.
- **Rezepte** laden in Portionen, weitere kommen beim Scrollen.
- **Alles auf Deutsch**: Rund 60 Texte, die noch englisch waren, sind übersetzt, vor allem in den Sammlungen und in der App.

### Verbessert (Tempo)
- **Weniger Daten**: Seiten werden komprimiert übertragen, das hilft vor allem unterwegs.
- **Finanz-Überblick und Kredite** rechnen Tilgungspläne nur noch einmal statt mehrfach.

## [1.262.0] – 2026-12-26

### Verbessert (Tempo)
- **Alle Seiten laden schneller**: Die App fragte für jeden Menüeintrag neu nach deinem Haushalt, rund 600 Abfragen pro Seite. Jetzt sind es meist unter 100.
- **Kein Warten mehr aufeinander**: Dauert etwas länger, zum Beispiel das Abrufen von Mails, bleibt der Rest der App bedienbar.

### Behoben (Mail)
- **Viele Mails auf einmal archivieren**: Hunderte Mails gehen jetzt zügig und in Schritten ins Archiv, mit Anzeige, wie viele noch fehlen. Vorher konnte die App dabei hängen bleiben.
- Auch „Rückgängig“, „Gelesen“ und „Löschen“ für viele Mails sind deutlich schneller.

### Sicherheit
- **Kalender-Abos und Vorschaubilder**: Adressen und Weiterleitungen, die auf den Server selbst zeigen, werden jetzt überall abgewiesen.
- **Bauwerkzeug der Oberfläche** (vite) aktualisiert.

## [1.261.0] – 2026-12-26

### Verbessert (Formulare)
- **Einheiten im Feld**: €, %, m², km und kWh stehen direkt im Eingabefeld, die Beschriftungen sind kürzer.
- **Speichern immer in Reichweite**: Bei langen Formularen bleiben „Speichern“ und „Abbrechen“ unten am Bildschirm sichtbar, auch beim Schreiben einer Mail.
- **Immobilie löschen** steht getrennt unter dem Formular, damit du es nicht aus Versehen triffst.

## [1.260.1] – 2026-12-26

### Sicherheit
- Das Paket für Datum und Uhrzeit (Carbon) ist auf 3.17.0 aktualisiert. Damit sind zwei Sicherheitslücken geschlossen.

## [1.260.0] – 2026-12-26

### Verbessert (Design)
- **Einheitliche Symbole**: Statt bunter Emojis zeigen Menüs, Reiter, Knöpfe und Listen überall die gleichen einfarbigen Linien-Symbole. Emojis, die du selbst gewählt hast (Listen, Gewohnheiten, Seiten), bleiben bunt.
- **Hinweis auf neue Versionen**: Bleibt die App lange offen, meldet sie sich beim Zurückkehren, sobald es eine neue Version gibt. Ein Tipp auf „Neu laden“ genügt.

## [1.259.0] – 2026-12-26

### Verbessert (Design)
- **Neuer Look**: Im dunklen Modus ist alles ruhiges Anthrazit ohne Blaustich, im hellen Modus neutrales Weiß und Grau. Lila ist die einzige Akzentfarbe und zeigt, was wichtig oder ausgewählt ist.
- **Knöpfe und Umschalter** sind überall rund, Karten und Felder haben weichere Ecken.
- **Eingabefelder** heben sich im dunklen Modus klar von der Karte ab.
- **Hinweise** wie „Neu für dich“ und „Erste Schritte“ drängen sich nicht mehr in den Vordergrund.

## [1.258.1] – 2026-12-26

### Behoben (PDFs)
- **Euro-Beträge**: Nach dem €-Zeichen ist jetzt in allen PDFs genug Abstand, auch auf iPhone und Mac.
- **Brief zur Indexmiete**: Der interne Hinweis „Vorlage bitte prüfen“ steht nicht mehr im Brief an den Mieter. Die IBAN ist in Viererblöcken geschrieben, auch in der Zahlungserinnerung.

## [1.258.0] – 2026-12-26

### Neu (Immobilien)
- **Mentor**: Er sagt dir aus deinen eigenen Zahlen, was als Nächstes dran ist: vom Polster über die Rücklage bis zum Anschlussdarlehen. Ein Tipp führt dorthin.
- **Stresstest**: Was passiert, wenn teurere Zinsen, eine leere Wohnung und eine große Reparatur zusammenkommen? Du siehst, wie viele Monate dein Geld reicht und wie viel du bräuchtest.
- **Vergleichsmiete**: Trage sie einmal beim Objekt ein. Mieterhöhung, Wert, Rechner und Mentor nutzen sie.
- **Wirkung sofort sehen**: Änderst du Kaufpreis, Bodenanteil oder Miete, zeigt die App vorher und nachher bei Steuer und Rendite.
- **Gewerke als Tabelle**: Unter „Budget & Gewerke“ lädst du alles für Bank oder Architekt herunter.
- **Neue Vorauszahlung**: Steigen Kosten sicher, rechnet die App den Anteil je Mieter ein. Pauschale Zuschläge sind nicht erlaubt.

## [1.257.2] – 2026-12-26

### Behoben (Immobilien)
- **Exposé und Jahresbericht**: Überschriften bleiben im PDF bei ihrem Text und stehen nicht mehr allein unten auf der Seite. Die Monatsübersicht im Jahresbericht wird nicht mehr zerteilt.

## [1.257.1] – 2026-12-26

### Geändert (Immobilien)
- **Vermögen**: Immobilien, deren Kauf du erst planst, zählen nicht mehr zu deinem Vermögen. Fehlt dort eine Immobilie, die dir schon gehört, stelle sie auf „Gekauft“ oder trage das Kaufdatum ein.
- **Was ist zu tun?** Zu verkauften Immobilien erscheint nur noch, was wirklich übrig ist, zum Beispiel offene Rechnungen, die letzte Nebenkostenabrechnung und die Steuer.

## [1.257.0] – 2026-12-26

### Neu (Vermietung)
- **Nebenkostenabrechnung in fünf Schritten**: Du siehst immer, was als Nächstes dran ist. Hinweise sagen dir, was du nicht umlegen darfst, zum Beispiel Kabelfernsehen, Verwaltung oder Reparaturen.
- **Kautionen**: Alle Kautionen in einer Liste: vereinbart, erhalten, wo sie liegen und was zurückgezahlt ist.
- **Vermieterdaten nur einmal eintragen**: Name, Adresse und IBAN gelten auf Wunsch für alle deine Objekte. Neue Objekte übernehmen sie von selbst.
- **Garage extra**: Trage ein, welcher Teil der Miete auf die Garage entfällt. In der Anlage V landet er in der richtigen Zeile.
- **Bauteile**: Unter „Kosten“, „Wartung“ siehst du, wie lange Dach, Heizung und Fenster noch halten und was du dafür im Monat zurücklegen solltest.
- **Was, wenn es anders kommt?** Die Wirtschaftlichkeitsprüfung zeigt, was höhere Zinsen, mehr Leerstand oder weniger Miete ausmachen.

## [1.256.0] – 2026-12-26

### Neu (Steuer bei Immobilien)
- **Rechenweg für jede Zeile**: Unter „Steuer“ siehst du zu jeder Zeile der Anlage V, wie sie entsteht und welche Rechnungen, Mieten oder Zinsen darin stecken. Trag daneben ein, was WISO zeigt, und du siehst Unterschiede sofort.
- **Bis zum Jahresende**: Schon im laufenden Jahr siehst du, was am Ende herauskommt und wie viel Ausgaben noch passen, bis keine Steuer bleibt.
- **Steuerjahr**: Alle Objekte auf einer Seite. Dort prüfst du auch, ob deine Vorauszahlungen ans Finanzamt passen.
- **Geerbt oder geschenkt**: Die Abschreibung läuft mit den Werten des Vorbesitzers weiter.
- **Verkauf**: Die App rechnet Gewinn, Steuer und die Zehn-Jahres-Frist aus. Abschreibung und Kosten enden mit der Übergabe.
- **Ferienwohnung**: Nutzt du sie auch selbst, zählen die Kosten nur anteilig nach Tagen.
- **Disagio und Gutachten**: Ein Disagio zählt sofort oder wird verteilt. Die Restnutzungsdauer aus einem Gutachten gilt jetzt genau, nicht als gerundeter Satz.

## [1.255.0] – 2026-12-26

### Neu (Immobilien)
- **Exposé als PDF**: Mit deinen Texten, Bildern und den Zahlen des Objekts, zum Vermieten, zum Verkaufen oder für die Bank. Die App sagt dir, was noch fehlt, zum Beispiel die Energiewerte.
- **Unterlagen für die Bank**: Alle Objekte, Darlehen und Mieten auf wenigen Seiten, auf Wunsch mit deinem übrigen Vermögen. Dazu eine Liste, was die Bank sonst noch sehen will.
- **Wert aus der Miete**: Unter „Wertentwicklung“ schätzt du mit Miete, Bodenrichtwert und Baujahr, was dein Haus wert ist. Jeder Schritt der Rechnung ist sichtbar.

## [1.254.0] – 2026-12-26

### Neu (Immobilien)
- **Projektordner für Bilder**: Jedes Objekt hat jetzt den Bereich „Bilder“. Lade viele auf einmal hoch und ordne sie nach Vorher, Baustelle, Leitungen und Fertig, dazu Wohnung und Raum. Der Tag kommt aus dem Bild, der Aufnahmeort wird entfernt.
- **Leitungen**: Rohre und Kabel stehen nach Räumen sortiert. So siehst du vor dem Bohren, was in der Wand liegt.
- **Vorher und nachher**: Bilder desselben Raums stehen nebeneinander.
- **Für die Anzeige**: Markiere die besten Bilder mit einem Stern und lade sie als ZIP herunter. Ein Titelbild schmückt die Übersicht.

## [1.253.0] – 2026-12-26

### Neu (Immobilien)
- **Belege suchen**: Finde Rechnungen und Dokumente über alle Objekte und Jahre, nach Firma, Nummer, Gewerk, Datum oder Betrag. Bei Tippfehlern zeigt die Suche ähnlich Geschriebenes. Du findest sie oben auf der Seite „Immobilien“.
- **Belege und Dokumente**: Jedes Objekt hat einen eigenen Bereich mit allem, was dazu gehört: Rechnungen, Verträge, Reparaturen und Mieterunterlagen. Rechnungen ohne Beleg lassen sich herausfiltern.
- **Objektkonto**: Alle Einnahmen und Ausgaben eines Jahres in einer Liste, dazu Plan und Wirklichkeit im Vergleich.
- **Für die Steuerberatung**: Jahresbericht als PDF, Bewegungen als Tabelle und alle Belege eines Jahres als ZIP mit Übersicht.
- **Dokumente an laufenden Kosten**: Bescheide und Verträge kannst du jetzt direkt an die Kosten hängen.

## [1.252.0] – 2026-12-26

### Neu (Immobilien)
- **Was ist zu tun?** Ganz oben siehst du für alle Objekte, was jetzt und demnächst ansteht: offene Mieten, Rechnungen, Reparaturen, Wartung, Fristen, Kautionen und die Nebenkostenabrechnung. Ein Tipp führt zum nächsten Schritt. Mit „Später“ schiebst du etwas eine Woche oder einen Monat auf. Wird es dringend, kommt es früher zurück.
- **Kennzahlen**: Für jedes vermietete Objekt und für alle zusammen siehst du, was im Monat nach Steuern bleibt, dazu Rendite, Wert und Schulden.
- **Teilzahlungen**: Tippe bei „Mieteingang“ auf einen Monat und trage Betrag und Datum ein. Mehrere Zahlungen je Monat sind möglich.

### Geändert
- **Miete bei Ein- und Auszug**: Zieht jemand mitten im Monat ein oder aus, wird die Miete tageweise gerechnet. Rückstände waren bisher in solchen Monaten zu hoch.

## [1.251.0] – 2026-12-25

### Neu (Steuer bei Immobilien)
- **Was zählt wie?** Eine Liste zeigt für Küche, Bad, Heizung, Anbau und mehr, was sofort zählt, was abgeschrieben wird und was zur 15-%-Grenze gehört.
- **Tag der Arbeiten**: Trage ihn bei der Rechnung ein, wenn sie später kam. Für die 15-%-Grenze zählt dieser Tag.
- **Neue Einordnungen für Rechnungen**: „Jährliche Arbeiten“ zählen nie zur 15-%-Grenze. „Deutliche Verbesserung“ wird immer mit dem Gebäude abgeschrieben.
- **Rechnung aufteilen**: Steckt eine Küche in einer größeren Rechnung, wird nur ihr Teil einzeln abgeschrieben. Der Rest bleibt Instandhaltung.
- **Küche im Kaufpreis**: Sie wird aus dem Gebäudewert herausgerechnet und schneller abgeschrieben.
- **Abgegebene Zahlen festhalten**: Danach siehst du sofort, wenn sich in dem Jahr noch etwas geändert hat.

## [1.250.0] – 2026-12-25

### Neu (Steuer bei Immobilien)
- **Anlage V vollständig**: Zu jeder Immobilie siehst du alle Zeilen mit Kennzahl und Betrag. Neu dabei sind Nachzahlungen bei Nebenkosten, Garagen, Zuschüsse, Kosten der Finanzierung und Fahrten. Auch das amtliche Formular füllt sich damit.
- **Zum Abtippen**: Tippe auf einen Betrag, und er ist kopiert, für WISO, ELSTER oder ein anderes Programm. Das gibt es unter „Steuererklärung“, „Export“ für alle Anlagen.
- **Küche, Möbel und Denkmal** werden einzeln abgeschrieben, auch direkt aus einer Rechnung. Kleine Anschaffungen zählen sofort.
- **15-%-Grenze**: Du siehst, wie viel Renovierung noch sofort absetzbar ist, bis wann die drei Jahre laufen und ob dein Budget die Grenze sprengt.
- **Sonderfälle**: Instandhaltung auf zwei bis fünf Jahre verteilen, Neubau degressiv oder mit Sonderabschreibung, eigener Satz nach Gutachten, günstige Vermietung an Angehörige.
- **Zehn Jahre voraus**: Ergebnis und Steuerwirkung Jahr für Jahr.
- **Steuerbescheid prüfen**: Trage die Werte vom Finanzamt ein. Die App zeigt Abweichungen, rechnet die Einspruchsfrist aus und erinnert dich auf Wunsch.

### Geändert
- **Abschreibung bei späteren Kosten**: Kosten, die zum Gebäude zählen, erhöhen die Abschreibung jetzt erst ab dem Jahr der Rechnung. Schätzungen für frühere Jahre können dadurch etwas anders ausfallen.

## [1.249.0] – 2026-12-25

### Neu (Immobilien: Finanzierung)
- **Eigener Bereich „Finanzierung“**: Zu jedem Darlehen siehst du, was heute offen ist, wann es abbezahlt ist und wie viel Zinsen noch anfallen. Kennst du die Rate deiner Bank, rechnet die App die Tilgung selbst aus.
- **Sondertilgungen**: Trage sie einmalig oder jährlich ein. Du siehst sofort, wie viel Zinsen sie sparen, wie viel früher du fertig bist und ob Sparen mehr bringen würde – nach Steuern gerechnet.
- **Nach der Zinsbindung**: Mit einem erwarteten Anschlusszins zeigt der Plan die neue Rate. Der Kalender erinnert ein Jahr vorher daran, Angebote zu vergleichen.
- **Mit der Bank abgleichen**: Korrigiere einzelne Monate nach dem Kontoauszug, der Plan rechnet ab dort weiter. Abbuchungen auf deinem Konto werden mit der Rate verglichen.
- **Zehn Jahre**: Was die Immobilie seit dem Kauf gebracht hat, was sie in zehn Jahren wert sein kann und ab wann ein Verkauf steuerfrei ist. Eigene Szenarien lassen sich speichern.
- **Geldbedarf**: Zwölf Monate mit Raten, Mieten, Kosten, Gewerken und offenen Rechnungen. Du siehst, in welchem Monat Geld fehlt.
- **Angebote je Gewerk**: Angebote stehen direkt beim Budget nebeneinander. Mit „Beauftragen“ wandern Firma und Preis ins Budget, die Rechnung lässt sich gleich eintragen.

### Geändert
- Die Restschuld im Vermögen, bei Finanzierungen und in der Wertentwicklung berücksichtigt jetzt Sondertilgungen und Korrekturen.

## [1.248.0] – 2026-12-25

### Neu (Kosten, Reparaturen, Wartung und Zähler bei Immobilien)
- **Laufende Kosten**: Unter „Kosten“ trägst du Grundsteuer, Versicherung oder Verwaltung einmal ein, mit Rhythmus, Beginn und Ende. Du siehst, was du selbst zahlst und was die Mieter tragen. Steuerschätzung und Rentabilität rechnen damit.
- **Wer zahlt ab der Vermietung?** Sobald der erste Mietvertrag feststeht, fragt die App einmal für jeden Posten nach.
- **Reparaturen**: Schaden melden, Handwerker notieren, als behoben abhaken. Der Betrag wird zur Rechnung und zählt in der Steuer, aber nicht im Budget der Renovierung.
- **Wartung**: Heizung, Rauchmelder oder Dachrinne mit festem Abstand. Die App erinnert dich, und alle Termine bleiben als Nachweis stehen.
- **Zähler**: Stände für Wasser, Wärme, Gas und Strom je Wohnung, auch nach einem Zählertausch.
- **Nebenkosten nach Verbrauch**: Wasser und Heizung werden nach den Zählern verteilt, auch wenn Mieter im Jahr wechseln. Fehlt ein Stand, sagt dir die App welcher.
- **CO₂-Kosten der Heizung**: Die App berechnet deinen Anteil nach dem gesetzlichen Stufenmodell und zieht ihn bei den Mietern ab.
- **Bescheinigung § 35a**: Mieter bekommen ihren Anteil an den Arbeitskosten als PDF für die Steuererklärung.
- **Neue Vorauszahlung**: Nach der Abrechnung schlägt die App einen passenden Betrag vor.
- **In der App** unter Immobilien, „Kosten, Reparaturen & Zähler“.

### Geändert
- **Monatliche Kosten der Immobilie**: Sobald du einzelne Kosten einträgst, gelten diese statt des bisherigen Pauschalbetrags. Du kannst ihn mit einem Klick übernehmen.
- **Verschickte Nebenkostenabrechnungen bleiben, wie sie sind**, auch wenn sich später Zählerstände oder Mieter ändern.

## [1.247.0] – 2026-12-25

### Neu (Wohnungen, Mieter und Verträge bei Immobilien)
- **Wohnungen je Haus**: Unter „Vermietung“ siehst du jede Wohnung mit Mieter, Miete pro m² und Leerstand. Vorhandene Wohnungen sind aus deinen Mietern schon angelegt.
- **Miteigentümer**: Gehört das Haus mehreren, stehen alle im Vertrag und in den Schreiben, und du siehst, wem wie viel Miete zusteht.
- **Mieterakte**: Miete, Kaution, offene Beträge, Dokumente und der ganze Verlauf auf einer Seite.
- **Miete erhöhen**: Für die ortsübliche Miete und nach einer Modernisierung rechnet die App Grenze, Fristen und Startdatum aus und schreibt den Brief. Staffelmieten, Vereinbarungen und neue Vorauszahlungen gehen auch.
- **Mieterwechsel**: Kündigung eintragen, das Mietende wird berechnet. Danach führt eine Liste durch Übergabe, Kaution, Nebenkosten und Nachmieter.
- **Kaution abrechnen** mit Zinsen, Abzügen und Einbehalt, dazu Kündigungs- und Wohnungsgeberbestätigung als PDF.
- **Eigene Vertragstexte**: Paragrafen ändern, ergänzen und ordnen, Hausordnung und Datenschutzhinweise anhängen. Bestehende Verträge behalten ihren Text.
- **In der App** unter Immobilien, „Vermietung“.

### Geändert
- **Mieten gelten ab ihrem Datum**: Eine neue Miete zählt erst ab dem Tag, an dem sie gilt. Frühere Monate behalten ihren alten Betrag, auch in Mieteingang und Steuer.
- **Leere Wohnungen zählen in der Nebenkostenabrechnung mit**, ihr Anteil bleibt bei dir. Schon verschickte Abrechnungen ändern sich nicht.

## [1.246.0] – 2026-12-25

### Neu (Helferzeiten bei Immobilien)
- **Stempeluhr für die Baustelle**: Helfer scannen einen QR-Code, geben ihre PIN ein und stempeln ein und aus, ohne eigenes Konto. Vorher sind keine Namen zu sehen. Den Aushang gibt es als PDF.
- **Zeiten prüfen**: Du gibst jede Zeit frei, änderst sie oder lehnst sie ab. Ungewöhnlich lange Zeiten sind markiert, und du kannst Zeiten auch selbst eintragen.
- **Kosten im Budget**: Freigegebene Stunden werden pro Helfer, Monat und Gewerk zu einer Rechnung. Ist sie bezahlt, bleiben die Stunden dahinter fest.
- **Zeit spenden**: Gespendete Stunden kosten nichts, ihr Wert steht extra da. Auf Wunsch zeigt die Stempeluhr den Helfer des Monats.
- **Erinnerung**, wenn jemand das Ausstempeln vergessen hat oder Zeiten auf dich warten.
- **In der App** unter Immobilien, „Helferzeiten“.

## [1.245.0] – 2026-12-25

### Neu (Einstellungen nach Bereichen)
- **Alle Einstellungen an einem Ort**: „Profil & Einstellungen“ zeigt jetzt oben Allgemeines und darunter jeden Bereich mit seinen Einstellungen, von Mail über Rezepte bis Portfolio. Auf dem Handy als Liste, am Computer mit Seitenleiste, überall mit Suche.
- **Direkt aus dem Bereich**: Das Reglersymbol oben auf einer Seite führt mit „Alle Einstellungen dieses Bereichs“ genau dorthin. Bei den Rezepten steht „Einstellungen“ zusätzlich im Kopf.
- **Farben für Rezept-Kategorien**: Sie erscheinen in den Filtern und färben das Kapitel im Kochbuch.
- **Klar beschriftet**, was für den ganzen Haushalt gilt und was nur für dich.

### Neu (App)
- **Mehrere Einkaufslisten**: Listen anlegen, teilen und aufräumen, Menge, Notiz und Abteilung ändern, oft Gekauftes antippen und Barcodes scannen.
- **„Rückgängig“ nach dem Löschen**, überall in der App.
- **Rezepte**: Favoriten, Bewertungen, „Gekocht“ mit Vorrat, Zutaten auswählen, Link zum Teilen, Kopie, Archiv und das Kochbuch.
- **Seiten**: Favoriten, Schlagwörter, Unterseiten, Aufgaben zur Seite, frühere Fassungen und Link zum Teilen.
- **Sammlungen**: aus Vorlagen anlegen, Felder einrichten und jeden Eintrag vollständig ausfüllen.
- **Rechnungen**: per Mail senden, erinnern, Zahlungen vom Konto zuordnen, stornieren, Gutschrift, Angebot zur Rechnung machen und Entwürfe ändern.
- **Mail und Arbeit**: „KI fragen“ bei einer einzelnen Mail und neue Aufgaben für die Arbeit.

### Behoben (Rechnungen)
- **Kopieren, Stornieren und Gutschrift** klappen jetzt auch bei Rechnungen, deren Link du schon geteilt hast.

## [1.244.0] – 2026-12-25

### Neu (Kochbuch-Baukasten)
- **Kochbuch selbst zusammenstellen**: „Als Kochbuch (PDF)“ öffnet jetzt einen Baukasten. Kapitel entstehen nach Kategorien, Mahlzeiten, Zubereitungszeit oder Schwierigkeit, dazu kommen eigene Kapitel wie „Omas Klassiker“.
- **Deine Reihenfolge**: Kapitel ziehen, umbenennen oder weglassen, einzelne Rezepte verschieben oder herausnehmen. Neue Rezepte landen später von selbst im passenden Kapitel.
- **Wie ein richtiges Buch**: Umschlag mit eigenen Worten, Titelseite je Kapitel, Inhaltsverzeichnis mit Seitenzahlen zum Antippen und ein Register von A bis Z.
- **Mehrere Bücher**: Du kannst verschiedene Kochbücher anlegen, etwa eins zum Verschenken. Sie bleiben gespeichert.

### Behoben
- **Große Kochbücher sind vollständig**: Bisher fehlten im PDF alle Rezepte nach dem sechzigsten. Jetzt gibt es dafür weitere Teile.

### Neu (App)
- **Rezepte und Wochenplan**: eigene Notizen, Vorschläge für offene Tage, feste Muster und „Rückgängig“ beim Verschieben.
- **Familie**: Zuständigkeiten und die Wochenabsprache Schritt für Schritt.
- **Einkauf**: Markt wählen, die Liste folgt deinem Weg durch die Gänge.
- **Geld**: Monatsabschluss, „Frei bis zum Gehalt“, Stand der Banken und Lohnsteuerbescheinigung per Foto.
- **Suche** in allem, mit Zeitraum und Reihenfolge, auch in Archiv, Laufwerken und Mails.
- **Smart Home und Gewohnheiten**: „Alle Lichter aus“, „Warum ist das so?“, einfache Ansicht, Pausen und der Weg durch Tag, Woche und Ziele.
- **Notizen und Mail**: Ablegen mit einem Tipp, Verwandtes, Aufräumen, Termine aus Mails.
- **Mitteilungen auf dem iPhone**: Übergebene Aufgaben direkt annehmen, zurückgeben oder erledigen, ohne die App zu öffnen.

### Behoben (Notizen)
- **Aufräumhilfe**: „Alle löschen“ bei leeren Seiten funktioniert wieder.

## [1.243.0] – 2026-12-25

### Neu (KI für unklare Mails)
- **„KI fragen“ bei einer einzelnen Mail**: Verstehst du eine Mail nicht, tippst du unter „Mehr“ auf „KI fragen“. Du bekommst eine kurze Erklärung, einen Vorschlag zum Einsortieren und gefundene Termine. Übernommen wird nur, was du antippst.
- **Nur auf deinen Wunsch**: Gesendet wird immer nur diese eine Mail, ohne Anhänge. Von allein geht keine Mail an die KI, und Mails mit Codes oder Passwörtern gar nicht. Der Administrator kann die Funktion in den Einstellungen unter KI abschalten.

## [1.242.0] – 2026-12-25

### Neu (Rückgängig überall & Stufen für den Alltag)
- **Löschen mit „Rückgängig“**: In fast allen Listen wird sofort gelöscht, ohne Rückfrage. Zehn Minuten lang holst du es mit einem Tipp zurück, samt Kommentaren, Schlagwörtern und Verknüpfungen. Das gilt für Aufgaben, Seiten, Notizen, Lesezeichen, Reisen, Gewohnheiten, Einkaufslisten, Verträge und vieles mehr.
- **Rückfrage nur noch, wenn es nötig ist**: Hängen Dateien an einem Eintrag, fragt die App weiterhin nach, denn die wären endgültig weg.
- **Nach links wischen löscht** jetzt auch bei Notizen, Lesezeichen, Erkenntnissen, Rückblicken, Gesundheit, Wartungen, Taschengeld und Arbeitszeiten.
- **Einfach, Normal oder Alles** gibt es jetzt auch für Aufgaben, Kalender, Rezepte, Wochenplan und Einkaufsliste. Felder, die du ausgefüllt hast, bleiben immer sichtbar. Für dich ändert sich nichts, solange du nichts umstellst.

### Verbessert
- **Kopfzeile auf dem Handy**: Bei Aufgaben und Rezepten liegen weitere Ansichten und Seiten hinter einem Knopf, der Titel hat wieder Platz.

## [1.241.0] – 2026-12-25

### Neu (Termine aus Mails & feste Essensmuster)
- **Termine und Fristen aus Mails**: Nennt eine Mail einen Elternabend, eine Klassenfahrt oder eine Frist, steht das über dem Text. Ein Tipp trägt es in den Kalender ein, für alle oder nur für dich. Wer sich um „Schule“ kümmert, bekommt es zugeteilt. Die Erkennung läuft auf deinem Server, ohne KI.
- **Feste Muster im Wochenplan**: „Freitags Pizza“ oder „zweimal pro Woche vegetarisch“. Die Vorschläge und der KI-Planer halten sich daran.

## [1.240.0] – 2026-12-25

### Neu (Detailseiten)
- **Detailseiten mit gleichem Aufbau** bei Wertpapieren, Immobilien und Smart Home: oben eine Zahl, ein Satz zum Stand und eine Hauptaktion. Alles Weitere steckt unter „Mehr“.
- **Wertpapiere**: Du siehst sofort, was du besitzt und wie es steht. Kennzahlen, Chartanalyse, Notizen und Transaktionen öffnen sich auf Tipp.
- **Immobilien**: Finanzierungslücke oder Puffer in einem Satz, die nächsten Termine gleich darunter.
- **Smart Home**: Wie viele Lichter an sind und was offen steht, mit „Alle Lichter aus“.
- **Mail lesen**: Der Text kommt früher. Antworten, Archivieren und Löschen in einer Reihe, seltene Aktionen unter „Mehr“.

### Neu (App)
- **Hilfe und Anleitung** auch in der App, mit Suche, PDF, Kurzanleitung, Hinweisen für neue Mitglieder, „In drei Fragen einrichten“ und Beispielen zum Üben.
- **„Das braucht dich heute“**, **Neu einplanen** und die Anzeige, wie voll der Tag ist, stehen auf der Startseite der App.
- **Inbox in der App**: Gedanken nach rechts wischen macht eine Aufgabe daraus, nach links löscht sie, beides mit „Rückgängig“.
- **Benachrichtigungen in der App**: feste Zeiten für alles, was warten kann, und „Davon weniger“ in der Liste.

## [1.239.0] – 2026-12-25

### Neu (Notizen & Anzeige)
- **Notizen mit einem Tipp ablegen**: Unter jeder Notiz stehen passende Seite, Schlagwort und Verknüpfung. Ablegen lässt sich rückgängig machen.
- **Verwandtes** neben jeder Seite: Einträge zum selben Thema, auf Wunsch auch aus Paperless, Laufwerken und Mails.
- **Aufräumhilfe**: Leere Seiten löschen, Seiten mit gleichem Titel ohne Verlust zusammenführen, liegen gebliebene Notizen ablegen.
- **Einfach, Normal oder Alles**: Über die Regler oben auf der Seite bestimmst du je Bereich, wie viel zu sehen ist. Neue Nutzer beginnen mit „Einfach“, für dich bleibt alles wie bisher.
- **Größere Schrift und stärkerer Kontrast** unter „Profil & Einstellungen“.
- **Ohne Netz lesbar**: Wochenplan und schon geöffnete Rezepte.

## [1.238.0] – 2026-12-25

### Neu (Smart Home & Gewohnheiten)
- **Warum ist das passiert?** Das Fragezeichen an jedem Gerät erklärt, wer oder was es geschaltet hat und welche Automation nicht gelaufen ist. Automationen zeigen Auslöser, Bedingung und Ergebnis in Alltagssprache.
- **Einfache Ansicht** für Gäste und Kinder: wenige große Knöpfe mit deinen ★ Geräten, ohne Schlösser und Einstellungen.
- **Stumme Geräte und leere Batterien**: Du bekommst einmal Bescheid, die Liste steht oben im Smart Home. Einzelne Geräte lassen sich abschalten.
- **Pausen für Gewohnheiten**: Krank, im Urlaub oder Auszeit. An diesen Tagen zählt nichts als verpasst, und es kommt keine Erinnerung.
- **Erfolgsanteil statt Serie**: Hauptzahl ist, wie viel du in den letzten 30 Tagen geschafft hast. Die Serie steht nur noch nebenbei.
- **Ein Weg durch Fokus & Zukunft**: Tag, Woche und Ziele als Schritte. Jede Seite führt zum nächsten offenen Schritt.

## [1.237.0] – 2026-12-25

### Neu (Familie & Essen)
- **Aufgaben direkt in der Benachrichtigung beantworten**: Annehmen, Zurückgeben, Erledigt oder Morgen, ohne die App zu öffnen. Bekommst du eine Aufgabe, steht sie auch auf der Startseite mit denselben Knöpfen.
- **Wer kümmert sich um was**: Wer „Schule & Kita“ übernimmt, bekommt neue gemeinsame Aufgaben dazu von selbst, auch Aufgaben aus einer Mail. Zu finden unter „Mitglieder“.
- **Wochenabsprache**: In zehn Minuten gemeinsam durch Termine, Essen, Aufgaben und Verteilung. Am Wochenende erinnert die Startseite daran.
- **Wochenplan mit Blick in den Kalender**: An Abenden mit Terminen schlägt die App schnelle Gerichte vor, auch im KI-Essensplaner.
- **Lernende Marktreihenfolge**: Die Einkaufsliste passt die Reihenfolge der Abteilungen an deinen Weg durch den Laden an. Abschaltbar je Laden.

## [1.236.0] – 2026-12-25

### Neu (Geld)
- **Monatsabschluss in zwei Minuten**: Unklare Buchungen kommen nacheinander. Nach rechts wischen übernimmt den Vorschlag, und die App merkt sich den Empfänger. Danach fragt sie nach Umbuchungen und Doppeltem und zeigt, was übrig blieb und was anders war als sonst.
- **Frei bis zum nächsten Gehalt**: Kontostand minus alle Abbuchungen, die vorher noch kommen, mit Betrag pro Tag. Steht unter „Prognose“ und als Karte für den Finanz-Überblick.
- **Bankstatus**: Jede Bankverbindung zeigt, ob sie läuft, wann zuletzt abgerufen wurde und wann der Zugang endet. Eine Woche vorher kommt eine Erinnerung, damit keine Lücke entsteht.
- **Lohnsteuerbescheinigung per Foto**: Die App liest die Werte aus, du prüfst sie und übernimmst sie in die Steuererklärung.
- Bankverbindungen und Monatsabschluss erscheinen auf der Startseite, wenn sie etwas von dir brauchen.

## [1.235.0] – 2026-12-25

### Neu (Suche)
- **Suchseite mit Filtern**: Enter oder „Alle Ergebnisse zeigen und filtern“ öffnet alle Treffer auf einer eigenen Seite. Filtern kannst du nach Bereich, Zeitraum und „Nur im Titel“, sortieren nach Relevanz oder Datum. Fundstellen sind markiert.
- **Genauer suchen**: „in Anführungszeichen“ findet Wörter nur zusammen, -Wort schließt etwas aus.
- Gesucht wird nun auch in den Notizen und Adressen von Personen, Orten und Reisen.

### Behoben
- **Suche**: Nach dem Ändern des Suchbegriffs blieben Treffer des alten Begriffs stehen. Paperless, Laufwerke, Google Drive und Mails suchen jetzt wirklich unabhängig voneinander, und eine laufende Suche wird beim Weitertippen abgebrochen.
- **Suche**: Enter öffnet nicht mehr ungefragt den ersten Treffer.

## [1.234.0] – 2026-12-25

### Neu (Rezepte & Wochenplan)
- **Meine Notizen** beim Rezept: eigene Kommentare, die nur du siehst.
- **Passt zu welcher Mahlzeit?** Frühstück, Mittagessen, Abendessen, Snack oder Beilage / Dip. Ohne Auswahl erkennt die App es an Titel und Kategorie.
- **Wochenvorschläge** nehmen nur Rezepte, die zur Mahlzeit passen. Beilagen und Dips stehen nie allein auf dem Plan.
- **KI-Essensplaner** plant auf Wunsch auch deine eigenen Rezepte ein, jeweils zur passenden Mahlzeit.

### Behoben
- **Wochenplan**: Gerichte lassen sich am Handy wieder verschieben. Gedrückt halten, auf einen anderen Tag ziehen, mit „Rückgängig“.
- **Rezept-PDF**: Zahlen sitzen mittig, Zutaten und Schritte rutschen nicht mehr geschlossen auf die zweite Seite. Was knapp übersteht, wird etwas enger gesetzt und passt auf eine Seite.
- **KI-Essensplaner**: „Im Kochbuch behalten“ galt bei mehreren Tagen manchmal für das falsche Rezept.

## [1.233.0] – 2026-12-25

### Neu (Heute, Aufgaben, Benachrichtigungen)
- **„Das braucht dich heute“** auf der Startseite: Fällige Aufgaben, Aufgaben der Kinder zur Freigabe, wartende Antworten, persönliche Mails und offene Gedanken in einer Liste, jeweils mit fertigen Knöpfen.
- **Neu einplanen**: Überfälliges steht als eine Zeile da. Ein Tipp zeigt einen Vorschlag für die Woche mit höchstens drei Aufgaben pro Tag, passend zu Dauer und Terminen.
- **Wie voll ist der Tag?** Die Startseite zeigt geplante und freie Zeit. Wie viel Zeit du pro Tag für Aufgaben hast, stellst du selbst ein.
- **Oft verschoben?** Ab dem dritten Mal fragt die App nach: kleiner machen, irgendwann, abgeben oder streichen.
- **Weniger Unterbrechungen**: Auf Wunsch kommt alles, was warten kann, gesammelt um 8, 13 und 18 Uhr oder zu eigenen Zeiten. Medikamente, Erinnerungen mit Uhrzeit und Kursalarme kommen weiterhin sofort.
- **„Davon weniger“** direkt in der Benachrichtigung und in der Liste. Pro Thema wählst du: Push, immer sofort, nur in der App oder aus.
- **Rückgängig** auch beim Verschieben und Einplanen von Aufgaben und in der Inbox. Dort wischst du nun nach rechts für eine Aufgabe und nach links zum Löschen.

### Verbessert
- Überfälliges ist nicht mehr als rote Warnung hervorgehoben.

## [1.232.0] – 2026-12-25

### Neu (Anleitung & Einstieg)
- **Hilfe in jedem Bereich**: Das Fragezeichen oben erklärt, wozu ein Bereich da ist, wie man anfängt, welche Kniffe es gibt und beantwortet häufige Fragen.
- **Anleitung** als eigene Seite mit Suche und als PDF. Auch die Lupe findet Antworten, zum Beispiel auf „Wie teile ich eine Liste?“.
- **Kurzanleitung für Mitglieder**: Einkaufsliste, Aufgaben und Kalender auf einen Blick, zum Ausdrucken oder Weiterschicken.
- **In drei Fragen einrichten**: Für wen, was zuerst, was nutzt du schon? Danach zeigt das Menü nur, was du brauchst, und schlägt den nächsten Schritt vor. Alles andere bleibt unter „Alle Bereiche“.
- **Mit Beispielen üben**: Ein paar Aufgaben, eine Notiz, ein Rezept und eine Einkaufsliste zum Ausprobieren, mit einem Tipp wieder weg.
- Neue Mitglieder sehen beim ersten Besuch eines Bereichs kurz, wofür er gut ist, mit einem Beispiel aus dem Alltag.

## [1.231.1] – 2026-12-25

### Behoben
- **Mail**: Das Sortieren im Hintergrund brach bei großen Postfächern wegen zu wenig Speicher ab. Dadurch blieben ältere Mails unsortiert, und Wiedervorlagen sowie Erinnerungen an fehlende Antworten kamen nicht.

## [1.231.0] – 2026-12-25

### Neu (App)
- **Mail sortiert sich selbst** jetzt auch in der App: Gruppen, To-do, Für später, Unwichtig, Später, „Alle durchgehen“, mehrere Mails auf einmal, „Warte auf Antwort“ mit Nachfassen, eigene Regeln, Archivfristen, Abos aufräumen und Rückgängig.
- **Steuererklärung** in der App: Zahlen prüfen und ändern, geschätzte Erstattung, Tipps und die Formulare als PDF.
- **Rente & Vermögensaufbau** in der App: Sparwege vergleichen, Altersvorsorgedepot, Wohnung oder Fonds.
- **Essensplan** in der App: erst Mahlzeit und Portionen, dann das Rezept; Reste planen und löschen per Wischen, mit „Rückgängig“; dazu Kalorien und Eiweiß pro Person und Tag.
- **Nährwerte** beim Rezept in der App, auch nachträglich von der Originalseite.

## [1.230.0] – 2026-12-25

### Verbessert (Finanz-Überblick)
- **Vermögensverlauf**: neuer Zeitraum „30 Tage“. In der App wechselt der Zeitraum sofort, statt auf das ganze Dashboard zu warten, und die Veränderung passt zum gewählten Zeitraum.
- Reicht der Verlauf noch nicht so weit zurück wie der gewählte Zeitraum, steht dort jetzt, wann er beginnt.

### Behoben (App)
- **Mail** stürzte beim Öffnen ab, wenn auf dem Gerät noch Daten einer App-Version vom November lagen. Nach einem Fehler räumt die App alte Zwischenstände jetzt selbst weg.

## [1.229.1] – 2026-12-25

### Verbessert
- **Wochenplan am Handy**: Die Pfeile zum Blättern sitzen links und rechts außen, die Woche steht genau in der Mitte. Die Knöpfe darunter sind gleich breit und brauchen eine Zeile weniger.

## [1.229.0] – 2026-12-24

### Neu (Mail)
- **Automatisch weiterleiten**: Eigene Regeln können neue Mails samt Anhängen an eine Adresse weiterleiten, zum Beispiel Rechnungen an die Steuerberatung. Mails, die nach Codes, Passwörtern oder Sicherheitswarnungen aussehen, werden nicht weitergeleitet, und pro Tag gehen höchstens 50 Mails hinaus.
- Die Schnittstelle für die iPhone-App kann mehrere Mails auf einmal einordnen, archivieren, löschen und als gelesen markieren.

### Verbessert
- **Unterhaltungen bleiben zusammen**: Wer eine Mail einordnet oder archiviert, nimmt die älteren Mails derselben Unterhaltung im Posteingang gleich mit. Ein To-do bleibt dabei eine Aufgabe.

## [1.228.0] – 2026-12-24

### Neu (Mail)
- **Mehrere Mails auf einmal**: Tippe auf das runde Bild einer Mail oder auf „Auswählen“, kreuze weitere an und ordne sie gemeinsam ein, archiviere, lösche oder markiere sie als gelesen. „Rückgängig“ gilt für alle zusammen.
- **Warte auf Antwort**: Beim Schreiben oder in einer gesendeten Mail „Erinnern, wenn niemand antwortet“ wählen (3, 7 oder 14 Tage). Kommt eine Antwort, verschwindet der Eintrag von selbst, sonst meldet sich die App. Abwesenheitsnotizen zählen nicht.
- **Nachfassen**: Öffnet mit einem Tipp eine fertig formulierte Nachfrage an dieselben Empfänger.

## [1.227.0] – 2026-12-24

### Verbessert (Mail)
- **Aufgeräumter Posteingang am Handy**: Suchen, Abrufen und Schreiben sind jetzt kleine Knöpfe neben der Kontoauswahl, der Archiv-Hinweis ist eine Zeile. Die erste Mail steht dadurch viel weiter oben.
- „Mail-Konto hinzufügen“ steht jetzt in der Liste der Postfächer, die Wischgesten unter „Sortieren & Archiv“.
- **To-do mit Termin**: Nach dem Tipp auf „To-do“ genügt ein weiterer für „Heute“, „Morgen“ oder „Nächste Woche“.
- **Die App lernt mit**: Wer die Mails eines Absenders dreimal gleich einordnet, wird gefragt, ob das künftig automatisch passieren soll. Das geht nun auch für „To-do“ und „Für später“, auch in eigenen Regeln.
- **Alle durchgehen** zeigt den Fortschritt und bietet auch Archivieren und Löschen an (mit „Rückgängig“). Am Computer geht es mit den Tasten 1 bis 5, Pfeil rechts überspringt, Esc beendet.

## [1.226.0] – 2026-12-24

### Neu (Mails mit einem Tipp einordnen)
- **Unwichtig, To-do, Für später**: Drei große Knöpfe in jeder geöffneten Mail. In der Liste geht es über den Pfeil an der Mail, mit der Maus direkt beim Darüberfahren. Jede Auswahl hat ihre eigene Liste über dem Posteingang.
- **To-do** legt zugleich eine private Aufgabe mit Link zur Mail an. „Erledigt, Mail archivieren“ hakt sie ab und räumt die Mail weg.
- **Unwichtig** wandert nach 3 Tagen ins Archiv (einstellbar) oder sofort mit „Alle archivieren“. Mit „Immer bei …“ merkt sich die App den Absender.
- **Alle durchgehen**: Nach jeder Entscheidung öffnet sich von selbst die nächste Mail.
- Alle drei lassen sich auch als Wischgeste belegen und mit einem Tipp rückgängig machen.

## [1.225.0] – 2026-12-24

### Neu (Mail sortiert sich selbst)
- **Vier Gruppen im Posteingang**: Persönlich, Newsletter, Belege und Hinweise. Jede Mail nennt den Grund, warum sie dort liegt. Mahnungen, Sicherheitswarnungen, Antworten und Mails deiner Personen gelten immer als persönlich.
- **Mit einem Tipp lernen**: Mail in eine andere Gruppe sortieren und „Ja, immer“ wählen, dann gilt das für den Absender.
- **Archiv nach Frist**: Newsletter nach 14, Belege nach 30 und Hinweise nach 3 Tagen, je Postfach einstellbar. Zuerst schlägt die App nur vor, automatisch wird es erst nach deinem Ja. Gelöscht wird nie etwas; Mails mit Stern und ungelesene Belege bleiben liegen.
- **Alles rückgängig**: „Verschoben“ zeigt die letzten 90 Tage, einzeln oder eine ganze Woche zurückholbar. Sonntags kommt eine kurze Zusammenfassung.
- **Später**: Mail bis heute Abend, morgen, zum Wochenende oder zu einem Wunschtermin zurückstellen, auch als Wischgeste.
- **Eigene Regeln** nach Absender, Domain, Betreff oder Anhang: einsortieren, sofort archivieren, Aufgabe anlegen, Anhänge nach Paperless.
- **Abos aufräumen**: alle Newsletter nach Menge sortiert, abbestellen und alte Mails in einem Schritt archivieren.
- **Alte Postfächer aufräumen**: ältere Mails nachladen, Vorschau ansehen, archivieren.

### Verbessert (Mail)
- Änderungen an anderen Geräten kommen an: verschobene und gelöschte Mails verschwinden aus dem Posteingang, Sterne und Gelesen-Markierungen werden übernommen.
- Archivieren nutzt den vorhandenen Archivordner deines Anbieters, auch wenn er anders heißt.
- Benachrichtigungen kommen nur noch für persönliche Mails; weitere Gruppen lassen sich je Postfach dazuschalten.

## [1.224.0] – 2026-12-24

### Verbessert (Bedienung am Handy)
- **Das Seitenmenü ist zurück**: ☰ oben links öffnet am Handy wieder das Menü mit Favoriten, allen Gruppen, Seiten und Sammlungen – zusätzlich zur Leiste unten und zu „Bereiche“. Schließen mit ✕, einem Tipp daneben oder per Wischen nach links.

## [1.223.0] – 2026-12-24

### Neu
- **Mail: gemeinsamer Posteingang** für alle verbundenen Postfächer, im Web und in der App. Jede Mail trägt links einen Streifen in der Farbe ihres Postfachs und darunter dessen Namen. Die Suche geht dort über alle Postfächer, „Jetzt abholen" holt alle auf einmal.
- **Farbe pro Mailkonto**: in den Einstellungen des Kontos aus acht Farben oder frei wählbar. Vorhandene Konten bekommen automatisch verschiedene Farben.
- **Ordner unter dem Postfach**: am Computer als Leiste an der Seite, am Handy als Popup. Ein Postfach aufklappen zeigt seine Ordner mit der Zahl der ungelesenen Mails.
- **Absender wählen** beim Schreiben, wenn mehrere Konten senden können. Antworten gehen immer vom Postfach der Mail aus; die Signatur wechselt mit.

### Geändert
- Die Mail-Liste im Web lädt keine kompletten Mailtexte mehr und zeigt ältere Mails per Knopf.

## [1.222.0] – 2026-12-24

### Verbessert (Wochenplan)
- **Erst Mahlzeit und Portionen, dann das Rezept**: Beim Hinzufügen fragt die App nach Frühstück, Mittag, Abendessen oder Snack und nach den Portionen. Auch beim Ziehen eines Rezepts auf einen Tag. Die zuletzt gewählte Portionszahl ist beim nächsten Mal schon eingestellt.
- **Wischen statt kleiner Knöpfe**: Tippen öffnet den Eintrag zum Bearbeiten, nach rechts wischen plant Reste für morgen, nach links wischen löscht. Löschen lässt sich rückgängig machen.
- **Bearbeiten mit großen Flächen**: Portionen, Mahlzeit und Tag ändern, Rezept öffnen, Reste planen oder löschen.

### Behoben (Rezepte)
- **Nährwerte werden beim Import übernommen**: aus Links, Text, Fotos, PDF und Paprika-Dateien, sofern sie dort pro Portion angegeben sind.
- Bei schon gespeicherten Rezepten mit Link holt „Von der Originalseite holen“ die Nährwerte nach.

## [1.221.0] – 2026-12-24

### Neu (Steuererklärung)
- **Steuererklärung vorbereiten** (Geld → Steuererklärung): Die App sammelt alle vorhandenen Zahlen – markierte Buchungen, Versicherungen, Arbeitstage, vermietete und eigene Immobilien, Handwerkerrechnungen, Kapitalerträge und dein Business. Jede Zahl zeigt ihre Herkunft und lässt sich überschreiben und zurückholen.
- **Geschätzte Erstattung oder Nachzahlung** mit Rechenweg, Abgabefrist und Hinweis, ob du abgeben musst.
- **PDF-Export**: die amtlichen Formulare 2025 mit deinen Zahlen (Hauptvordruck, Anlagen N, V, Vorsorgeaufwand, Sonderausgaben, Haushaltsnahe Aufwendungen, Außergewöhnliche Belastungen, Kind, KAP, Energetische Maßnahmen) sowie eine Übersicht nach Zeile und Kennzahl für ELSTER.
- **Persönliche Steuertipps** mit möglicher Ersparnis, dazu die Neuerungen 2025 bis 2027.
- Persönliche Daten und eigene Eingaben sind verschlüsselt gespeichert und nur für dich sichtbar.

### Neu (Business)
- **Rechtsform und Steuer** in den Business-Einstellungen: EÜR als Teil deiner Einkommensteuererklärung oder zusätzlich eine eigene Betriebserklärung als PDF. Personen- und Kapitalgesellschaften bekommen immer eine eigene, mit Umsatz-, Gewerbe- und Körperschaftsteuer.

### Neu (Rente & Vermögensaufbau)
- **Sparwege vergleichen** (Planen & sparen → Rente & Vermögensaufbau): Altersvorsorgedepot, freies Fondsdepot, Basisrente und Tagesgeld – was nach Steuern und in heutiger Kaufkraft im Monat bleibt.
- **Altersvorsorgedepot ab 2027 erklärt**: deine Förderung, was du tun musst, was es kostet, wann und wie du an das Geld kommst und was eine vorzeitige Kündigung kostet.
- **Wohnung oder Fonds**: Vermietung und Fonds mit demselben Geld im Vergleich.
- **Tipps** zu ETF, Aktien, Immobilien und Rente.

## [1.220.0] – 2026-12-24

### Neu (App)
- **Finanz-Überblick** in der App: eigene Dashboards mit allen Karten, Vorlagen, Zeitraum und Auswahl, was mitzählt – samt **Finanzmanager** mit seinen Hinweisen.
- **Kredite & Leasing** und **Versicherungen** in der App: anlegen, bearbeiten, Tilgungsplan, Sondertilgung, „Was wäre, wenn", Kilometer, Fristen, Kündigung und Zahlungen aus den Buchungen.
- **Finanzberichte** in der App: zusammenstellen, ansehen, als PDF erstellen, zeitgesteuert laufen lassen und in Paperless ablegen.
- **Vermögen**: Werte, Schulden und Sparziele lassen sich in der App anlegen und ändern, mit Verlauf. **Verträge**: Abbuchungen ohne Vertrag übernehmen, verknüpfen oder ausblenden.
- **Dokumente**: Fotos und Dateien an Einträgen, Buchungen, Krediten, Versicherungen und Co. direkt aus der App hochladen (nach Paperless, wenn verbunden).
- **Steuer**: einzelne Vorschläge annehmen oder ablehnen, bekannte Empfänger automatisch markieren, Buchungen ohne Beleg sehen.

### Behoben
- **Mail in der App** lädt deutlich schneller: Die Liste holt keine kompletten Mail-Inhalte mehr und kommt in Portionen.
- Die Buchungen, Konten und Finanz-Kacheln der App zeigten auch Bankdaten anderer Haushaltsmitglieder. Jetzt sieht dort – wie im Web – jeder nur die eigenen.

## [1.219.0] – 2026-12-24

### Neu (Suche)
- **Paperless in der Suche**: Dokumente erscheinen beim Tippen von selbst, mit Volltext aus der Texterkennung und der passenden Textstelle. Auch Wortanfänge werden gefunden. Ein Tipp öffnet die Vorschau in der App.
- **Laufwerke in der Suche**: Dateien und Ordner auf NAS, Nextcloud und Co. werden nach Name, Ordner und Inhalt gefunden (PDF, Word, Excel, PowerPoint, OpenDocument, Text). Dafür liest die App die Laufwerke nach und nach ein und hält sie täglich aktuell. Je Laufwerk lässt sich abschalten, dass Inhalte gelesen werden.
- **Google Drive in der Suche**: direkte Volltextsuche bei Google.
- **Mails in der Suche**: Betreff, Absender und Text der neuesten 1.500 Mails.

### Verbessert (Suche)
- Die Suche findet jetzt auch Lesezeichen, Buchungen, Erkenntnisse, Kundenkarten, Fahrzeuge und Texte in den Feldern von Sammlungen.
- Beim Suchen stehen die Treffer oben und „Anlegen“ darunter; über „+“ ist es umgekehrt.
- Jede Quelle antwortet für sich: Ist Paperless oder das VPN langsam, erscheinen alle anderen Treffer trotzdem sofort.

## [1.218.0] – 2026-12-24

### Verbessert (Bedienung im ganzen Tool)
- **Alle Bereiche auf einen Blick**: Neue Kachelseite mit allen Bereichen in klaren Gruppen und einem Feld zum schnellen Finden. Am Handy ersetzt sie das lange Seitenmenü, das bisher doppelt erreichbar war. Profil, Hilfe, Neuerungen und Abmelden stehen am Ende der Seite.
- **Leiste unten am Handy selbst belegen**: Die zwei Plätze links und rechts von „Anlegen“ wählst du unter „Alle Bereiche → Anpassen“. Offene Aufgaben und Einkäufe erscheinen dort als Zahl.
- **Menü anpassen ist einfacher**: Favoriten mit dem Stern, per Ziehen sortiert; Änderungen wirken sofort, ohne dass die Seite nach oben springt.
- **Aufgeräumte Seitenleiste am Computer**: kleinere Gruppen (neu: Notizen & Wissen, Planen & sparen, Familie & ich), „Anlegen“ oben neben der Suche statt eines schwebenden Knopfs über dem Inhalt, Konto und Hilfe in einem Menü.
- **Einheitlicher Seitenkopf**: Die wichtigste Aktion sitzt auf den umgestellten Seiten immer oben rechts, z. B. bei Seiten, Personen, Verträgen, Rezepten, Reisen und Fahrzeugen.
- **Aufgaben ruhiger**: Kategorien, Spaces, Schlagwörter und Suche liegen am Handy hinter „Filter“. Eingabehilfe und Zusatzknöpfe erscheinen erst beim Schreiben.
- **Übersicht kompakter**: „Erste Schritte“ zeigt am Handy nur den nächsten Schritt, „Anpassen“ steht oben im Kopf, die ganze Titelzeile einer Kachel öffnet den Bereich, Zieh-Griffe erscheinen nur beim Anpassen.
- **Profil in fünf Reitern**: Konto, Anmeldung & Sicherheit, Benachrichtigungen, Verbindungen, Deine Daten – statt einer sehr langen Seite.
- **Kalender, Rezepte und Einkauf** mit weniger Knöpfen auf den ersten Blick; „Einkaufen gehen“ startet den Einkaufsmodus direkt oben.
- Kleine Knöpfe sind auf Touch-Geräten höher und leichter zu treffen. Leere Seiten bei Personen, Seiten und Rezepten erklären den nächsten Schritt.

## [1.217.0] – 2026-12-24

### Neu (Eigene Finanz-Dashboards)
- Im Finanz-Überblick lassen sich **beliebig viele Dashboards** anlegen und frei gestalten: Name, Icon, 21 Karten, Reihenfolge (Pfeile oder Ziehen) und Breite. Zum Start gibt es **Gesamtvermögen**, **Bar und Bank** sowie **Aktien und Fonds**, dazu Vorlagen für Ausgaben und Schulden.
- Je Dashboard bestimmst du, **was mitzählt**: Vermögensarten, einzelne Konten, Portfolios und Einträge sowie **Einnahmen- und Ausgabenkategorien**. Dieselbe Auswahl gibt es für **Finanzberichte** – auf Wunsch von einem Dashboard übernommen.

### Neu (Finanzmanager)
- Meldet, was auffällt: schnelleres Ausgeben als sonst, Kategorien über dem Üblichen, ungewöhnlich hohe Zahlungen, Preiserhöhungen, drohendes Minus, volle Budgets, fehlende Kategorien. Hinweise lassen sich ausblenden; neue Warnungen landen abends in der Glocke.
- **„Noch frei verfügbar"**: was nach allen noch ausstehenden festen Abbuchungen bis Monatsende bleibt, auch pro Tag. Dazu anstehende Abbuchungen und der Vergleich mit dem Üblichen.

### Neu (Steuer)
- Steuerrelevante Buchungen werden besser erkannt und **direkt an der Buchung** vorgeschlagen; die App lernt aus deinen Markierungen. Nicht Relevantes lässt sich ablehnen, bekannte Empfänger auf Wunsch automatisch markieren. Buchungen **ohne Beleg** werden angezeigt.

### Neu (Dokumente in Paperless)
- Dokumente lassen sich jetzt auch bei **Krediten, Leasing, Versicherungen, Fahrzeugen, Konten, Vermögenswerten, Kontakten, Gesundheit, Wartung, Zählern, Notfallordner und Mietern** hochladen oder aus Paperless verknüpfen.
- Mit Paperless-Verbindung liegen Dokumente **nur noch dort**; die App behält den Link. Auch Dokumente an Listen-Einträgen und Belege des Kleingewerbes gehen nach Paperless. Ist es nicht erreichbar, wartet die Datei und wird später gesendet.
- Unter „Dokumente" lassen sich **bereits in der App gespeicherte Dokumente nach Paperless verschieben** – sie bleiben an ihrer Stelle verknüpft.

### Verbessert (Darstellung)
- **Buchungsliste** neu aufgebaut: Auf Tablets und kleineren Laptops fehlte der Name des Empfängers, auf dem Handy waren Felder abgeschnitten.
- Kredite, Überblick und Steuer: keine umbrechenden Beträge, keine Lücken im Raster, lange Namen bleiben lesbar.
- Der Vermögensverlauf nutzt für das Portfolio die echten Tageswerte und zeigt so auch rückwirkend die richtige Kurve.

## [1.216.0] – 2026-12-23

### Neu (Finanz-Überblick)
- Eine Seite für **alle Finanzen**: Nettovermögen mit Verlauf und Zusammensetzung, Einnahmen und Ausgaben, **Portfolio**, Kredite und Leasing, Fixkosten, Sparziele, Budgets und die nächsten Fristen.
- **Finanz-Check mit Ampel**: Sparquote, Notgroschen, Belastung durch Raten, teuerster Kredit, wichtige Versicherungen und größte Position.

### Neu (Kredite & Leasing)
- Autokredit, Ratenkredit, 0-%-Finanzierung, Studienkredit, Dispo, Privatdarlehen und **Leasing** verwalten – mit Restschuld, Tilgungsplan, Schlussrate, Zinsen und Schuldenfrei-Datum. Immobilienkredite erscheinen mit in der Übersicht.
- **„Was, wenn ich mehr zahle?"** rechnet aus, wie viel Zinsen und Zeit eine Sondertilgung spart.
- Leasing mit **Kilometer-Hochrechnung** aus dem Fahrzeugbuch, inklusive erwarteter Mehrkosten.
- Raten werden in den Bankbuchungen erkannt und lassen sich übernehmen; Vertragsende und Fristen erscheinen im Kalender und als Erinnerung. Restschulden zählen im Nettovermögen.

### Neu (Versicherungen)
- Eigene Seite für alle Policen: Beitrag und Zahlweise, Versicherungsnummer, Deckung, Selbstbeteiligung, Schadennummer und **Dokumente** direkt am Vertrag.
- Der letzte **Kündigungstag** wird aus Hauptfälligkeit und Frist berechnet und rückt jedes Jahr automatisch weiter. Kündigung schreiben und vermerken geht direkt dort.

### Neu (Berichts-Baukasten)
- **Finanzberichte selbst zusammenstellen**: 30 Abschnitte, freie Reihenfolge, Zeitraum, Konten, Vergleich mit dem Zeitraum davor, Vorschau und PDF. Sechs Vorlagen, z. B. Monatsbericht, Jahresabschluss und Selbstauskunft für die Bank.
- **Automatisch erstellen**: einmalig zu einem Termin oder wöchentlich, monatlich, vierteljährlich, halbjährlich, jährlich.
- **Automatisch in Paperless ablegen** mit Tags, Korrespondent und Dokumenttyp; ist Paperless nicht erreichbar, folgt der Upload später von selbst.

### Behoben (Nettovermögen)
- Nettovermögen, Cashflow-Analyse und Depotwerte in den Finanzen rechneten mit dem **ältesten** statt dem neuesten gespeicherten Portfolio-Wert.

## [1.215.0] – 2026-12-23

### Neu (iPhone-App: Schnittstellen für alle neuen Bereiche)
- Die App kann jetzt auf **Fokus-Übersicht, Leitsätze, Lern-Impulse (mit Serie, Notizen und Erinnerung), Reflexion, Mandala-Zielpläne, Tagesfrage im Journal** und **eigene Checklisten-Vorlagen** zugreifen.
- **Mehrere Dashboards** lassen sich auch in der App wählen, anlegen, umbenennen und löschen. Karten, die du in der App änderst, gelten wieder auch im Web.
- **Aufgaben** liefern Dauer und genaue Uhrzeit, **Packlisten** Mengen und eigene Vorlagen, die **Heute-Ansicht** nächste Ziel-Schritte und knappe Budgets.
- **Mail in der App:** Text, Link und Anhänge beim Übernehmen wählbar, Anhänge in die Dateien speichern, Newsletter abbestellen.

### Behoben (Packliste in der App)
- **Persönliche Packlisten** anderer Mitreisender waren in der App sichtbar. Sie bleiben jetzt privat, wie im Web.
- „Alles auspacken" setzt auch Mengen und die eigene Liste zurück.

### Sicherheit
- Drei Fremdpakete (`league/commonmark`, `spomky-labs/pki-framework`, `es-toolkit`) auf Versionen mit geschlossenen Sicherheitslücken angehoben.

## [1.214.0] – 2026-12-20

### Behoben (Lesefenster: die ganze Seite scrollt, kein innerer Scroll)
- Bei eingepassten (skalierten) Mails blieb bisher ein **innerer Scrollbereich**, weil das Skalieren nur die Optik verkleinert, nicht die Layout-Höhe. Jetzt wird die Höhe korrekt gesetzt – die **gesamte Seite scrollt** wie bei modernen Mail-Apps.

## [1.213.0] – 2026-12-20

### Behoben (Lesefenster: kein Aufblitzen beim Bilder-Laden)
- Wenn externe Bilder über den Button geladen werden, passt sich die Mail jetzt **sofort** wieder ein (per ResizeObserver auf jede Größenänderung), statt kurz im un-eingepassten Zustand aufzublitzen.

## [1.212.0] – 2026-12-20

### Neu (Newsletter-Erkennung & Abbestellen)
- Mails von einer **Verteilerliste/Newsletter** werden erkannt (`List-Unsubscribe`-Header) und zeigen im Lesefenster einen Hinweis mit **„Abbestellen"-Button** – ein Klick öffnet den Abmelde-Link (oder die vorbereitete Abmelde-Mail).

## [1.211.0] – 2026-12-20

### Behoben (Lesefenster jetzt auch zuverlässig auf iPhone/iOS)
- Das Lesefenster passte HTML-Mails auf iOS bisher nicht ein (seitlich abgeschnitten), weil das Skalier-Skript **innerhalb** des Mail-Rahmens auf iOS nicht lief. Jetzt übernimmt die **Seite selbst** das Messen und Einpassen (Branchenstandard: isolierter Rahmen **ohne Skripte**, Größenanpassung von außen). Ergebnis: responsive Mails in voller Breite, feste Breiten sauber eingepasst – auf iPhone wie Desktop.

## [1.210.0] – 2026-12-20

### Behoben (Lesefenster wie moderne Mail-Apps)
- HTML-Mails werden jetzt korrekt dargestellt: **responsive Newsletter füllen die volle Breite in voller Schriftgröße** (randlos), **fixe Breiten werden sauber auf den Bildschirm eingepasst** – ohne seitliches Abschneiden und **ohne separaten Scrollkasten**. (Die vorige Fassung skalierte bzw. begrenzte responsive Mails nicht richtig.)

## [1.209.0] – 2026-12-20

### Verbessert (Mail: moderneres Layout & Anhang-Weiterverwendung)
- **Zweispaltige Ansicht am Desktop** (Proton-Stil): Mail-Liste links, Lesefenster rechts (mitscrollend); am Handy ersetzt das Lesefenster die Liste.
- **Lesefenster wie moderne Mail-Apps**: HTML-Mails behalten ihr Layout, werden aber **passend auf die Bildschirmbreite skaliert** (Tabellen-Newsletter brechen nicht mehr, nichts wird seitlich abgeschnitten). Die Höhe sitzt exakt auf dem Inhalt – **kein separater Scrollkasten** mehr.
- **Anhänge direkt „In Dateien speichern"**: pro Anhang ein 📁-Button, der die Datei in die Haushalts-Dateien übernimmt (überall weiterverwendbar) – zusätzlich zu Download und Paperless.

## [1.208.0] – 2026-12-20

### Neu (Mail: Übernahme-Auswahl & stabile Verlinkung)
- Beim **Erstellen aus einer Mail** (Aufgabe/Notiz/Inbox) kannst du jetzt wählen, was übernommen wird: **Text**, **Anhänge** und/oder eine **Verknüpfung zur Mail** – frei kombinierbar.
- Die **Mail-Verknüpfung bleibt gültig, auch wenn die Mail ins Archiv verschoben wird** (Auflösung über die stabile Message-ID statt der Datenbank-ID). Ein Klick auf „📧 Mail öffnen" springt direkt zur Mail zurück.
- Übernommene **Anhänge landen in den Dateien** und sind damit überall im Tool weiterverwendbar (an Aufgaben/Seiten anhängen, einbetten).
- **Moderneres Lesefenster**: HTML-Mails werden jetzt responsiv und nahtlos dargestellt (kein fester Rahmen, kein innerer Scrollkasten, kein horizontales Abschneiden) – die Höhe passt sich dem Inhalt an.

## [1.207.0] – 2026-12-17

### Verbessert (Übungen verständlicher mit Beispielen)
- Jede Lern-Übung (ABC-Liste, KaWa, Dekodieren) zeigt jetzt ein **konkretes Beispiel** und hat einen **„Beispiel laden"-Button**, der die Felder ausfüllt – so ist sofort klar, wie es geht.

## [1.206.0] – 2026-12-16

### Neu (Fokus-Bereich: Übungen, Fortschritt, Erinnerung)
- **Lern-Übungen** (neue Seite): interaktiver **ABC-Listen-Builder**, **KaWa-Builder** und ein **Dekodier-Werkzeug** (Birkenbihls Sprachmethode: Satz Wort für Wort dekodieren + 4-Schritte-Checkliste). Jedes Ergebnis lässt sich direkt in „Meine Notizen" speichern.
- **Fortschritts-Überblick** im Lernbereich: gelesen X/N, behalten, 🔥-Tage-Serie auf einen Blick.
- **Tägliche Erinnerung** an den Tagesimpuls: opt-in-Schalter; eine geplante Benachrichtigung (In-App/Push) bringt morgens den Impuls des Tages.

## [1.205.0] – 2026-12-16

### Neu (Birkenbihl-Lernbereich vertieft)
- **Kurz-Einführung** „Gehirn-gerecht lernen" (wer Vera F. Birkenbihl war, ihre Kernidee) – aufklappbar oben im Lernbereich.
- **Beispiel + häufiger Fehler** bei jeder Methode: ein konkretes, ausgefülltes Beispiel und der typische Stolperstein – im „Mehr erfahren"-Bereich.
- **Drei weitere Methoden**: Dein inneres Archiv, Mit W-Fragen durchdringen, Denke „sowohl-als-auch".

## [1.204.0] – 2026-12-16

### Neu (Fokus-Bereich erweitert)
- **Lern-Streak**: Markiere den Tagesimpuls als „heute erledigt" – eine 🔥-Serie zählt die zusammenhängenden Tage und motiviert dranzubleiben.
- **Eigene Notizen** im Lernbereich: Halte eigene Erkenntnisse, Methoden und Merker fest (hinzufügen/löschen).
- **Reflexions-Verlauf im Fokus-Überblick**: Die letzten Reflexionen (Aufreger, Dankbarkeit, Rückblick, ABC-Liste) auf einen Blick, mit Sprung zur Reflexion.

## [1.203.0] – 2026-12-16

### Verbessert (Mengen-Zähler bei Teilaufgaben)
- Teilaufgaben mit einer Menge (z. B. aus einer Packliste „Shirt × 4") zeigen jetzt einen **echten Zähler** mit −/＋ statt des „× N"-Textes: Du hakst Stück für Stück ab (0/4, 1/4 …) und die Teilaufgabe gilt als erledigt, sobald die Menge erreicht ist.
- Beim manuellen Anlegen einer Teilaufgabe wird ein angehängtes „× N" automatisch in einen Zähler umgewandelt. Gilt in der Aufgaben-Detailansicht, im Schnell-Sheet und in der Mobile-API.

## [1.202.0] – 2026-12-15

### Verbessert (Vera-Birkenbihl-Lernbereich vertieft)
- **„Mehr erfahren" bei jedem Impuls**: Jede Methode hat jetzt eine ausführlichere Erklärung und eine konkrete Mini-Übung zum Ausprobieren – aufklappbar, damit die Liste kompakt bleibt.
- **Schaubilder**: Anschauliche, mitwachsende Grafiken zu zentralen Methoden – Vergessenskurve mit Wiederholungen, Stress-Leistungs-Kurve, ABC-Gerüst, Wissensinseln, Fokus-Wellen und KaGa-Mindmap. Passen sich automatisch an Hell-/Dunkel-Modus an.

## [1.201.0] – 2026-12-15

### Neu & Verbessert (Fokus & Zukunft ausgebaut)
- **Fokus-Überblick** (neue Startseite des Bereichs): Tagesimpuls, nächste Ziel-Schritte, Routine & Timeboxing von heute und die letzten Tagebuch-Einträge an einem Ort – plus **Werte & Leitsätze** (dein Entscheidungs-Kompass).
- **Zielplan nach der Mandala-Chart-Methode**: Hauptziel in die Mitte, 8 Unterziele drumherum, je 8 konkrete Maßnahmen – aus einem großen Ziel wird ein klarer Plan.
- **Reflexion erweitert**: zusätzlich **„3 gute Dinge" (Dankbarkeit)** als positives Gegenstück zum Aufreger und ein **Wochen-/Monats-Rückblick** (Was lief gut / behalte ich / ändere ich).
- **Rotierende Reflexionsfrage im Tagebuch**: jeden Tag eine andere, sanfte Frage zum Nachdenken.
- Die Menü-Gruppe „Fokus & Zukunft" ist neu sortiert: Überblick → Das beste Ich → Zielplan → Tagesroutine → Fokus & Timeboxing → Routinen & Tagebuch → Reflexion → Impulse.

## [1.200.0] – 2026-12-15

### Neu (Reflexions-Werkzeuge in „Fokus & Zukunft")
- **Aufreger & Umdeuten**: Schreib auf, worüber du dich aufgeregt hast, und deute es gehirn-gerecht um – mit Leitfragen (Was kann ich beeinflussen? Was lerne ich daraus? Was würde ich einem Freund raten?).
- **ABC-Liste**: Thema wählen und zu den Buchstaben A–Z Assoziationen sammeln – aktiviert dein Vorwissen (nach Vera F. Birkenbihl).
- Beide Werkzeuge liegen im neuen Menüpunkt **„Reflexion"** (Bereich „Fokus & Zukunft") und sind privat.

## [1.199.0] – 2026-12-15

### Neu (Fokus & Zukunft)
- Neuer Menübereich **„Fokus & Zukunft"** bündelt **Das beste Ich (Odyssey-Plan), Tagesroutine, Fokus & Timeboxing, Routinen & Tagebuch** sowie den neuen Bereich **Impulse**.
- **Impulse (nach Birkenbihl)**: ein Lernbereich mit Kernmethoden gehirn-gerechten Lernens als Karten zum **Merken/Abhaken** – eigene Zusammenfassungen ihrer öffentlich bekannten Ansätze (keine Zitate).
- **Tagesimpuls auf dem Dashboard**: täglich ein wechselnder Impuls mit Link zum Lernbereich. Neue Karte „Tagesimpuls" – bei bestehenden Dashboards über „Dashboard anpassen" hinzufügbar.

## [1.198.0] – 2026-12-14

### Verbessert (Mail-Ansicht)
- **Liste**: Absender-**Avatar** (Initialen), ungelesene fett markiert, mit Betreff und einer **Vorschauzeile**; Datum, Stern und 📎 kompakt rechts.
- **Lese-Ansicht**: aufgeräumter Kopf mit Avatar, Absendername und E-Mail-Adresse; bessere Lesbarkeit des Mailtexts.
- **Aktionen kompakter**: Antworten/Archivieren/Löschen bleiben sichtbar; seltener genutzte Aktionen (Stern, gelesen/ungelesen, Weiterleiten) liegen jetzt in einem **„⋯ Mehr"-Menü**.
- **Anhänge** als **Karten** mit Typ-Symbol, Dateigröße und Aktionen (Herunterladen, → Paperless).

## [1.197.0] – 2026-12-14

### Verbessert (Mail)
- Die **Konten- und Ordner-Leiste** oben ist jetzt eine **horizontal scrollbare Zeile** (statt umzubrechen) – sie nimmt auf dem Handy deutlich weniger Platz ein.
- Wenn du aus einer Mail eine **Aufgabe, Notiz, einen Posteingang-Eintrag oder Einkaufslisten-Einträge** erstellst, fragt die App jetzt direkt: **„Öffnen und weiterbearbeiten"** oder **„In der Mail bleiben"**.

## [1.196.1] – 2026-12-14

### Sicherheit
- `livewire/livewire` auf 3.8.14 aktualisiert (schließt GHSA-vw9g-2c4c-g767; kein Einfluss auf Funktionen).

## [1.196.0] – 2026-12-14

### Neu & Verbessert (Checklisten-Editor)
- Der Vorlagen-Editor bearbeitet jetzt **alle eigenen Checklisten** (nicht mehr nur Packlisten) und ist auch direkt aus dem **Aufgaben-Vorlagen-Menü** erreichbar („Checklisten-Vorlagen erstellen & bearbeiten").
- Pro Vorlage wählbar: **Einfache Checkliste** (nur abhaken) oder **Mit Mengen** (Anzahl je Teil; eine Zahl „pro 7 Tage" kann optional mit der Reiselänge skalieren). Der Modus lässt sich jederzeit umschalten.
- Hinweis zu den Zahlen in Aufgaben: Sie erscheinen nur, wenn in der Vorlage eine **Menge größer als 1** gesetzt ist (z. B. „T-Shirts × 4"); Dinge mit Menge 1 bleiben bewusst ohne Zahl. Bereits früher erstellte Listen bekommen die Zahl erst beim erneuten Einfügen.

## [1.195.4] – 2026-12-13

### Behoben
- Weitere Ursache der **404-Seite beim Löschen einer Aufgabe**: Das Kommentar-/Aktivitäts-Panel im geöffneten Aufgaben-Detail konnte nach dem Löschen noch einmal rendern und warf dann einen 404. Es zeigt jetzt eine leere Aktivität statt der Fehlerseite.

## [1.195.3] – 2026-12-13

### Verbessert
- Wird eine **Packlisten-Vorlage als Aufgabe/Checkliste** (oder als Checklisten-Seite) eingefügt, steht jetzt die **Anzahl** am Teil (z. B. „T-Shirts × 4"). Aufgaben haben keine Reiselänge, daher wird die in der Vorlage hinterlegte 7-Tage-Zahl verwendet; eine Menge von 1 bleibt ohne Zusatz.

## [1.195.2] – 2026-12-13

### Verbessert
- Die **Packlisten-Vorlagen** sind jetzt direkt über die **Reisen-Übersicht** erreichbar (Link oben rechts), nicht mehr nur aus einer geöffneten Reise. So kannst du Vorlagen auch anlegen/bearbeiten, bevor du eine Reise hast. (Die eigentliche Packliste bleibt innerhalb einer Reise unter „Organisieren → Packliste".)

## [1.195.1] – 2026-12-13

### Sicherheit
- Entwicklungs-Pakete `laravel/pint` und `masterminds/html5` aktualisiert, um neue Sicherheits-Advisories zu schließen (kein Einfluss auf Funktionen).

## [1.195.0] – 2026-12-13

### Neu (Packlisten mit Mengen)
- Packlisten-Teile haben jetzt eine **Menge mit Pack-Zähler** (z. B. „2/8 gepackt"). Ein Teil mit Menge 1 bleibt ein einfaches Häkchen.
- Beim Hinzufügen einer Vorlage wird die Menge **automatisch an die Reiselänge angepasst** – Basis ist eine Angabe **pro 7 Tage**, und es wird **immer aufgerundet** (z. B. 4 T-Shirts/7 Tage → bei 10 Tagen 6). Die eingebauten Vorlagen haben dafür sinnvolle Werte bekommen (Kleidung skaliert, Dokumente/Technik bleiben fest).
- Beim manuellen Hinzufügen kannst du direkt eine **Anzahl** angeben.
- Neuer **Editor für eigene Packlisten-Vorlagen** (Reisen → Packliste → „Packlisten-Vorlagen bearbeiten"): Teile, Kategorie und die 7-Tage-Menge festlegen und je Teil „skaliert" an-/ausschalten.

## [1.194.1] – 2026-12-13

### Behoben
- Beim Öffnen einer bereits **gelöschten** (oder nicht mehr sichtbaren) Aufgabe – etwa über einen veralteten Link auf der Startseite – erschien eine **404-Seite**. Jetzt kommt stattdessen ein kurzer Hinweis und du bleibst, wo du bist. Auch mehrfaches Löschen derselben Aufgabe löst keinen Fehler mehr aus.

## [1.194.0] – 2026-12-10

### Verbessert
- Der **Wochenplan** ist jetzt ein **eigener Menüpunkt** (unter „Alltag", gleich über den Rezepten) – in der Webversion und in der WebApp direkt erreichbar, statt erst über die Rezepte. Du kannst ihn wie jeden Menüpunkt anpinnen oder ausblenden, und häufiges Öffnen zählt auf den Wochenplan selbst. (Nur sichtbar, wenn das Rezepte-Modul aktiv ist.)

## [1.193.0] – 2026-12-10

### Neu (Mehrere Dashboards)
- Du kannst jetzt **mehrere Startseiten anlegen und umschalten** – z. B. eine fürs Handy und eine für den Laptop, oder privat und beruflich. Oben erscheint ein **Umschalter**, sobald es mehr als eine gibt.
- **Automatisch nach Gerät:** Markierst du ein Dashboard als „Handy" bzw. „Computer", wird es auf dem passenden Gerät automatisch gezeigt (deine manuelle Auswahl wird pro Gerät gemerkt).
- **Editor** unter „Dashboard anpassen": Dashboards **anlegen, umbenennen, Gerät zuweisen, löschen** – und je Dashboard die **Karten an/aus schalten und sortieren** (Drag & Drop bleibt). Dein bisheriges Layout wird automatisch zur ersten Startseite.
- *(Als Nächstes geplant: eigene Inhaltsblöcke wie Notizen/Links/Einbettungen, Spalten/Breite pro Karte, sowie Export/Import als YAML/JSON.)*

## [1.192.1] – 2026-12-10

### Sicherheit (Entwickler-Werkzeug aktualisiert)
- Das Entwickler-Paket **Laravel Boost** (und die mitgelieferte `laravel/mcp`) auf aktuelle Versionen angehoben, um ein Advisory zu beheben. Betrifft nur die Entwicklungsumgebung, nicht die Live-App.

## [1.192.0] – 2026-12-10

### Verbessert (Startseite – Aufgaben direkt bedienbar)
- Die **„Offenen Aufgaben"** auf der Startseite sind jetzt klar interaktiv: ein **großes rundes Häkchen** erledigt die Aufgabe direkt, und die **ganze Zeile öffnet die Aufgabe** als schnelles Fenster – ohne die Seite zu verlassen (mit Hover-Hervorhebung und Pfeil-Hinweis).
- **Neue Aufgabe direkt in der Karte eintippen**: unten in „Offene Aufgaben" gibt es jetzt ein Eingabefeld (erkennt Datum, !Priorität, @Person, #Tags).
- Auch Aufgaben im **„Heute"-Block** öffnen sich jetzt an Ort und Stelle statt auf eine andere Seite zu springen.

## [1.191.0] – 2026-12-10

### Neu (Geführte Tagesroutine)
- Neuer Bereich **Tagesroutine** (unter „Alltag", auch direkt von der Startseite): ein kurzer **geführter Flow** statt freier Navigation. **Morgens**: Tag im Blick → Überfälliges aufräumen → was heute zählt. **Abends**: Tagesbilanz → Offenes auf morgen → Gewohnheiten abhaken. Aufgaben lassen sich direkt erledigen oder auf morgen schieben; am Ende gibt's eine kleine Feier.

## [1.190.0] – 2026-12-10

### Neu (Startseite – verdichtetes „Heute"-Cockpit)
- Die Startseite zeigt jetzt oben – **nur wenn relevant** – drei kompakte Karten: **🔴 Überfälliges** (mit „erledigt"/„morgen" direkt), **🧭 dein nächster kleiner Schritt** aus dem Odyssey-Plan und **💶 Budget diesen Monat** (knappe/überschrittene Budgets mit Balken). So siehst du das Wichtigste auf einen Blick, ohne durch Module zu klicken.

## [1.189.0] – 2026-12-10

### Verbessert (Schnell-Erfassung & kleine Freuden)
- Die **Schnell-Erfassung** zeigt jetzt gut sichtbar als Chip, **was aus deinem Text wird** (Aufgabe, Ausgabe, Einkaufsliste, Termin …) – schon beim Tippen, bevor du speicherst.
- Neuer **„+"-Knopf am Desktop** (unten rechts): öffnet die Erfassung von jeder Seite. Am Handy weiterhin in der unteren Leiste, am Desktop zusätzlich per **⌘K**.
- Kleine **Feier** beim Abhaken einer Aufgabe und beim Erfassen (Konfetti + sanfte Haptik) – respektiert die Einstellung „Bewegung reduzieren".

## [1.188.1] – 2026-12-10

### Behoben (Tägliche Sicherung)
- Die **geplante tägliche Datenbank-Sicherung** scheiterte zuletzt mit „Allowed memory size exhausted", weil der Scheduler mit knappem Speicher (128 MB) lief und die Datenbank gewachsen ist. Der Sicherungs-Befehl hebt das Speicherlimit jetzt selbst an (wie schon beim Deploy).

## [1.188.0] – 2026-12-09

### Neu (Odyssey-Plan – vom Plan zur Tat)
- **Nächster kleiner Schritt:** Jeder Plan hat jetzt ein Feld für den nächsten kleinen Schritt, der sich mit einem Klick **als Aufgabe anlegen** lässt (automatisch fällig in 7 Tagen).
- **Zeitstrahl im Kalender:** Jede Jahres-Zeile kann ein **Datum** bekommen – der Meilenstein erscheint dann im **Kalender** (unter „Leben & Vorsorge").
- **KI-Hilfe:** Pro Plan **„Mit KI brainstormen"** (Entwurf für Überschrift, Beschreibung und die fünf Jahre) und **„Fragen vorschlagen"** – füllt nur leere Felder, du behältst die Kontrolle. (Nur wenn KI auf dem Server aktiv ist.)
- **Verlauf & Snapshots:** Du kannst jederzeit einen **Snapshot** aller drei Pläne speichern; zusätzlich wird einmal im Jahr automatisch einer angelegt. Im Tab **„Verlauf"** siehst du, wie du früher gedacht hast.
- **Export & Teilen:** Pläne als **PDF** exportieren und optional **schreibgeschützt mit einem Haushaltsmitglied teilen**.
- **Reflexion & Übersicht:** Reflexions-Zeile („Wetterbericht") je Plan, Regler-Werte als Zahl in der Übersicht und ein Hinweis, welcher Plan aktuell am besten abschneidet.
- **Mobile-App:** Der Odyssey-Plan ist jetzt auch über die App-Schnittstelle verfügbar.

## [1.187.0] – 2026-12-09

### Verbessert (Odyssey-Plan)
- **Automatisches Speichern:** Eingaben werden jetzt beim Verlassen eines Feldes und beim Tab-Wechsel automatisch gesichert – **kein Datenverlust** mehr, wenn man zwischen den Plänen wechselt oder die Seite verlässt. „Zuletzt gespeichert" wird angezeigt.
- **Plan leeren:** Jeder Plan lässt sich mit einer Rückfrage wieder vollständig zurücksetzen.
- Interne Korrekturen: Pläne werden unabhängig vom aktuell gewählten Haushalt angezeigt, und das Löschen eines Haushalts entfernt die persönlichen Pläne nicht mehr.

## [1.186.0] – 2026-12-08

### Neu (Odyssey-Plan)
- Neuer persönlicher Bereich **Odyssey-Plan** (aus *Designing Your Life*): drei alternative Fünf-Jahres-Lebensentwürfe – **Plan A (naheliegend)**, **Plan B (Alternative)** und **Plan C (Wildcard)**. Jeder Plan lässt sich ausführlich ausfüllen und anpassen: Überschrift, Beschreibung, **Fünf-Jahres-Zeitstrahl**, offene Fragen und das **Dashboard** mit den vier Reglern **Ressourcen, Gefällt mir, Zuversicht, Stimmigkeit**. Die Übersicht vergleicht die Regler aller drei Pläne. Nur du selbst siehst deine Pläne.

### Sicherheit (Abhängigkeiten aktualisiert)
- **Laravel-Framework** und der **Passkey-Stack** (`web-auth/webauthn-lib`, `spomky-labs/cbor-php`, `spomky-labs/pki-framework`) auf die aktuellen Versionen angehoben. Damit sind die am 8.12.2026 veröffentlichten Sicherheits-Advisories behoben.
- JS-Abhängigkeit **`ws`** auf eine gepatchte Version aktualisiert (Behebung eines DoS-Advisories).

## [1.185.0] – 2026-12-01

### Sicherheit (App – Arbeitsaufgaben)
- Die Trennung **Privat / Arbeit** gilt jetzt auch für die **iPhone-App**: Aufgaben aus beruflichen Bereichen erscheinen dort nicht mehr in der Aufgabenliste, in „Mein Tag“, im Kalender, im Fokus-Import, in der Aufgaben-Sammlung und in den Widgets. Zum Ansehen oder Ändern muss das Passwort bestätigt werden (15 Minuten).

## [1.184.0] – 2026-12-01

### Neu (Dashboard – Wischgesten für Aufgaben)
- Die **Aufgaben auf der Startseite** lassen sich jetzt wie im Aufgaben-Bereich **wischen**: nach **rechts = erledigt**, nach **links = auf morgen**. Damit funktionieren die Wischgesten auch auf dem Dashboard.

### Behoben (Finanzen – Buchungen am Monats-/Tagesanfang)
- Eine Buchung, die genau auf den heutigen Tag fällt, wurde im Finanz-Report je nach Datenbank fälschlich **nicht mitgezählt**. Der Zeitraum deckt nun den vollen Tag ab.

## [1.183.0] – 2026-11-30

### Neu (Aufgaben – Dauer, Zeitplanung & Erinnerung)
- Jede Aufgabe lässt sich jetzt **planen**: entweder mit einer **groben Dauer** (15 min … 2 h) oder mit einer **genauen Start-/Endzeit** (plus Datum). Genau geplante Aufgaben **erscheinen im Kalender** als Zeitblock.
- Aufgaben **ohne Dauer und ohne Datum** werden oben im Aufgaben-Bereich **gesammelt angemahnt** („⚠ … braucht noch Dauer oder Datum") – ein Klick öffnet die Aufgabe zum Eintragen.
- Die Trennung Beruflich/Privat gilt auch hier: die Anmahnung zeigt nur Aufgaben der aktiven Ansicht.

## [1.182.0] – 2026-11-30

### Behoben (Finanzen – Monatsende)
- Die Monats-Zeiträume (Finanz-Übersicht, Buchungsfilter, Budgets, Mietkonto, Kinder-Aufgaben) schließen jetzt den **gesamten letzten Tag** ein. Zuvor konnte am Monats- bzw. Wochenletzten eine Buchung mit Uhrzeit knapp aus dem Zeitraum fallen.

### Neu (Aufgaben – Beruflich/Privat trennen)
- Im Aufgaben-Bereich gibt es jetzt oben einen **Umschalter „🏠 Privat / 💼 Arbeit"**. Jeder Arbeitsbereich (Space) lässt sich als **privat oder beruflich** markieren (unter „Bereiche verwalten"); der Umschalter zeigt jeweils nur die passenden Aufgaben. Aufgaben ohne Bereich zählen als privat.
- Der **berufliche Bereich ist mit deinem Passwort geschützt**: beim Umschalten wird es abgefragt und bleibt danach **15 Minuten** entsperrt, dann wieder nötig. Ein „🔒 Sperren" schließt sofort wieder.
- Hinweis: weitere Aufgaben-Ansichten (Heute, Fokus) sowie Aufwand/Zeitplanung und durchgängige Wischgesten folgen in den nächsten Schritten.

## [1.181.2] – 2026-11-26

### Sicherheit
- **Siri-Kurzbefehle können nur noch etwas hinzufügen** (Einkauf, Aufgabe, Notiz, Inbox). Bisher gab ihr Zugang fast die gesamte App-Schnittstelle frei, auch zum Lesen und Löschen. Gilt auch für bereits eingerichtete Kurzbefehle; sie funktionieren weiter.
- Symfony-Pakete auf 8.1.12 aktualisiert; schließt sieben am 25.11. gemeldete Lücken (u. a. in Mailversand und Adresserzeugung).

## [1.181.1] – 2026-11-25

### Behoben (App-Schnittstelle)
- **Kaufpreis aus der App wird gespeichert:** Eine importierte Position ließ sich nicht ändern (Serverfehler), und alle weiteren Änderungen der App blieben dahinter hängen.
- Positionen, Packlisten-Einträge und Buchungen lassen sich aus der App anlegen, auch wenn Name, Währung, Kategorie oder Art leer sind.

## [1.181.0] – 2026-11-25

### Neu (App-Schnittstelle – Einstellungen und Startseite)
- **Alle Konto-Einstellungen in der App:** Profil, Passwort, Zwei-Faktor, Geräte und Browser, Sicherheitsprotokoll, Morgenbriefing, Wochenübersicht, Erinnerungen, Kalender-Abo, Google Kalender, paperless, Siri-Kurzbefehl und Konto löschen. Geschützte Änderungen verlangen das Passwort.
- **Startseiten-Karten in der App** wie im Web, mit eigener Auswahl und Reihenfolge.

## [1.180.0] – 2026-11-24

### Neu (App-Schnittstelle – Portfolio-Übersicht)
- **Gesamt-Übersicht aller Depots** für die App: Summen, Wertverlauf, jedes Depot, Verteilung nach Anlageklasse und alle Positionen mit Gewicht.

## [1.179.1] – 2026-11-24

### Sicherheit
- Passkey-Bibliothek (`web-auth/webauthn-lib`) auf 5.3.17 aktualisiert; schließt mehrere gemeldete Lücken bei der Prüfung von Authenticator-Metadaten.

## [1.179.0] – 2026-11-24

### Neu (App-Schnittstelle – Bankabruf und Smart-Home-Dashboards)
- **Bankabruf aus der App:** FinTS-Abruf (Depotbestand, Umsätze, Konten, Test) mit PIN und TAN bzw. Freigabe in der Banking-App; ist die PIN gespeichert, entfällt die Eingabe.
- **Smart-Home-Dashboards in der App:** Dashboards öffnen (mit Live-Werten und Schalten), anlegen, umbenennen, löschen und die Karten anordnen (Gerät, ganzer Raum, Überschrift, Energiefluss, Wetter, Termine, Szenen).
## [1.178.0] – 2026-11-24

### Neu (App-Schnittstelle – Finanzen, Einkauf, Depot)
- **Finanzen in der App wie im Web:** Auswertung mit freiem Zeitraum und Vergleich zur Vorperiode, Umbuchungen und Sparen ein-/ausblenden, Filter nach Kategorie und Konto, Ausgaben je Konto, erkannte Umbuchungen und Duplikate bestätigen, Buchungen bearbeiten und löschen, eigene Kategorien sowie die Konten-Übersicht mit Salden und Depots.
- **Einkaufsliste:** angepinnte, abhakbare Hinweise.
- **Depot:** Kaufkurs importierter Positionen (inkl. Gebühren) manuell setzen, Hinweise „Kaufkurs setzen/prüfen“ und der Bestandsabgleich mit der Bank („angleichen“ oder „ersetzen“).

## [1.177.0] – 2026-11-24

### Neu (App-Schnittstelle – Mail komplett)
- **Mail in der App wie im Web:** Ordner (Posteingang, Gesendet, Archiv …) und Konversationen, Suche über alle Ordner, HTML-Ansicht mit blockierten externen Bildern, Markieren (gelesen/ungelesen, Stern), Archivieren und Papierkorb direkt auf dem Mailserver, Wischen mit frei wählbaren Aktionen, Verfassen/Antworten/Weiterleiten mit Cc/Bcc, Anhängen, Signatur und Entwürfen, Anhänge öffnen oder ins Dokumentenarchiv, und Übernehmen als Aufgabe, Notiz, Eingang oder Einkaufsliste.

## [1.176.0] – 2026-11-24

### Neu (Benachrichtigungen – pro Thema einstellbar, Push in die App)
- **Pro Thema festlegen, wie du benachrichtigt wirst:** Für Mail, Aufgaben & Kalender, Einkauf, Finanzen, Portfolio, Zuhause, Gesundheit, Familie & Reisen, Dokumente, Notfallordner und Sonstiges: **Push + Mitteilung**, **nur Mitteilung** (Glocke) oder **aus**. Das Thema ergibt sich aus dem Bereich, auf den die Benachrichtigung verweist. Der Notfallordner lässt sich nicht ganz abschalten.
- **Push auf das iPhone (App):** Die App registriert ihr Gerät, der Server schickt Benachrichtigungen über Apples Push-Dienst (APNs; Schlüssel in `.env`: `APNS_KEY_ID`, `APNS_TEAM_ID`, `APNS_KEY` oder `APNS_KEY_PATH`, `APNS_BUNDLE_ID`). Ruhezeiten gelten auch hier.
- **API:** `GET/PUT /notification-settings`, Geräte unter `/push/devices`, Testpush unter `/push/test`.

## [1.175.0] – 2026-11-24

### Neu (Depot-Übersicht – Einblicke & Empfehlungen)
- Auf der Depot-Übersicht gibt es jetzt einen **auf-/zuklappbaren Block „💡 Einblicke & Empfehlungen"** (standardmäßig eingeklappt, damit die Übersicht aufgeräumt bleibt – der zuletzt gewählte Zustand wird gemerkt). Er bündelt vier Dinge:
  - **🔎 Top-Empfehlungen** (Kaufkandidaten aus der täglichen Analyse, mit Score, klickbar),
  - **📰 Aktuelle Schlagzeilen** zu deinen Depot- und Watchlist-Werten,
  - **🎯 Strategie-To-dos** (Nachkauf-Tranchen, Verkaufssignale, Klumpenrisiko),
  - **🎥 Aktuelle Markteinschätzung** – die wichtigsten Punkte aus dem zuletzt analysierten Video (Heiko Thieme / Instagram), inkl. „was zu tun ist".

## [1.174.0] – 2026-11-24

### Verbessert (Depot & Benachrichtigungen)
- **Nach dem Bankabgleich** springst du jetzt direkt ins betroffene Depot und siehst oben einen Hinweis, welche Positionen (⚠) noch einen Kaufkurs brauchen.
- **Schlagzeilen zu deinen Aktien und Watchlist-Werten** erscheinen in den Benachrichtigungen jetzt unter **„Wichtig"** (statt „Allgemein").

## [1.173.0] – 2026-11-23

### Neu (Depot – Kaufkurs manuell setzen)
- Importierte Depot-Positionen lassen sich jetzt mit einem **manuellen Kaufkurs** versehen. Liefert die Bank keinen verlässlichen Einstandskurs, wird die Position mit **„⚠ Kaufkurs setzen"** markiert; über den Stift trägst du deinen echten Kaufpreis (plus optionale Gebühren) ein. Der Gewinn/Verlust stimmt damit sofort.
- Der manuelle Kaufkurs **bleibt beim nächsten Bankabgleich erhalten** (er wird nicht mehr vom Import überschrieben). Leeres Feld = wieder den Importwert verwenden.
- **Ändert sich beim Import die Stückzahl** einer Position mit manuellem Kaufkurs, wird sie mit **„⚠ Kaufkurs prüfen"** markiert und du bekommst eine **Benachrichtigung (Kategorie „Wichtig") mit Link ins Depot**, um den Kaufkurs bei Bedarf neu einzutragen – denn der Durchschnitts-Kaufwert ändert sich dann ja.

## [1.172.0] – 2026-11-23

### Neu (Benachrichtigungen – getrennte Kategorien)
- Benachrichtigungen haben jetzt **Kategorien**: **📬 Mails**, **❗ Wichtig** und 🔔 Allgemein. Neue-Mail-Hinweise laufen in einer eigenen Spur und werden **nicht mehr mit den übrigen Benachrichtigungen vermischt** – auf dem Handy erscheinen Mail-Sammelmeldungen getrennt von den anderen (jede Spur mit drei oder mehr Wartenden wird zu einer eigenen Sammelmeldung mit eigenem Hinweis). Dringende Hinweise (z. B. Medikamente, zeitgenaue Erinnerungen) landen in **Wichtig**, der Rest in Allgemein.
- Im **Benachrichtigungs-Center** lässt sich jetzt oben nach **Alle / 📬 Mails / ❗ Wichtig** filtern; jede Zeile zeigt ihre Kategorie an.

## [1.171.1] – 2026-11-23

### Behoben (Depot – unrealistischer Gewinn nach Bank-Import)
- Beim Übernehmen von Depot-Beständen aus der Bank wurde der **Einstandskurs** ungeprüft übernommen. Einige Banken liefern über FinTS gar keinen oder einen falsch skalierten Einstandskurs (z. B. `47,92` statt `479,16`) – dadurch wurde der durchschnittliche Kaufpreis zu niedrig angesetzt und der angezeigte **Gewinn unrealistisch hoch** (bei Netflix z. B. ein Gewinn fast in Höhe des aktuellen Kurses). Der gemeldete Einstandskurs wird jetzt nur noch übernommen, wenn er plausibel zum aktuellen Kurs passt; andernfalls wird der aktuelle Kurs als Einstand gebucht (kein Gewinn, bis der echte Kaufpreis von Hand eingetragen wird).

## [1.171.0] – 2026-11-22

### Verbessert (Finanzen – Umbuchungen schneller bestätigen)
- Werden mehrere Umbuchungen zwischen deinen Konten erkannt, lassen sie sich jetzt mit **einem Klick „Alle bestätigen"** als interne Umbuchung markieren – sie fallen dann gesammelt aus der Einnahmen-/Ausgabenrechnung heraus (statt jede einzeln zu bestätigen).

## [1.170.0] – 2026-11-22

### Neu (Finanzen – Buchungen bearbeiten)
- **Buchungen direkt bearbeiten:** Jede Buchung lässt sich über das ✏️-Symbol inline anpassen – Datum, Gegenseite, Verwendungszweck und Betrag – oder ganz löschen. (Die Kategorie war schon direkt änderbar.)

## [1.169.0] – 2026-11-22

### Neu (Finanzen – Konten-Übersicht)
- **Neuer Tab „Konten":** Zeigt oben die Summen **Gesamt auf Konten**, **Gesamt in Depots** und beides zusammen. Darunter jedes Konto mit aktuellem Saldo und Buchungsanzahl – direkt umbenennen, Saldo setzen (bank-synchronisierte Konten aktualisieren sich weiter automatisch), Buchungen öffnen oder das Konto löschen. Depots werden mit ihrem letzten Wert gelistet; ein Link führt zum vollen Gesamtvermögen inkl. Immobilien.

## [1.168.0] – 2026-11-22

### Neu (Mail – einfache interne Weiterverwendung)
- **Mehr Übernehmen-Ziele:** Eine Mail lässt sich jetzt zusätzlich als **Notiz** übernehmen (neben Aufgabe, Einkaufsliste und Inbox).
- **Anhänge mit einem Klick:** Jeder Anhang hat jetzt einen **Download**-Button (direkt speichern) – zusätzlich zur bestehenden Paperless-Archivierung.

## [1.167.0] – 2026-11-22

### Neu (Mail – Swipe-Gesten wie in Profi-Mail-Apps)
- **Wischen auf der Mailliste:** Jede Mail lässt sich jetzt nach links und rechts wischen, um eine Aktion auszulösen (mit farbigem Hintergrund und haptischem Feedback, armt ab ~35 %).
- **Frei konfigurierbar:** Über „👆 Swipe-Aktionen" wählst du pro Richtung die Aktion – Archivieren, Löschen, Gelesen/Ungelesen, Markieren oder keine. Standard: rechts markieren, links archivieren.

## [1.166.0] – 2026-11-22

### Neu (Einkaufsliste – angepinnte Hinweise)
- Über der Einkaufsliste lassen sich jetzt frei formulierte Hinweise anpinnen (z. B. „Pfandflaschen mitnehmen"). Sie bleiben beim Scrollen durch die Liste sichtbar, du kannst mehrere anlegen, einzeln abhaken (bleiben durchgestrichen stehen) und wieder entfernen.

## [1.165.0] – 2026-11-21

### Neu (Depot-Abgleich: angleichen oder komplett ersetzen)
- Beim Depot-Abgleich per FinTS gibt es jetzt zwei Optionen: **„Stückzahlen angleichen"** (wie bisher – nur die von der Bank gemeldeten Positionen werden angepasst) und **„Gesamten Bestand ersetzen"** – dabei werden zusätzlich Positionen ausgebucht, die du im E11LifeOS-Depot noch hältst, die die Bank aber nicht mehr meldet. So spiegelt das Depot nach dem Ersetzen exakt den Bank-Bestand.

## [1.164.0] – 2026-11-21

### Verbessert (Finanzen – Bankensuche bei Enable Banking)
- **Treffsicherere Suche:** Die Banksuche berücksichtigt jetzt auch die BIC und ignoriert Bindestriche/Leerzeichen, sodass z. B. „ing", „ING-DiBa" und „ingdiba" dieselbe Bank finden.
- **Transparenz:** Unter dem Suchfeld steht nun, wie viele Banken über Enable Banking verfügbar sind. Ist die Liste auffällig kurz, weist ein Hinweis darauf hin, dass die Enable-Banking-Anwendung vermutlich noch nicht für den Produktivbetrieb freigeschaltet ist (dann fehlen echte Banken wie ING).

## [1.163.0] – 2026-11-21

### Neu (Finanzen – FinTS-Depotabruf für neuere Banken)
- **HKWPD v6:** Der FinTS-Depotabruf unterstützt jetzt auch Banken, die die Depotaufstellung nur in der neueren Protokoll-Version 6 anbieten (z. B. DKB). Dafür wird der bereits in der FinTS-Bibliothek gemergte, aber noch nicht veröffentlichte v6-Support als gepinnter Patch mitgeliefert und beim Deploy angewandt. Ob dein Depot damit abrufbar ist, hängt davon ab, welche Version deine Bank ankündigt – ING und Smartbroker (Baader) bitte einmal neu testen.

## [1.162.0] – 2026-11-21

### Behoben (Mail – Absturz bei großen Anhängen)
- Mails mit großen Anhängen ließen den Mail-Abruf (`mail:sync`) mit „Allowed memory size exhausted" abstürzen, weil der MIME-Parser große Teile mehrfach kopierte. Der Parser bekommt jetzt genug Speicher-Reserve und überspringt übergroße Teile, die ohnehin über der 20-MB-Anhanggrenze lägen – der Abruf läuft wieder durch.

## [1.161.0] – 2026-11-21

### Behoben (Finanzen – Enable-Banking-Abruf scheiterte bei Konten ohne IBAN)
- Konten, die die Bank ohne IBAN freigibt (z. B. manche Depot-/Verrechnungskonten), ließen den Abruf mit „Data too long for column 'iban'" abbrechen, weil die (lange) Konto-Kennung der Bank nicht in das IBAN-Feld passte. Das Feld fasst jetzt auch lange Kennungen – der Abruf läuft durch.

## [1.160.0] – 2026-11-21

### Verbessert (Finanzen – Enable Banking transparenter & robuster)
- **Echter Fehlergrund:** Scheitert der Bankabruf eines verknüpften Kontos (Enable Banking/GoCardless), zeigt die Meldung jetzt den tatsächlichen Grund der Bank (z. B. abgelaufene Zustimmung oder 401) statt nur „bitte später erneut versuchen".
- **Kein Abbruch bei mehreren Konten:** Scheitert ein einzelnes Konto, werden die übrigen trotzdem abgerufen; nur wenn gar kein Konto durchkommt, gilt der Abruf als fehlgeschlagen.

## [1.159.0] – 2026-11-21

### Verbessert (Finanzen – Bank-Sync robuster)
- **Keine fehlenden Umsätze mehr:** Zwei echte, am selben Tag gleich hohe Buchungen ohne Bank-Referenz werden beim FinTS-Sync nicht mehr fälschlich als Dublette zusammengefasst – beide landen jetzt zuverlässig in den Finanzen (wie beim CSV-Import).
- **Kein Abbruch mehr:** Eine einzelne fehlerhafte Buchung oder ein problematisches Konto bricht den Sync nicht mehr komplett ab; der Rest wird importiert und das übersprungene Konto wird gemeldet.

## [1.158.0] – 2026-11-21

### Neu (Finanzen – eigene Kategorien)
- **Eigene Kategorien:** Im Budgets-Tab lassen sich jetzt eigene Kategorien anlegen (Name, Icon und 50/30/20-Gruppe needs/wants/savings). Sie funktionieren überall wie die festen Kategorien – bei der Zuordnung von Buchungen, im Bericht (inkl. Filter), bei Budgets und im 50/30/20-Check. Beim Löschen einer eigenen Kategorie wandern ihre Buchungen zurück nach „Sonstige Ausgaben".
- Die „Sparen"-Logik im Bericht ist nun gruppenbasiert: auch eine eigene Kategorie der Gruppe „Sparen" wird korrekt aus den Ausgaben herausgerechnet.

## [1.157.0] – 2026-11-21

### Neu (Finanzen – Filtern & Gruppieren im Bericht)
- **Kategorie-Drilldown:** Über die neue Auswahl „Alle Kategorien" lässt sich der komplette Bericht (inkl. Monatsverlauf, Vergleich und PDF-Basis) auf eine einzelne Kategorie einschränken – ein kleiner Chip zeigt den aktiven Filter und lässt ihn mit einem Klick wieder entfernen.
- **Aufschlüsselung nach Konto:** Bei mehreren Konten zeigt der Bericht jetzt zusätzlich, wie sich die Ausgaben auf die einzelnen Konten verteilen.

## [1.156.0] – 2026-11-21

### Neu (Finanzen – Umbuchungen/Sparen einblenden)
- **Umschalter im Bericht:** Zwei neue Optionen „Umbuchungen einbeziehen" und „Sparen als Ausgabe zählen" zeigen auf Wunsch die Roh-Zahlen – Umbuchungen zwischen eigenen Konten zählen dann wieder als Einnahme/Ausgabe, Sparbeträge als normale Ausgabe. Standard bleibt: beides herausgerechnet.

## [1.155.0] – 2026-11-21

### Neu (Finanzen – flexible Auswertung: Zeitraum)
- **Freier Zeitraum:** Neben den Vorgaben (3/6/12 Monate, dieses/letztes Jahr) lässt sich im Bericht jetzt ein **eigener Von–Bis-Zeitraum** wählen.
- **Zeitraumvergleich:** Ein Schalter „Mit Vorperiode vergleichen" blendet auf den Kennzahl-Kacheln die Veränderung gegenüber dem gleich langen Zeitraum davor ein (Pfeil + Differenz, grün/rot je nach Richtung).

## [1.154.0] – 2026-11-21

### Neu (Finanzen – Umbuchungen & Duplikate erkennen)
- **Umbuchungs-Erkennung:** Überweisungen zwischen deinen eigenen Konten (eine Abbuchung, die eine gleich hohe Gutschrift auf einem anderen Konto findet) werden im Bericht als Vorschlag angezeigt. Bestätigst du sie, zählen sie nicht mehr als Einnahme **und** Ausgabe – das korrigiert zu hohe Monatswerte.
- **Duplikat-Erkennung:** Buchungen, die (gleicher Betrag, fast gleiches Datum, gleiche Gegenpartei/Verwendungszweck) doppelt importiert wurden – z. B. einmal per CSV und einmal per Bank-Sync – werden als mögliches Duplikat vorgeschlagen; bestätigt wird eine aus den Summen herausgerechnet (nicht gelöscht).
- Beides bleibt eine reine **Erkennung mit Bestätigung** („Behalten" lässt die Buchung unverändert und blendet den Vorschlag künftig aus). Bestätigte Umbuchungen/Duplikate fließen nirgends mehr in die Auswertung ein.

## [1.153.1] – 2026-11-21

### Behoben (Bankverbindung – Enable Banking)
- **Echte Fehlerursache sichtbar:** Scheitert der Start der Bankverbindung (z. B. weil die Redirect-URL nicht in der Enable-Banking-Anwendung hinterlegt ist), zeigt das Banking die konkrete Fehlermeldung der Bank/API inkl. Hinweis auf die zu registrierende Callback-URL – statt eines generischen Hinweises.
- **Fehlerbanner jetzt rot:** Fehlermeldungen im Banking wurden bislang irreführend grün (wie Erfolg) dargestellt; Fehler erscheinen nun rot, Erfolge weiterhin grün.

## [1.153.0] – 2026-11-18

### Neu (Mail – Benachrichtigungen & Sync)
- **Push bei neuer Mail:** Kommt im Posteingang neue, ungelesene Mail an, gibt es eine Push-Benachrichtigung (Absender + Betreff, Tippen öffnet das Mail-Modul). Pro Konto an-/abschaltbar.
- **Ungelesen-Zähler:** Der Mail-Eintrag in der Navigation zeigt jetzt ein Badge mit der Zahl der ungelesenen Posteingangs-Mails.
- **Häufigerer Sync:** Mails werden jetzt alle 2 Minuten (statt alle 5) abgeholt.

## [1.152.0] – 2026-11-18

### Neu (Mail – Ordner & Suche)
- **Alle Ordner:** Der Sync holt jetzt nicht mehr nur Posteingang/Gesendet/Archiv, sondern **alle Ordner** des Kontos (bis zu 30, über `LIST` erkannt; nicht wählbare Container werden übersprungen). Die Ordner erscheinen als Chips zum Umschalten.
- **Ordnerübergreifende Suche:** Die Suche durchsucht jetzt **alle Ordner** des Kontos (nicht nur den gerade geöffneten); Treffer zeigen ihren Ordner als kleines Label.

## [1.151.0] – 2026-11-18

### Neu (Mail – Verfassen erweitert)
- **CC/BCC:** Beim Verfassen, Antworten und Weiterleiten gibt es jetzt zusätzlich **Cc-** und **Bcc-Felder**.
- **Anhänge:** Dateien lassen sich an eine Mail anhängen (bis zu 5 Dateien, je 10 MB) und vor dem Senden wieder entfernen.
- **Signatur:** Pro Konto kann eine **Signatur** hinterlegt werden, die automatisch an neue Mails angehängt wird.
- **Entwürfe:** Begonnene Mails können als **Entwurf** gespeichert, später geladen, weitergeschrieben oder gelöscht werden; beim Senden wird der Entwurf automatisch entfernt.

## [1.150.0] – 2026-11-18

### Neu (Mail – Client-Aktionen)
- **Markieren:** Mails lassen sich in der Leseansicht als **gelesen/ungelesen** markieren und mit einem **Stern** (Flag) versehen – der Status wird direkt auf dem IMAP-Server gesetzt. Sterne erscheinen auch in der Liste.
- **Archivieren & Papierkorb:** Mails können per Klick ins **Archiv** oder in den **Papierkorb** verschoben werden (echtes `UID MOVE` auf dem Server, mit Fallback für Server ohne MOVE). Die lokale Kopie wird entfernt und beim nächsten Sync im Zielordner wieder eingelesen. Löschen ist mit einer Rückfrage abgesichert.

## [1.149.0] – 2026-11-18

### Neu (Mail – Anhänge archivieren)
- **Anhänge nach Paperless:** In der Leseansicht lässt sich jeder Dokument-/Foto-Anhang (PDF, JPG, PNG, WebP, HEIC) mit einem Klick ins Paperless-Archiv übernehmen. Der Anhang wird dabei bei Bedarf per UID frisch vom Server geladen (Anhänge liegen nicht lokal), virengeprüft und – wenn das Archiv gerade nicht erreichbar ist – für einen späteren Upload vorgemerkt. Der Button erscheint nur, wenn ein Paperless-Archiv verbunden ist.

## [1.148.0] – 2026-11-18

### Neu (Mail – Ordner & Konversationen)
- **Ordner:** Neben dem Posteingang werden jetzt auch **Gesendet** und **Archiv** synchronisiert; Umschalten per Ordner-Chips. UIDVALIDITY wird pro Ordner geführt.
- **Konversationen (Threads):** Zusammengehörige Mails werden anhand von `References`/`In-Reply-To` zu einer Konversation gruppiert – die Liste zeigt eine Zeile pro Unterhaltung mit Anzahl, die Leseansicht blendet die übrigen Mails der Unterhaltung ein (auch über Ordner wie Gesendet hinweg).

## [1.147.0] – 2026-11-18

### Neu (Mail – HTML-Ansicht)
- **HTML-Mails anzeigen:** formatierte Mails werden jetzt sicher in einer abgeschotteten Sandbox dargestellt (kein JavaScript, keine aktiven Inhalte). Umschalter zwischen **HTML** und **Text**.
- **Tracking-Schutz:** externe Bilder/Ressourcen werden standardmäßig blockiert (keine Zählpixel); per Button „Externe Bilder laden" bei Bedarf nachladbar.

## [1.146.0] – 2026-11-18

### Neu (Mail – Senden & Antworten)
- **Mails senden:** Im Mail-Modul neue Mail verfassen sowie **Antworten** und **Weiterleiten** (über den SMTP-Server des Kontos, z. B. Proton Bridge auf Port 1025). Antworten zitieren die Ursprungsmail und setzen `In-Reply-To`/`References`.
- Senden erscheint nur bei Konten mit SMTP-Server; TLS/STARTTLS wird automatisch ausgehandelt, bei der Bridge ohne Zertifikatsprüfung.

## [1.145.0] – 2026-11-18

### Neu (App-Schnittstelle)
- **Mail in der App:** Eigene Mailkonten (IMAP, Proton über Bridge) anlegen, testen und synchronisieren, Mails lesen und durchsuchen sowie eine Mail als Aufgabe, in den Eingang oder in die Einkaufsliste übernehmen.

## [1.144.0] – 2026-11-17

### Neu (Mail – Stufe 1: Lesen & Weiterverwenden)
- **Neues Modul „Mail" (Alltagsbereich).** Pro Nutzer **private** IMAP-Mailkonten (mehrere möglich), inkl. **Proton-(Bridge-)Vorlage** mit vorausgefüllten Ports (IMAP 1143/STARTTLS, SMTP 1025) für Proton Mail über die Proton Bridge.
- **Konten verwalten:** anlegen, bearbeiten, löschen, **Verbindung testen**; Zugangsdaten verschlüsselt gespeichert.
- **Mails lesen:** inkrementeller IMAP-Sync (`mail:sync`, alle 5 Minuten) holt neue Mails ins Tool, **ohne sie auf dem Server zu löschen**; Liste mit Gelesen-/Ungelesen-Status, Suche, Leseansicht (Klartext). Geänderte UIDVALIDITY wird erkannt und neu synchronisiert.
- **Mails weiterverwenden:** eine Mail per Klick als **Aufgabe**, in die **Einkaufsliste** oder in den **Eingang** übernehmen.
- Das Modul lässt sich pro Nutzer über die Navigation ein-/ausblenden.
- Hinweis: Senden (SMTP), Ordner/Threads und Anhang-Übernahme sind als nächste Stufen vorgesehen.

## [1.143.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Gruppen in der App:** Einer Gruppe per Einladungslink beitreten (allein oder als Haushalts-Inhaber mit dem ganzen Haushalt) und einen Haushalt wieder aus einer Gruppe nehmen.

## [1.142.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Mehr aus dem Web in der App:** Kosten teilen (Freigabe-Link mit Ablauf, Person umbenennen, CSV und PDF), Vertrauenspersonen im Notfallordner (einladen, Zugriff erlauben oder ablehnen, neuen Link senden) und Smart Home einrichten (Verbindungen zu Home Assistant und evcc, Geräte auswählen und benennen, Regler, Lademodus und Ladegrenze).

## [1.141.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Mehr aus dem Web in der App:** Reisekarte (Orte mit Position), Familienbildschirm, Menü anpassen, PDF-Design (mit Vorschau eines echten Rezepts), Business-Einstellungen mit Logo, Google Drive verbinden (die Anmeldung läuft im Browser und führt zurück in die App), Kontoauszug-Import (CSV) sowie Steuer-CSV und Finanzbericht als PDF zum Teilen.

## [1.140.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Finanzen in der App:** Auswertung mit KI-Analyst (Zusammenfassung, Stärken, Empfehlungen mit Ersparnis pro Jahr), Steuerjahr (Abzüge, Gutschriften, Steuereffekt, Buchungen einer Steuerkategorie zuordnen, Vorschläge übernehmen, Steuersatz und Kinder) und Budgets als Topf (Rest wandert in den nächsten Monat).

## [1.139.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Reise-Routen in der App:** Dauer und Strecke pro Tag und zu jedem Ort (zu Fuß, Rad, Auto für die ganze Reise oder pro Weg) und „Zeiten planen“ für einen Tag.

## [1.138.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Banking in der App** (hinter der Passwort-Bestätigung): Übersicht der Bank-Verbindungen (PSD2 und FinTS) mit Konten und Abrufstand, PSD2-Verbindung jetzt abrufen, Auto-Abruf, Verbindung trennen, Kontoschalter und Bank-Benachrichtigungen (Gehalt, hohe Abbuchung, Kontostand, Prognose). Das Einrichten einer Verbindung (PIN, TAN, Weiterleitung zur Bank) bleibt im Browser.

## [1.137.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Portfolio „Instagram“ in der App:** die analysierten Beiträge des Aktien-Profils (Stimmung, Einstieg, Stop-Loss), Filter, auf die Watchlist, Kursalarme am Einstiegskurs und Push an/aus.

## [1.136.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Portfolio-Import in der App:** CSV-Export des Brokers oder PDF/Foto einer Abrechnung (per KI) einlesen, Vorschau prüfen und die Transaktionen ins Depot übernehmen.

## [1.135.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Portfolio „Einblicke“ in der App:** die eigenen Werte auf einen Blick (Analysten, Insider, eigene Strategie, nächste Zahlen, letzte Nachricht) und das Insider-Barometer; Kennzahlen neu laden.

## [1.134.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Portfolio „Entdecken“ in der App:** die wichtigsten Indizes und der tägliche Marktscan (Gewinner, Verlierer, unterbewertete Werte …) mit Übernahme in die Watchlist.
- **Portfolio-Einstellungen in der App:** Strategie, Schwellen, Freibetrag, Kirchensteuer, Vergleichsindex, Standard-Depot, Benachrichtigungen (Pushover, Nachrichten) und Gewichtung des Punktesystems.

## [1.133.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **Reisen in der App:** Wetter-Vorhersage, Kommentare und Vorschläge der Reisegruppe (übernehmen, ablehnen, löschen) und „Orte nach Entfernung sortieren“ für einen Tag.

## [1.132.1] – 2026-11-17

### Behoben
- **Anmeldung in der App:** „Too Many Attempts“ schon beim ersten Versuch. Das Limit zählte nur pro Adresse, sodass sich alle Geräte hinter derselben Adresse (Mobilfunk, Proxy) die 10 Versuche pro Minute teilten. Es gilt jetzt pro Konto (10 pro Minute) und großzügig pro Adresse.

## [1.132.0] – 2026-11-17

### Neu (App-Schnittstelle)
- **KI-Wochenplaner in der App:** Vorlieben speichern, Woche erzeugen, in den Essensplan übernehmen (mit Doppelt-Abfrage, Rezepte optional dauerhaft behalten) und Einkaufsliste anlegen.
- **Rezept-Kategorien in der App:** anlegen, umbenennen, Symbol ändern, verschieben und löschen (Rezepte bleiben erhalten); Rezepte lassen sich Kategorien zuordnen.

## [1.131.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Finanzen in der App:** alle Buchungen mit Filtern (Monat, Konto, Kategorie, Suche) und Summen; Barausgaben erfassen, auch per Belegfoto mit KI-Auslesen und Erkennung schon gebuchter Zahlungen; Konten umbenennen und löschen; „Für diese Gegenstelle immer merken“, gemerkte Regeln anwenden oder löschen; offene Buchungen per KI einer Kategorie zuordnen.
- **Reisen in der App:** Reise anlegen (mit Packlisten-Vorlage), Details bearbeiten, löschen, Packlisten-Vorlagen hinzufügen und alles auspacken.
## [1.130.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Rezepte importieren:** per Link (auch Instagram), Text oder Foto; die Rezeptdatei (schema.org, Paprika, Mealie) und PDF gehen ebenfalls.
- **Portfolio:** Marktanalyse (Weltlage, Branchen, Bewertung der eigenen Aktien) und Nachrichten zu den eigenen Werten; Depots anlegen, ändern und löschen; Käufe, Verkäufe, Dividenden, Splits, Gebühren und Übertragungen erfassen, ändern und löschen (die Positionen werden daraus neu berechnet).
- **Weniger „Zu viele Anfragen“:** Das Limit der App-Schnittstelle liegt jetzt bei 600 statt 120 Anfragen pro Minute, weil ein Abgleich der App viele einzelne Abrufe macht.
- Im Web ändert sich dadurch nichts.

## [1.129.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Hilfe & Support in der App:** Anfrage an das Team schreiben (Frage, Problem, Fehler, Wunsch, Konto) mit Bereich, Dringlichkeit und bis zu drei Anhängen; eigene Anfragen verfolgen, antworten, als gelöst markieren und die Hilfe bewerten.
## [1.128.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Vermietung vollständig in der App:** Nebenkostenabrechnung (Kosten nach Schlüssel, Anteil und Saldo je Mieter, PDF, als versendet markieren), Indexmiete berechnen und übernehmen samt Brief, Mieterportal-Link erstellen und widerrufen, Mietvertrag und Zahlungserinnerung als PDF, Übergabeprotokolle mit Zählern, Schlüsseln, Räumen und Fotos, Bewerbungsformular online stellen und Bewerber verwalten bis zur Übernahme als Mieter.
- Im Web ändert sich dadurch nichts.

## [1.127.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Buchhaltung des Kleingewerbes in der App:** Belege (Einnahmen und Ausgaben) mit Foto erfassen und per KI auslesen, suchen und bearbeiten; die Einnahmenüberschussrechnung (EÜR) mit den Zahlen für die Anlage EÜR, Monatsübersicht und Hinweisen; Umsatzsteuer-Voranmeldung nach Quartal oder Monat (Kz 81, 86, 66, 83); PDF für die Steuererklärung. Alle Zahlen kommen aus denselben Berechnungen wie im Web.
- Im Web ändert sich dadurch nichts.

## [1.126.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Block-Editor der Automationen in der App:** Auslöser, Bedingungen (auch „Eine davon“) und Aktionen aus dem Baukasten zusammenstellen, bestehende Automationen bearbeiten, Probelauf ohne Ausführung.
- Im Web ändert sich dadurch nichts.

## [1.125.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Rentabilitätsprüfung in der App:** Berechnungen speichern, aus einer eigenen Immobilie vorbefüllen, live neu berechnen (Urteil, Kennzahlen, Hinweise, Entwicklung über die Jahre).
- **Vermietung in der App:** Mieter mit Mietvertragsdaten anlegen und bearbeiten, Mieteingang je Monat abhaken.
- Im Web ändert sich dadurch nichts.

## [1.124.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Immobilien-Finanzierung in der App:** Darlehen mit Rate, Restschuld und Zinsen, Förderungen mit Antragsstand und Frist, geplante gegen tatsächliche Abrufe (Finanzierungs-Controlling).
- Im Web ändert sich dadurch nichts.

## [1.123.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Kleingewerbe in der App:** Produkte verwalten und in Rechnungen einfügen, Zeiten manuell erfassen und bearbeiten, mehrere Zeiten eines Kunden mit einem Tipp zu einem Rechnungsentwurf abrechnen, wiederkehrende Rechnungen anlegen, pausieren, sofort erzeugen und löschen.
- **Aufgaben per Hand sortieren:** neue Reihenfolge wird gespeichert und im Web genauso angezeigt.
- Im Web ändert sich dadurch nichts.

## [1.122.0] – 2026-11-16

### Neu (App-Schnittstelle)
- **Angebotsvergleich, Vorsorge-Check, Automationen, Immobilien und Kleingewerbe für die App.** Angebote vergleichen und wählen; Versicherungslücken und Rentenlücke; Automationen ein-/ausschalten, ausführen, aus Vorlagen, Paketen oder einem Satz (KI) anlegen; Immobilien mit Gewerken und Rechnungen; Rechnungen, Angebote, Kunden und Zeiterfassung.
- **Aufgaben:** Checklisten-Vorlagen anwenden und aus einer Aufgabe speichern, Kategorien anlegen, umbenennen und löschen.
- Im Web ändert sich dadurch nichts.

## [1.121.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Spaces und Gruppen für die App:** Spaces (Arbeit, Zuhause, Verein …) anlegen, ändern und löschen, Aufgaben direkt hineinlegen oder verschieben. Gruppen jenseits des Haushalts mit Einladungslink, Mitgliedern und der Übersicht, was mit wem geteilt ist.
- Im Web ändert sich dadurch nichts.

## [1.120.0] – 2026-11-15

### Geändert (Scannen)
- **Scans ohne weißen Rand.** Das PDF aus gescannten Seiten hat jetzt genau die Größe des Bildausschnitts statt eines weißen DIN-A4-Blatts. Ein zugeschnittener Kassenzettel bleibt ein schmaler Streifen. Das gilt auch für den Scan im Web.

## [1.117.1] – 2026-11-15

### Verbessert (Anlegen / „+")
- **„+"-Menü ist jetzt ein echtes Anlegen-Menü:** neben Notiz, Aufgabe, Einkaufsliste und Termin lässt sich dort direkt ein **Link speichern** (Lesezeichen).
- **Dokument scannen** im „+"-Menü: öffnet den Dokumentenscanner (Kamera → PDF → Paperless), wie in der iOS-App. Wird angezeigt, sobald Paperless eingerichtet ist.

## [1.119.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Lesezeichen & Später lesen in der App:** Links speichern (mit Webseiten-Vorschau und Bereichs-Vorschlag), Bereiche anlegen, als gelesen markieren, privat oder geteilt, KI-Zusammenfassung sowie „Auf die Wunschliste“ und „Als Ort speichern“.
- Die Aufgabenliste liefert zusätzlich Kategorie und Zuständige, damit die App danach filtern kann.
- Im Web ändert sich dadurch nichts.

## [1.118.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Aufgaben-Details für die App:** Unteraufgaben (Checkliste), Notizen, Uhrzeit, Wiederholung, Zuständige/r, Kategorie, Schlagwörter, Rotation (Putzplan) und verknüpfte Seiten lassen sich jetzt auch in der App bearbeiten. In der Aufgabenliste zeigt die App den Fortschritt der Unteraufgaben, die Wiederholung und Schlagwörter.
- Im Web ändert sich dadurch nichts.

## [1.117.0] – 2026-11-15

### Behoben (App-Schnittstelle)
- **„Too Many Attempts" bei Scan-Vorschau und Scan-Upload.** Die Begrenzungen einzelner App-Routen (Scan, Laufwerke, KI-Fragen, Briefe, Jobsuche, Einladungen) teilten sich mit allen anderen Anfragen eines Mitglieds einen Zähler und waren dadurch schnell aufgebraucht. Jede Route zählt jetzt für sich.

## [1.116.0] – 2026-11-15

### Neu (Lesezeichen & Später lesen)
- **Neues Modul „Lesezeichen & Später lesen".** Speichere Artikel, Shopping-Links und Online-Zeitschriften, um sie später zu lesen oder wiederzufinden – mit eigenen Bereichen, Webseiten-Vorschau, Kommentar und „als gelesen", privat oder im Haushalt geteilt. Zu finden unter **Alltag → Lesezeichen & Später lesen**.
  - **Eigene Bereiche/Kategorien** (z. B. Einkäufe, Zeitschriften, Artikel) und **Schnell-Bereiche** per Klick (Geschenke, Videos, Rezepte, Reise, Lernen, Restaurants …); nach Bereich filtern.
  - **Webseiten-Vorschau:** „Vorschau laden" holt Titel, Beschreibung, Seitenname und Vorschaubilder (sicher serverseitig); ein Bild der Seite auswählen und speichern.
  - **Bereich vorschlagen** (regelbasiert, z. B. YouTube → Videos, Chefkoch → Rezepte) und **KI-Zusammenfassung** des Artikels per Button.
  - **Übernehmen:** als Wunsch in die Wunschliste, Rezept-Links direkt in den Rezept-Import, Hotel-/Orts-Links als Ort ins Reisen-/Orte-Modul.

## [1.116.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Scans nachbearbeiten.** In der App lassen sich die Ränder einer fotografierten Seite verschieben (der Server entzerrt sie zu einem geraden Blatt), die Seite drehen und ein Filter wählen: Dokument (Kontrast und Schärfe, Papier wird weiß), Grau oder Schwarz-Weiß. Eine Vorschau zeigt vorab, wie die Seite abgelegt wird. Ohne Anpassung bleibt die Seite unverändert.
- Im Web ändert sich dadurch nichts.

## [1.115.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Laufwerke für die native App:** WebDAV-Laufwerke (NAS, Nextcloud, Storage Box) anlegen, Ordner durchsuchen, Dateien laden und hochladen; die Adressprüfung (VPN oder öffentlich) und der Virenscan gelten wie im Web. Google Drive wird weiterhin im Web verbunden.
- **Dokumente und E-Mails an Einträge hängen** (Seiten, Einträge, Reisen, Karriere …): paperless-Dokumente und Mail-Links verknüpfen und lösen. Die Dokumente bleiben in paperless.
- **Mail-Eingang des Haushalts** in der App: Adresse ansehen, neu vergeben oder entfernen (nur der Besitzer) und das Protokoll der letzten Mails.
- **Jobvorschläge** in der Karriere aus der Jobbörse der Arbeitsagentur, mit einem Tipp als geplante Bewerbung merken.
- Im Web ändert sich dadurch nichts.

## [1.114.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Haushalt für die native App:** Mitglieder, Module des Haushalts und je Mitglied ein- oder ausschalten (nur der Besitzer), Einladungen mit Code und Link.
- **Karriere für die native App** (nur für dich sichtbar): Werdegang mit Stationen, Ausbildung, Weiterbildungen, Meilensteinen, Arbeitsverträgen und Bewerbungen samt Status, Hinweisen zu ablaufenden Zertifikaten und Probezeit, Profil und Lebenslauf als PDF.
- Im Web ändert sich dadurch nichts.

## [1.113.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Jahresrückblick, „Frag dein Second Brain“, Briefvorlagen sowie Arbeitszeit und Urlaub für die native App.** Der Rückblick zeigt Geld, Alltag und Auto je Jahr. Die KI antwortet aus den eigenen Seiten, Einträgen und Rezepten und schlägt Aufgaben, Einkäufe oder Inbox-Einträge vor, die erst nach Bestätigung angelegt werden. Briefvorlagen (Kündigung, Widerspruch, Adressänderung, freier Brief) lassen sich aus einem Vertrag vorbefüllen und als PDF öffnen. Arbeitszeit: Stempeln, Tage bearbeiten, Soll/Ist, Überstundenkonto, Urlaub planen mit Feiertagen und Brückentagen sowie die Einstellungen.
- Im Web ändert sich dadurch nichts.

## [1.112.0] – 2026-11-15

### Neu (App-Schnittstelle)
- **Dokumentenarchiv und Scannen für die native App.** Die Dokumente bleiben in paperless: Die App durchsucht und filtert sie (Schlagwort, Korrespondent, Dokumententyp), zeigt Vorschau und Original, ändert Titel, Datum und Zuordnung, fügt Notizen hinzu und löscht Dokumente. Fotografierte Seiten werden zu einem PDF zusammengefasst und an paperless geschickt – ist paperless nicht erreichbar, wird der Scan wie im Web zwischengespeichert und später hochgeladen.
- Im Web ändert sich dadurch nichts.

## [1.111.0] – 2026-11-14

### Neu (App-Schnittstelle)
- **Gesundheit und Notfallordner für die native App – geschützt.** Beide Bereiche öffnen sich in der App erst, nachdem das Passwort bestätigt wurde (15 Minuten, nur für das jeweilige Gerät; wie im Web mit „Passwort bestätigen“). Falsche Eingaben werden gezählt (fünf pro Minute) und im Sicherheitsprotokoll vermerkt, jeder Zugriff ebenso. Die Antworten werden nicht zwischengespeichert, die App legt sie nicht auf dem Gerät ab. Enthalten: Profile mit Notfallkarte, Vorsorge, Impfungen, Medikamente und Termine sowie die Einträge des Notfallordners mit Ablauf-Erinnerung; Vertrauenspersonen bleiben im Web.
- **Geldwissen und Angebote für die App:** Tipps (mit Suche und Kategorien), Nachrichten je Thema und Favoriten; Supermarkt-Angebote mit Postleitzahl, Märkten und Merkliste, einzelne Angebote lassen sich mit einem Tipp auf die Einkaufsliste setzen.
- Im Web ändert sich dadurch nichts.

## [1.110.0] – 2026-11-14

### Neu (App-Schnittstelle)
- **Fotos für die native App.** Kundenkarten können ein Foto der Vorder- und Rückseite bekommen, im Journal sind bis zu sechs Fotos pro Tag möglich (weiterhin nur für das eigene Konto sichtbar).
- **Portfolio-Auswertungen für die native App:** Dividenden (Verlauf, erwartete Ausschüttungen, Rendite auf Kosten), Steuern (Gewinne, Verluste, Freibetrag je Jahr), Analyse (Wert, Aufteilung, Entwicklung gegen den Benchmark, Risiko) und Rebalancing mit speicherbaren Zielgewichten.
- Im Web ändert sich dadurch nichts.

## [1.109.0] – 2026-11-14

### Neu (App-Schnittstelle)
- **Fokus & Time Boxing, Gelerntes und Vermögensplan für die native App.** Die Handy-API (`/api/v1`) liefert jetzt den persönlichen Tagesplan (Brain Dump, Eisenhower-Quadranten, Top 3, Zeitblöcke – Abhaken erledigt die verknüpfte Aufgabe), die Wiederholungen und die Bibliothek der Erkenntnisse sowie den live gerechneten Vermögensplan.
- Im Web ändert sich dadurch nichts.

## [1.108.0] – 2026-11-14

### Neu (App-Schnittstelle)
- **Haus & Familie für die native App.** Die Handy-API (`/api/v1`) liefert jetzt auch **Fahrzeuge** (Kosten pro Monat und Kilometer, Verbrauch, nächste Termine, Log für Tanken, Werkstatt und Fahrten), **Zuhause** (Wartungsaufgaben aus Vorlagen oder eigene, Zähler mit Ständen und Verbrauch) sowie **Kinder & Taschengeld** (Guthaben, Sparziel, Aufgaben abhaken und bestätigen, Geld ein- und ausbuchen) – auf den Haushalt begrenzt und an die Modulsperren angebunden.
- Im Web ändert sich dadurch nichts.

## [1.107.0] – 2026-11-14

### Neu (App-Schnittstelle)
- **Zwölf weitere Bereiche für die native App.** Die Handy-API (`/api/v1`) liefert jetzt auch, was es bisher nur im Web gab – jeweils mit denselben Regeln für Sichtbarkeit (Haushalt, privat nur für den Ersteller) und Modulsperren:
  - **Alltag:** Kundenkarten (inkl. fertig gerendertem Strich-/QR-Code für die Anzeige ohne Netz), Wunschliste, Journal, Gewohnheiten, Menschen & Geschenkideen, Orte, Vorrat und Essensplan (inkl. Zutaten der Woche auf die Einkaufsliste).
  - **Finanzen:** Kosten teilen (Gruppen, Ausgaben, Salden, Ausgleich), Vertragskosten, Kursalarme und Sparpläne.
- Im Web ändert sich dadurch nichts; die Bereiche erscheinen in der App, sobald deren nächste Version installiert ist.

## [1.106.0] – 2026-11-14

### Neu (Fokus & Time Boxing)
- **Neues Produktivitäts-Modul „Fokus".** Ein Tagesplaner nach der Time-Boxing-Methode, wie sie fokussierte Manager nutzen:
  - **Brain Dump:** alles aus dem Kopf in eine Liste – wahlweise direkt als verknüpfte Aufgabe (To-Do) gespeichert, oder bestehende offene To-Dos per „Aus To-Dos holen" übernehmen (eine Quelle der Wahrheit).
  - **Eisenhower-Matrix:** Einträge in die vier Felder (Sofort erledigen / Einplanen / Delegieren / Streichen) sortieren.
  - **Top-3 des Tages (MITs):** die wichtigsten Aufgaben werden aus der Matrix vorgeschlagen und markiert (max. 3).
  - **Time Boxing:** jeder wichtigen Aufgabe einen festen Zeitblock (Start + Dauer) geben; der Tagesplan zeigt die Blöcke der Reihe nach.
  - Abhaken synchronisiert die verknüpfte Aufgabe; alles ist pro Person privat und mit „Routinen & Tagebuch" verlinkt. Zu finden unter **Alltag → Fokus & Time Boxing**.

## [1.105.4] – 2026-11-14

### Behoben (Navigation)
- **Kundenkarten-Symbol fehlte im Menü.** Das Icon „credit-card" war im Symbolsatz nicht hinterlegt und blieb leer; es wird jetzt angezeigt.

## [1.105.3] – 2026-11-14

### Neu (Kundenkarten)
- **Kartenfoto/Logo zuschneiden.** Nach dem Hochladen eines Bildes öffnet sich ein Zuschneide-Fenster: Bild per Ziehen verschieben, per Regler zoomen und zwischen Karten- (Querformat) und quadratischem Ausschnitt wählen. Alternativ „Original verwenden". Läuft komplett im Browser (Canvas), ohne zusätzliche Bibliothek.

## [1.105.2] – 2026-11-14

### Behoben (Kundenkarten)
- **Nach der ersten Karte ließ sich keine zweite anlegen.** Die Buttons „Neue Karte" und „Scannen" lagen im Seitenkopf, der außerhalb des interaktiven Bereichs gerendert wird – nach dem Anlegen der ersten Karte reagierten sie nicht mehr. Die Buttons sitzen jetzt direkt über der Kartenliste und funktionieren dauerhaft.

## [1.105.1] – 2026-11-14

### Behoben (Kundenkarten)
- **Karten-Formular ließ sich auf dem Handy nicht scrollen.** Mit Fotos, Konto-Link und Zusatztexten wurde der Dialog höher als der Bildschirm; „Speichern" war nicht erreichbar. Der Dialog (Anlegen/Bearbeiten und die Kartenansicht) hat jetzt eine maximale Höhe und scrollt intern.

## [1.105.0] – 2026-11-13

### Neu (Kundenkarten)
- **Karten sehen aus wie das Original – oder individuell gestaltet.** Zu jeder Kundenkarte lassen sich jetzt **Fotos** hinzufügen (Vorder-/Rückseite bzw. Logo); die Vorderseite erscheint direkt auf der Kartenkachel. Ohne Foto bleibt die farbige Karte.
- **Konto-Link.** Pro Karte kann ein Link zum Online- oder App-Konto hinterlegt werden; in der Kartenansicht öffnet ihn ein „Konto öffnen"-Button (nur sichere http/https-Links werden klickbar, alles andere wird als Text angezeigt).
- **Eigene Texte.** Beliebige beschriftete Angaben (z. B. Kundennummer, „Mitglied seit", PIN-Hinweis) lassen sich hinzufügen und werden in der Kartenansicht übersichtlich angezeigt.

## [1.104.3] – 2026-11-13

### Behoben (Banking)
- **Erneutes Verbinden legte jedes Mal einen neuen Bank-Eintrag an.** Bei „Erneut verbinden" (z. B. nach einem `server_error`) entstand pro Versuch eine weitere Bankverbindung in der Liste. Jetzt wird der vorhandene Eintrag derselben Bank wiederverwendet (neue Freigabe, alte Fehlermeldung gelöscht), und bereits entstandene Doppel-Einträge werden beim nächsten Verbinden zu einem zusammengeführt.

## [1.104.2] – 2026-11-13

### Sicherheit
- **Laravel auf 13.42 aktualisiert.** Schließt eine am 13.11. veröffentlichte Sicherheitsmeldung (CVE-2026-128083, „Task Output Injection", niedrige Schwere) in `laravel/framework < 13.40`. Nur die Lockdatei wurde auf eine gepatchte Version angehoben; die deklarierten Abhängigkeiten (`^13.17`) bleiben unverändert.

## [1.104.1] – 2026-11-13

### Verbessert (Banking Enable Banking)
- **Vorübergehende Bank-Fehler klarer gemeldet.** Meldet die Bank beim Verbinden ein `server_error` oder `temporarily_unavailable` zurück (ein vorübergehendes Problem auf Bankseite, kein echter Abbruch – bei DKB z. B. rund um die App-Freigabe), erscheint jetzt statt des rohen Fehlercodes der Hinweis, dass es an der Bank liegt und die Verbindung in ein paar Minuten einfach erneut gestartet werden kann. Ein echter Abbruch durch die nutzende Person wird separat gemeldet.

## [1.104.0] – 2026-11-13

### Neu (Kundenkarten)
- **Kundenkarten (Stocard-Ersatz).** Neues Modul „Kundenkarten": Kunden- und Bonuskarten speichern und an der Kasse anzeigen. Karten lassen sich per **manueller Eingabe**, durch **Scannen mit der Kamera** oder durch **Hochladen eines Bildes** des Codes anlegen. Die Karte wird als echte Karte (mit Name und Farbe) dargestellt und der Code im **Original-Typ** angezeigt – QR-Code oder klassischer Barcode (EAN-13, EAN-8, UPC-A, Code 128, Code 39) –, damit er an der Kasse zuverlässig scannt. Karten sind im Haushalt geteilt oder privat; der Code-Renderer (QR + Barcode) läuft serverseitig ohne externe Dienste.

## [1.103.1] – 2026-11-09

### Neu (KI-Essensplaner)
- **Doppelte Gerichte werden vor dem Einfügen abgefragt.** Übernimmt man einen KI-Plan in den Wochenplan und ist ein Gericht mit demselben Titel in dieser Woche bereits eingeplant, wird nicht sofort eingefügt: Alle Dubletten (über alle betroffenen Tage) erscheinen als gesammelte Liste. Standardmäßig werden sie übersprungen; per Häkchen lässt sich einzeln wählen, welches trotzdem ein zweites Mal eingefügt werden soll. Die übrigen (eindeutigen) Gerichte werden normal übernommen.

## [1.103.0] – 2026-11-08

### Neu (KI-Essensplaner)
- **KI-Rezepte in den Wochenplan übernehmen, ohne sie ins Kochbuch zu importieren.** Bisher gingen beim „Nur in Plan übernehmen" alle KI-Details verloren – im Plan stand nur der Titel. Jetzt werden die generierten Rezepte **zwischengespeichert** und im Wochenplan verlinkt: Du kannst das vollständige Rezept (Zutaten, Schritte) jederzeit öffnen. Diese temporären Rezepte erscheinen **nicht** im Kochbuch und werden nach Ablauf der Woche automatisch wieder gelöscht (täglicher Aufräum-Lauf).
- **Einzelne Rezepte dauerhaft behalten.** In der Ergebnisliste lässt sich pro Rezept ⭐ „Im Kochbuch behalten" anhaken – nur diese werden dauerhaft importiert, der Rest bleibt temporär. Alternativ „Alle Rezepte speichern & übernehmen".
- **Nachträglich behalten.** Öffnet man ein temporäres Rezept über den Wochenplan, weist ein Hinweis auf das Löschdatum hin und bietet „Im Kochbuch behalten" an.

## [1.102.4] – 2026-11-08

### Verbessert (Banking)
- **Klarer Hinweis beim Tageslimit der Bank.** PSD2 erlaubt nur wenige Konto-Abrufe pro Tag ohne neuen Login; danach antwortet die Bank mit „429". Statt „Bankabruf fehlgeschlagen" erscheint jetzt „Tageslimit erreicht – bitte morgen erneut".

## [1.102.3] – 2026-11-08

### Behoben (Banking Enable Banking)
- **Bankabruf schlug nach dem Transaktions-Update fehl.** Lieferte die Bank einen leeren Fortsetzungs-Schlüssel (`continuation_key`) für die Seiten-Navigation zurück, brach der Abruf mit „Bankabruf fehlgeschlagen" ab (bzw. lief in eine Schleife). Die Paginierung endet jetzt zuverlässig (bei leerem Schlüssel und spätestens nach 50 Seiten).
- **Fehler bei „Sync now" werden protokolliert.** Ein fehlgeschlagener manueller Bankabruf landete bisher nur als Hinweis, nicht im Protokoll – der echte Grund erscheint jetzt unter **Admin → System → letzte Fehler**.

## [1.102.2] – 2026-11-08

### Behoben (Banking Enable Banking)
- **Buchungen wurden teils nicht importiert (0 Buchungen).** Manche Banken (z. B. DKB, Berlin-Group-Standard) liefern Transaktionen als `{booked, pending}` statt als flache Liste und/oder über mehrere Seiten (`continuation_key`). Beides wird jetzt gelesen: gebuchte und vorgemerkte Umsätze werden zusammengeführt und alle Seiten abgerufen. Kommt trotzdem nichts an, wird die Antwortstruktur in Admin → System protokolliert.

## [1.102.1] – 2026-11-08

### Verbessert (Banking Enable Banking)
- **Abgelehnte Bank-Freigabe nennt den Grund.** Schickt die Bank/Enable Banking beim Rückruf einen Fehler statt eines Freigabe-Codes zurück (Freigabe abgebrochen, abgelehnt oder falsch konfiguriert), zeigt die Verbindung jetzt den konkreten Fehlertext der Bank an (und protokolliert ihn in Admin → System), statt nur „kein Code".

## [1.102.0] – 2026-11-08

### Neu (Rezepte / Wochenplan)
- **Wochenplan-Vorschläge für jeden Gang.** Die „Woche vorschlagen"-Funktion schlug bisher nur **Abendessen** aus den eigenen Rezepten vor. Jetzt lässt sich daneben der **Gang auswählen** (Frühstück, Mittagessen, Abendessen, Snack); die Vorschläge und das Einplanen gelten dann für den gewählten Gang – und blockieren sich gegenseitig nicht (ein Tag mit Abendessen kann z. B. trotzdem einen Frühstücksvorschlag bekommen).

## [1.101.7] – 2026-11-08

### Verbessert (Banking Enable Banking)
- **Klarere Ursache, wenn die Bank die Verbindung nicht bestätigt.** Statt eines pauschalen Hinweises zeigt die Verbindung jetzt, ob **kein Freigabe-Code** zurückkam (Freigabe nicht abgeschlossen) oder die Bank **kein Konto** zum Zugriff freigegeben hat. Der nicht-bestätigte Rückruf wird zudem in **Admin → System** protokolliert (inkl. der zurückgegebenen Parameter), damit sich der Grund eindeutig bestimmen lässt.
- **Enable-Banking-Konten in beiden Antwortformaten gelesen.** Gibt Enable Banking die freigegebenen Konten als reine UID-Liste statt als Objekte zurück, werden sie jetzt trotzdem korrekt übernommen; ein unerwartetes Format wird protokolliert.

## [1.101.6] – 2026-11-08

### Behoben (Banking)
- **Bankverbindung blieb auf „angelegt" hängen.** Die PSD2-Rückruf-Route lag hinter der Passwort-Bestätigung (sensibler Bereich, 15 Minuten). Kam man von der Bank zurück und war die Bestätigung abgelaufen, fing die Middleware den Rückruf ab und leitete zur Passwort-Eingabe um – der Abschluss lief nie, die Verbindung blieb „angelegt", ohne Fehlermeldung. Der Rückruf (externe Rückleitung von der Bank) braucht diese Bestätigung nicht mehr; die Connect-Route bleibt abgesichert.

## [1.101.5] – 2026-11-08

### Verbessert (Banking-Diagnose)
- **Bankverbindungen zeigen ihren echten Status.** Statt pauschal „Noch nicht bestätigt" wird jetzt unterschieden: „Warten auf Bestätigung bei der Bank" (Rückruf steht noch aus), ein konkreter Fehlertext (wenn die Bank die Verbindung abgelehnt hat) sowie der Anbieter (Enable Banking / GoCardless). Nicht abgeschlossene Verbindungen haben einen **↻ Erneut verbinden**-Knopf.
- **Nicht bestätigte Rückrufe werden protokolliert** (Admin → System), auch wenn kein Fehler geworfen wird – so ist sichtbar, ob der Rückruf der Bank überhaupt ankam.

## [1.101.4] – 2026-11-08

### Behoben (KI)
- **Essensplaner brach mit „Schema is too complex" (HTTP 400) ab.** Das an die Anthropic-API gesendete JSON-Schema des Wochenplans war zu umfangreich. Es wurde verschlankt (feste Auswahllisten/`enum` für Mahlzeit und Schwierigkeit sowie die ungenutzten Felder `tags`/`meal_prep` entfernt), ohne dass im Plan sichtbare Felder wegfallen. Mahlzeitentyp und Schwierigkeit steuert jetzt der Prompt statt eines Schema-Enums.

## [1.101.3] – 2026-11-08

### Geändert (Banking)
- **GoCardless aus der Bankanbindung entfernt.** Da GoCardless keine neuen Zugänge mehr vergibt, bietet die Banking-Seite zum Verbinden nur noch **Enable Banking** an (Depots weiterhin über FinTS). Die GoCardless-Bankliste und der zugehörige Fehlerhinweis entfallen damit; bereits verbundene Konten bleiben sichtbar.
- **Fehler beim Bankverbinden werden jetzt protokolliert.** Brach das Verbinden oder der Rückruf einer PSD2-Bank ab (z. B. nicht registrierte Redirect-URL, ungültiger Schlüssel), landete man kommentarlos wieder auf der Übersicht. Der echte Fehler wird jetzt geloggt und erscheint unter **Admin → System → letzte Fehler**.

## [1.101.2] – 2026-11-08

### Behoben (Admin)
- **Enable-Banking-Privatschlüssel ließ sich nicht speichern** („darf höchstens 2000 Zeichen lang sein"). Das Längenlimit der Servereinstellungen gilt jetzt feldabhängig: mehrzeilige Felder (RSA-Privatschlüssel, WireGuard-Konfiguration) erlauben bis zu 8000 Zeichen, sodass auch 4096-Bit-Schlüssel passen.

## [1.101.1] – 2026-11-08

### Behoben (KI)
- **KI-Essensplaner (und andere KI-Funktionen) brachen mit „KI-Dienst nicht erreichbar" ab.** Die Anthropic-API verlangt für strukturierte Antworten, dass jedes Objekt im JSON-Schema `additionalProperties: false` ausdrücklich setzt (sonst HTTP 400). Das Schema wird jetzt zentral vor dem Senden entsprechend ergänzt, sodass alle KI-Funktionen wieder durchlaufen.

## [1.101.0] – 2026-11-08

### Neu (Admin, Roadmap #1)
- **Enable-Banking-Zugänge in den Servereinstellungen.** Application-ID und RSA-Privatschlüssel für Enable Banking lassen sich jetzt bequem unter **Servereinstellungen → Portfolio** eintragen (verschlüsselt gespeichert, Vorrang vor der `.env`) – kein SSH-Zugriff auf die Server-`.env` mehr nötig. Sobald beide Werte gesetzt sind, erscheint die Enable-Banking-Bankauswahl auf der Banking-Seite.

## [1.100.1] – 2026-11-08

### Verbessert (Roadmap #1)
- **Stabilerer CSV-Import von Kontoauszügen.** Der Parser liest die Datei jetzt als Datenstrom statt Zeile für Zeile: mehrzeilige Verwendungszwecke in Anführungszeichen (und darin enthaltene Trennzeichen) bleiben korrekt einer Buchung zugeordnet. Zusätzlich werden mehr Datumsformate erkannt (`2026/09/24`, `24-09-2026`, ISO mit Uhrzeit).

## [1.100.0] – 2026-11-08

### Neu (Banking, Roadmap #1)
- **Enable Banking als PSD2-Kontoanbindung.** Da GoCardless keine neuen Zugänge mehr vergibt, kann der Kontoimport jetzt alternativ über **Enable Banking** laufen (eigener lizenzierter AISP, kein eigenes Zertifikat nötig). Auf der Banking-Seite erscheint – sobald in den Servereinstellungen hinterlegt – eine Enable-Banking-Bankauswahl; der Verbindungs-, Freigabe- und Sync-Fluss (Salden + Buchungen in die Finanzen) funktioniert wie bei GoCardless. Depots bleiben wie gehabt bei FinTS (PSD2 deckt keine Depots ab). Einrichtung: App auf enablebanking.com registrieren und `ENABLEBANKING_APPLICATION_ID` + `ENABLEBANKING_PRIVATE_KEY` setzen.

## [1.99.0] – 2026-11-07

### Neu (Registrierung & Admin, Roadmap #4)
- **Offene Selbstregistrierung mit Admin-Freigabe.** Die Registrierung funktioniert jetzt auch **ohne** Einladungscode: Name, E-Mail, Passwort und ein Haushaltsname genügen. Ein so angelegter Haushalt wird als „wartet auf Freigabe" markiert; die Anmeldung ist erst nach Freigabe durch einen Administrator möglich (Administratoren selbst sind ausgenommen, damit sich das erste Konto nicht aussperrt). Im Admin-Bereich werden wartende Haushalte mit einem Hinweis und einem **Freigeben**-Button angezeigt. Einladungs-Registrierungen bleiben sofort freigeschaltet.

## [1.98.0] – 2026-11-07

### Neu (Admin, Roadmap #4)
- **Nutzer direkt im Admin anlegen.** Im Haushalt lässt sich ein neues Konto mit Name und E-Mail anlegen; die Person setzt ihr Passwort selbst über einen Link (wird angezeigt und per E-Mail verschickt) – es wird nie ein Passwort im Admin vergeben. Das erste Konto eines Haushalts wird automatisch Eigentümer.
- **Einladung per E-Mail.** Ein Einladungslink lässt sich direkt an eine E-Mail-Adresse verschicken (zusätzlich zum anzeigbaren Link). Voraussetzung ist ein eingerichteter Mailversand auf dem Server.

## [1.97.0] – 2026-11-06

### Geändert / Neu (Admin & Registrierung, Roadmap #4)
- **Aktive Einladungslinks je Haushalt sichtbar.** Im Admin-Bereich werden pro Haushalt alle aktiven Einladungslinks aufgelistet (Link kopierbar, mit Ablaufdatum) und lassen sich einzeln **deaktivieren** – statt nur einer Zählung.
- **Registrierung ohne verwirrendes Haushalt-Feld.** Wird über einen Einladungslink für einen bestehenden Haushalt registriert, erscheint kein Feld „Name des Haushalts" mehr; es kommt nur noch beim Gründen eines neuen Haushalts. Der per Link vorausgefüllte Einladungscode wird ausgeblendet.

_Noch offen aus Roadmap #4 (benötigt Abstimmung): Nutzer direkt im Admin anlegen, Einladung per E-Mail versenden, offene Selbstregistrierung mit Admin-Freigabe._

## [1.96.1] – 2026-11-06

### Behoben
- **Ticket-Antwort als Admin auf eigenes Ticket (Fehler 422).** Wer als Administrator ein selbst gemeldetes Ticket im Admin-Bereich beantwortete oder schloss, bekam einen 422-Fehler (bzw. 403 bei internen Notizen), weil die Person als Anfragender statt als Agent behandelt wurde. Der Admin-Bereich arbeitet jetzt immer als Agent. (Roadmap #5)

## [1.96.0] – 2026-11-06

### Neu
- **Zeitstrahl-/Gantt-Ansicht für Sammlungen.** Einträge mit einem Datum erscheinen als Balken auf einer Monats-Zeitachse. Optional lässt sich ein zweites Datumsfeld als Enddatum wählen, dann spannt der Balken von Start bis Ende (Gantt); sonst ein Ein-Tages-Marker. Ein Klick öffnet den Eintrag. (Damit sind die Sammlungs-Ansichten Tabelle, Board, Kalender, Karten, Liste und Zeitstrahl komplett.)

## [1.95.0] – 2026-11-06

### Neu
- **Gruppierte Tabellenansicht.** Die Tabelle einer Sammlung lässt sich jetzt – wie das Board – nach einer Auswahl-Spalte gruppieren: pro Gruppe eine Zwischenüberschrift mit Anzahl, plus eine Gruppe „Ohne …" für Einträge ohne Wert. (Verknüpfte Datenbank-Ansichten lassen sich bereits über den Block „Datenbank einbetten" auf Seiten einfügen.)

## [1.94.0] – 2026-11-06

### Neu
- **UND/ODER-Verknüpfung von Filtern.** Bei mehreren Filtern lässt sich wählen, ob **alle** (UND) oder **mindestens einer** (ODER) erfüllt sein müssen. Die Einstellung wird in gespeicherten Ansichten und eingebetteten Datenbank-Ansichten mitgespeichert.

## [1.93.0] – 2026-11-06

### Neu
- **Spalte direkt in der Tabelle anlegen.** In der Tabellenansicht einer Sammlung legt ein „+" im Spaltenkopf eine neue Spalte an (Name + Typ), ohne den Umweg über die Einstellungen (nicht bei der System-Aufgabenliste).
- **Erstellt/Bearbeitet-Infos je Eintrag.** Die Detailansicht eines Eintrags zeigt jetzt automatisch, wann und von wem er erstellt wurde und wann er zuletzt bearbeitet wurde.

## [1.92.0] – 2026-11-06

### Neu
- **Öffentliches Wiki per Link.** Eine Seite lässt sich als schreibgeschützter öffentlicher Link veröffentlichen (`/w/<token>`). Die Freigabe umfasst die Seite und ihre freigegebenen Unterseiten als navigierbaren Baum mit Breadcrumbs; private Unterseiten bleiben außen vor. Interne Verweise bleiben innerhalb des öffentlichen Links, Einbettungen (Aufgaben/Kalender) werden ausgeblendet. Der Link ist optional mit Ablaufdatum (7/30/90 Tage) und jederzeit abschaltbar – wie bei den öffentlichen Sammlungen.

## [1.91.0] – 2026-11-06

### Neu
- **@-Erwähnungen im Seiten-Editor.** Mit `@` erscheint eine Vorschlagsliste der Haushaltsmitglieder; die gewählte Person wird als farbiger Chip in den Text eingefügt und bleibt stabil, auch wenn sich der angezeigte Name später ändert (gespeichert als `@[id:Name]`). Wird beim Anzeigen theme-sicher gerendert.

## [1.90.0] – 2026-11-06

### Neu
- **Favoriten & „Zuletzt besucht" für Seiten.** Jede Seite lässt sich mit einem Stern als Favorit anheften; die Seitenübersicht zeigt oben persönliche Favoriten und die zuletzt geöffneten Seiten als Schnellzugriff. Beides ist pro Person – jede/r sieht die eigenen. (Seitenbaum, Breadcrumbs und Seiten-Vorlagen gibt es bereits.)

## [1.89.0] – 2026-11-06

### Neu
- **Schriftgrößen im Seiten-Editor.** Markierten Text im Rich-Text-Editor über die Mini-Werkzeugleiste auf drei Stufen bringen – **klein, groß, sehr groß** – oder auf Normalgröße zurücksetzen. Die Größe wird als `{size=…}`-Markdown gespeichert und theme-sicher gerendert (ergänzt die bereits vorhandenen Textfarben, Überschriften und Hervorhebungen). Gilt für Wiki-/Seiten-Editor und Notizen.

## [1.88.0] – 2026-11-06

### Neu
- **Video-Startbild im PDF-Bericht.** Beim Hochladen eines Videos in eine Medienspalte extrahiert der Server mit **ffmpeg** automatisch ein Vorschaubild (erstes Bild). Der Bericht bettet dieses statt der Platzhalter-Kachel ein. Ist ffmpeg auf dem Server nicht installiert, bleibt es bei der Kachel – nichts bricht. (Server-Voraussetzung: `apt-get install -y ffmpeg`.)

## [1.87.0] – 2026-11-06

### Neu
- **Inhaltsverzeichnis & Überschriften-Anker in Seiten.** Überschriften (H1–H3) bekommen automatisch anklickbare Anker. Eine Zeile `[toc]` – oder der neue Slash-Befehl „Inhaltsverzeichnis" – wird beim Anzeigen zu einem automatischen Inhaltsverzeichnis, das zu den Abschnitten der Seite springt. (Callouts/Infoboxen, aufklappbare Toggles und Spaltenlayout gibt es im Seiten-Editor bereits.)

## [1.86.0] – 2026-11-06

### Neu
- **Rollup-Spalten in Sammlungen.** Eine Rollup-Spalte folgt einer Relations-Spalte zu den verknüpften Einträgen und aggregiert dort eine Zielspalte: **Summe, Durchschnitt, Minimum, Maximum** oder **Anzahl**. Der Wert wird automatisch berechnet (nie gespeichert) und erscheint in Tabelle, Detailansicht und PDF-Bericht. Eingestellt wird Relation, Zielspalte und Funktion in den Spalten-Einstellungen. (Ergänzt die Formel-Spalten um Notions zweites Datenbank-Kernfeature.)

## [1.85.0] – 2026-11-05

### Neu
- **Formel-Spalten in Sammlungen.** Berechnete Spalten mit Ausdrücken über andere Zahlen-, Bewertungs- und Fortschritts-Spalten: `+ − × ÷`, Klammern und `{Spaltenname}`-Referenzen (z. B. `{Preis} * {Menge}`). Der Wert wird automatisch berechnet (nie gespeichert) und erscheint in Tabelle, Detailansicht und PDF-Bericht. Sicherer Auswerter ohne `eval`; eine ungültige Formel oder Division durch 0 ergibt leer. (Rollups über Relationen folgen als nächster Schritt.)

## [1.84.0] – 2026-11-05

### Neu
- **Spaltentypen „Bewertung" (1–5 Sterne) und „Fortschritt" (0–100 %).** Für Status- und Fortschrittsübersichten in Sammlungen; filter- und sortierbar wie Zahlen.

### Verbessert
- **Bericht als echte Dokumentation.** Bilder aus Bild- und Datei-Spalten werden jetzt direkt ins PDF eingebettet (nicht nur als Dateiname gelistet). Videos erscheinen als beschriftete Kachel; sobald ein Startbild hinterlegt ist, wird dieses eingebettet.

## [1.83.1] – 2026-11-05

### Behoben
- **Sammlungen: „Bearbeiten" warf einen Server-Fehler (400).** Datei-/Bild-Spalten luden über ein verschachteltes Formularfeld hoch, das Livewire bei der nächsten Aktion abbrechen ließ. Auf ein robustes Upload-Verfahren umgestellt; Bearbeiten funktioniert wieder.

### Neu
- **Spaltentyp „Text (mehrzeilig)".** Zusätzlich zum einzeiligen Textfeld gibt es jetzt ein mehrzeiliges (Textarea) für längere Notizen.
- **Videos in Bild-/Medienspalten.** Bildspalten nehmen jetzt auch Videos an (mp4, webm, mov, m4v) und zeigen eine abspielbare Vorschau.

## [1.83.0] – 2026-11-05

### Neu
- **KI-Essensplaner.** Neuer Bereich `Rezepte → Planer`: aus den Vorlieben (Budget, Supermarkt, PLZ, Personen, Tage, gewünschte Mahlzeiten, Allergene, Gerichtsarten, Küchen, Abneigungen, vorhandene Küchengeräte, Meal-Prep) erstellt die KI einen Wochenplan für **einen** Supermarkt – inklusive erfundener Rezepte, konsolidierter Einkaufsliste mit Preisschätzung und Gesamtkosten gegen das Budget. Die Rezepte lassen sich in die Rezepte-App und den Wochenplan übernehmen, die Einkaufsliste wird direkt angelegt.
- **Wunschliste: automatische Preis-Recherche und bessere Übersicht.** Aus der hinterlegten Artikel-URL wird je Wunsch regelmäßig der Online-Preis ermittelt (JSON-LD/OpenGraph) mit Tiefstpreis und Benachrichtigung bei Preisrückgang. Dazu Filtern nach Kategorie, Sortieren (Priorität, Preis, größte Ersparnis, neueste, Name) und ein „Preis prüfen"-Knopf.
- **Abo-Radar.** Ein täglicher Abgleich der erkannten wiederkehrenden Zahlungen meldet proaktiv, wenn ein **neues Abo** auftaucht oder ein bekanntes **teurer** wird (ab +5 % und mindestens 1 €), mit Link zu den Vertragskosten. Der erste Lauf merkt sich nur den Stand, ohne zu benachrichtigen.
- **Sammlungen wie in Notion: Datei-/Bild-Spalten und Bericht.** Die frei definierbaren Tabellen/Datenbanken lassen sich jetzt um Spalten vom Typ **Bilder** und **Dateien/Anhänge** erweitern (Upload je Eintrag, Bildvorschau als Miniatur). Zusätzlich erzeugt ein **PDF-Bericht** aus einer Sammlung alle (gefilterten) Einträge mit ihren Spaltenwerten, Notizen und eingebetteten Bildern im PDF-Design des Haushalts.

### Sicherheit
- **symfony-Komponenten auf v8.1.11.** Schließt zehn am 04.11.2026 gemeldete Sicherheitshinweise in `symfony/http-foundation`, `symfony/http-kernel`, `symfony/routing`, `symfony/serializer` und `symfony/yaml` (u. a. CVE-2026-118514, -118515 und -118516).

## [1.82.0] – 2026-10-29

### Neu
- **Portfolio: Drei-Drittel-Strategie-Coach.** Neuer Bereich `Portfolio → Strategie`, der das Depot entlang der antizyklischen Drei-Drittel-Strategie auswertet: eine **Depot-Gesundheit** gegen die Grundregeln (höchstens 3 % je Wert = Klumpenrisiko-Warnung, mindestens fünf Branchen, rund 30 Positionen) mit Ampel-Status und Gesamtscore, den **Drei-Drittel-Kaufstatus** je Position (ein Drittel je Kauf, mit dem Trigger-Kurs für das nächste Drittel bei −10/−15 % unter dem letzten Kauf) sowie **Verkaufssignale** gegen den Durchschnittseinstand (+25 % erstes Drittel, +35 % zweites Drittel, Trailing-Stop ab +30 %, spätestens +100 %). Hinweis, keine Anlageempfehlung. Zusätzlich als API für die native App: `GET /api/v1/strategy`.

### Sicherheit
- **symfony/mime aktualisiert (CVE-2026-45070).** Patch-Update von v8.1.6 auf v8.1.10 gegen eine Header-Injection-Schwachstelle in den Mime-Parameternamen.
- **PHP 8.4 als Zielversion festgelegt.** Die Composer-Anforderung wurde von `^8.3` auf `^8.4` angehoben (die Abhängigkeiten, u. a. Symfony 8.1, setzen real PHP ≥ 8.4.1 voraus) und die Plattform auf die Server-Version 8.4.27 gepinnt, damit Entwicklung, CI und Deploy konsistent auf derselben PHP-Version auflösen.

## [1.81.2] – 2026-10-26

### Sicherheit
- **Node.js auf 24 LTS angehoben.** Build und Deploy nutzen jetzt Node 24 (Active LTS bis ~April 2028) statt des auslaufenden Node 20, das keine Sicherheitsupdates mehr erhält (u. a. die Brotli-RCE CVE-2026-111497 „Node2Shell" ist erst ab 24.22.1 gepatcht). Node dient bei uns nur zum Asset-Bauen und als PM2-Prozessmanager; die Anwendung selbst ist PHP, daher betrifft die Lücke unseren Code nicht – der Schritt hält die Werkzeugkette aber auf einer unterstützten, gepflegten Version. Server-Anleitung dazu: `docs/node-aktualisieren.md`.

## [1.81.1] – 2026-10-22

### Behoben
- **„Seite abgelaufen" (419) abgefangen.** Wenn die App nach längerer Zeit wieder geöffnet wird und die Sitzung abgelaufen ist, erschien bisher Livewires englischer Dialog „This page has expired." Die Seite lädt sich jetzt still neu und übernimmt dank „Angemeldet bleiben" wieder die Anmeldung, statt den Nutzer mit einem Hinweis zu unterbrechen.
- **Sitzung bleibt länger bestehen.** Die Standard-Sitzungsdauer wurde von 2 Stunden auf 30 Tage angehoben, damit die wie eine native App genutzte Oberfläche angemeldet bleibt und 419-Fehler kaum noch auftreten.

## [1.81.0] – 2026-10-21

### Neu
- **App-API: Seiten/Notizen bearbeiten.** Neue Endpunkte für den „Second Brain"-Bereich, damit die native App Seiten offline lesen und schreiben kann: `GET /api/v1/pages`, `POST /api/v1/pages`, `GET|PUT|DELETE /api/v1/pages/{id}`. Der Seiteninhalt ist Markdown (content.body); eine Seite mit Unterseiten wird nicht gelöscht. Haushaltsbezogen abgesichert.

## [1.80.0] – 2026-10-21

### Neu
- **App-API: Reisen bearbeiten.** Neue Schreib-Endpunkte, damit die native App unterwegs den Reiseverlauf (Stationen), die Packliste und Buchungen pflegen kann: `POST /api/v1/trips/{id}/stops` + `PUT|DELETE /api/v1/trip-stops/{id}`, `POST /api/v1/trips/{id}/packing` + `PUT|DELETE /api/v1/trip-packing/{id}` sowie `POST /api/v1/trips/{id}/bookings` + `PUT|DELETE /api/v1/trip-bookings/{id}`. Alles haushaltsbezogen abgesichert.

## [1.79.0] – 2026-10-21

### Neu
- **App-API: Reisen lesen.** Neue Endpunkte `GET /api/v1/trips` und `GET /api/v1/trips/{id}` liefern Reisen mit Reiseverlauf (Stationen), Orten, Packliste und Buchungen – damit die native App eine Reise unterwegs offline anzeigen kann. Das Bearbeiten von Reisen in der App folgt als nächste Stufe.

## [1.78.0] – 2026-10-21

### Neu
- **App-API für Offline-Bearbeitung erweitert.** Neue Endpunkte unter `/api/v1`, damit die native App weitere Bereiche offline lesen und schreiben und bei Verbindung synchronisieren kann: Sammlungen/Einträge (Notizen, Haushaltsvorrat, eigene Datenbanken) mit Eigenschaften (`GET /collections`, `GET/POST /collections/{id}/items`, `PUT/DELETE /items/{id}`) sowie Portfolio-Positionen (`POST /portfolios/{id}/positions`, `PUT/DELETE /positions/{id}`). Alles haushalts- bzw. kontobezogen abgesichert.

## [1.77.1] – 2026-10-21

### Behoben
- **Familien-Bildschirm: Uhr nicht mehr hinter der Statusleiste.** Die große Uhr saß am iPhone-Tablet zu weit oben und wurde von der Systemleiste (Uhrzeit/Akku) überlagert. Die Ansicht berücksichtigt jetzt den sicheren Bereich (Notch/Statusleiste) oben und an den Rändern.

## [1.77.0] – 2026-10-21

### Neu
- **Google-Kalender-Anbindung (Vorbereitung + Termin-Import).** Im Profil lässt sich der Google Kalender verbinden (OAuth); verbundene Google-Termine erscheinen danach als eigene Quelle „Google Kalender" im LifeOS-Kalender und werden stündlich aktualisiert. Die Anbindung bleibt verborgen, bis die Google-Zugangsdaten am Server hinterlegt sind (`GOOGLE_CALENDAR_*`). Das Zurückschreiben von LifeOS-Terminen nach Google folgt als nächster Schritt.

## [1.76.0] – 2026-10-21

### Neu
- **Familien-Bildschirm (Kiosk-Dashboard).** Neue, großflächige Vollbild-Ansicht fürs Küchen-Tablet: große Uhr & Datum, die heutige Agenda (Termine, Aufgaben, Essensplan, Fristen) und die offene Einkaufsliste – ohne Menü-Drumherum und mit automatischer Aktualisierung (alle 60 s). Erreichbar über „Familien-Bildschirm" im Menü.

## [1.75.0] – 2026-10-21

### Neu
- **Einkaufsliste aktualisiert sich live.** Die Einkaufsliste lädt sich bei geöffnetem Tab automatisch alle 30 Sekunden neu. Fügt ein Haushaltsmitglied am Handy etwas hinzu oder hakt es ab, erscheint das auf dem Küchen-Tablet oder dem zweiten Gerät ohne manuelles Neuladen.

## [1.74.0] – 2026-10-21

### Neu
- **Sammlungen: Zusammenfassung pro Zahlenspalte wählbar.** Unter einer Tabelle zeigte LifeOS bei Zahlenspalten bisher immer die Summe. Jetzt lässt sich pro Spalte in den Sammlungs-Einstellungen wählen, wie zusammengefasst wird: **Summe (Σ), Durchschnitt (Ø), Minimum (↓), Maximum (↑) oder Anzahl (#)** – Notion-artige Rollups.

## [1.73.0] – 2026-10-21

### Neu
- **Datenübersicht im Profil (Datenhoheit).** Das Profil zeigt jetzt „Deine Daten auf einen Blick": wie viele Seiten, Aufgaben, Inbox-Einträge, Datenbanken, Anhänge, Buchungen und Depots du hast, plus welche Dienste verbunden sind (paperless, Bank, Smart Home, Push, Kalender-Abos). Direkt darüber/darunter liegt der vollständige Export – transparent an einem Ort.

## [1.72.0] – 2026-10-21

### Neu
- **Vorabpauschale-Rechner im Portfolio.** Die Steuer-Seite hat jetzt einen eigenen Abschnitt für die **Vorabpauschale** thesaurierender Fonds/ETFs: Wert zu Jahresanfang und -ende, Ausschüttungen und Fondsart (Teilfreistellung 30/15/60/0 %) eingeben – der Rechner zeigt Basisertrag (Basiszins × 70 %), die Vorabpauschale (gedeckelt auf den Wertzuwachs, abzüglich Ausschüttungen) und die geschätzte Steuer (25 % + Soli, optional Kirchensteuer). Basiszins-Tabelle 2023–2026 hinterlegt.

## [1.71.0] – 2026-10-21

### Neu
- **Kategorie-Regeln auf alle Buchungen anwenden.** In den Finanzen gibt es bei den gemerkten Kategorien jetzt den Button **„Regeln auf alle Buchungen anwenden"**. Damit werden alle nicht von Hand gesetzten Buchungen anhand deiner Regeln und des Stichwort-Katalogs neu einsortiert – praktisch nach einem Import, der vor dem Anlegen einer Regel lief, oder nach dem Ändern von Regeln. Von Hand gesetzte (gesperrte) Kategorien bleiben unangetastet.

## [1.70.0] – 2026-10-21

### Neu
- **Fristen werden zu Aufgaben.** Ablaufende Dokumente/Ausweise (Notfallordner) und Fahrzeug-Termine (TÜV/Inspektion, Service) landen jetzt automatisch als **To-Do** in deiner Aufgabenliste, sobald sie in ihre Vorlaufzeit kommen – mit Fälligkeitsdatum, Zuweisung und Rücklink. Ergänzt die bestehenden Kalender-Einträge und Push-Erinnerungen; jede Frist wird genau einmal angelegt. (Verträge & Garantien aus Sammlungen erzeugen weiterhin über den Vertrags-Assistenten Aufgaben.)

## [1.69.0] – 2026-10-21

### Neu
- **Vermögensplan nutzt Portfolio-Sparpläne.** Unter der Sparrate gibt es jetzt Schnellauswahl-Chips: **„Aus Cashflow"** (Überschuss aus der Cashflow-Analyse, inkl. Mieten & Dividenden) und **„Aus Sparplänen"** (monatliche Summe deiner aktiven Portfolio-Sparpläne, wöchentlich/quartalsweise automatisch umgerechnet). So lässt sich die FIRE-Hochrechnung mit einem Tipp auf echte Zahlen stützen.

## [1.68.0] – 2026-10-20

### Behoben
- **„Anlegen" in der unteren Leiste öffnete die Suche.** Der „+"-Button (und das Tastenkürzel **N**) öffnet die Befehlsleiste jetzt im **Anlegen-Modus**: Mit sofort sichtbaren Optionen (Neue Notiz, Neue Aufgabe, Einkaufsliste, Neuer Termin) und dem Hinweis, dass man einfach lostippen kann, um etwas als Aufgabe, Einkauf oder Inbox-Eintrag zu erfassen. Im Suchmodus (Lupe / „/") bleibt alles wie gehabt.

## [1.67.0] – 2026-10-20

### Neu
- **Vermögensplan (FIRE).** Neuer Bereich unter „Geld", der dein aktuelles Nettovermögen und deine monatliche Sparrate aus der Cashflow-Analyse nimmt und in die Zukunft hochrechnet. Du siehst deine **FIRE-Zahl** (Jahresausgaben ÷ Entnahmerate, klassische 4-%-Regel), wann dein Vermögen dein Ziel erreicht (Jahr + Dauer) und wie viel **passives Einkommen** pro Monat am Ziel herauskommt. Rendite, Entnahmerate, Sparrate, Ausgaben und ein eigenes Zielvermögen sind frei einstellbar; dazu eine Verlaufskurve und eine Meilenstein-Tabelle alle 5 Jahre.

## [1.66.0] – 2026-10-20

### Neu
- **Blöcke anordnen.** Im Seiten-/Notiz-Editor lässt sich der aktuelle Block jetzt per **Alt + ↑ / ↓** nach oben oder unten verschieben (Notion-artiges Umsortieren). Bewusst ohne das offizielle Drag-&-Drop-Paket umgesetzt, da dieses den gesamten Kollaborations-/Yjs-Stack mitgezogen hätte.

## [1.65.0] – 2026-10-20

### Neu
- **Inbox-Einträge mit Seiten, Aufgaben & Co. verknüpfen.** Beim Öffnen eines Inbox-Eintrags gibt es jetzt den Bereich **„Verknüpfungen"** (wie bei Seiten und Aufgaben): den Eintrag mit Seiten, Aufgaben, Einträgen oder Rezepten verbinden und sehen, was auf ihn verweist. Damit sind Inbox und ToDos mit den Seiten durchgängig verzahnt.

## [1.64.0] – 2026-10-20

### Neu
- **Mehrspalten-Layout auf Seiten (Notion-Blöcke).** Über das „/"-Menü lassen sich **zwei oder drei Spalten** einfügen; darin kann beliebiger Inhalt (Text, Listen, Bilder, Callouts …) stehen. Auf breiten Bildschirmen stehen die Spalten nebeneinander, auf dem Handy werden sie automatisch untereinander gestapelt.

## [1.63.0] – 2026-10-20

### Neu
- **Mehr Text-Stile im Seiten-/Notiz-Editor (Notion/Craft).** Über das Auswahl-Menü lassen sich Textstellen jetzt **einfärben** (8 Farben) und schnell in **Überschrift 1/2/3** umwandeln (vorher nur H2). Die Farben werden hell- und dunkelmodus-gerecht dargestellt und bleiben beim Speichern erhalten.

## [1.62.0] – 2026-10-20

### Verbessert
- **App-Gefühl der installierten Web-App (PWA) verbessert.** Auf dem iPhone/iPad startet die zum Home-Bildschirm hinzugefügte App jetzt im **Vollbild-App-Modus** (ohne Browser-Leiste) mit passender Statusleiste und App-Titel. Das App-Icon bietet beim langen Drücken **Schnellaktionen** (Heute, Aufgaben, Neue Notiz, Dokument scannen). Zusätzlich saubere App-Kennung, Kategorien und Behebung der Manifest-Warnung beim Teilen.

## [1.61.0] – 2026-10-20

### Neu
- **Notizen komfortabler bearbeiten (wie Craft).** Beim Bearbeiten einer Notiz gibt es jetzt ein eigenes Titelfeld und denselben Rich-Editor wie bei den Seiten: Formatierung (fett/kursiv/durchgestrichen/markiert/Code/Link), per **„/"** Überschriften, Listen, Checklisten, Tabellen, Callouts und Umschalt-Abschnitte sowie **[[Verlinkungen]]** zu anderen Seiten – statt wie bisher nur ein einfaches Textfeld.

## [1.60.1] – 2026-10-19

### Behoben
- **Echtzeit/Live-Updates unter Unterpfad repariert.** Läuft die App unter einem Pfad (z. B. „/E11LifeOS-staging"), ging die Kanal-Autorisierung fälschlich an „/broadcasting/auth" auf der Domain-Wurzel → 404. Sie nutzt jetzt die App-Basis-URL. Außerdem verursachte der Reconnect-Handler einen unbehandelten JavaScript-Fehler („$refresh is not a function"), der die Editor-Bedienung (u. a. „Liste/Datenbank einfügen") stören konnte – jetzt abgesichert.

## [1.60.0] – 2026-10-19

### Neu
- **Datenbanken direkt auf Seiten anlegen (wie in Notion).** Auf einer Seite gibt es jetzt den Befehl **„/Datenbank"** (und im Editor „📋 Liste einfügen" → Gruppe „Neue Datenbank"): damit legst du mitten im Text eine neue Datenbank an – leer oder aus einer Vorlage (Projekte, Haushaltsbuch, Verträge, Inventar, Lesezeichen, Tagebuch, Gewohnheiten, Leseliste). Sie wird als **lebendiger Block** in die Seite eingebettet und immer aktuell angezeigt. Vorher ging das nur mit einer schon vorhandenen Sammlung.
- **Eingebettete Datenbanken als Tabelle.** Eine eingebettete Sammlung mit Eigenschaften wird auf der Seite jetzt als **kompakte Tabelle** mit Spalten (Status, Datum, Person, Betrag …) angezeigt statt nur als Titelliste – jeder Eintrag verlinkt in die volle Datenbank zum Bearbeiten.

## [1.59.1] – 2026-10-19

### Behoben
- **Dokumente-Archiv: Dokument öffnen ging nicht.** Beim Tippen auf ein Dokument lud die App zwar, blieb auf dem Handy aber bei der Übersicht stehen – die Detailansicht öffnete sich weit unterhalb außerhalb des Bildschirms. Das Dokument öffnet sich jetzt als eigenständige Ansicht über der Liste (am Rechner weiterhin in der Spalte daneben) und springt sichtbar auf. Zusätzlich wird das Dokument nur noch einmal geladen statt bei jeder Interaktion erneut – das macht das Öffnen über VPN deutlich schneller.

## [1.59.0] – 2026-10-19

### Neu
- **Dokumente-Archiv: paperless voll im Tool verwalten.** Neuer Bereich **„Dokumente"** (unter Vorsorge & Dokumente): alle paperless-Dokumente durchsuchen (Volltext), nach **Tag, Korrespondent, Dokumenttyp und Datum filtern**, sortieren und blättern. In der Detailansicht: Vorschau öffnen, **Metadaten bearbeiten** (Titel, Tags, Korrespondent, Dokumenttyp, Datum), **Notizen** hinzufügen, herunterladen und **löschen** (mit Sicherheitsabfrage). Die Dokumente bleiben in paperless – das Tool liest/steuert nur über die API (VPN-fähig).

## [1.58.1] – 2026-10-18

### Neu
- **Scan: paperless-Tags, Korrespondent & Dokumenttyp direkt vergeben.** Beim Dokument-Scan lassen sich jetzt vorhandene **Tags** (Mehrfachauswahl), ein **Korrespondent** und ein **Dokumenttyp** aus paperless auswählen – sie werden direkt beim Upload mitgegeben. Die Auswahl wird auch in der Offline-Queue gespeichert, sodass sie beim späteren Nachladen erhalten bleibt. Der Posteingang-Tag wird wie bisher automatisch ergänzt.

## [1.58.0] – 2026-10-18

### Neu
- **Dokumente scannen (mehrseitig) → paperless.** Neue Seite „Dokument scannen" (📷 in der Inbox): mit der Handy-Kamera mehrere Seiten nacheinander aufnehmen, automatische Optimierung (Dokumentmodus: graustufig, mehr Kontrast), Seiten sortieren/löschen, alles zu **einer PDF** zusammenfügen und an paperless senden. Alternativ aus Fotos/Dateien.
- **Offline-Sicherung für Scans.** Ist paperless gerade nicht erreichbar (z. B. VPN/Server down), wird die PDF **zwischengespeichert** und automatisch hochgeladen, sobald die Verbindung wieder steht (Scheduler alle 5 Minuten). Ein Scan geht so nie verloren; wartende Scans werden angezeigt.

### Geändert
- **Inbox: Paperless-Bereich einklappbar** und standardmäßig **zugeklappt**, damit die eigentlichen Inbox-Einträge nicht untergehen. Der Zustand wird pro Gerät gemerkt.

## [1.57.1] – 2026-10-12

### Neu
- **Tabellenzeilen/-spalten einfügen und löschen**: Steht der Cursor in einer Tabelle, zeigt die Seiten-Bearbeitung jetzt eine kleine Werkzeugleiste (+/− Zeile, +/− Spalte, Tabelle löschen).
- **Spaltenbreite auch per Fingertipp ändern** (↔ − / ↔ +) – als Alternative zum Ziehen am Spaltenrand, das sich auf dem Handy kaum treffen lässt.

### Behoben
- **Ein Codeblock mit HTML-ähnlichem Text (z. B. `<div>…</div>` als Beispielcode) sperrte die ganze Seite dauerhaft auf den rohen Markdown-Modus** – ohne „/“-Menü, ohne Tabellen, ohne Formatierung. Die Prüfung schaut jetzt nicht mehr in Codeblöcke/Inline-Code hinein, da deren spitze Klammern dort nur Text sind, kein echtes HTML.

## [1.57.0] – 2026-10-12

### Neu
- **Tabellenspalten in Seiten lassen sich jetzt per Ziehen verbreitern/verschmälern** – wie bei Notion. Die Breite wird beim Speichern gemerkt und beim nächsten Öffnen der Seite wieder hergestellt.
- **Sammlungen in Seiten einbetten** („Linked Database“): über „📋 Liste einfügen“ lässt sich jede eigene Sammlung – optional mit einer ihrer gespeicherten Ansichten (Filter/Sortierung) – live in eine Seite einfügen. Die Einträge sind direkt verlinkt, ein nicht mehr sichtbares oder gelöschtes Sammlung-Embed zeigt einen Hinweis statt eines Fehlers.
- **Einträge einer Sammlung in eine Aufgabe umwandeln**: Button „✅ Task“ in der Detailansicht eines Eintrags verschiebt ihn in die Aufgabenliste, Titel und Notiz bleiben erhalten.
- **Ganze Seiten in eine Aufgabe oder auf die Einkaufsliste übernehmen**: neue Buttons im Seitenkopf. Seiten mit Unterseiten lassen sich (noch) nicht in eine Aufgabe umwandeln, um Unterseiten nicht verwaist zurückzulassen.
- **Checklisten-Zeilen in Seiten auf die Einkaufsliste übernehmen**: zweiter Button neben dem bestehenden „→ Aufgabe“-Button an jeder Checklisten-Zeile.

## [1.56.0] – 2026-10-11

### Neu
- **Wochenplan-Einträge bearbeiten.** Ein Stift-Button neben dem Löschen-Button öffnet den bekannten Dialog vorausgefüllt – Tippfehler bei Freitext-Einträgen oder die Portionsgröße lassen sich jetzt korrigieren, ohne den Eintrag neu anzulegen.

### Sicherheit
- **Zwei-Faktor-Pflicht gilt jetzt auch für die Mobile-App-Anmeldung** (vorher nur im Browser erzwungen).
- **Bank-Zugangsadresse (FinTS) wird geprüft:** nur noch öffentlich erreichbare Server erlaubt, wie schon bei Paperless und Netzlaufwerken.
- Die Bank-PIN bleibt nach dem Speichern/Abbrechen nicht mehr im Formular stehen.
- Der Zugangs-Token für Siri-Kurzbefehle landet nicht mehr in Fehlerberichten.
- CSV-Exporte (Steuer, EÜR, Kostenaufteilung) sind jetzt gegen präparierte Bank-Buchungen abgesichert, die beim Öffnen in Excel Formeln ausführen könnten.
- Geteilte paperless-ngx-Dokumente: nur noch tatsächlich verlinkte Dokumente abrufbar.
- Smart-Home-Webhook-Adressen werden jetzt wie Freigabelinks gehasht statt im Klartext gespeichert.
- Login, Registrierung und Reise-Ordner-Passwörter sperren jetzt zusätzlich nach wiederholten Fehlversuchen.
- `.env.example` setzt produktionstaugliche Standardwerte (Debug aus, 2FA-Pflicht an).

### Behoben
- **Monatlich wiederkehrende Aufgaben** (z. B. „zum 31.“) behalten bei pünktlichem Abhaken dauerhaft ihren Tag, statt über kurze Monate langsam auf einen früheren Tag abzudriften; manuelles Verschieben per Drag & Drop übernimmt den neuen Tag korrekt.
- Gleichzeitiges Abhaken desselben Einkaufslisten-Artikels durch zwei Haushaltsmitglieder führte zu einem Serverfehler.
- Ein Fehler beim Bank-Depot-Abgleich konnte die gespeicherten Positionen unwiederbringlich löschen.
- Echte Bank-Duplikate (gleicher Tag/Betrag/Empfänger, z. B. zwei Abhebungen) wurden beim Import fälschlich als „bereits vorhanden“ übersprungen.
- Live-Updates (Reverb) synchronisieren nach einer kurzen Verbindungsunterbrechung jetzt wieder korrekt, statt veraltete Daten stehen zu lassen.
- Benachrichtigungen (Erinnerungen, Wochenrückblick) laufen jetzt über die Warteschlange mit Wiederholung – ein einzelner Fehler (z. B. ein E-Mail-Timeout) lässt nicht mehr alle folgenden Mitglieder leer ausgehen.

### Geändert
- Die interne Systemprüfung (Admin → System) erkennt jetzt auch eine gestörte Datenbank- oder Live-Verbindung.

### Neu
- **Siri: Notizen als Ziel + ein Kurzbefehl für alles.** Die Schnellerfassung per Token-Adresse kennt jetzt auch **Notizen** (`…/quick/note`) – die erste Zeile wird zum Titel, der Rest zum Text, abgelegt im Notizen-Bereich. Zusätzlich gibt es die Adresse **`…/quick/auto`**: Beginnt das Diktat mit einem Schlüsselwort – „Aufgabe …“, „Notiz …“, „Inbox …“ (sonst Einkaufsliste) – wird das passende Ziel automatisch gewählt. So reicht **ein einziger Kurzbefehl** statt vier. In Profil → Mobile App ist „Automatisch (per Schlüsselwort)“ als neues Standard-Ziel wählbar.
- Mehrere Artikel in einem Diktat (z. B. „2 Liter Milch, Butter und 6 Eier“) werden – wie bei der Einkaufsliste schon bisher – als **einzelne Einträge** erkannt; das gilt jetzt auch über `…/quick/auto`.

## [1.55.2] – 2026-10-11

### Behoben
- **Profilseite lud nicht mehr**: In der Siri-Karte (Profil → Mobile App) fehlte das schließende `>` des umschließenden `<div>`-Tags, wodurch das HTML/Alpine-Markup brach und die Seite hängen blieb. Tag wieder korrekt geschlossen; der Token wird weiterhin per `$wire.entangle` live übernommen und in der Web-Adresse URL-codiert.

## [1.55.1] – 2026-10-10

### Behoben
- **Siri-Kurzbefehl funktioniert jetzt zuverlässig**: Die bisherige Anleitung mit JSON-Body + „Authorization"-Header war fehleranfällig (es landete nichts in der Liste). Neu gibt es einen schlanken Endpunkt, bei dem **Token und Text in der Web-Adresse** stehen (`…/api/v1/quick/shopping?token=…&text=…`). Der Kurzbefehl braucht damit nur **eine Aktion** („Inhalte von URL abrufen", GET) ohne Header/Body. In Profil → Mobile App wird die fertige Adresse (mit eingetragenem Token) je Ziel – Einkaufsliste, Aufgabe, Inbox – zum Kopieren angezeigt.

## [1.55.0] – 2026-10-10

### Neu
- **Notizen-Bereich** (Menü → Notizen): Schnelle Notizen, aufgebaut wie Seiten – einfach lostippen, die erste Zeile wird zur Überschrift. Notizen liegen in einer eigenen „Notizen"-Ablage und tauchen nicht zwischen den Seiten auf, bis du sie per **„In Seiten einordnen"** in den Seitenbaum übernimmst (dann sind sie eine normale Seite mit allen Blöcken). Bearbeiten und Löschen direkt in der Liste.

## [1.54.2] – 2026-10-10

### Geändert
- **Siri-Kurzbefehle überarbeitet** (Profil → Mobile App): Der herunterladbare Kurzbefehl funktionierte auf iPhones nicht („kann nicht ausgeführt werden"), weil Apple seit iOS 15 Kurzbefehle signiert und selbst erzeugte Dateien nicht zuverlässig importiert werden. Der Download wurde daher entfernt und durch eine klare Ein-Minuten-Anleitung mit **vorausgefülltem Zugangs-Token** ersetzt. Neu: Du kannst das **Ziel wählen** – Einkaufsliste, Aufgabe oder Inbox (die Inbox ordnet die Notiz automatisch ein). Die passende API-URL wird je Ziel angezeigt.

## [1.54.1] – 2026-10-10

### Neu
- **Fertiger Siri-Kurzbefehl zum Herunterladen** (Profil → Mobile App): Statt der manuellen Anleitung gibt es jetzt einen Button, der einen **fertigen iOS-Kurzbefehl** (mit bereits eingetragenem Zugangs-Token) herunterlädt – öffnen, „Kurzbefehl hinzufügen" tippen, fertig. Die manuelle Einrichtung bleibt als einklappbarer Fallback erhalten.

### Behoben
- Rezepte: Downloads (Kochbuch-PDF, ZIP-Export, Rezept-PDF/JSON/Markdown, Wochenplan-PDF) wurden in der installierten Web-App nur angezeigt, aber nicht gespeichert. Sie öffnen jetzt zum Herunterladen (neuer Tab / `download`), sodass die Datei auch in der Web-App sicher gespeichert werden kann.

## [1.54.0] – 2026-10-10

### Neu
- **Diagramme & Vermieten-vs-selbst-Vergleich im Immobilien-Rechner** (Immobilien → Wirtschaftlichkeit): Die Prognose wird jetzt zusätzlich grafisch dargestellt – ein **Vermögensaufbau-Chart** (Immobilienwert und Eigenkapital im Objekt über die Jahre, die Lücke ist die Restschuld) und ein **Miete-&-Cashflow-Chart** (Jahresmiete gegen Cashflow nach Steuern). Dazu ein **„Vermieten vs. selbst nutzen"-Vergleich**: Vermieten (Miete, AfA, Steuer) gegen Selbstnutzen (gesparte Kaltmiete steuerfrei, Verkauf ohne Spekulationssteuer) mit Gesamtergebnis und Hinweis, welche Variante vorn liegt.

## [1.53.1] – 2026-10-10

### Behoben
- Bank verbinden (PSD2/GoCardless): Beim Öffnen von „Bank verbinden" kam es zu einem Server-Fehler (500), wenn die GoCardless-Zugangsdaten fehlten oder ungültig waren (die Bank-Schnittstelle antwortete mit 401). Statt eines Absturzes erscheint jetzt ein verständlicher Hinweis, die Secret-ID/den Key in den Servereinstellungen zu prüfen.

## [1.53.0] – 2026-10-10

### Neu
- **Finanzierungs-Controlling für Immobilien** (Objekt → Controlling): Neuer Reiter, der die Finanzierung begleitet. KPI-Kacheln zeigen Gesamtkosten, geplante Finanzierung (inkl. Hinweis auf eine Deckungslücke), bereits Abgerufenes und die Renovierung bisher. **Eigenkapital-Einsätze und Darlehensabrufe** lassen sich je Darlehen erfassen – geplant/„beantragt" gegen das, was die Bank tatsächlich ausgezahlt hat, mit Fortschrittsbalken pro Abruf. Dazu eine **Gewerke-Auslastung** (geplant vs. in Rechnung gestellt vs. bezahlt je Gewerk) und die **laufenden Kosten pro Monat** als Balkengrafik.

## [1.52.3] – 2026-10-10

### Neu
- **Per Siri zur Einkaufsliste hinzufügen** (Profil → Mobile App): Anleitung und ein per Knopfdruck erzeugter Zugangs-Token für einen iOS-Kurzbefehl, der Diktiertes an die Einkaufsliste schickt – auch freihändig über „Hey Siri". Mehrere Artikel auf einmal funktionieren ebenfalls, z. B. „2 Liter Milch, Butter und 6 Eier"; eine führende Menge je Artikel wird erkannt und doppelte Einträge werden wie beim manuellen Hinzufügen zusammengefasst. Neuer API-Endpunkt `POST /api/v1/shopping/quick`.

## [1.52.2] – 2026-10-10

### Behoben
- Einkaufsliste: Der Barcode-Scanner zeigte auf dem iPhone nur ein schwarzes Bild. Die Kamera wird jetzt erst gestartet, nachdem das Scanner-Fenster sichtbar ist (iOS zeigte sonst ein eingefrorenes Standbild). Zusätzlich `autoplay`/`webkit-playsinline` gesetzt.

## [1.52.1] – 2026-10-10

### Behoben
- Rezepte-Import (und Portfolio-Altdaten-Import) aus der Admin-Seite schlug mit „Access denied … (using password: NO)" fehl, obwohl die Zugangsdaten unter Einstellungen hinterlegt waren. Ursache: Der Hintergrund-Job eines langlaufenden Queue-Workers nutzte die Konfiguration vom Start-Zeitpunkt. Der Job wendet die gespeicherten Einstellungen jetzt vor jedem Lauf frisch an und baut die Alt-Datenbankverbindungen neu auf.

## [1.52.0] – 2026-10-06

### Neu
- **Bank verbinden ohne FinTS** (Portfolio → Banking): Konten lassen sich jetzt zusätzlich über die offizielle **PSD2-Schnittstelle** (GoCardless Bank Account Data) verbinden – auch für Banken, die FinTS abgeschaltet haben. Bank suchen, einmal bei der Bank bestätigen, danach landen **Salden und Umsätze automatisch in den Finanzen** (täglicher Abruf; manuell per „Jetzt abrufen"). Die 90-Tage-Zustimmung wird überwacht; läuft sie ab, kommt eine Erinnerung zum Neu-Verbinden.
- Hinweis: PSD2 deckt **Zahlungskonten** ab (Giro/Karte), **keine Wertpapierdepots** – Depots laufen weiter über FinTS. Die Funktion erscheint nur, wenn die GoCardless-Zugangsdaten als Umgebungs-Secrets hinterlegt sind.

## [1.51.0] – 2026-10-06

### Neu
- **Meilenstein-Planung mit ausführlichen Texten und Bildern** (Administration → Roadmap): Jeder Meilenstein hat jetzt neben der Kurzbeschreibung ein Feld für eine **ausführliche Erklärung** (Hintergrund, Anforderungen, Akzeptanzkriterien, offene Fragen) und kann **Bilder** (Mockups, Screenshots, Skizzen) mit Bildunterschrift bekommen. Beides erscheint auf der Roadmap-Seite und wird **beim Export für Claude mitgenommen**: Hat ein Meilenstein Bilder, ist der Download ein **ZIP**, das das Markdown (inkl. ausführlicher Texte und Bildverweise) zusammen mit den Bildern bündelt.

## [1.50.0] – 2026-10-06

### Neu
- **Gewinn-Alarme per Knopfdruck**: Beim Bearbeiten einer Portfolio-Position richtet ein Button auf einen Schlag Benachrichtigungen bei **+5 %, +10 %, +20 % und +30 %** über deinem durchschnittlichen Kaufpreis ein. Die Zielkurse werden automatisch berechnet und angezeigt; wird ein Kurs erreicht, kommt eine Push-Benachrichtigung (und per Pushover, falls eingerichtet). Bereits eingerichtete Stufen bleiben erhalten, ein zweiter Klick legt nichts doppelt an. Die Alarme erscheinen mit „📈 +X %"-Kennzeichnung unter Portfolio → Alarme.

## [1.49.2] – 2026-10-06

### Behoben
- Rezept-Detailseite: Das „⋯"-Menü öffnete am Smartphone an einer ungünstigen Stelle (zu weit am Rand). Die Aktionsleiste ist auf kleinen Displays jetzt rechtsbündig, der „⋯"-Button sitzt rechts und das Menü klappt vollständig im sichtbaren Bereich auf.

## [1.49.1] – 2026-10-06

### Behoben
- Rezept-Detailseite: Das „⋯"-Menü wurde am Smartphone von der abgerundeten Karte abgeschnitten und war nicht sichtbar. Das Menü klappt jetzt vollständig auf.

## [1.49.0] – 2026-10-06

### Neu
- Rezepte **mehrfach auswählen**: In der Rezeptliste (Karten, Liste, Tabelle) lassen sich mehrere Rezepte antippen; eine schwebende Leiste macht daraus gezielt ein **Kochbuch (PDF)** oder einen **ZIP-Export** – genau die ausgewählten, unabhängig vom Filter.
- **Wochenplan als PDF**: Der Essensplan einer Woche lässt sich als übersichtliches PDF herunterladen (Wochenplan → „Woche als PDF").

## [1.48.0] – 2026-10-06

### Neu
- Rezepte aus Dateien importieren – ohne KI: schema.org-Rezept-JSON (eigener Export, Mealie u. v. a.), eine Liste mehrerer Rezepte oder ein **Paprika-Archiv** (`.paprikarecipes`). Eine Datei öffnet das Rezept zur Kontrolle, mehrere werden auf einmal importiert (Rezepte → Import → „Rezept-Datei").
- Sammel-Export: Alle Rezepte des aktuellen Filters als **ZIP** (ein schema.org-JSON je Rezept inkl. Foto) – ideal für Backup oder Umzug in eine andere App (Rezepte-Liste → „Als ZIP exportieren").

## [1.47.0] – 2026-10-05

### Neu
- Rezepte teilen & mitnehmen: Jedes Rezept lässt sich als **Rezept-Datei (JSON im schema.org-Standard)** oder als **Text (Markdown)** exportieren (Rezept → ⋯ → Exportieren) – so wandert es in andere Koch-Apps oder in eine Nachricht.
- Geteilte Rezeptseiten enthalten jetzt strukturierte schema.org-Daten (JSON-LD). Dadurch erkennt Google das Rezept und andere Rezept-Apps können es direkt importieren.

### Verbessert
- Geteilte Rezeptseite neu gestaltet (einfacher bedienbar beim Mitkochen): Zutaten und Schritte lassen sich per Tippen abhaken (bleibt auf dem Gerät gespeichert), eine schwebende Kopfleiste mit „Drucken", sauberes Druck-Layout, größere Tippflächen mit sofortigem Feedback und bessere Lesbarkeit.
- Rezept-Menü (⋯) aufgeräumt: Export-Aktionen gruppiert, destruktive Aktionen abgesetzt, mit ruhiger Einblend-Animation.

## [1.46.0] – 2026-10-05

### Neu
- Datenschutz: KI-Anbieter wählbar (Admin → Server-Einstellungen → KI). „Anthropic API (USA)" wie bisher oder „AWS Bedrock" – damit läuft Claude in einer AWS-Region deiner Wahl (z. B. Frankfurt), sodass die Daten in der EU bleiben. Umschaltbar ohne Code-Änderung; AWS-Zugangsdaten nur nötig, wenn der Server keine eigenen hat.

## [1.45.0] – 2026-10-05

### Verbessert
- Immobilien-Wirtschaftlichkeit professioneller bewertet: Das Urteil richtet sich jetzt nach der Gesamtrendite (IRR inkl. Tilgung, Steuer, Wertzuwachs) statt allein nach dem Cashflow. Ein negativer Cashflow wird als Zuzahlung erklärt, deren Tilgungsanteil ins eigene Vermögen fließt.
- Neue Kennzahlen: operativer Cashflow (deckt die Miete Kosten und Zinsen?), Rendite pro Jahr (IRR) und der Tilgungsanteil der monatlichen Rate.

## [1.44.0] – 2026-10-05

### Neu
- Immobilien-Wirtschaftlichkeit als Komplettbild: Verkaufsszenario am Ende der Haltedauer (Verkaufspreis, Verkaufskosten, Restschuld, Spekulationssteuer bei Verkauf innerhalb von zehn Jahren, Netto-Verkaufserlös), Gesamtrendite inkl. interner Zinsfuß (IRR) und Vergleich mit einer Alternativanlage.
- Förderungen fließen in die Kalkulation ein: einmaliger Zuschuss senkt den Kapitalbedarf, ein günstiger Förderkredit (z. B. KfW) wird mit dem Bankdarlehen zu einem Mischzins verrechnet.
- Detaillierte Renovierungskalkulation: Einzelposten (Dach, Heizung, Bad …) werden zur Renovierungssumme addiert und mit der Berechnung gespeichert.
- Kauf-Checkliste „Vor dem Kauf: worauf achten“ (Lage, Gebäude, Unterlagen, Geld, Vertrag) direkt in der Wirtschaftlichkeitsprüfung.

## [1.43.0] – 2026-10-05

### Neu
- Support: Anfragen lassen sich direkt per E-Mail beantworten – die Antwort auf die Benachrichtigungs-Mail landet automatisch im Ticket (nur von der eigenen Adresse der anfragenden Person, ohne zitierten Verlauf, mit Anhängen nach Virenprüfung).
- Textbausteine für das Support-Team: wiederkehrende Antworten mit Platzhaltern ({name}, {number}, {subject}, {agent}) und optionalem Folgestatus, im Ticket per Auswahl einfügbar.
- Admin-Übersicht: Konten und Aktivität (7/30 Tage), Speicher pro Haushalt, Support-Warteschlange und Fehlertrend der letzten 14 Tage auf einen Blick.

## [1.42.0] – 2026-10-05

### Neu
- „Module & Abo“ (Benutzermenü): zeigt für jeden lizenzpflichtigen Bereich den Status (Test, Lizenz, freigegeben bis, gesperrt) und den Preis. Inhaber/innen starten einen kostenlosen Testzeitraum einmal pro Haushalt; alle anderen fragen eine Lizenz an – die Anfrage landet als Ticket im Support.
- Admin → Module: Testtage und Preistext je lizenzpflichtigem Modul einstellbar.

## [1.41.0] – 2026-10-05

### Verbessert
- Rechteverwaltung lückenlos: Gesperrte oder nicht lizenzierte Bereiche tauchen auch nicht mehr in der Suche, im Kalender, in den Kacheln der Übersicht und in der App (API) auf.

## [1.40.1] – 2026-10-05

### Behoben
- „Log-Dateien: Für die App nicht beschreibbar: laravel.log“: Web-App und Hintergrundprozesse (Scheduler, Queue) laufen auf dem Server unter verschiedenen Benutzern und sperrten sich gegenseitig aus derselben Datei aus. Hintergrundprozesse schreiben jetzt in eine eigene `laravel-cli.log`; die Systemprüfung bewertet nur die eigene Datei und verschiebt eine gesperrte sofort zur Seite.

## [1.40.0] – 2026-10-05

### Neu
- Roadmap: Punkte (Aufgaben, Feature-Wünsche, Bugs) direkt in einem Meilenstein oder im Backlog anlegen – zusätzlich zu den Bugs und Wünschen aus dem Support.
- Export für Claude: die ganze Roadmap oder ein einzelner Meilenstein als Markdown zum Kopieren oder als .md-Datei – mit Beschreibungen, technischem Kontext (Seite, Version, Browser) und internen Notizen, nach Priorität sortiert. Namen, E-Mail-Adressen und Links mit Tokens der Anfragenden sind nie enthalten.

### Behoben
- Fehlermeldung „Scheduled command [] failed with exit code [1]“: Der minütliche Scheduler-Herzschlag galt als fehlgeschlagen, wenn der Datenbank-Cache beim Schreiben keine Zeile änderte. Geplante Aufgaben werten Rückgabewerte nicht mehr als Fehler.

## [1.39.0] – 2026-10-05

### Neu
- Listen einfügen: In Seiten und Aufgaben-Notizen fügt „/“ → „Liste einfügen“ (oder der Link „📋 Liste einfügen“ über dem Editor) Packlisten, Checklisten, eigene Vorlagen und Einkaufslisten als abhakbare Checkliste ein – auch ohne Reise. Einkaufslisten lassen sich zusätzlich live einbetten und zeigen dann immer die aktuellen offenen Einträge.
- Aufgaben: „Liste als Unteraufgaben einfügen“ übernimmt eine Pack-, Check- oder Einkaufsliste als Unteraufgaben (ohne Doppelte).

### Behoben
- Administration auf dem Handy: Das Bereichsmenü rutschte nach oben weg und ließ sich nicht bedienen. Auswahlblätter öffnen jetzt immer unten am Bildschirm.

## [1.38.0] – 2026-10-05

### Neu
- Hilfe & Support: Über „Hilfe & Support“ in der Seitenleiste schreiben Mitglieder Anfragen (Frage, Problem, Bug, Feature-Wunsch, Konto) mit Bereich, Dringlichkeit und bis zu drei Screenshots. Sie sehen den Verlauf, antworten, markieren als gelöst und bewerten die Hilfe; neue Antworten kommen per Push, Glocke und E-Mail.
- Administration › Support: Ticketverwaltung wie in einem Helpdesk – Ansichten (alle ungelösten, nicht zugewiesen, meine, neu, überfällig, wartend, Bugs, Feature-Wünsche, gelöst), Suche nach Betreff, #Nummer, Name oder E-Mail, Prioritätsfilter und Kennzahlen (offene Tickets, Ø erste Antwort, Zufriedenheit).
- Tickets bearbeiten: öffentliche Antworten und interne Notizen, „Senden als“ Status, Zuweisung, Priorität, Typ, Bereich, Tags und Meilenstein – jede Änderung steht im Verlauf. Zielzeiten für die erste Antwort je Priorität (4 h bis 72 h) mit Überfällig-Hinweis; gelöste Tickets schließen sich nach 7 Tagen.
- Administration › Roadmap: Meilensteine mit Version, Zieldatum, Status und Fortschritt; Bugs und Feature-Wünsche aus dem Support werden eingeplant, alles andere steht im Backlog. Interne Tickets für Ideen aus dem Team.
- Datenschutz: Anhänge sehen nur die anfragende Person und Administratoren; wird ein Konto gelöscht, gehen seine Anfragen samt Dateien mit.

## [1.37.1] – 2026-10-05

### Behoben
- Notizen in Aufgaben und Sammlungseinträgen: Beim Tippen im Editor (z. B. „/“ für eine Checkliste) erschien nach kurzer Pause „500 Server Error“. Das automatische Speichern ist nur noch auf Seiten aktiv, wo es hingehört; Einträge speichern weiter mit „Speichern“.

## [1.37.0] – 2026-10-05

### Neu
- Administration › Nutzer: alle Konten mit Haushalten und Rolle, letzter Anmeldung, zweitem Faktor und Registrierungsdatum, mit Suche. Eigener Reiter „Administratoren“; Administratorrechte vergeben oder entziehen nur nach erneuter Passworteingabe (nie für sich selbst).
- Rechteverwaltung: Jeder Bereich (Reisen, Gesundheit, Finanzen, Smart Home …) lässt sich pro Haushalt und pro Konto freigeben oder sperren, auf Wunsch bis zu einem Datum. Gesperrte Bereiche verschwinden aus dem Menü und sind nicht mehr aufrufbar; die Daten bleiben erhalten. Sperren gehen immer vor.
- Administration › Module: pro Bereich „Inklusive“ oder „Lizenzpflichtig“, mit Übersicht aller aktiven Freigaben, Sperren und Lizenzen. Das Datenmodell ist für ein späteres Lizenzsystem vorbereitet (Herkunft Administrator/Lizenz/Testzeitraum, Gültigkeitszeitraum, Referenz).
- Haushaltsseite: Vom Administrator gesperrte oder lizenzpflichtige Zusatzmodule sind gekennzeichnet.

## [1.36.2] – 2026-10-05

### Verbessert
- Untermenüs überall einheitlich: Finanzen, Karriere, Reisen, Notfallordner, Haus, Journal, Wissen, Lernen, Vorsorge, Kostenteilung, Fahrzeuge, Arbeit, Vermietung, Gesundheit, Smart Home, Business, Rezept-Import und Administration nutzen dieselbe Navigation – bis vier Bereiche als Segmentschalter, mehr als Blatt auf dem Handy bzw. gruppierte Leiste auf größeren Bildschirmen.
- Lange Bereichsnamen werden auf dem Handy sauber umbrochen statt abgeschnitten.

## [1.36.1] – 2026-10-05

### Verbessert
- Untermenüs (Portfolio, Business, Immobilien): Auf dem Handy öffnet der aktuelle Bereich ein Blatt mit allen Bereichen in Gruppen – kein seitliches Scrollen mehr. Auf größeren Bildschirmen sind alle Bereiche auf einen Blick sichtbar und nach Gruppen getrennt.
- Seitlich scrollende Leisten bleiben in sich, zeigen keinen Scrollbalken mehr und blenden an den Rändern aus.

### Behoben
- In der installierten App lud ein schräges Wischen am Seitenanfang (z. B. im Untermenü) die Seite neu: Nur ein klar senkrechtes Herunterziehen außerhalb seitlich scrollender Bereiche löst noch das Neuladen aus.

## [1.36.0] – 2026-10-05

### Neu
- Administration als eigener Bereich mit Reitern: System (Systemzustand, Status, Fehler, Hintergrundaufgaben), Haushalte, Servereinstellungen und Admin-Protokoll.
- Haushalte verwalten: neue Haushalte anlegen (mit bestehendem Konto als Inhaber/in oder per Einladungslink), umbenennen, Mitglieder hinzufügen, Rollen ändern und entfernen, Registrierungslinks erstellen.
- Datenschutzkonform: Admins sehen nur Namen, Mitglieder und Mengen – nie Inhalte. Exporte enthalten nur die gemeinsamen Daten (keine privaten Einträge, keine Zugangsdaten), sind mit AES-256 und eigenem Passwort verschlüsselt, und die Inhaber/innen bekommen einen Hinweis.
- Haushalt löschen: mit Namensbestätigung und erneuter Passworteingabe, inklusive aller Dateien; auf Wunsch auch die Konten von Mitgliedern, die danach zu keinem Haushalt mehr gehören.
- Admin-Protokoll: jede Aktion von Administrator:innen mit Zeit, Gerät und IP-Adresse.

### Verbessert
- Wer sich als Erste/r mit einem Einladungslink eines von der Administration angelegten Haushalts registriert, wird Inhaber/in.

## [1.35.2] – 2026-10-05

### Behoben
- Live-Verbindung zu Home Assistant: Eine halb geschlossene Verbindung kann den Prozess nicht mehr in eine Dauerschleife mit voller CPU-Last bringen – sie wird erkannt und neu aufgebaut, mit wachsender Wartezeit zwischen den Versuchen.

## [1.35.1] – 2026-10-05

### Behoben
- Eine Log-Datei, die von einem anderen Benutzer neu angelegt wurde (z. B. durch die Log-Rotation), ließ geplante Aufgaben abbrechen: Schreibfehler im Log brechen nichts mehr ab, der Wächter und der Deploy legen eine nicht beschreibbare Log-Datei beiseite, und der Systemzustand zeigt das Problem an.
- Lehnt Apify den Schlüssel ab (401/402/403), erscheint kein Fehler mehr alle sechs Stunden – Admins bekommen höchstens einmal am Tag den Hinweis, Schlüssel und Kontingent zu prüfen.

## [1.35.0] – 2026-10-05

### Neu
- Automationen per KI-Entwurf: einfach beschreiben („Wenn der Letzte geht, frag, ob alle Lichter ausgehen sollen“) – die KI füllt den Editor aus, du prüfst, testest und speicherst. Lässt sich unter Admin › KI abschalten.
- Neue Auslöser: Wetter heute (Regen, Höchst-/Tiefsttemperatur), Müllabfuhr morgen, Mail an die Haushaltsadresse (z. B. Paketankündigung), Fristen aus Sammlungen (z. B. Kündigungsfrist), Geburtstage, Mindesthaltbarkeit im Vorrat, Kontostand und „Gerät bleibt in einem Zustand“ (z. B. Tür 10 Minuten offen).
- Neue Aktionen: Einkaufsliste, Kalendereintrag, E-Mail an dich oder den Haushalt, Sprachausgabe auf einem Lautsprecher (TTS), Szenen-Schnappschuss (Lichter merken und wiederherstellen) und Webhook.
- ODER-Bedingungen: „Eines davon“ fasst mehrere Bedingungen zusammen.
- Platzhalter in Texten: {reason}, {automation}, {time}, {date}, {weekday}, {weather} und {state:sensor.…}.
- Probelauf im Editor: zeigt, was jetzt passieren würde – ohne etwas zu schalten oder zu senden.
- Verlauf aller Ausführungen mit Grund und geprüften Bedingungen.
- Pakete mit einem Klick: Urlaub, Morgen, Gute Nacht, Gäste, Energie sparen und Sicherheit; Automationen, die noch ein Gerät brauchen, starten pausiert.

## [1.34.0] – 2026-10-05

### Neu
- Smart Home live: Eine dauerhafte Verbindung zu Home Assistant (über das VPN oder die öffentliche Adresse) liefert jede Zustandsänderung sofort – Automationen reagieren in Sekunden statt Minuten; Bereiche aus Home Assistant werden automatisch übernommen.
- Verbindungswächter: Ist Home Assistant zweimal hintereinander nicht erreichbar, bekommen die Haushaltsbesitzer eine Push-Nachricht – und eine Entwarnung, sobald es wieder geht. Der Systemzustand zeigt zusätzlich, ob das VPN läuft.
- Automationen fragen per Push nach: Aktion „Per Push fragen“ mit zwei Knöpfen direkt in der Benachrichtigung (z. B. „Ausschalten“ / „Anlassen“); die folgenden Aktionen laufen erst nach „Ja“. Ohne Knöpfe auf dem Handy öffnet sich eine Seite zum Antworten. Neue Vorlage: „Alle sind weg → fragen, ob das Licht ausgehen soll“.
- Dashboards: neue Karten für Kamera (Live-Bild), Wetter, „Heute“ und Szenen; Karten lassen sich an Bedingungen knüpfen („nur zeigen, wenn …“).
- Wandtablet-Ansicht: Dashboard im Vollbild mit Uhr, bleibt wach und dimmt nachts.
- Ein Dashboard lässt sich auf der Übersicht anzeigen („☆ Auf Übersicht zeigen“).
- App-Schnittstelle: Die App kann melden, ob man zu Hause oder unterwegs ist – zählt für Anwesenheits-Automationen mit.

## [1.33.0] – 2026-10-05

### Neu
- Übersicht › „Mein Tag“: alles mit Datum von heute aus allen Bereichen in einer Zeitleiste (Aufgaben, Termine, Fristen, Essen, Kalender-Abos), dazu „Als Nächstes in 20 Min.“, Wetter, überfällige und heute erledigte Aufgaben. Morgens „Dein Morgen“, abends „Dein Abend“ mit Vorschau auf morgen; Aufgaben direkt abhaken (mit Rückgängig).
- Ein Eingabefeld für alles („✨ Automatisch“ in der Schnellerfassung und in der Befehlsleiste): „Einkauf: Milch, Brot“ → Einkaufsliste, „50 € Tanken“ → Ausgabe in Finanzen, „Zahnarzt Do 10 Uhr“ → Termin, „Licht Wohnzimmer an“ → Gerät, „Urlaubsmodus an“ → Modus, alles andere → Inbox. Unter dem Feld steht vorab, was daraus wird; mit Rückgängig.
- Menü anpassen: Module anpinnen (oben im Menü), ausblenden (bleiben über die Suche erreichbar), „Oft genutzt“ lernt mit, Schnellstart-Vorlagen (Alles, Familie & Haushalt, Schwerpunkt Geld, Minimal) – auch als erster Schritt für neue Mitglieder.
- App-Schnittstelle: „Mein Tag“, Widgets (nächster Termin, offene Einkäufe, Energie, Wetter), das Eingabefeld für alles sowie Smart Home (Geräte, Modi, Dashboards, Energie; schalten mit Bestätigung für Schlösser).

### Verbessert
- Aufgaben verstehen kurze Wochentage („Do 10 Uhr“, „Fr.“).

## [1.32.0] – 2026-10-04

### Neu
- Admin › Systemzustand: Zeitplaner, Hintergrundaufgaben, Warteschlange, Speicherplatz, tägliche Sicherung, Kopie außerhalb des Servers und Wiederherstellungstest auf einen Blick.
- Wächter: alle zehn Minuten geprüft – Admins bekommen eine Push-Nachricht (und E-Mail), wenn etwas rot wird, und eine Entwarnung, wenn es wieder passt.
- Serverfehler kommen zusätzlich als Push aufs Handy (derselbe Fehler höchstens einmal pro Stunde).
- Wiederherstellungstest jede Nacht auf Sonntag: Die neueste Sicherung wird geprüft (Archiv, alle Tabellen mit allen Zeilen, alle Dateien) und in eine Testdatenbank eingespielt; jede Sicherung enthält dafür jetzt ein Inhaltsverzeichnis.
- Langsame Seiten: jeder Aufruf wird gemessen; die langsamsten Seiten der Woche und Aufrufe über einer Sekunde (mit Anzahl der Datenbankabfragen) stehen im Systemzustand.

## [1.31.0] – 2026-10-04

### Neu
- Smart Home › eigene Dashboards: beliebig viele Dashboards (gemeinsam oder „Nur für mich“) mit Name und Symbol, als eigene Reiter neben dem Überblick.
- Karten für Geräte, Überschriften und den Energiefluss; ein ganzer Bereich (z. B. Wohnzimmer) lässt sich mit einem Klick samt Überschrift hinzufügen.
- Pro Karte wählbar: Anzeigeart (Kachel, große Taste, großer Wert, Ring-Anzeige mit Min/Max, Regler, Verlaufsdiagramm über 6 Std. bis 7 Tage, kompakte Zeile mit Schalter), Größe (klein, breit, groß, ganze Breite) und ein eigener Titel.
- Karten per Drag & Drop anordnen; angeboten werden nur Anzeigearten, die zum Gerät passen.

## [1.30.1] – 2026-10-04

### Behoben
- VPN mit vollem Tunnel (AllowedIPs = 0.0.0.0/0, z. B. UniFi): Adressen im privaten Heimnetz (192.168.x.x, 10.x.x.x, 172.16–31.x.x) gelten jetzt als über das VPN erreichbar – Home Assistant, evcc und NAS lassen sich damit eintragen.
- Die Meldung „Diese Adresse ist nicht erlaubt“ sagt jetzt, wo das Heimnetz eingetragen wird.

## [1.30.0] – 2026-10-04

### Neu
- Smart Home › Energie: PV-Ertrag, Verbrauch, Netzbezug, Einspeisung und Laden heute mit Tageskurve, letzte 30 Tage mit Autarkie – aufgezeichnet alle fünf Minuten aus evcc.
- Übersicht: Kacheln „Energie heute“ und „Lieblingsgeräte“ (mit ★ markierte Geräte direkt schalten); Energie auch im Morgen-Briefing und im Wochenrückblick.
- Zählerstände aus Home-Assistant-Sensoren landen jede Nacht automatisch unter „Zuhause › Verbrauch“; das tägliche Laden in evcc wird mit kWh und Kosten (Strompreis des Stromzählers) im Fahrtenbuch des zugeordneten Autos eingetragen.
- Regler auf den Gerätekacheln: Helligkeit, Solltemperatur der Heizung, Position der Rollläden.
- Automationen – neue Auslöser: Sonnenaufgang/-untergang (mit Versatz), Termin beginnt bald, Aufgabe wird fällig, Budget erreicht, Kommen und Gehen (Personen aus Home Assistant); neue Bedingungen: draußen dunkel/hell, wer zu Hause ist; neue Aktionen: Warten (Minuten), evcc-Ladeplan „bis Uhrzeit auf X %“; evcc-Werte je Ladepunkt; weitere Vorlagen.
- Befehlsleiste: Automationen ausführen, Modi umschalten und Geräte schalten.

### Sicherheit
- Schlösser, Tore, Ventile und Alarmanlagen werden nur nach einer Rückfrage geschaltet und im Sicherheitsprotokoll vermerkt.
- Haushalt: pro Mitglied einstellbar, ob es Smart-Home-Geräte schalten oder nur ansehen darf.
- Geänderte Werte aktualisieren offene Smart-Home-Seiten und die Übersicht live.

## [1.29.0] – 2026-10-04

### Neu
- Smart Home (neues Modul unter „Zuhause & Familie“): Home Assistant und evcc verbinden – im Heimnetz über das VPN, mit Nabu Casa bzw. externer Adresse als Rückfall, wenn das VPN nicht steht.
  - Geräte aus Home Assistant auswählen, nach Räumen ordnen, Werte sehen und Licht, Schalter, Szenen und Skripte per Tippen schalten.
  - evcc: Energiefluss (PV, Verbrauch, Netz/Einspeisung, Akku), Ladepunkte mit Fahrzeug und Ladestand, Lademodus (Aus/Schnell/Min+PV/Nur PV) und Ladelimit umschalten.
  - Home Assistant kann Änderungen sofort per Webhook melden; sonst werden die Werte jede Minute abgefragt.
- Automationen für das ganze Tool: „Wenn … nur wenn … dann …“.
  - Auslöser: Kalendereintrag mit Stichwort (z. B. „Urlaub“), Reisen, Urlaub aus der Arbeitszeit, Modi, Uhrzeit, Werte aus Home Assistant und evcc oder nur von Hand.
  - Bedingungen: Modus an/aus, Zeitfenster, Wochentage, Kalendereintrag heute, Werte aus Home Assistant.
  - Aktionen: Home-Assistant-Dienste, Anwesenheitssimulation mit Lichtern, Lademodus und Ladelimit in evcc, Modus schalten, Benachrichtigung, Aufgabe anlegen.
  - Modi für den Haushalt (Urlaubsmodus, Niemand zu Hause, Gäste, Nacht) – von Hand oder per Automation geschaltet.
  - Vorlagen, z. B. „Urlaub im Kalender → Urlaubsmodus → abends Anwesenheit simulieren“, Protokoll jeder Ausführung und „Jetzt ausführen“.

## [1.28.3] – 2026-10-03

### Behoben
- Rezepte › Instagram-Import wie in der RezepteApp: der Beitrag wird wie auf dem iPhone gelesen (Beschreibung und Foto, auch gekürzte Texte), das Foto wird mit passendem Referer geladen.
- Neues Feld „Beitragstext (optional)“ beim Link-Import: eingefügter Text hat Vorrang, damit die Mengen vollständig sind.
- Gibt Instagram nur das Foto heraus, öffnet sich das Formular trotzdem mit dem Foto und einem Hinweis.

## [1.28.2] – 2026-10-03

### Behoben
- Rezepte: Import per Link funktioniert wieder mit Instagram-Beiträgen und Reels – der Beitragstext wird gelesen (Einbettung, Link-Vorschau oder – falls eingerichtet – Apify) und von der KI in ein Rezept mit Foto umgewandelt. Gibt Instagram den Text nicht heraus, steht ein klarer Hinweis da.

## [1.28.1] – 2026-10-03

### Behoben
- VPN (WireGuard): eine FRITZ!Box-Konfiguration mit Suchdomain bei „DNS“ (z. B. „192.168.178.1, fritz.box“) bringt wireproxy nicht mehr sofort zum Abbruch; die Verbindung bekommt beim Start bis zu 10 Sekunden Zeit, und statt „wireproxy hat sich sofort beendet“ steht der Grund da (Exit-Code und Ergebnis der Konfigurationsprüfung).
- VPN-Verbindungstest: läuft wireproxy nicht, nennt der Test den Grund aus dem VPN-Status statt nur „Failed to connect to 127.0.0.1“.

## [1.28.0] – 2026-10-03

### Neu
- Push-Benachrichtigungen bringen ihren Text jetzt verschlüsselt mit (Web-Push-Standard RFC 8291) – sie erscheinen auf dem iPhone auch dann vollständig, wenn die App gerade nicht angemeldet ist.
- Erinnerungen (Aufgaben mit Uhrzeit, Medikamente, Gewohnheiten) gehen mit hoher Priorität raus und werden sofort angezeigt.
- Profil › Push: Diagnose je Gerät – über welchen Dienst (z. B. Apple) es läuft, ob der Text verschlüsselt mitkommt, wann zuletzt zugestellt wurde und der letzte Fehler; Geräte lassen sich entfernen. Abgelaufene Anmeldungen werden automatisch gelöscht.
- Optional: alle Benachrichtigungen zusätzlich über Pushover (Schlüssel aus den Portfolio-Einstellungen), dringende mit hoher Priorität.

### Behoben
- „Angemeldet bleiben“ funktioniert wieder: Geräte, die mit „Angemeldet bleiben“ angemeldet sind, werden nicht mehr nach 30 Minuten Inaktivität abgemeldet.
- Nach dem Abmelden (und nach dem Löschen des Kontos) landest du wieder auf der Anmeldeseite von E11LifeOS statt auf der Plesk-Seite von zimmimail.de.

## [1.27.0] – 2026-10-03

### Neu
- Tagebuch & Gewohnheiten (unter „Alltag“ › Routinen & Tagebuch, nur für dich sichtbar):
  - Gewohnheiten abhaken oder zählen (z. B. 8 Gläser Wasser) – täglich, an bestimmten Wochentagen oder x-mal pro Woche, mit Push-Erinnerung zur Uhrzeit, solange sie noch offen ist.
  - Serie, beste Serie, Erfolgsquote und Gewohnheitsstärke (ein verpasster Tag kostet nur ein wenig) sowie eine Jahresansicht.
  - Tagebuch pro Tag: Stimmung, Aktivitäten, Fragen für morgens und abends, Notizen und Fotos – Texte verschlüsselt.
  - „Der Tag in E11LifeOS“ mit Terminen, erledigten Aufgaben und Reisen und „An diesem Tag“ aus früheren Jahren.
  - Auswertung: Stimmung der letzten 90 Tage, welche Aktivitäten und Gewohnheiten mit guter Stimmung zusammenhängen.
- Übersicht: Kachel „Gewohnheiten heute“ zum Abhaken; der Wochenrückblick zeigt Gewohnheiten und Stimmung.

## [1.26.0] – 2026-10-03

### Neu
- Aktien: Punktesystem wie im „Aktien- und Börsenführerschein“ – 0–3 Punkte je Bewertungsfaktor, doppelte Gewichtung für KGV, Börsensegment, 52-Wochen-Hoch/Tief, Portfoliostreuung, Eigenkapital/Schulden, KBV, Dividende, Umsatz und Ertrag, Nachhaltigkeit, Value, Growth und Technische Analyse, einfache für Geschäftsmodell, Marktstellung, Internationalität, Bekanntheitsgrad, Nachrichten, Analysten und Handelbarkeit – mit Zwischensummen und Endergebnis.
- Kennzahlen werden automatisch bewertet; Geschäftsmodell, Ruf & Co. bewertest du selbst per Tippen und kannst jede Punktzahl überstimmen.
- Portfolio-Einstellungen: eigene Gewichtung je Faktor (aus, ×1, ×2, ×3) – auch als „kreative Variante“ mit dreifacher Gewichtung wie im Buch.

## [1.25.1] – 2026-10-03

### Behoben
- Portfolio: „Zur Watchlist“ funktioniert wieder bei Empfehlungen, Entdecken und Instagram.
- Positionen: beim Anlegen lassen sich Kaufgebühren angeben – sie fließen in den durchschnittlichen Kaufkurs ein.
- Handy: Seiten werden nicht mehr breiter als der Bildschirm (iOS zoomte z. B. bei Vertragskosten heraus) – lange Auswahlfelder und Tippflächen am Rand bleiben im Bildschirm; die Vertragstabelle zeigt Anbieter und Kündigungsdatum unter dem Namen.
- Finanzen › Budgets: der Kategoriename bleibt lesbar, wenn ein Budget gesetzt ist.
- Listen: „Zurück“ (z. B. „← Alle Rezepte“) führt an dieselbe Stelle der Liste zurück, mit den gewählten Filtern.
- Hinweis „Neu“ an der Versionsnummer erscheint wieder nach einem Update.

## [1.25.0] – 2026-10-03

### Neu
- Reisen: aufklappbare „Tipps für …“ in der Übersicht – kurze Einführung aus Wikipedia, sehenswerte Orte und Restaurants & Cafés, mit einem Tipp direkt als Idee in den Plan.
- Reisen: Plan nach Kategorie anzeigen (z. B. alle geplanten und möglichen Restaurants) und Orte als besucht abhaken – auch Ideen ohne Tag.
- Reisekarte: „Orte in der Nähe“ lassen sich nach Art (Sehenswürdigkeiten, Essen & Trinken, Aktivitäten, Einkaufen …) ein- und ausblenden und direkt auf der Karte auswählen.

### Sicherheit
- Oberfläche auf Tailwind CSS 4 umgestellt – damit ist eine Sicherheitslücke in den Build-Werkzeugen von Tailwind 3 behoben. Das Aussehen bleibt gleich.

## [1.24.0] – 2026-10-02

### Neu
- Portfolio-Einstellungen: Abschnitt „Automatische Abläufe“ zeigt, wann Kurse, Kursalarme, Sparpläne, Markt-Scan mit Kennzahlen, News und Instagram automatisch laufen.

### Verbessert
- Insiderbarometer: „Weitere Aktien im Markt“ zeigt jetzt Aktien aus dem Markt-Scan, die nicht in deinem Depot oder auf der Watchlist sind – mit Knopf zum Nachladen weiterer Insidergeschäfte.

## [1.23.0] – 2026-10-02

### Neu
- Vertragskosten: neuen Vertrag direkt anlegen (Liste wählbar, optional mit Zahlung aus Finanzen) und unter „Alle weiteren Zahlungen“ jede Abbuchung als Vertrag anlegen oder mit einem verknüpfen – auch einmalige und jährliche.

## [1.22.1] – 2026-10-01

### Verbessert
- Vorsorgecheck: Bei Versicherungen lässt sich jetzt jede Abbuchung aus Finanzen auswählen – nicht nur erkannte regelmäßige Zahlungen. So passen auch Jahresbeiträge, die bisher nur einmal abgebucht wurden.

## [1.22.0] – 2026-10-01

### Neu
- Portfolio: neue Seite „Marktanalyse“ von oben nach unten wie im „Aktien- und Börsenführerschein“ – Globalanalyse (Indizes, Zinsen, VIX, Währung, Rohstoffe) mit Börsenampel, Branchenanalyse (Branchen-ETFs im Vergleich zum S&P 500) und das Punktesystem für deine Aktien.
- Aktien: Punktesystem (0–2 Punkte je Kriterium für Bewertung, Rentabilität, Wachstum, Verschuldung, Dividende, Chart, Branche und Markt) mit Einschätzung auf jeder Aktienseite.

## [1.21.0] – 2026-10-01

### Neu
- Aktien: weitere Kennzahlen – EBIT, EBITDA, KCV (Kurs-Cashflow-Verhältnis), EV/EBITDA, Free-Cashflow-Rendite – mit Einordnung und Verlauf über die Zeit.
- Aktien: Chartanalyse mit 200-Tage-Linie im Chart, Trend, Golden/Death Cross, RSI, Momentum, 52-Wochen-Spanne, Unterstützung/Widerstand und Volatilität.
- Aktien: eigene Notizen und Hinweise zu jeder Aktie im Depot oder auf der Watchlist.

## [1.20.0] – 2026-10-01

### Neu
- Karriere (unter „Zuhause & Familie“): Werdegang mit Jobs, Schule & Studium, Schulungen und Meilensteinen; Schulungen mit Zertifikat (paperless oder Upload) und Ablaufdatum-Hinweis; Arbeitsverträge mit Gehalt, Kündigungsfrist, Urlaub und Unterlagen; Lebenslauf mit PDF; Bewerbungen mit Status und Vorschlägen aus der Jobbörse der Bundesagentur für Arbeit sowie Suchlinks zu StepStone, Indeed, LinkedIn und XING. Nur für dich sichtbar.

## [1.19.0] – 2026-10-01

### Neu
- Cashflow-Analyse: „Werte aus Finanzen“ – pro Finanzkategorie festlegen, wie sie zählt (Gehalt, Kapitaleinkommen, passives oder sonstiges Einkommen, Ausgabe, Erstattung, nicht berücksichtigen). Auch mit „nur eigene Einträge“ lassen sich einzelne Kategorien dazunehmen.

## [1.18.0] – 2026-10-01

### Neu
- Finanzen: Buchungen nach „mit Beleg“ / „ohne Beleg“ filtern (z. B. Gehaltsabrechnungen für die Steuer finden), Anzahl der Belege direkt an der Buchung.
- Finanzen: Rechnung aus paperless an der Buchung „bezahlt markieren“ (Tag „Bezahlt“ und Notiz mit der Buchung) oder ohne Rechnung einen Buchungsbeleg nach paperless schicken. Die paperless-Suche startet mit dem Empfänger.

## [1.17.0] – 2026-10-01

### Neu
- Packlisten: gemeinsame Liste für alle und eine persönliche Liste pro Person, die nur sie selbst sieht – beide aus Vorlagen befüllbar.
- Eigene Vorlagen: eine Packliste als Vorlage speichern (auch nur für dich) und sie für Reisen, Aufgaben (Checkliste) und neue Seiten nutzen.

## [1.16.0] – 2026-10-01

### Neu
- Reisen: Kommentare und Vorschläge zum Reiseplan – auch über den Reiseordner und die persönlichen Teilnehmer-Links. Vorschläge werden im Tab „Plan“ freigegeben (als Idee oder an einem Tag) oder abgelehnt; die Organisatoren werden benachrichtigt.

## [1.15.0] – 2026-10-01

### Neu
- Reiseordner: zeigt jetzt auch den Tagesplan, weitere Ideen, ausgewählte Seiten mit Infos und Links – einstellbar unter „Gruppe & Reiseordner“, Notizen nur auf Wunsch.

## [1.14.0] – 2026-10-01

### Neu
- Reisen: Tab „Entdecken“ mit Kategorien (Sehenswürdigkeiten, Museen, Restaurants, Cafés, Bars, Natur, Aktivitäten, Shopping), Bildern, Links zu Speisekarte, Fotos und Website.
- Reisen: Orte als besucht abhaken – sie verschwinden aus der Liste und lassen sich wieder einblenden; Orte direkt einem Tag zuplanen.

## [1.13.0] – 2026-10-01

### Neu
- Versionsnummer mit Build in Staging und Live sowie diese Seite „Neuigkeiten“ mit allen Änderungen.

## [1.12.0] – 2026-10-01

### Neu
- Vorsorgecheck: Versicherungen (z. B. Berufsunfähigkeit) direkt anlegen und mit ihrer Abbuchung aus Finanzen verknüpfen.
- Vorsorgecheck: falsch erkannte Verträge ablehnen, nicht erkannte Versicherungen selbst zuordnen, Versicherungsbeiträge ohne Vertrag anlegen oder verknüpfen.
- Vertragskosten: Zahlungen ohne Vertrag mit einem bestehenden Vertrag verknüpfen.
- Neues App-Icon und Logo.

### Behoben
- Live-Updates (Reverb) auf Live: die App sendet jetzt an den Port, mit dem Reverb gestartet wird.

## [1.11.0] – 2026-10-01

### Neu
- Seiten-Checklisten: Enddatum mit `//15.10.`, Verantwortliche mit `@Name`, Punkt als Aufgabe anlegen und verlinken.
- Vorräte: Lebensmittel und Verbrauchsartikel mit Mindestbestand, Haltbarkeit und Einkaufsliste.
- Portfolio: Insiderbarometer, Analysten, Umsatz und Gewinn, Pläne aus den News, Positions-Check.
- Mail-Eingang: eigener IMAP-Abruf, Einrichtung auf der Admin-Seite.

### Verbessert
- Dark Mode: Auswahl- und Formularfelder im ganzen Tool lesbar.
- Reisen: Ortsnamen in der Sprache des Tools.

### Behoben
- Seiten: abgehakte Punkte auch in der Leseansicht durchgestrichen.
- Reisen: Verschieben der Zeile „Noch nichts geplant“ führte zu einer Fehlerseite.

## [1.10.0] – 2026-09-30

### Neu
- Mail-Eingang pro Haushalt mit eigener Adresse: Buchungen zur Reise, Anhänge nach paperless, Rest in die Inbox.
- Aufgaben-Kanban, Aufgaben aus Mails, Seiten-Versionen und Vorlagengalerie, Suche inklusive OCR, gebündelte Benachrichtigungen, neu gegliedertes Menü.
- Garantien, Budget-Töpfe, Impfpass und Arzttermine, Geschenkideen.
- Reisen: Buchungen per Mail, Wetter pro Tag, Fremdwährung, offline verfügbar, PDF- und Kalender-Export.
- Rezepte: lange nicht gekocht, Reste, Kochbücher, Nährwerte pro Tag, Wochenplan per Drag & Drop.

## [1.9.0] – 2026-09

### Neu
- Reiseplanung mit Tagesplan, interaktiver Karte, Tagesrouten mit Wegzeiten und vorgeladenen Orten.
- PDF-Export im neuen Design mit einfachem Vorlagen-Editor.
- Rezepte: Einkaufsliste mit zusammengefassten Einheiten, Vorrat abziehen, Haltbarkeit.

## [1.8.0] – 2026-09

### Neu
- Kostenteilung, Wunschliste mit Leistbarkeits-Check, Orte & Merkliste, Arbeitszeit & Urlaub, Gruppenreisen mit geschütztem Reiseordner.
- Immobilien-Wirtschaftlichkeit, Portfolio-Wissen, persönliche Cashflow- und Spartipps, Erkenntnisse.
- NAS-Zugriff über VPN, Google Drive und iCloud, Spaces für Seiten, Gruppen zum Teilen über Haushalte hinweg.

### Sicherheit
- Login-Benachrichtigung, Sitzungen, Sicherheitsprotokoll, Inaktivitäts-Sperre, Passkeys, Virenscan, strengere Content-Security-Policy.

## [1.7.0] – 2026-08

### Neu
- Notfallordner, Fahrzeuge, Zuhause (Wartung & Verbrauch), Gesundheit & Familie, Menschen & Anlässe.
- Versicherungs- und Rentencheck, Cashflow-Analyse nach „Rich Dad Poor Dad“, Wissensbereich.
- Banking: Kontostand-Prognose, Abos mit Verträgen abgleichen, Benachrichtigungen.
- Reisen und Taschengeld & Kinder-Aufgaben.

## [1.6.0] – 2026-08

### Neu
- Einkaufslisten mit Läden und Gängen, globaler Kalender, Benachrichtigungscenter, Nettovermögen.
- Vermietung, Immobilien, Angebotsvergleiche, KI-Assistent mit Aktionen.

## [1.5.0] – 2026-07

### Neu
- Portfolio mit Kursdaten, Depots, Broker-Import, Analyse, Empfehlungen, Bank-Sync (FinTS) und Instagram-Analyse.
- Business: Angebote, Rechnungen, Mahnwesen, Zeiterfassung, XRechnung, USt-Voranmeldung.

## [1.0.0] – 2026-06

### Neu
- Second Brain für Haushalte: Seiten, Aufgaben, Inbox, Sammlungen, Rezepte, Finanzen, Kalender-Abo, Offline-Erfassung, Web-Push und automatische Backups.
