# Änderungsverlauf

Alle nennenswerten Änderungen an der Einkaufsliste. Das Format orientiert sich an
[Keep a Changelog](https://keepachangelog.com/de/1.1.0/), die Versionierung an
[Semantic Versioning](https://semver.org/lang/de/).

## [1.3.2] – 2026-12-22

### Behoben

- **Kein Springen mehr beim Eintragen und Abhaken auf dem Handy.** Vier Ursachen,
  die sich gegenseitig verstärkten:
  - Nach jedem Neuaufbau rückte die App den aktiven Reiter der Listenleiste mit
    `scrollIntoView()` ins Bild. Das scrollt aber nicht nur die Leiste seitlich,
    sondern auch die ganze Seite – wer weiter unten abhakte, landete wieder oben.
    Die Leiste wird jetzt nur noch seitlich verschoben.
  - Die Vorschläge in der mitlaufenden Eingabekarte brachen je nach Eingabe in eine
    bis vier Zeilen um oder verschwanden ganz. Die Liste darunter sprang bei jedem
    Tastendruck und nach jedem Eintragen um diese Höhe. Sie stehen jetzt in einer
    Zeile mit fester Höhe, weitere Vorschläge lassen sich seitlich wischen.
  - Die Liste wurde bei jeder Änderung komplett neu gebaut. Jetzt werden nur noch
    die geänderten Zeilen ausgetauscht; der Browser behält seinen Bezugspunkt, und
    der regelmäßige Abgleich lässt eine unveränderte Liste ganz in Ruhe.
  - Der Hinweis „Keine Verbindung“ schob beim Ein- und Ausblenden alles nach unten.
    Er schwebt jetzt unten über der Liste.
- Nach dem Eintragen springt der Cursor zurück ins Artikelfeld, ohne dass iOS die
  Seite dafür scrollt.

## [1.3.1] – 2026-12-20

### Geändert

- **Listenverwaltung aufgeräumt.** Jede Zeile hat jetzt dieselben vier Knöpfe in
  festen Spalten – nach oben, nach unten, archivieren bzw. zurückholen, löschen –,
  alle als gleich große Symbole. Bisher fehlte der Löschknopf bei benutzten Listen,
  wodurch die Namensfelder unterschiedlich breit waren und nichts fluchtete. Was
  gerade nicht geht, ist ausgegraut; der Löschknopf einer benutzten Liste erklärt
  beim Antippen, warum sie sich nur archivieren lässt. Das Feld für eine neue Liste
  schließt bündig mit den Zeilen darüber ab.

## [1.3] – 2026-12-20

### Neu

- **Eigenes Feld für die Menge.** Die Eingabe hat jetzt drei Zeilen: Artikel,
  Menge („2“, „500 g“, „1 Pack“) und Details („Bio“, „die große Packung“). Die Menge
  erscheint auf der Liste als gut sichtbare Pille direkt neben dem Artikelnamen –
  im Laden ist sie die wichtigste Angabe. Wie Details landet sie nie in der
  Artikeldatenbank, sondern hängt am einzelnen Listeneintrag.
- **Einträge nachträglich bearbeiten.** Ein Stift neben jedem offenen Artikel
  öffnet einen Dialog, in dem sich Menge und Details ändern lassen. Ein leeres
  Feld entfernt die Angabe. Den Artikelnamen selbst ändert der Dialog bewusst nicht –
  das hieße, ihn in allen Listen umzubenennen, und gehört ins Backend.
- **Artikel zwischen Listen verschieben.** Im selben Dialog lässt sich die Liste
  wechseln. Unter der Liste verschiebt „↪ Offene Artikel in andere Liste
  verschieben“ den kompletten offenen Rest auf einmal – etwa alles, was es beim
  Supermarkt nicht gab, auf die Liste des nächsten Ladens. Abgehaktes bleibt, wo es
  gekauft wurde. Steht derselbe Artikel in der Zielliste schon offen, werden beide
  zusammengeführt statt verdoppelt.
- **„Wo gibt es was?“ in der Statistik.** Jede Verschiebung wird protokolliert.
  Daraus zeigt die Statistik je Liste eine Trefferquote (gekauft gegen
  weitergeschoben) und je Artikel, wo er gekauft und wo er nicht bekommen wurde.
- **Jahresfilter in der Statistik**, kombinierbar mit dem Listenfilter. Ohne Auswahl
  zählt sie wie bisher über alle Jahre.
- **Reihenfolge der Listen änderbar.** In der Verwaltung stehen neben jeder
  aktiven Liste ↑ und ↓. Oben in der Verwaltung entspricht links in der Leiste.
  Zurückgeholte Listen kommen ans Ende.

### Geändert

- **Vorschlags-Chips setzen den Artikel nicht mehr sofort auf die Liste.**
  Antippen übernimmt ihn ins Artikelfeld und springt in das Mengenfeld; erst „+“
  oder Enter fügt hinzu. So lassen sich auch bei bekannten Artikeln Menge und
  Details ergänzen. Der angetippte Chip bleibt hervorgehoben, bis man den Namen von
  Hand ändert oder hinzufügt.
- Die Backend-Aktionen „Einkäufe zurücksetzen“ und „App zurücksetzen“ leeren
  auch das Protokoll der Verschiebungen.

### Sicherheit

Für diese Version wurde der seit dem letzten Audit (1.1) hinzugekommene Code –
Listen, Verschiebungen, Migration, rund 1.600 Zeilen – noch einmal auf SQL-Injection,
XSS, CSRF und Datenintegrität durchgesehen. Ergebnis: keine ausnutzbare Lücke. Alle
Datenbankzugriffe sind parametrisiert, alle schreibenden Aktionen verlangen POST und
CSRF-Token, alle Texte laufen maskiert ins HTML. Nachgebessert wurde:

- **Listenbezogene Aktionen greifen nicht mehr daneben.** Wurde eine Liste
  archiviert, während jemand sie noch offen hatte, wichen „Hinzufügen“,
  „Aufräumen“ und „Alles verschieben“ still auf die erste Liste aus – ein Tipp
  traf dann eine Liste, die der Nutzer nie gesehen hatte. Jetzt brechen diese
  Aktionen mit einem Hinweis ab, und die Ansicht springt sofort auf eine gültige
  Liste.
- IDs werden beim Einbau ins HTML zusätzlich als Zahl erzwungen. Kein Angriffsweg
  bekannt – sie stammen aus Primärschlüsseln –, aber eine spätere Änderung kann so
  nicht versehentlich eine Lücke öffnen.
- Alle Sicherheitskorrekturen aus 1.1 wurden auf Regressionen geprüft und sind
  vollständig erhalten.

### Aktualität

- **Bootstrap 5.3.8 → 5.3.9** (11.11.2026), gegen die Prüfsumme der npm-Registry
  und unabhängig gegen jsDelivr verifiziert. Für 5.3.8 ist keine Lücke bekannt –
  die beiden Advisories vom 2.12.2026 (GHSA-pj28-6c95-2682, GHSA-hhp5-vh47-5858)
  betreffen ausschließlich die Vorabversion 6.0.0-alpha.1. 5.3.9 bringt Bugfixes;
  an den von der App genutzten CSS-Variablen und Komponenten ändert sich nichts.
- Popper 2.11.8 (im Bootstrap-Bundle) ist aktuell und ohne Meldungen.

### Behoben

- **Migration:** Ein Schritt aus 1.2 setzte `list_id` bei jedem Durchlauf erneut auf
  `NOT NULL` – auch wenn die Spalte das längst war und einen Fremdschlüssel trug.
  Beim Update auf 1.3 hätte das die Tabelle unnötig neu aufgebaut und hätte an
  „used in a foreign key constraint“ scheitern können. Jeder Schritt prüft jetzt
  vorher, ob er noch nötig ist.

### Datenbank

Schema 3. Das Update läuft wie gewohnt beim ersten Aufruf von selbst und ist rein
additiv: Die neue Spalte `list_items.amount` darf leer bleiben, und die neue Tabelle
`item_moves` beginnt leer. Vorhandene Einträge behalten ihre Details unverändert –
wer dort bisher Mengen eingetragen hat, findet sie weiterhin unter Details.

## [1.2.1] – 2026-12-17

### Geändert

- **Backend-Tabellen brechen auf dem Handy zu Karten um.** Benutzer- und
  Artikelverwaltung mussten auf schmalen Schirmen seitlich gescrollt werden, weil
  Bootstraps `.table-responsive` die Tabelle unverändert ließ und nur einen
  Scrollbalken darunter legte. Unterhalb von 576 px steht jetzt jede Zeile als
  eigene Karte: Avatar, Name und Status nebeneinander, darunter die Mailadresse
  – die in der Tabellenansicht aus Platzgründen ausgeblendet ist – und die
  Aktionen über die volle Breite. Die Tabellenansicht auf größeren Schirmen
  bleibt unverändert.

Am Datenbankschema ändert sich nichts; ein Update von 1.2 ist ein reiner
Datei-Upload.

## [1.2] – 2026-12-17

### Neu

- **Mehrere Listen.** Neben der bisherigen Liste lassen sich weitere anlegen –
  etwa „Supermarkt“, „Baumarkt“ und „Drogerie“. Über eine Leiste am oberen Rand
  wechselt man zwischen ihnen; jede Schaltfläche zeigt, wie viele Artikel offen
  sind. Alle Listen gehören allen Mitgliedern, so wie bisher die eine.
- **Jede Liste lernt ihren eigenen Laufweg.** Die Sortierung nach der üblichen
  Abhak-Reihenfolge wird je Liste gezählt – der Weg durch den Supermarkt
  verwässert also nicht den durch den Baumarkt.
- **Vorschläge richten sich nach der Liste.** Die Chips zeigen, was in *dieser*
  Liste häufig gekauft wird. Sobald jemand tippt, durchsucht die Autovervoll-
  ständigung weiterhin die ganze Artikeldatenbank. Eine frisch angelegte Liste
  bekommt übergangsweise die insgesamt häufigsten Artikel vorgeschlagen.
- **Die Artikeldatenbank bleibt gemeinsam** – „Milch“ gibt es nur einmal,
  unabhängig davon, in wie vielen Listen sie vorkommt. Derselbe Artikel darf
  gleichzeitig in mehreren Listen offen stehen.
- **Listen verwalten** über das Zahnrad neben der Leiste: anlegen, umbenennen,
  archivieren und zurückholen. Archivierte Listen verschwinden aus der Leiste,
  ihre Einkäufe bleiben in der Statistik. Endgültig löschen lässt sich nur eine
  Liste, an der kein einziger Eintrag hängt – alles andere würde Historie
  zerreißen. Die letzte verbliebene Liste ist geschützt.
- **Statistik mit Listenfilter.** Standardmäßig zählt sie weiter über alle
  Listen zusammen, lässt sich aber auf eine einzelne einschränken. In „Zuletzt
  gekauft“ steht jetzt zusätzlich, aus welcher Liste ein Artikel stammt.
- **Automatisches Datenbank-Update.** Die App erkennt an einer Versionsmarke,
  dass ihr Schema älter ist, und zieht es beim ersten Aufruf selbst nach –
  abgesichert über eine Datenbanksperre, damit parallele Aufrufe sich nicht in
  die Quere kommen. Ein Update ist damit weiterhin ein reiner Datei-Upload.

### Geändert

- Das Abräumen über „🧹 Aufräumen“ betrifft nur noch die gerade angezeigte
  Liste. Eine Runde in einer anderen Liste bleibt unberührt.
- **Benutzertabelle im Backend aufgeräumt.** Die drei Aktionen standen als
  nebeneinander laufende Formulare in einer Zelle ohne Breitenbegrenzung; das
  native Dateifeld für das Profilbild bringt eine eigene Mindestbreite mit und
  ließ die Tabelle dadurch waagerecht aus dem Container laufen. Jetzt stehen
  die Aktionen untereinander in einer Spalte fester Breite, und lange
  Mailadressen brechen nicht mehr mitten im Wort um.
- Das Schema steht jetzt gemeinsam in `inc/schema.php`, statt im Installations-
  Assistenten zu stecken. Installation und Update erzeugen dadurch garantiert
  dieselben Tabellen.
- Neue Indizes auf `list_items` und `purchases` entlasten den 5-Sekunden-Abgleich,
  der bisher bei jedem Aufruf zwei vollständige Tabellendurchläufe brauchte.

### Datenbank

Erstmals seit 1.0 ändert sich das Schema. Das Update läuft von selbst und ist so
gebaut, dass **nichts verloren geht**: Die Spalte `list_id` kommt zunächst
leer hinzu, alle vorhandenen Einträge und Einkäufe wandern in die automatisch
angelegte Liste „Einkaufsliste“, und erst danach wird die Spalte verbindlich
gemacht. Artikel, Benutzer, Historie und Statistik bleiben unverändert.

Ein abgebrochener Durchlauf lässt sich gefahrlos wiederholen – jeder Schritt
prüft vorher, ob er schon erledigt ist.

> **Vor dem Update bitte trotzdem eine Sicherung der Datenbank anlegen.** Es ist
> die erste Schemaänderung dieses Projekts, und eine Sicherung kostet im
> Kundenmenü des Hosters zwei Klicks.

## [1.1.1] – 2026-09-13

### Sicherheit

- **`.htaccess` erzwingt jetzt HTTPS.** Bisher war die Anmeldeseite auch über `http://`
  erreichbar, ohne jede Umleitung – ein dort eingegebenes Passwort wäre im Klartext
  übers Netz gegangen, und das Session-Cookie hätte kein `Secure`-Flag bekommen. Die
  Umleitung berücksichtigt Hoster, die TLS vor dem Webserver terminieren, und steckt in
  `<IfModule mod_rewrite.c>`. Wer bewusst ohne TLS betreibt, entfernt den Block.

Ein Update von 1.1 auf 1.1.1 ist ein reiner Datei-Upload; am Datenbankschema ändert
sich nichts.

## [1.1] – 2026-09-13

### Geändert

- **Artikel und Details in einem Rutsch.** Das Detailfeld (Menge, Marke, …) steht jetzt
  dauerhaft unter dem Artikelnamen, statt erst über einen ✎-Knopf aufgeklappt zu werden.
  Enter legt aus beiden Feldern an, Tab springt weiter. Auch die Vorschlags-Chips
  übernehmen die eingetippten Details.
  In der Artikeldatenbank landet weiterhin **ausschließlich der Artikelname** – Details
  hängen am einzelnen Listeneintrag und werden nie zu einem eigenen Artikel.
- **Kein „Einkauf starten/beenden“ mehr.** Abhaken funktioniert jederzeit ohne Vorlauf.
  Abgehakte Artikel verschwinden wie bisher aus der Liste, stehen aber durchgestrichen
  darunter und lassen sich durch Antippen zurückholen.
- **Neuer Knopf „🧹 Aufräumen“** über den abgehakten Artikeln: räumt sie von der Liste.
  Die Einträge bleiben in Historie und Statistik erhalten – nur zurückholen geht danach
  nicht mehr.
- Vergessene Listen räumen sich nach **12 Stunden ohne weiteres Abhaken** selbst auf,
  damit der durchgestrichene Block nicht unbegrenzt wächst.
- Einkaufsrunden gibt es weiterhin – aber nur noch intern und automatisch: Das erste
  Abhaken eröffnet eine Runde, „Aufräumen“ schließt sie ab. Dadurch funktionieren die
  lernende Sortierung und die komplette Statistik unverändert weiter.
- Die Backend-Seite zeigt unten die installierte App- und PHP-Version an.

### Sicherheit

- **Anmelde-Bremse überarbeitet.** Bisher sperrte die Zählung `username ODER ip` –
  damit konnte jeder ein fremdes Konto mit acht falschen Versuchen dauerhaft
  aussperren, und ein einziger Vertipper legte den ganzen Haushalt hinter derselben
  IP lahm. Jetzt zählen IP und Benutzer-IP-Paar getrennt; gegen verteiltes Raten auf
  ein einzelnes Konto wirkt eine wachsende Wartezeit statt einer Sperre. Eine
  geglückte Anmeldung räumt die eigenen Fehlversuche weg.
- **Rate-Limit-Umgehung geschlossen:** Bei Anmeldung mit einer Mailadresse über
  50 Zeichen griff die Zählung gar nicht, weil Abfrage und Protokollspalte
  unterschiedlich lange Werte verglichen.
- **Benutzer-Enumeration über die Antwortzeit** unterbunden: Auch ohne Treffer wird
  einmal gegen einen Vergleichs-Hash geprüft.
- **Deaktivierte Zugänge können sich nicht mehr selbst reaktivieren.** Ein noch
  gültiger Passwort-Link setzte `active = 1` – unabhängig davon, ob der Zugang
  zwischenzeitlich entzogen worden war. Zusätzlich werden offene Links beim
  Deaktivieren jetzt sofort entwertet, und das Einlösen eines Links ist atomar.
- **SMTP-Passwort gelangte ins Fehler-Log:** Schlug die Anmeldung am Mailserver fehl,
  enthielt die Fehlermeldung das base64-kodierte Passwort. Fehlermeldungen benennen
  jetzt nur noch den Schritt.
- **Zentrale Fehlerbehandlung:** `display_errors` ist aus, ungefangene Ausnahmen
  werden protokolliert statt ausgegeben. Vorher konnte ein Datenbankfehler
  Benutzername, Hostnamen und Serverpfade im Browser anzeigen; im Backend erschienen
  rohe SQL-Fehlertexte, weil `PDOException` von `RuntimeException` erbt.
- **`.htaccess` sperrt jetzt auch Punkt-Verzeichnisse.** Wer die App per `git clone`
  ausrollt, lieferte sonst `/.git/` samt Historie aus.
- **Zusätzliche Security-Header:** `Cross-Origin-Opener-Policy`,
  `Cross-Origin-Resource-Policy`, `X-Permitted-Cross-Domain-Policies`,
  `object-src 'none'` und `Cache-Control: private, no-store`.
- **Mailversand gehärtet:** Zeilenumbrüche in Adressen, Absendername und Betreff
  werden entfernt (Header-Injection), der TLS-Aufbau verlangt mindestens TLS 1.2 und
  prüft das Zertifikat.
- **Bild-Upload:** Maße werden vor dem Dekodieren geprüft (max. 50 Megapixel), damit
  ein kleines, extrem hoch aufgelöstes JPG den PHP-Prozess nicht lahmlegt.
- **Abmelden funktioniert jetzt immer.** Bei abgelaufenem CSRF-Token blieb man
  stillschweigend angemeldet, obwohl man auf „Abmelden“ getippt hatte.
- Eingaben der JSON-Schnittstelle werden auf skalare Werte geprüft, `config.php` wird
  mit Dateirechten `0640` geschrieben, abgelaufene Passwort-Token werden aufgeräumt,
  und das Backend-Zurücksetzen läuft in einer Transaktion.

### Aktualität

- **Bootstrap 5.3.3 → 5.3.8** (Prüfsummen gegen die offiziellen SRI-Hashes
  verifiziert). Für Bootstrap 5.x ist keine Sicherheitslücke bekannt – das Update
  bringt Bugfixes und behebt insbesondere eine Fokus-Regression bei Dropdowns aus
  5.3.6/5.3.7.
- **Mindestanforderung auf PHP 8.3 angehoben.** PHP 8.1 ist seit dem 31.12.2025 End
  of Life, 8.2 erhält nur noch bis Ende 2026 Sicherheitsupdates. Getestet bis PHP 8.5.
- **`imagedestroy()` entfernt** – seit PHP 8.0 wirkungslos und seit PHP 8.5
  deprecated; unter 8.5 erzeugte jeder Bild-Upload eine Deprecation-Meldung.

### Behoben / aufgeräumt

- Der Service-Worker-Cache trägt jetzt die App-Version im Namen, damit Aktualisierungen
  zuverlässig bei allen installierten PWAs ankommen. Er lagert außerdem keine
  Fehlerantworten mehr ein, ignoriert fremde Ursprünge und lässt sich von einer
  einzelnen fehlenden Datei nicht mehr an der Installation hindern.
- Hängende Anfragen brechen nach 12 Sekunden ab – vorher konnte eine einzige
  klemmende Mobilfunkanfrage den 5-Sekunden-Abgleich dauerhaft einfrieren.
- Netzwerkfehler werden nicht mehr stillschweigend geschluckt, sondern als Hinweis
  über der Liste angezeigt. Verspätet eintreffende Antworten überschreiben einen
  neueren Stand nicht mehr.
- Legen zwei Geräte im selben Moment denselben neuen Artikel an, gibt es keinen
  Serverfehler mehr; gleichzeitiges Abhaken eröffnet keine zwei Runden mehr.
- Reste des privaten Ursprungsprojekts aus Kommentarköpfen entfernt.

### Datenbank

Das Schema ist gegenüber 1.0 **unverändert**. Ein Update ist ein reiner Datei-Upload;
Artikeldatenbank, Benutzer, Historie und Statistik bleiben vollständig erhalten.

### Hinweise beim Update von 1.0

- Ein zum Zeitpunkt des Updates *laufender* Einkauf läuft als Einkaufsrunde einfach
  weiter und lässt sich mit „Aufräumen“ abschließen. Liegt sein letztes Abhaken schon
  länger als 12 Stunden zurück, gilt er beim ersten Aufruf als abgeschlossen und zählt
  ab dann in der Statistik als Einkauf.
- Artikel, die in 1.0 **außerhalb** eines Einkaufs abgehakt wurden, tauchen nicht mehr
  im durchgestrichenen Block auf und lassen sich nicht mehr zurückholen. Sie sind und
  bleiben in Historie und Statistik gespeichert – es geht nichts verloren.
- Die Kennzahl **„Einkäufe“** zählt jetzt Einkaufsrunden. In 1.0 entstand ein Eintrag
  nur, wenn jemand ausdrücklich „Einkauf starten“ drückte; jetzt eröffnet das erste
  Abhaken eine Runde. Die Zahl wächst dadurch schneller und ist mit den Werten von
  vorher nicht direkt vergleichbar. Die alten Werte bleiben unverändert erhalten.
- Alle eigenen Dateien unter `assets/` werden jetzt mit Versionskennung eingebunden
  (`app.js?v=1.1.1`). Ohne das hätte ein bereits installiertes Gerät nach dem Update
  die alte, zwischengespeicherte `app.js` zum neuen HTML bekommen – die Liste wäre
  beim ersten Öffnen leer geblieben.

## [1.0] – 2026-08-03

- Erste Veröffentlichung: gemeinsame Einkaufsliste als selbst gehostete PWA
  (PHP + MySQL/MariaDB) mit Installations-Assistent, lernender Sortierung,
  Einkaufs-Modus, Autocomplete, Statistik, Benutzerverwaltung und Admin-Backend.

[1.3.2]: ../../releases/tag/v1.3.2
[1.3.1]: ../../releases/tag/v1.3.1
[1.3]: ../../releases/tag/v1.3
[1.2.1]: ../../releases/tag/v1.2.1
[1.2]: ../../releases/tag/v1.2
[1.1.1]: ../../releases/tag/v1.1.1
[1.1]: ../../releases/tag/v1.1
[1.0]: ../../releases/tag/v1.0
