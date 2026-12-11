# MyBattery

`MyBattery` ist ein eigenes PHP-Modul für IP-Symcon zur zentralen Überwachung von Batterien. Es erfasst Ladewerte (Prozent oder Volt/Millivolt) und Zustandsvariablen (`Boolean`), erkennt Batteriewechsel automatisch, berechnet Laufzeiten sowie Durchschnittswerte pro Gerät und Batterietyp, versendet Benachrichtigungen an die Kachel-Visualisierung und liefert Daten für eine eigene HTML-Kachelansicht (`module.html`).

---

## Funktionsumfang im Detail

### 1. Überwachung von Ladewert und Zustand
Pro konfigurierter Batterie können eine Ladewert-Variable (`LevelVarID`), eine Zustandsvariable (`StateVarID`) oder beide kombiniert angegeben werden:
* **Prozent (`percent`):** Werte werden auf `0.0` bis `100.0` begrenzt und gegen `LowThresholdPercent` geprüft. Liegt der Wert kleiner oder gleich dem Schwellwert, gilt die Batterie als schwach.
* **Spannung (`volt`):** Werte größer als `100.0` werden automatisch als Millivolt (`mV`) interpretiert und durch `1000.0` in Volt (`V`) umgerechnet. Liegt der Wert kleiner oder gleich `LowThresholdVolt`, gilt die Batterie als schwach.
* **Zustand (`Boolean`):** Wertet eine Statusvariable aus. Über `InvertBool` lässt sich festlegen, ob `true` oder `false` einen schwachen Zustand signalisiert.
* **Kombination:** Ist mindestens eine der beiden Bedingungen erfüllt, wird die Batterie insgesamt als **schwach** (`$isWeak = true`) gewertet.

### 2. Ereignisgesteuerte und zyklische Auswertung
* **Ereignisse (`VM_UPDATE`):** In `ApplyChanges()` registriert das Modul Nachrichten auf alle gültigen `LevelVarID`- und `StateVarID`-Variablen. Ändert sich ein Wert, ruft `MessageSink()` bei aktivem Modul `EvaluateAll()` auf.
* **Timer (`UpdateTimer`):** Zusätzlich läuft ein konfigurierbarer Timer (`UpdateInterval` in Sekunden), der regelmäßig `EvaluateAll()` auslöst.
* **Statussteuerung (`UpdateStatus()` / `ApplyChanges()`):** Ist `Active` deaktiviert, wird der Timer gestoppt (`0` ms) und der Instanzstatus auf `201` gesetzt. Bei aktivem Modul wird der Status auf `102` gesetzt und der Timer gestartet.

### 3. Automatische Wechselerkennung und Lebensdauer-Statistik
Wenn `AutoDetectChange` aktiv ist und seit dem letzten gespeicherten Wechsel (`lastChange`) **mindestens 1 Tag** (`86400` Sekunden) vergangen ist, prüft `EvaluateAll()`, ob ein Batteriewechsel stattgefunden hat:
* **Bei Volt-Sensoren:** Der vorherige Wert lag bei oder unter `LowThresholdVolt` und ist um mindestens `0.40 V` gestiegen.
* **Bei Prozent-Sensoren:** Der vorherige Wert lag bei oder unter `LowThresholdPercent` (oder galt als schwach), liegt nun bei mindestens `90.0 %` und ist um mindestens `30.0` Prozentpunkte gestiegen.
* **Allgemeiner Übergang:** Die Batterie galt beim vorherigen Lauf als schwach (`lastWeak === true`) und ist nun nicht mehr schwach (`$isWeak === false`).

Wird ein Wechsel erkannt:
1. `RecordBatteryChange()` berechnet die genutzten Tage seit `lastChange` und hängt sie (ab `1` Tag) an das `history`-Array an.
2. `lastChange` wird auf den aktuellen Zeitstempel (`time()`) gesetzt.
3. `notifiedWeak` wird auf `false` zurückgesetzt, damit ein künftiges erneutes Leerwerden wieder gemeldet werden kann.

In `BuildStatsHtml()` werden daraus zwei Tabellen erzeugt:
* **Gerätetabelle:** Zeigt Gerät, Batterietyp, aktuellen Status (`OK` / `Schwach`), Einbaudatum (`d.m.Y`), aktuelle Laufzeit in Tagen, Dauer des letzten Wechsels sowie die durchschnittliche Lebensdauer inklusive Anzahl der Wechsel.
* **Typ-Auswertung:** Gruppiert Geräte nach normalisiertem Batterietyp (z. B. `CR2032`, `AA`) und berechnet Durchschnittswerte aus Wechselhistorie und aktuellen Laufzeiten.

### 4. Benachrichtigungen in der Kachel-Visualisierung
* Wird eine Batterie als schwach erkannt (`$isWeak === true`) und `notifiedWeak` steht noch auf `false`, erzeugt `EvaluateAll()` eine Meldung (`Batterie <Name> (<Typ>) muss ausgetauscht werden.`).
* Sind `EnableVisuNotification` aktiviert, `VisuInstanceID > 0` und das Zielobjekt vorhanden, ruft das Modul `SendVisuNotification()` (`VISU_PostNotification`) auf.
* `notifiedWeak` wird auf `true` gesetzt, sodass bei unverändert schwacher Batterie nicht bei jedem Timer- oder `VM_UPDATE`-Lauf erneut dieselbe Meldung gesendet wird.
* Sobald die Batterie wieder als nicht schwach gilt (`!$isWeak`), wird `notifiedWeak` automatisch auf `false` zurückgesetzt.
* Über `ResetWeakNotifications()` lässt sich `notifiedWeak` für alle Einträge in `BatteryStats` manuell auf `false` setzen und danach `EvaluateAll()` ausführen.

### 5. Kachel-Visualisierung (`module.html`)
* Das Modul nutzt `SetVisualizationType(1)` für eine eigene HTML-/Kachelansicht.
* `GetVisualizationTile()` lädt `module.html`, serialisiert das Payload-JSON aus `BuildVisualizationPayload()` mit `JSON_HEX_*` und hängt ein Initialisierungs-Skript an, das `handleMessage(...)` bzw. `renderBatteries(...)` nach `DOMContentLoaded` aufruft.
* Am Ende von `EvaluateAll()` werden aktualisierte Daten zusätzlich über `UpdateVisualizationValue(...)` an die Visualisierung gesendet.

---

## Konfigurationseigenschaften

| Eigenschaft | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `Active` | `bool` | `true` | Schaltet die Überwachung, den Timer und die Auswertung ein oder aus. |
| `AutoDetectChange` | `bool` | `true` | Aktiviert die automatische Erkennung von Batteriewechseln. |
| `EnableVisuNotification` | `bool` | `true` | Aktiviert das Senden von Benachrichtigungen über `VISU_PostNotification`. |
| `VisuInstanceID` | `int` | `0` | Objekt-ID der Ziel-Visualisierungsinstanz. |
| `UpdateInterval` | `int` | `300` | Prüfintervall des `UpdateTimer` in Sekunden. |
| `LowThresholdPercent` | `int` | `20` | Schwellwert für schwache Batterien in Prozent. |
| `LowThresholdVolt` | `float` | `2.5` | Schwellwert für schwache Batterien in Volt. |
| `Batteries` | `string` (JSON) | `'[]'` | Array von Batterie-Konfigurationen (`Name`, `BatteryType`, `LevelVarID`, `LevelUnit`, `StateVarID`, `InvertBool`). |

---

## Variablen, Attribute und Methoden

### Erzeugte Instanzvariablen
* `WeakCount` (`Integer`): Anzahl der aktuell als schwach erkannten Batterien.
* `WeakList` (`String`): Lesbare Liste der aktuell schwachen Batterien (inkl. Typ und Messwert/Zustand) oder `'Keine schwachen Batterien'`.
* `StatsTable` (`String`, Profil `~HTMLBox`): Vollständige HTML-Auswertung je Gerät und je Batterietyp.
* `BatWeak_<LevelVarID>_<StateVarID>` (`Boolean`, Profil `~Alert`): Individuelle Schwach-Variable für jede überwachte Batterie. Beim Speichern der Konfiguration werden nicht mehr benötigte Variablen automatisch entfernt.

### Internes Attribut
* `BatteryStats` (`String`, JSON): Speichert pro Schlüssel `<LevelVarID>_<StateVarID>` die Felder:
  * `lastChange` (`int`): Unix-Timestamp des letzten bekannten Batteriewechsels bzw. der Initialisierung.
  * `history` (`int[]`): Liste bisheriger Batterielaufzeiten in Tagen.
  * `lastValue` (`float|null`): Zuletzt normalisierter Ladewert.
  * `lastWeak` (`bool`): Schwach-Status aus der vorherigen Auswertung.
  * `notifiedWeak` (`bool`): Kennzeichnet, ob für den aktuellen Schwach-Zustand bereits eine Benachrichtigung ausgelöst wurde.

### Öffentliche Methoden (`BAT_*`)
* `EvaluateAll()`: Führt die vollständige Auswertung aller Batterien durch, aktualisiert Variablen, HTML-Tabelle und Kachel-Visualisierung und steuert Wechselerkennung sowie Benachrichtigungen.
* `UpdateStatus()`: Aktualisiert den Instanzstatus (`102` / `201`) abhängig von `Active` und startet `EvaluateAll()`.
* `GetVisualizationTile()`: Gibt `module.html` zusammen mit dem initialen JSON-Payload für die Kachel-Visualisierung zurück.
* `SendVisuNotification(int $visuInstanceID, string $title, string $message)`: Sendet eine Benachrichtigung über `VISU_PostNotification` und schreibt Fehler im Fehlerfall ins Debug-Log (`VisuNotificationError`).
* `ResetWeakNotifications()`: Setzt `notifiedWeak` bei allen Einträgen in `BatteryStats` auf `false` (sofern gesetzt), speichert den Stand und ruft `EvaluateAll()` auf.