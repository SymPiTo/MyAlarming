# Alarming

IP-Symcon-Modul zur Sensorüberwachung, Alarmierung und responsiven Visualisierung über eine HTML5-Kachel (`SetVisualizationType(1)`).

## Inhaltsverzeichnis

1. [Funktionsumfang](#funktionsumfang)
2. [Voraussetzungen](#voraussetzungen)
3. [Software-Installation](#software-installation)
4. [Einrichten der Instanzen in IP-Symcon](#einrichten-der-instanzen-in-ip-symcon)
5. [Konfiguration (`form.json`)](#konfiguration-formjson)
6. [Statuscodes](#statuscodes)
7. [Visualisierungskachel (`module.html`)](#visualisierungskachel-modulehtml)
8. [PHP-Referenz](#php-referenz)

## Funktionsumfang

* Überwachung beliebiger Variablen (`VM_UPDATE`) mit individueller Alarmmeldung und Alarmtyp (`auto`, `fire`, `water`, `alert`).
* Zusammenfassung aller aktiven Alarme in der Statusvariable `Alarm`.
* Multi-Channel-Benachrichtigungen bei neuen Alarmen:
  * **Tablet / Kachel-Visualisierung** via `VISU_PostNotification` (`targetID = 0`).
  * **Mobile / WebFront** via `WFC_PushNotification`.
  * **Telegram** via `Telegram_SendText` (inkl. Markdown-Escaping).
* Persistente Statusverfolgung für ausgelöste Meldungen (`LastNotifySent`).
* Responsive HTML5-Kachel mit dynamischer JS-Skalierung (`ResizeObserver`), CSS-Animationen für Wasser-/Feueralarme, Kanal-Icons (Handy, Telegram) sowie „Gesendet“-Kennzeichnung.
* Konfigurationsprüfung in `ApplyChanges()` mit Statuscodes `102` und `201`–`204`.

## Voraussetzungen

* IP-Symcon (mit `IPSModuleStrict` und Visualisierungskacheln).
* Optional für Push-Nachrichten: Konfigurierte Mobile-/WebFront-Instanz.
* Optional für Telegram: Konfigurierte Telegram-Modul-Instanz sowie gültige Sender-ID.

## Software-Installation

1. Modulordner (z. B. `Alarming`) im `modules`-Verzeichnis von IP-Symcon ablegen (inkl. `module.php`, `module.json`, `form.json`, `module.html`).
2. In IP-Symcon sicherstellen, dass das Repository bzw. Modulverzeichnis eingebunden ist.
3. Eine neue Instanz vom Typ **Alarming** anlegen.

## Einrichten der Instanzen in IP-Symcon

1. Instanz **Alarming** im Objektbaum erstellen und öffnen.
2. **Modul aktiv** (`ModActive`) aktivieren.
3. Unter **Sensoren** (`Sensors`) die gewünschten Variablen hinzufügen (z. B. Rauch- oder Wassermelder; bei Zigbee-Rauchmeldern wie dem Heiman HS1SA-E Plus die eigentliche Alarmvariable und nicht die Identify-Variable „Erkennen“).
4. Gewünschte Benachrichtigungskanäle aktivieren und deren Ziel-IDs hinterlegen.
5. **Übernehmen** klicken, damit `ApplyChanges()` die Registrierungen und Statusprüfung ausführt.
6. Die Instanz bei Bedarf in einer Visualisierung als Kachel einbinden.

## Konfiguration (`form.json`)

| Eigenschaft | Typ | Beschreibung |
| :--- | :--- | :--- |
| `ModActive` | `CheckBox` | Aktiviert oder pausiert die Sensorüberwachung. |
| `Tablet` | `CheckBox` | Aktiviert Benachrichtigungen über die Kachel-Visualisierung. |
| `VisID` | `SelectInstance` | Ziel-Visualisierungsinstanz für `VISU_PostNotification`. |
| `TabletID` | `SelectInstance` | Optionale Fallback-Instanz, falls `VisID` nicht gesetzt ist. |
| `Mobile` | `CheckBox` | Aktiviert Push-Benachrichtigungen über WebFront/Mobile. |
| `MobileID` | `SelectInstance` | Ziel-Instanz für `WFC_PushNotification`. |
| `Telegram` | `CheckBox` | Aktiviert Benachrichtigungen über Telegram. |
| `TelegramModulID` | `SelectInstance` | Telegram-Modul-Instanz für `Telegram_SendText`. |
| `SenderID` | `NumberSpinner` | Empfänger-/Sender-ID in Telegram (muss `> 0` sein). |
| `Sensors` | `List` | Liste überwachter Sensoren mit `ID`, `AlarmType` (`auto`, `fire`, `water`, `alert`) und `AlarmText`. |

## Statuscodes

| Code | Icon | Bedeutung |
| :--- | :--- | :--- |
| `102` | `active` | Modul ist aktiv und vollständig konfiguriert. |
| `201` | `error` | Tablet / Kachelansicht ist aktiviert, aber es wurde keine Kachel-Visualisierung (`VisID` / `TabletID`) ausgewählt. |
| `202` | `error` | Mobile / Symcon-App ist aktiviert, aber keine Mobile- / WebFront-Instanz ausgewählt. |
| `203` | `error` | Telegram ist aktiviert, aber kein Telegram-Modul ausgewählt. |
| `204` | `error` | Telegram ist aktiviert, aber die Telegram Sender ID fehlt oder ist `<= 0`. |

## Visualisierungskachel (`module.html`)

Die Kachel erhält beim Laden Platzhalter-Werte aus `GetVisualizationTile()` und verarbeitet Live-Updates über `window.addEventListener('message', ...)` aus `UpdateVisualizationValue()`:

* `modActive` (`bool`)
* `alarmText` (`string`)
* `alarmType` (`none` | `water` | `fire` | `alert`)
* `instanceName` (`string`)
* `notifyMobile` (`bool`)
* `notifyTelegram` (`bool`)
* `notifySent` (`bool`)

Layout-Anpassungen erfolgen direkt über JavaScript (`applyTileSize()`), damit Schrift- und Icon-Größen beim Verkleinern und Vergrößern der Kachel ohne `transform: scale()`-Clipping mitwachsen.

## PHP-Referenz

* `GetVisualizationTile(): string` – Rendert das HTML-Template mit aktuellem Zustand, Kanalstatus und `LastNotifySent`.
* `MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void` – Reagiert auf Namensänderungen (`IPS_KERNELMESSAGE`) und Sensor-Updates (`VM_UPDATE`), löst Benachrichtigungen aus und aktualisiert die Visualisierung.