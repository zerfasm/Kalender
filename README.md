# Kalender Plus für IP-Symcon

Kalendermodul für IP-Symcon ab Version 8.1, entwickelt für 9.1. Voreingestellt auf Rheinland-Pfalz.

## Funktionen

- Gesetzliche Feiertage für Deutschland (alle Bundesländer) und Thailand, jedes Land per Haken aktivierbar
- Schulferien des gewählten Bundeslandes, täglich online aktualisiert, mit mitgeliefertem Stand für den Ausfall
- Eigener Urlaub, in der Konfiguration oder direkt in der Kachel eintragbar
- Anwesenheitsvariable automatisch schalten, solange Urlaub ist
- Beliebig viele Google-Kalender und andere iCal-Adressen (iCloud, Outlook, Nextcloud mit öffentlichem Link)
- Import beliebig vieler `.ics`-Dateien, einschließlich Serienterminen
- Geburtstage und Todestage mit Alter bzw. Jahrestag
- Jahreszeiten (astronomisch oder meteorologisch), Kalenderwoche, Tag im Jahr, Tage und Arbeitstage im Monat
- Kachel für die Kachel-Visualisierung mit Monatsansicht, passt sich an Größe, Farben und Smartphone an

## Installation

**Weg 1, für alle Systeme einschließlich SymBox:** In Symcon ein neues PHP-Skript anlegen, den Inhalt von `Installer.php` hineinkopieren und einmal ausführen. Es legt die Moduldateien im Ordner `modules` der Symcon-Daten ab. Danach Symcon neu starten und das Skript löschen.

**Weg 2, von Hand:** Den Ordner `IPSymconKalender` aus der ZIP-Datei in den Modulordner kopieren und Symcon neu starten.

| System | Modulordner |
| --- | --- |
| Windows | `C:\ProgramData\Symcon\modules` |
| Linux, Raspberry Pi, Docker | `/var/lib/symcon/modules` |
| macOS | `/Library/Application Support/Symcon/modules` |

Danach: Instanz hinzufügen, nach **KalenderPlus** suchen, anlegen und in der Kachel-Visualisierung einblenden.

Vor der Installation empfiehlt sich ein Symcon-Backup.

## Google-Kalender verbinden

1. [Google Kalender](https://calendar.google.com/) am Computer öffnen, Zahnrad, **Einstellungen**.
2. Links den Kalender auswählen, **Kalender integrieren**.
3. Die **Privatadresse im iCal-Format** kopieren.
4. Im Modul unter „Google Kalender und andere Online-Kalender“ eine Zeile anlegen und die Adresse einfügen. Für jeden weiteren Kalender eine weitere Zeile.

Die Verbindung liest nur. Termine werden weiterhin in Google angelegt und geändert. Wer die Adresse kennt, kann den Kalender lesen. Sie steht verdeckt in der Konfiguration und wird vom Modul nicht ins Log geschrieben. Im Notfall bei Google **Zurücksetzen** wählen. Google liefert Änderungen über diese Adresse teils mit Verzögerung aus.

Unter **Inhalt** legst du fest, was ein Kalender enthält. Ein Kalender mit „Urlaub“ zählt wie eingetragener Urlaub, schaltet also auch die Anwesenheit. Termine unter 24 Stunden Dauer mit Uhrzeit zählen dabei als normale Termine.

## Anwesenheit

Unter „Anwesenheit im Urlaub schalten“ den Haken setzen und die eigene Variable (Boolean) wählen. Während des Urlaubs wird sie auf `false` gesetzt, danach wieder auf `true`. Für eine Abwesenheitsvariable lässt sich der Wert auf `true` umstellen. Geschaltet wird nur beim Beginn und Ende (kurz nach Mitternacht) oder sofort, wenn heutiger Urlaub eingetragen wird. Hat die Variable eine Aktion, wird diese ausgelöst.

Achtung: Urlaub zu Hause gilt genauso als „nicht anwesend“. Hängen Alarmanlage oder Heizung an der Variable, dann vorher prüfen.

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
PKAL_AddVacation($id, 'Urlaub', '2027-08-02', '2027-08-13'); // liefert Kennung
PKAL_DeleteVacation($id, $kennung);                   // bool
PKAL_Synchronize($id);                                // Kalender sofort abrufen
```

## Hinweise zu den Daten

- **Thailand:** Die mondabhängigen Feiertage sind für 2024 bis 2027 hinterlegt. Für spätere Jahre werden sie berechnet und mit „(berechnet)“ gekennzeichnet, dann ist ein Tag Abweichung möglich. Zusätzliche Feiertage, die das Kabinett kurzfristig beschließt, sind nur enthalten, soweit hinterlegt. Der Termin der Pflugzeremonie 2027 stand bei Erstellung noch nicht fest und fehlt deshalb.
- **Thailändische Schulferien** sind die Regeltermine staatlicher Schulen, private und internationale Schulen weichen ab.
- **Schulferien Deutschland:** [OpenHolidays API](https://www.openholidaysapi.org), Daten unter der Open Database License (ODbL). Für die nordfriesischen Inseln und Berufsschulen in Mecklenburg-Vorpommern gelten teils andere Termine, die das Modul nicht zeigt.
- Termine werden für das vergangene, das laufende und die zwei folgenden Jahre geladen, höchstens 10.000 je Kalender und 8 MB je Abruf.

## Tests

`SYMCON_STUBS=/pfad/zu/SymconStubs phpunit tests`, mit den [SymconStubs](https://github.com/symcon/SymconStubs).
