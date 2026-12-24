<?php

/*
 * The subsidised pension depot (Altersvorsorgedepot) explained. German law, state of December 2026;
 * figures that are used for calculations live in App\Support\Retirement\PensionDepot.
 */

return [
    'as_of' => '24.12.2026',

    'how' => [
        ['title' => 'Was ist das?', 'text' => 'Ein staatlich gefördertes Depot für die private Rente. Du sparst in Fonds und ETFs, ohne Pflicht zur Beitragsgarantie. Für neue Verträge ab 2027 löst es Riester ab.'],
        ['title' => 'Wer bekommt die Förderung?', 'text' => 'Vor allem alle, die in die gesetzliche Rente einzahlen, dazu Beamte und – neu – auch Selbstständige. Ehepartner ohne eigenen Anspruch können über den anderen gefördert werden, dann mit kleinerer Grundzulage (Quellen nennen höchstens 175 € im Jahr).'],
        ['title' => 'Was zahlt der Staat?', 'text' => '50 % auf die ersten 360 € im Jahr und 25 % auf alles bis 1.800 €, zusammen höchstens 540 €. Je Kind kommen bis zu 300 € dazu (1 € je eingezahltem Euro). Wer unter 25 startet, bekommt einmalig 200 €. Mindestens 120 € im Jahr musst du selbst einzahlen.'],
        ['title' => 'Was bringt die Steuererklärung?', 'text' => 'Das Finanzamt prüft automatisch, ob der Abzug deiner Beiträge und der Grundzulage als Sonderausgaben mehr bringt als die Zulagen. Die Differenz bekommst du als Erstattung. Das lohnt sich vor allem bei höherem Einkommen.'],
        ['title' => 'Wie wird besteuert?', 'text' => 'In der Sparphase fällt keine Abgeltungsteuer an, auch nicht beim Umschichten. Dafür versteuerst du die Auszahlungen im Alter voll mit deinem dann meist niedrigeren Steuersatz.'],
        ['title' => 'Worin darf ich anlegen?', 'text' => 'In breit gestreute Fonds und ETFs, dazu bestimmte Anleihen und Geldmarktfonds. Einzelne Aktien, Zertifikate, Hebelprodukte und Kryptowährungen sind nach übereinstimmenden Berichten ausgeschlossen. Wer Sicherheit will, kann stattdessen ein Produkt mit 80 % oder 100 % Garantie wählen.'],
    ],

    'costs' => [
        ['title' => 'Standarddepot', 'text' => 'Jeder Anbieter eines Altersvorsorgedepots braucht eine einfache Standardlösung. Deren Effektivkosten sind auf 1,0 % im Jahr begrenzt. Das ist ein Höchstwert – günstige ETF-Depots liegen deutlich darunter.'],
        ['title' => 'Andere Depots', 'text' => 'Außerhalb des Standarddepots gibt es keinen solchen Deckel. Vergleiche immer die Effektivkosten im Produktinformationsblatt, nicht nur die Fondskosten.'],
        ['title' => 'Anbieterwechsel', 'text' => 'Ein Wechsel kostet keine Förderung. In den ersten fünf Jahren darf der alte Anbieter nach den meisten Quellen bis zu 150 € verlangen, danach nichts mehr; der neue darf ebenfalls höchstens 150 € berechnen.'],
    ],

    'steps' => [
        ['title' => 'Notgroschen prüfen', 'text' => 'Lege zuerst drei bis sechs Monatsausgaben aufs Tagesgeld. Geld im Altersvorsorgedepot ist bis 65 praktisch gebunden.'],
        ['title' => 'Beitrag festlegen', 'text' => 'Die ersten 360 € im Jahr (30 € im Monat) sind am stärksten gefördert. Bis 150 € im Monat gibt es Zulage. Mehr lohnt sich oft eher im freien ETF-Depot.'],
        ['title' => 'Alten Riester-Vertrag prüfen', 'text' => 'Achtung: Wer neu abschließt, wechselt nach mehreren Quellen auch mit alten Verträgen in die neue Förderung. Vergleiche vorher Zulagen, Garantien und Kosten.'],
        ['title' => 'Anbieter vergleichen', 'text' => 'Achte auf Zertifizierung, Effektivkosten, Fondsauswahl und die Bedingungen für die Auszahlung.'],
        ['title' => 'Vertrag und Dauerzulagenantrag', 'text' => 'Halte Steuer-ID und Rentenversicherungsnummer bereit. Mit dem Dauerzulagenantrag holt der Anbieter die Zulagen jedes Jahr für dich. Ohne ihn musst du sie selbst beantragen – für 2027 bis Ende 2029.'],
        ['title' => 'Jedes Jahr kurz prüfen', 'text' => 'Beitrag bis Dezember einzahlen, neue Kinder melden und das Depot in der Steuererklärung angeben. Die Zulage kommt erst im Folgejahr, frühestens ab Mai.'],
    ],

    'access' => [
        ['when' => 'Vor 65', 'state' => 'warn', 'title' => 'Nur mit Verlust der Förderung', 'text' => 'Du kommst jederzeit an dein Geld, aber das gilt als förderschädlich: Zulagen und Steuervorteile gehen zurück, und die Gewinne werden mit deinem Steuersatz versteuert.'],
        ['when' => 'Vor 65', 'state' => 'ok', 'title' => 'Für das eigene Zuhause', 'text' => 'Für eine selbst genutzte Wohnung darfst du Guthaben ohne Rückzahlung entnehmen, wenn der Vertrag es vorsieht. Versteuert wird es dann später im Alter.'],
        ['when' => 'Ab 65', 'state' => 'ok', 'title' => 'Auszahlung beginnt', 'text' => 'Frühestens mit 65, spätestens mit 70. Wer schon früher gesetzliche Altersrente bezieht, kann auch früher starten.'],
        ['when' => 'Zum Start', 'state' => 'ok', 'title' => 'Bis zu 30 % auf einmal', 'text' => 'Einen Teil darfst du dir direkt auszahlen lassen. Er ist voll zu versteuern – ein Jahr mit wenig anderem Einkommen spart Steuern.'],
        ['when' => 'Danach', 'state' => 'ok', 'title' => 'Auszahlplan oder Rente', 'text' => 'Monatliche Raten bis mindestens 85, während der Rest weiter angelegt bleibt, oder eine lebenslange Rente. Eine Pflicht zur lebenslangen Rente gibt es nicht mehr.'],
        ['when' => 'Todesfall', 'state' => 'ok', 'title' => 'Vererbbar', 'text' => 'Ehepartner können das Guthaben ohne Nachteil auf einen eigenen Vertrag übertragen. Andere Erben bekommen es ebenfalls, müssen die Förderung aber in der Regel zurückzahlen.'],
    ],

    'sources' => [
        ['label' => 'Deutsche Rentenversicherung: Altersvorsorgereformgesetz', 'url' => 'https://www.deutsche-rentenversicherung.de/DRV/DE/Rente/Moeglichkeiten-der-Altersvorsorge/Altervorsorgereformgesetz'],
        ['label' => 'Finanzfluss: Altersvorsorgedepot', 'url' => 'https://www.finanzfluss.de/ratgeber/altersvorsorgedepot/'],
        ['label' => 'ING: Steuern und Auszahlung', 'url' => 'https://www.ing.de/wissen/altersvorsorge/steuern-auszahlung/'],
        ['label' => 'Taxfix: Vererbung', 'url' => 'https://taxfix.de/ratgeber/altersvorsorgedepot/altersvorsorgedepot-vererben/'],
    ],

    'wealth' => [
        'ETF' => [
            ['title' => 'Breit und billig', 'text' => 'Ein Welt-ETF mit rund 0,2 % Kosten steckt in über tausend Firmen. 1 Prozentpunkt mehr Kosten frisst über 30 Jahre etwa ein Viertel des Endvermögens.'],
            ['title' => 'Automatisch sparen', 'text' => 'Ein Sparplan direkt nach dem Gehaltseingang schlägt jeden Vorsatz. Erhöhe ihn bei jeder Gehaltserhöhung um die Hälfte des Plus.'],
            ['title' => 'Zeit statt Zeitpunkt', 'text' => 'Rechne mit Kursrückgängen von 50 %. Was du in den nächsten zehn Jahren brauchst, gehört nicht in Aktien.'],
            ['title' => 'Freibetrag ausschöpfen', 'text' => '1.000 € Gewinn im Jahr sind steuerfrei (Paare 2.000 €). Verkaufe und kaufe im Dezember so viele Anteile zurück, dass du den Betrag nutzt.'],
        ],
        'Aktien' => [
            ['title' => 'Nur als Beimischung', 'text' => 'Einzelne Aktien können ausfallen. Als Faustregel höchstens 5 % je Aktie und 10 bis 20 % des Depots insgesamt.'],
            ['title' => 'Dividenden sind kein Geschenk', 'text' => 'Der Kurs sinkt um die Ausschüttung, und Steuer wird sofort fällig. Für den Aufbau ist die Gesamtrendite wichtiger.'],
            ['title' => 'Verluste richtig nutzen', 'text' => 'Verluste aus Aktien zählen nur gegen Gewinne aus Aktien. Bei mehreren Banken brauchst du bis 15. Dezember eine Verlustbescheinigung.'],
        ],
        'Immobilien' => [
            ['title' => 'Kaufpreis durch Jahresmiete', 'text' => 'Bis etwa 25 Jahresmieten kann sich eine Wohnung tragen, darüber zahlst du meist monatlich drauf.'],
            ['title' => 'Nebenkosten zählen mit', 'text' => 'Grunderwerbsteuer, Notar und Makler kosten 7 bis 15 % und sind beim Verkauf weg. Plane mindestens zehn Jahre.'],
            ['title' => 'Zehn Jahre halten', 'text' => 'Nach zehn Jahren ist der Verkaufsgewinn einer vermieteten Wohnung steuerfrei. Vorher zählt er voll zum Einkommen.'],
            ['title' => 'Rücklage einplanen', 'text' => 'Rechne mit 1 bis 1,5 € je Quadratmeter und Monat für Reparaturen und mit einem Monat Leerstand alle zwei Jahre.'],
        ],
        'Rente' => [
            ['title' => 'Rentenlücke kennen', 'text' => 'Schau in die jährliche Renteninformation und rechne mit heutiger Kaufkraft. Rund 80 % des letzten Nettos gelten als Ziel.'],
            ['title' => 'Betriebsrente prüfen', 'text' => 'Der Arbeitgeber muss mindestens 15 % zuschießen, wenn er durch die Umwandlung Sozialabgaben spart. Lohnt sich meist ab 20 bis 30 % Zuschuss.'],
            ['title' => 'Rentenbeiträge nachkaufen', 'text' => 'Ab 50 kannst du Abschläge für eine frühere Rente ausgleichen und die Zahlung von der Steuer absetzen.'],
            ['title' => 'Mischen statt wetten', 'text' => 'Geförderter Teil bis 150 € im Monat, darüber freies ETF-Depot, dazu der Notgroschen – so bleibst du flexibel und nimmst die Zulagen mit.'],
        ],
    ],
];
