# 🛒 Einkaufsliste

**Aktuelle Version: 1.3.2** · [Änderungsverlauf](CHANGELOG.md) · [Releases](../../releases)

Eine selbst gehostete, gemeinsame Einkaufsliste für Familie, Haushalt oder WG – inspiriert von Apps wie Bring!, aber ohne Cloud-Zwang: Die Daten bleiben auf dem eigenen Webspace. Läuft als installierbare Web-App (PWA) auf jedem Smartphone, Tablet oder Desktop.

> 🤖 **Dieses Projekt wurde vollständig mit [Claude Code](https://claude.com/claude-code) erstellt** – Konzept, Code, Installer und Dokumentation stammen aus der Arbeit mit Anthropics KI-Coding-Tool. Es entstand als privates Familienprojekt und wird als solches geteilt.
>
> ⚠️ **Nutzung auf eigene Gefahr:** Die Software wird ohne jede Gewährleistung oder Support bereitgestellt (siehe [MIT-Lizenz](LICENSE)). Wer sie installiert, ist selbst für Betrieb, Datensicherung und Absicherung des eigenen Webspace verantwortlich. Vor dem Einsatz bitte den Code prüfen – insbesondere, wenn die App öffentlich erreichbar ist.

## Funktionen

- **Gemeinsame Listen in Echtzeit** – alle Mitglieder sehen dieselben Listen, Änderungen erscheinen automatisch (5-Sekunden-Abgleich), ohne dass die Seite neu geladen werden muss
- **Mehrere Listen** – „Supermarkt“, „Baumarkt“, „Drogerie“ … nebeneinander, umschaltbar über eine Leiste mit Anzahl offener Artikel. Anlegen, umbenennen, sortieren und archivieren direkt in der App
- **Eingabe in einem Rutsch** – Artikel, Menge und Details stehen direkt untereinander; Enter legt an. Die Menge erscheint auf der Liste gut sichtbar neben dem Namen, und beides lässt sich später noch ändern
- **Lernende Sortierung je Liste** – jede Liste merkt sich, in welcher Reihenfolge ihre Artikel im Laden abgehakt werden, und sortiert sich mit der Zeit passend zum jeweiligen Laufweg
- **Abhaken ohne Vorlauf** – kein Starten und Beenden eines Einkaufs: Abgehaktes verschwindet aus der Liste und steht durchgestrichen darunter, bis jemand auf „🧹 Aufräumen“ tippt. Versehentlich Abgehaktes holt ein Antippen zurück
- **Artikel zwischen Listen verschieben** – einzeln oder den kompletten offenen Rest auf einmal, etwa alles, was es beim Supermarkt nicht gab, auf die Liste des nächsten Ladens
- **Vorschläge passend zur Liste** – die Chips zeigen, was in *dieser* Liste häufig gekauft wird. Antippen übernimmt den Artikel ins Eingabefeld, sodass sich Menge und Details noch ergänzen lassen; beim Tippen durchsucht die Autovervollständigung die ganze Artikeldatenbank
- **Gemeinsame, schlanke Artikeldatenbank** – gespeichert wird nur der Artikelname, einmal für alle Listen; Menge und Details hängen am einzelnen Listeneintrag und blähen die Vorschläge nicht auf
- **Statistik** – wer kauft am meisten, Top-Artikel, letzte Einkäufe und „Wo gibt es was?“: je Liste eine Trefferquote und je Artikel, wo er gekauft und wo er nicht bekommen wurde. Filterbar nach Liste und Jahr
- **Benutzerverwaltung** – Admin-Backend zum Anlegen von Mitgliedern (Aktivierung per Mail-Link oder manuell weitergegebenem Link), Profilbilder, Artikeldatenbank pflegen
- **PWA** – „Zum Startbildschirm hinzufügen“ ergibt eine App mit eigenem Icon, inklusive Offline-Hinweisseite
- **Ohne Framework, ohne Composer** – reines PHP + Vanilla-JS + Bootstrap, bewusst einfach gehalten für klassisches Shared Hosting

## Voraussetzungen / Anforderungen an den Webspace

Die App ist für klassisches Shared Hosting gebaut, wie es die gängigen Anbieter im deutschsprachigen Raum verkaufen. Benötigt wird:

| Anforderung | Details |
|---|---|
| **Webserver** | Apache 2.4 mit aktivierter `.htaccess`-Unterstützung (Schutz von `config.php`, `inc/`, `sessions/`, `uploads/`) |
| **PHP** | Version **8.3 oder neuer** (getestet bis 8.5). 8.1 ist seit Ende 2025 End of Life, 8.2 erhält nur noch bis Ende 2026 Sicherheitsupdates – bei allen gängigen Hostern lässt sich die PHP-Version im Kundenmenü umstellen |
| **PHP-Erweiterungen** | `pdo_mysql` (Datenbank), `gd` (Profilbilder), `mbstring` (UTF-8), `fileinfo` (Upload-Prüfung), `openssl` (TLS für Mailversand) – bei praktisch allen Hostern Standard |
| **Datenbank** | MySQL ≥ 5.7 oder MariaDB ≥ 10.2, eine leere Datenbank mit Zugangsdaten (utf8mb4 wird von der App gesetzt) |
| **HTTPS** | Zwingend empfohlen; ohne HTTPS ist keine PWA-Installation („Zum Startbildschirm hinzufügen“) möglich. Bei den meisten Hostern per Let's Encrypt kostenlos |
| **SMTP-Postfach** | *Optional* – für automatische Aktivierungs- und Passwort-Reset-Mails (STARTTLS, meist Port 587). Ohne SMTP zeigt das Backend die Links zum manuellen Weitergeben an |
| **Speicherplatz** | ca. 1 MB für die App plus Platz für Profilbilder (je ~20 KB) |
| **Schreibrechte** | PHP muss ins App-Verzeichnis schreiben dürfen (`config.php` bei der Installation, Ordner `uploads/` und `sessions/`) |

**Nicht** benötigt werden: Composer, Node.js, Cronjobs, Shell-Zugang oder ein eigener Server.

## Installation

1. **Datenbank anlegen** – im Kundenmenü des Hosters eine leere MySQL/MariaDB-Datenbank erstellen und Zugangsdaten notieren.
2. **Dateien hochladen** – den kompletten Inhalt dieses Ordners per FTP/SFTP in das Zielverzeichnis auf dem Webspace laden (Hauptverzeichnis oder Unterordner, z. B. `/einkauf`).
3. **Installer aufrufen** – `https://deine-domain.tld/pfad/install.php` im Browser öffnen. Der Assistent
   - prüft die Server-Voraussetzungen,
   - fragt App-Name, Basis-URL, Datenbank-, SMTP- (optional) und Admin-Zugangsdaten ab,
   - legt alle Tabellen und dein Admin-Konto an,
   - schreibt die Konfiguration nach `config.php`
   - und **löscht sich anschließend selbst** (falls das nicht klappt, erscheint ein Hinweis – dann `install.php` bitte manuell löschen).
4. **Anmelden** – unter `login.php` mit dem eben angelegten Admin-Konto einloggen und im Backend weitere Mitglieder einladen.

> **Sicherheitshinweis:** Zwischen Hochladen und Ausführen des Installers sollte möglichst wenig Zeit liegen, da `install.php` bis zum Abschluss ohne Anmeldung erreichbar ist. Nach erfolgreicher Installation verweigert das Skript jede weitere Ausführung.

### Aktualisieren

Neue Version einfach über die bestehenden Dateien hochladen – **ohne** `config.php` zu überschreiben (steht ohnehin in `.gitignore` und ist in Releases nicht enthalten). `install.php` startet bei vorhandener `config.php` nicht erneut.

**Datenbank-Updates laufen von selbst.** Seit Version 1.2 merkt die App an einer Versionsmarke in der Datenbank, dass ihr Schema älter ist, und zieht es beim ersten Aufruf nach – abgesichert über eine Datenbanksperre, damit parallele Zugriffe sich nicht in die Quere kommen. Ein abgebrochener Durchlauf darf einfach wiederholt werden: Jeder Schritt prüft vorher, ob er schon erledigt ist.

Vorhandene Daten bleiben dabei erhalten. Beim Schritt auf 1.2 etwa wandern alle bisherigen Einträge und Einkäufe in eine automatisch angelegte Liste namens „Einkaufsliste“, die sich anschließend umbenennen lässt. Artikel, Benutzer, Historie und Statistik sind unverändert.

> **Lege vor einem Update trotzdem eine Sicherung der Datenbank an.** Im Kundenmenü der meisten Hoster sind das zwei Klicks, und es ist die einzige Rückfallebene, die wirklich trägt.

Was sich in der jeweiligen Version sonst ändert, steht im [Änderungsverlauf](CHANGELOG.md). Wenn die App nach einem Update einen Serverfehler meldet, fehlen dem Datenbank-Benutzer vermutlich die Rechte für `ALTER TABLE` – bei den gängigen Hostern besitzt er die Datenbank und hat sie.

### Neuinstallation

`config.php` löschen, Tabellen in der Datenbank leeren/löschen, `install.php` erneut hochladen und aufrufen.

## Technik

- **Backend:** PHP (PDO/MySQL, Sessions, CSRF-Schutz, Rate-Limiting beim Login, Security-Header inkl. CSP)
- **Frontend:** Bootstrap **5.3.9** (mitgeliefert unter `assets/`, keine CDN-Einbindung – die Content-Security-Policy erlaubt ohnehin nur eigene Quellen) + Vanilla-JavaScript ohne Build-Schritt, JSON-API mit Versions-Abgleich für den Live-Sync
- **Mail:** minimaler eigener SMTP-Client (STARTTLS + AUTH LOGIN), keine Abhängigkeiten
- **Uploads:** Profilbilder werden serverseitig neu kodiert und auf 256×256 px beschnitten (entfernt Metadaten und eingebetteten Schadcode); der Upload-Ordner ist per `.htaccess` auf JPG-Auslieferung beschränkt und für Code-Ausführung gesperrt
- **Sessions:** eigener Session-Ordner mit 30 Tagen Laufzeit (unabhängig von der Systembereinigung des Hosters)

## Sicherheit

Was die App selbst mitbringt:

- Passwörter als `password_hash()`-Bcrypt, automatisches Rehashing beim Anmelden
- CSRF-Token für jede zustandsändernde Aktion, `SameSite=Lax`-Session-Cookie mit `HttpOnly` und – über HTTPS – `Secure`
- Anmelde-Bremse: getrennte Zähler je IP und je Benutzer-IP-Paar sowie eine wachsende Wartezeit, wenn ein einzelnes Konto auffällig oft falsch geraten wird. Ein fremder Benutzername lässt sich damit **nicht** mutwillig aussperren
- Gleich lange Antwortzeit bei unbekanntem Benutzernamen, damit sich keine Kontenliste erraten lässt
- Security-Header: CSP, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy`, `Cache-Control: private, no-store`
- Fehler landen ausschließlich im Server-Log: Datenbank-Benutzer, Hostnamen und Serverpfade erreichen nie den Browser
- Alle Datenbankzugriffe sind parametrisiert; jede Ausgabe wird maskiert (`h()` serverseitig, `esc()` im JavaScript)
- `.htaccess` sperrt `config.php`, `inc/`, `sessions/` sowie sämtliche Punkt-Pfade – ein versehentlich mit ausgerolltes `.git/` ist damit nicht abrufbar
- `.htaccess` leitet `http://` auf `https://` um, damit ein versehentlich unverschlüsselt aufgerufenes Anmeldeformular kein Passwort im Klartext überträgt (läuft deine Installation bewusst ohne TLS, entferne den `mod_rewrite`-Block)

Was **du** auf deinem Webspace ergänzen solltest:

- **HSTS setzen.** Die App liefert bewusst keinen `Strict-Transport-Security`-Header aus, weil er für die gesamte Domain gilt und nicht nur für das Unterverzeichnis der App – und weil er sich nicht kurzfristig zurücknehmen lässt. Wenn deine Domain durchgängig über HTTPS läuft, gehört er in die Server- bzw. Domainkonfiguration.
- **`install.php` nach der Installation löschen.** Bis zum Abschluss ist die Datei ohne Anmeldung erreichbar; sie löscht sich selbst, meldet aber, wenn das nicht klappt.
- **Regelmäßige Datensicherung** der Datenbank und des Ordners `uploads/`.

Bekannte, bewusst in Kauf genommene Einschränkungen:

- Die CSP enthält `style-src 'unsafe-inline'`, weil Fortschrittsbalken und einige Layout-Details ihre Maße als `style`-Attribut mitbringen. Eine ausnutzbare XSS-Lücke ist nicht bekannt; der Verzicht darauf ist für eine künftige Version vorgesehen.
- Alle angemeldeten Mitglieder sind gleichberechtigt: Wer Zugang hat, darf jeden Listeneintrag abhaken, ändern und löschen. Das ist für einen gemeinsamen Haushalt gewollt.
- Ein Passwortwechsel beendet bestehende Sitzungen auf anderen Geräten nicht. Wer einen Zugang wirklich sperren will, deaktiviert ihn im Backend – das wirkt sofort bei jedem Aufruf.

## Lizenz

[MIT](LICENSE) – frei nutzbar, auch kommerziell. Beiträge willkommen!
