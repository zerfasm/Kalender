# Kalender Plus für IP-Symcon

Kalendermodul für IP-Symcon ab Version 8.1, entwickelt für 9.1. Voreingestellt auf Rheinland-Pfalz.

## Funktionen

- Gesetzliche Feiertage für Deutschland (alle Bundesländer) und Thailand, jedes Land per Haken aktivierbar
- Schulferien des gewählten Bundeslandes, täglich online aktualisiert, mit mitgeliefertem Stand für den Ausfall
- Eigener Urlaub, auf Wunsch mit eigenem Verreist-Zeitraum, mit Resturlaub und Vorschlägen für Brückentage
- Termine, Urlaub, Müllabfuhr und freie Tage direkt in der Kachel anlegen, ändern und löschen
- Vorhandene Google-Termine in der Kachel ändern und löschen, auch einzelne Termine einer Serie, in mehreren Kalendern
- Fenster mit allen Angaben beim Antippen eines Eintrags
- Kalender in der Kachel per Kästchen ein- und ausblenden, für jedes Gerät getrennt
- Erinnerungen aufs Handy mit frei wählbarer Vorlaufzeit
- Termine schalten Geräte, zum Beispiel die Heizung an Homeoffice-Tagen
- Variable „Verreist heute“ zur Abfrage in anderen Modulen und Skripten
- Beliebig viele Google-Kalender und andere iCal-Adressen (iCloud, Outlook, Nextcloud mit öffentlichem Link)
- Import beliebig vieler `.ics`-Dateien, einschließlich Serienterminen
- Geburtstage und Todestage mit Alter bzw. Jahrestag
- Jahreszeiten (astronomisch oder meteorologisch), Kalenderwoche, Tag im Jahr, Tage und Arbeitstage im Monat
- Kachel für die Kachel-Visualisierung mit Tages-, Wochen-, Monats-, Jahres- und Listenansicht sowie Urlaubsplaner, passt sich an Größe, Farben und Smartphone an

## Installation über GitHub

1. In Symcon unter **Kern Instanzen** die Instanz **Modules** (Module Control) öffnen.
2. Auf **+** klicken und die Adresse dieses Repositorys einfügen, zum Beispiel `https://github.com/NAME/KalenderPlus`.
3. Instanz hinzufügen, nach **KalenderPlus** suchen, anlegen und in der Kachel-Visualisierung einblenden.

`library.json` muss im Repository ganz oben liegen, nicht in einem Unterordner.

## Aktualisieren

Die geänderten Dateien ins Repository hochladen und das Modul in Module Control aktualisieren. Die Instanz nicht löschen, dann bleiben Einstellungen, Variablen und Einträge erhalten.

Beim Update von einer Version vor 1.5 werden vorhandene `http://`-Adressen weiter abgerufen. Die Konfiguration weist aber darauf hin.

Seit Version 1.9 lassen sich Google-Termine wieder in der Kachel ändern. Ohne Schlüsseldatei werden Google-Kalender wie bisher nur gelesen.

Seit Version 1.7 ändern verknüpfte Kalender und `.ics`-Dateien „Verreist heute“ nicht mehr. Ihr Urlaub zählt weiterhin als Urlaub.

Mit Version 1.6 entfällt das Schalten einer eigenen Anwesenheitsvariable. Wer es genutzt hat, fragt stattdessen „Verreist heute“ ab. Lief beim Update gerade ein Urlaub, die eigene Variable einmal von Hand zurückstellen.

## Umstieg von der Installation per Skript

Wer das Modul vorher mit `Installer.php` angelegt hat, muss es einmal umstellen, weil es nicht doppelt vorhanden sein darf:

1. Symcon-Backup anlegen.
2. In Module Control das Modul **Kalender Plus** löschen, die Instanz im Objektbaum aber behalten.
3. Direkt danach das Repository wie oben hinzufügen. Meldet Symcon, dass die Bibliothek schon vorhanden ist, Symcon neu starten und erneut hinzufügen.
4. Prüfen, ob die Einstellungen der Instanz noch da sind. Falls nicht, das Backup einspielen.

## Ansichten der Kachel

- **Tag:** Stundenraster, ganztägige Einträge separat
- **Woche:** sieben Tage im Stundenraster, auf schmalen Geräten als Liste
- **Monat:** Kalenderblatt mit Kalenderwochen
- **Jahr:** alle zwölf Monate. Ein Tipp auf den Monatsnamen öffnet den Monat, ein Tipp auf den Tag die Tagesansicht
- **Liste:** alle Einträge des Monats untereinander
- **Planer:** Resturlaub, Brückentage und eingetragener Urlaub eines Jahres
- **Eigene Seiten:** beliebige Kalender unter einer eigenen Überschrift, als Liste oder Planer, siehe unten

Startansicht und Markierung der Einträge (farbiger Strich, farbiger Text, helle Farbfläche, volle Farbfläche oder farbiger Rahmen) stehen ganz oben in der Konfiguration. Die Markierung gilt für Monat, Woche und Tag. Die Höhe der Einträge in Monat und Woche ist wählbar (18, 20 oder 22 Pixel). In der großen Monatsansicht sind je Tag bis zu sechs Einträge sichtbar, bei mehr steht darunter zum Beispiel „+2 weitere“. Ein Tipp auf den Tag zeigt alle. Auf breiten Kacheln erscheinen sie rechts, ein zweiter Tipp oder das Kreuz schließt sie wieder. Auf schmalen Geräten zeigt der Monat Punkte. Sehr kleine Kacheln zeigen nur den heutigen Tag.

Der Bereich **Auf einen Blick** über dem Kalender zeigt den nächsten Feiertag, Brückentag, Urlaub, Geburtstag und die nächste Müllabfuhr mit Datum und Abstand, nach Datum sortiert. Was morgen ansteht, ist farbig markiert. Geburtstag und Müllabfuhr erscheinen nur, wenn in den nächsten 180 Tagen etwas eingetragen ist. Auf breiten Kacheln stehen rechts unter **Als Nächstes** deine nächsten fünf Termine und die übrigen Einträge, zum Beispiel Schulferien, Todestage und Jahreszeiten. Termine von heute erscheinen dort, solange sie noch nicht begonnen haben und nicht schon in der Tagesliste darüber stehen, alles andere beginnt mit dem morgigen Tag. Darunter listet **Meine Urlaube** den selbst eingetragenen Urlaub auf, der läuft oder bevorsteht, mit Zeitraum, Urlaubstagen und den freien Tagen am Stück samt angrenzender Wochenenden und Feiertage. Urlaub aus verknüpften Kalendern steht dort nicht. Ein Tipp springt zu dem Tag. Auf schmalen Geräten lässt er sich einklappen. Oben in der Konfiguration legst du fest, welche Karten erscheinen, oder schaltest den Bereich ganz ab. Abgewählte Feiertage, Geburtstage und Müllabfuhren stehen auf breiten Kacheln unter „Als Nächstes“. Als Brückentag erscheint der nächste Vorschlag aus dem Planer, für den noch kein Urlaub eingetragen ist. Die Variablen „Nächster Brückentag“ und „Tage bis Brückentag“ enthalten dasselbe, bei `-1` gibt es keinen. Sind Samstag und Sonntag unter „Arbeitstage“ angehakt, findet das Modul meist keine Brückentage.

Im Bereich **Farben** der Konfiguration lassen sich die Farben für Feiertage, Schulferien, Urlaub, eigene Termine, Geburtstage und die anderen eingebauten Bereiche ändern. „Transparent“ stellt die Vorgabe wieder her.

## Eigene Seiten

Unter **Eigene Seiten** legst du zusätzliche Reiter an, zum Beispiel „Fußball“, „Müll“ oder „Geburtstage“. Sie stehen neben den Ansichten, auf schmalen Geräten in einer eigenen Zeile. Mit bis zu sechs Seiten bleibt die Kachel übersichtlich, möglich sind 20.

Je Seite einstellbar:

- **Überschrift:** Name des Reiters
- **Format beim Öffnen:** „Liste“ zeigt die nächsten 400 Tage nach Monaten, „Planer“ die zwölf Monate eines Jahres mit farbigen Tagen. In der Kachel lässt sich jederzeit umschalten
- **Kalenderwochen:** gliedert die Liste nach Wochen und zeigt die Wochennummern im Planer
- **Karte oben:** zeigt den nächsten Eintrag der Seite unter „Auf einen Blick“
- **Kalender:** Haken im Bearbeiten-Fenster der Zeile. Zur Wahl stehen alle verknüpften Kalender und Dateien sowie Einträge aus dem Modul wie Geburtstage, Todestage, Urlaub, Feiertage und Schulferien. Neue Kalender erscheinen dort nach „Änderungen übernehmen“

Über der Liste und dem Planer stehen Knöpfe mit Farbpunkt, mit denen sich Einträge dieser Seite ein- und ausblenden lassen: je Abfallart, je Art von Jahrestag oder je Kalender. Sie richten sich nach der Farbliste unten, Einträge ohne passende Zeile stehen unter dem Namen ihres Kalenders oder unter „Andere“. Die Auswahl gilt nur für diese Seite und merkt sich jedes Gerät selbst.

**Farben auf eigenen Seiten** färbt Einträge nach ihrem Titel, in der Liste und im Planer. Steht eines der Wörter im Titel, gilt die Farbe der Zeile. Mehrere Wörter trennst du mit Komma, bei mehreren Treffern zählt die oberste Zeile. Vorbelegt sind die üblichen Abfallarten sowie Geburtstag, Hochzeitstag und Todestag. Geburts- und Todestage werden auch ohne das Wort im Titel erkannt. Alle anderen Ansichten behalten ihre Farben, und ohne passende Zeile gilt auch hier die Farbe des Kalenders.

Wird die Adresse eines Kalenders geändert, muss er auf den Seiten neu angehakt werden.

## Kalender ein- und ausblenden

Der Knopf **Kalender** oben in der Kachel öffnet eine Liste mit einem Kästchen je Kalender. Auch Urlaub, Feiertage, Schulferien, eigene Termine, Geburts- und Todestage sowie Jahreszeiten lassen sich dort ausblenden.

- Die Auswahl gilt in Tag, Woche, Monat, Jahr, Liste und auf den eigenen Seiten. Der Urlaubsplaner zeigt immer alles.
- Jedes Gerät merkt sich seine eigene Auswahl. Werden die Browserdaten gelöscht, sind wieder alle Kalender sichtbar.
- Ausblenden ändert nur die Anzeige. Erinnerungen, Schaltregeln, Arbeitstage, Resturlaub und „Verreist heute“ laufen normal weiter.
- Ausblenden ist kein Schutz vor Mitlesen. Dafür gibt es „Nur belegt anzeigen“.

## Google-Kalender verbinden

1. [Google Kalender](https://calendar.google.com/) am Computer öffnen, Zahnrad, **Einstellungen**.
2. Links den Kalender auswählen, **Kalender integrieren**.
3. Die **Privatadresse im iCal-Format** kopieren.
4. Im Modul unter „Google Kalender und andere Online-Kalender“ eine Zeile anlegen und die Adresse einfügen. Für jeden weiteren Kalender eine weitere Zeile.

Diese Verbindung liest nur. Zum Ändern dient der nächste Abschnitt. Wer die Adresse kennt, kann den Kalender lesen. Sie steht verdeckt in der Konfiguration und wird vom Modul nicht ins Log geschrieben. Im Notfall bei Google **Zurücksetzen** wählen. Google liefert Änderungen über diese Adresse teils mit Verzögerung aus.

Steht dieselbe Adresse in zwei Zeilen, zeigt das Modul nur die untere an und weist oben in der Konfiguration darauf hin.

Je Kalender gibt es diese Einstellungen, die bei neuen Kalendern ausgeschaltet sind:

- **Nicht unter Als Nächstes:** Die Termine dieses Kalenders fehlen in der Liste „Als Nächstes“. Kalender mit „Rechts auflisten“ oder auf einer eigenen Seite stehen dort ohnehin nicht doppelt. Gibt es auch bei `.ics`-Dateien.
- **Rechts auflisten:** Die kommenden Termine dieser Kalender stehen auf breiten Kacheln rechts unter „Meine Urlaube“ in einer gemeinsamen Liste, der nächste zuerst, höchstens 30 je Kalender. Die Überschrift legst du darunter fest, zum Beispiel „Fußballspiele“. Der nächste dieser Termine bekommt auch eine Karte unter „Auf einen Blick“.
- **Nur belegt anzeigen:** Kachel, Variablen, Erinnerungen und Skriptfunktionen zeigen statt Titel und Ort nur „Belegt“ und die Zeit. Gibt es auch bei `.ics`-Dateien. Schaltregeln und der Textfilter der Erinnerungen kennen den Titel weiterhin. Einträge, die in der Kachel selbst angelegt wurden, bleiben lesbar.
- **Unverschlüsselt erlauben:** Abgerufen wird sonst nur über `https://`, auch bei Umleitungen. Die Ausnahme ist nur für Kalender im eigenen Heimnetz gedacht.

Unter **Inhalt** legst du fest, was ein Kalender enthält. Ein Kalender mit „Urlaub“ zählt wie eingetragener Urlaub. Termine unter 24 Stunden Dauer mit Uhrzeit zählen dabei als normale Termine.

Bei Kalendern mit dem Inhalt „Geburtstage“ oder „Todestage“ berechnet das Modul das Alter, wenn das Jahr am Ende des Titels steht. Aus „Geburtstag Anna Muster (1980)“ wird 2027 „Anna Muster (47. Geburtstag)“. Aus „Todestag Hans Muster (2024)“ wird „Hans Muster (3. Todestag)“. Aus „Hochzeitstag Anna und Max (2007)“ wird „Hochzeitstag Anna und Max (20. Hochzeitstag)“, auch ohne Namen. Alle drei dürfen im selben Kalender stehen: Das Wort „Geburtstag“, „Todestag“ oder „Hochzeitstag“ im Titel entscheidet, und ohne eines davon gilt der Inhalt des Kalenders. Weicht das Wort vom Inhalt ab, bekommt der Eintrag die Farbe für Geburtstage, Todestage oder Termine statt der Kalenderfarbe. Ein Hochzeitstag zählt als Termin, auch bei Erinnerungen und Schaltregeln. Der Titel in Google bleibt dabei unverändert, und beim Bearbeiten siehst du ihn mit der Jahreszahl. Ohne Jahreszahl zeigt das Modul den Titel wie eingetragen. Abschalten lässt sich die Erkennung unter „Geburtstage und Todestage“.

## Google-Termine in der Kachel ändern

Google verlangt dafür eine eigene Anmeldung für das Modul, ein sogenanntes Dienstkonto. Einmalige Einrichtung am Computer:

1. Den Kalender wie oben mit seiner iCal-Adresse eintragen, falls noch nicht geschehen.
2. In der [Google Cloud Console](https://console.cloud.google.com/) ein neues Projekt anlegen.
3. Die [Google Calendar API](https://console.cloud.google.com/apis/library/calendar-json.googleapis.com) für dieses Projekt aktivieren.
4. [Dienstkonten](https://console.cloud.google.com/iam-admin/serviceaccounts) öffnen, **Dienstkonto erstellen**, einen Namen vergeben und auf **Fertig** klicken. Rollen sind nicht nötig.
5. Das Dienstkonto anklicken, **Schlüssel**, **Schlüssel hinzufügen**, **Neuen Schlüssel erstellen**, **JSON**. Die Datei wird heruntergeladen.
6. Im Modul unter „Google-Termine in der Kachel ändern“ die Datei auswählen und übernehmen. Nach erneutem Öffnen der Konfiguration steht dort eine E-Mail-Adresse.
7. In Google Kalender jeden Kalender, den du ändern möchtest, für diese Adresse freigeben, Berechtigung **Termine ändern**.
8. Im Modul unter „Urlaub“ das Bearbeiten in der Kachel erlauben, übernehmen, dann **Google-Zugriff testen** anklicken. Danach werden die Kalender neu geladen.

Danach öffnet ein Tipp auf einen Termin das Fenster mit **Bearbeiten** und **Löschen**. Bei Serien wählst du, ob nur dieser Termin oder die ganze Serie gemeint ist. Neue Termine landen in dem Kalender, den du im Formular auswählst.

### Schlüsseldatei aus einem festen Ordner

Statt die Datei im Modul auszuwählen, kannst du sie in den Ordner `kalender-plus` im Symcon-Verzeichnis legen, unter Linux und auf der SymBox `/var/lib/symcon/kalender-plus`, unter Windows `C:\ProgramData\Symcon\kalender-plus`. Das Modul legt den Ordner an, sobald ein Google-Kalender eingetragen und das Bearbeiten in der Kachel erlaubt ist. Dort findet es den Schlüssel auch, wenn du die Instanz neu anlegst. Du kannst auch einen anderen Ordner eintragen, musst das nach dem Neuanlegen aber wiederholen. Eine im Modul ausgewählte Datei hat Vorrang.

In die Ordner `user`, `skins`, `webfront` und `modules` gehört die Datei nicht. Die ersten drei sind über den Webserver erreichbar, `modules` wird bei Updates überschrieben. Das Modul verwendet sie dort nicht.

### Grenzen


- Bei einer ganzen Serie lassen sich Titel, Ort, Uhrzeit und Dauer ändern, nicht der Wochentag. Das wirkt auch auf vergangene Termine der Serie.
- Termine mit Gästen, Einladungen anderer Personen und besondere Google-Termine zeigt das Modul nur an.
- Kalender mit „Nur belegt anzeigen“ lassen sich nicht bearbeiten.
- Wurde ein Termin inzwischen in Google geändert, speichert das Modul nicht, sondern weist darauf hin.
- Nicht freigegebene Kalender werden weiter über ihre iCal-Adresse gelesen.

## Erinnerungen

Unter „Erinnerungen“ einschalten, eine Visualisierung als Ziel wählen und je Zeile festlegen, woran wie lange vorher erinnert wird (Minuten, Stunden oder Tage). Bei Tagen gilt die eingetragene Uhrzeit. Außerhalb des Sendezeitraums wird nichts verschickt. Mit dem Haken lässt sich alles abschalten.

Nötig sind eine gültige Symcon-Subskription und ein Gerät, das in der Visualisierung angemeldet ist. **Testnachricht senden** prüft die Zustellung.

## Müllabfuhr

Die `.ics`-Datei des Entsorgers importieren und als Inhalt **Müllabfuhr** wählen, oder die Termine in der Kachel als Wiederholung anlegen. Eigene Variablen zeigen, was heute, morgen und als Nächstes abgeholt wird. Voreingestellt ist eine Erinnerung am Vorabend um 18 Uhr.

## Termine schalten Geräte

Eine Regel verbindet einen Text im Titel mit einer Variable, einem Wert zu Beginn und auf Wunsch einem Wert am Ende. Geschaltet wird nur beim Beginn und Ende, dazwischen bleibt eine Bedienung von Hand erhalten.

Unter **Aus Kalender** steht, welcher Kalender schalten darf. Leer sind das nur Einträge, die im Modul angelegt wurden, `*` steht für alle Kalender. Jeder Kalender braucht dafür einen eigenen Namen. Fehlt einer oder ist er doppelt vergeben, weist die Konfiguration oben darauf hin.

## Urlaub und Variable „Verreist heute“

Die Variable „Verreist heute“ (Boolean, Ident `Away`) steht nur auf `true`, solange ein eigener Urlaub mit dem Haken **Verreist** läuft, sonst auf `false`. Bei neuem Urlaub ist der Haken aus.

Bist du nur einen Teil des Urlaubs weg, zum Beispiel eine von drei Wochen, trage zusätzlich **Verreist von** und **Verreist bis** ein. Der ganze Zeitraum zählt weiter als Urlaub, „Verreist heute“ gilt nur an den Reisetagen. Mehrere Reisen in einem Urlaub lassen sich als getrennte Urlaubseinträge anlegen.

Einträge aus Versionen vor 1.4 gelten als verreist. Die Variable wechselt kurz nach Mitternacht oder sofort, wenn ein Eintrag für heute geändert wird.

Das Modul schaltet damit selbst nichts. Andere Module, Ereignisse oder Skripte können die Variable abfragen, zum Beispiel so:

```php
$verreist = GetValue(IPS_GetObjectIDByIdent('Away', $id));
```

Urlaub aus Online-Kalendern und `.ics`-Dateien ändert „Verreist heute“ nie.

Für den Resturlaub den Jahresanspruch eintragen. Übertrag oder Sonderurlaub kommt je Jahr als Korrektur dazu. Gezählt werden nur Tage, die sonst Arbeitstage wären.

## Einstellungen sichern und wiederherstellen

Unten in der Konfiguration, im Bereich **Einstellungen sichern und wiederherstellen**:

- **Einstellungen sichern** lädt eine Datei mit allen übernommenen Einstellungen und den in der Kachel angelegten Einträgen herunter. Kalenderadressen und der Google-Schlüssel fehlen darin. Persönliche Angaben wie Namen, Geburtstage und importierte Kalenderdateien sind enthalten, bewahre die Datei also privat auf.
- **Sichern mit geheimen Adressen und Google-Schlüssel** ist für einen Umzug oder Notfall gedacht. Wer diese Datei hat, kann deine Kalender lesen und mit dem Schlüssel ändern. Ein Schlüssel aus einem Ordner auf dem Symcon-Rechner ist nicht enthalten, nur ein im Modul ausgewählter.
- **Wiederherstellen** ersetzt die jetzigen Einstellungen und Einträge aus der Kachel. Termine bei Google bleiben unberührt. Fehlt in der Sicherung eine Kalenderadresse, wird die noch eingetragene weiterverwendet, sonst nennt das Modul die betroffenen Kalender.

Weichen die Schaltregeln der Sicherung von den jetzigen ab, bleiben sie nach dem Wiederherstellen ausgeschaltet, bis du die Variablen geprüft und „Regeln ausführen“ wieder angehakt hast. Eine ungültige Datei ändert nichts. Stelle nur Dateien wieder her, die du selbst erstellt hast.

## Sicherheit

- **Keine Zugangsdaten auf GitHub:** Die Schlüsseldatei und die privaten iCal-Adressen gehören nur in die Konfiguration der Instanz, niemals in dieses Repository. Ist eine Adresse doch öffentlich geworden, sie bei Google sofort **zurücksetzen**. Einen öffentlich gewordenen Schlüssel sofort in der Google Cloud Console löschen.
- **Speicherort:** Symcon speichert die Konfiguration samt Schlüssel und Adressen in seiner Einstellungsdatei und damit auch in Backups. Backups deshalb nicht weitergeben.
- **Fremde Einladungen:** Google kann Einladungen von Unbekannten automatisch in den Kalender eintragen. Kalender, die Geräte schalten, sollten deshalb eigene Kalender ohne Einladungen sein. In Google Kalender lässt sich unter **Termineinstellungen** festlegen, dass nur Einladungen bekannter Absender erscheinen. Alarmanlage und Türschlösser nicht allein von einem Kalender abhängig machen.
- **Kachel:** Das Bearbeiten in der Kachel ist bei neuen Instanzen ausgeschaltet und lässt sich unter „Urlaub“ einschalten. Danach kann jeder, der die Visualisierung bedienen darf, Einträge und freigegebene Google-Termine ändern oder löschen und damit Regeln auslösen und „Verreist heute“ verändern. Das ist wichtig, wenn Alarmanlage oder Heizung diese Variable auswerten. **Nach einem Update** von einer älteren Version kann das Bearbeiten noch eingeschaltet sein. Es erlaubt jetzt mehr als früher, mit hinterlegter Schlüsseldatei auch das Ändern und Löschen von Google-Terminen. Bitte den Haken prüfen und ausschalten, wenn er nicht gebraucht wird.
- **Übertragene Daten:** Für die Schulferien wird nur das Bundesland abgefragt. Erinnerungen laufen mit Titel, Uhrzeit und Ort über den Push-Dienst von Symcon.

## Arbeitstage

- **Arbeitstage im Monat:** gewählte Wochentage abzüglich Feiertage
- **abzüglich Urlaub:** zusätzlich ohne eigenen Urlaub
- **verbleibend:** ab einschließlich heute

Thailändische Feiertage mindern die Arbeitstage nur, wenn der entsprechende Haken gesetzt ist.

## Funktionen für Skripte

Datumsangaben als `"JJJJ-MM-TT"`, ein leerer Text steht für heute.

```php
PKAL_IsWorkday($id, '');                              // bool
PKAL_IsHoliday($id, '2027-05-01', 'DE');              // 'DE', 'TH' oder '' für alle
PKAL_IsSchoolHoliday($id, '');                        // bool
PKAL_IsVacation($id, '');                             // bool
PKAL_GetWorkdays($id, 2027, 1);                       // Anzahl
PKAL_GetDayInfo($id, '');                             // JSON mit allen Angaben zum Tag
PKAL_GetEvents($id, '2027-01-01', '2027-01-31');      // JSON-Liste
PKAL_AddVacation($id, 'Urlaub', '2027-08-02', '2027-08-13'); // liefert Kennung, setzt "Verreist" nicht
PKAL_AddEvent($id, 'Zahnarzt', '2027-03-10', '2027-03-10', '10:00', '11:00'); // leere Uhrzeiten = ganztägig
PKAL_DeleteEntry($id, $kennung);                      // bool
PKAL_GetVacationBalance($id, 2027);                   // JSON: total, taken, planned, left
PKAL_GetBridgeDays($id, 2027);                        // JSON-Liste der Vorschläge
PKAL_Synchronize($id);                                // Kalender sofort abrufen
PKAL_TestGoogle($id);                                 // zeigt je Google-Kalender, ob er änderbar ist
PKAL_ExportSettings($id, false);                      // string: Sicherung als JSON, mit true samt geheimer Adressen und Schlüssel
PKAL_RestoreSettings($id, $json);                     // string: Meldung, ersetzt alle Einstellungen und Einträge aus der Kachel
```

## Hinweise zu den Daten

- **Thailand:** Die mondabhängigen Feiertage sind für 2024 bis 2027 hinterlegt. Für spätere Jahre werden sie berechnet und mit „(berechnet)“ gekennzeichnet, dann ist ein Tag Abweichung möglich. Zusätzliche Feiertage, die das Kabinett kurzfristig beschließt, sind nur enthalten, soweit hinterlegt. Der Termin der Pflugzeremonie 2027 stand bei Erstellung noch nicht fest und fehlt deshalb.
- **Thailändische Schulferien** sind die Regeltermine staatlicher Schulen, private und internationale Schulen weichen ab.
- **Schulferien Deutschland:** [OpenHolidays API](https://www.openholidaysapi.org), Daten unter der Open Database License (ODbL). Für die nordfriesischen Inseln und Berufsschulen in Mecklenburg-Vorpommern gelten teils andere Termine, die das Modul nicht zeigt.
- Termine werden für das vergangene, das laufende und die zwei folgenden Jahre geladen, höchstens 10.000 je Kalender und 8 MB je Abruf. Enthält ein Kalender außergewöhnlich viele oder aufwendige Serientermine oder belegen seine Termine zusammen mehr als 50.000 Tage, wird er mit einer Meldung abgelehnt und der letzte gültige Stand bleibt erhalten.

## Tests

`SYMCON_STUBS=/pfad/zu/SymconStubs phpunit tests`, mit den [SymconStubs](https://github.com/symcon/SymconStubs).
