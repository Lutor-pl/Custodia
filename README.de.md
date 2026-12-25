# Custodia

🇬🇧 [English version](README.md)

Ein Unraid-Plugin, das alles bündelt, was ein Backup-Server macht: Ordner-Sicherungen mit rsync (lokal oder per SSH) mit ZFS-Snapshots, die Sicherung des eigenen Boot-Laufwerks, Sicherungen der OPNsense- und AdGuard-Home-Einstellungen, ZFS-Scrubs, Meldungen – und das Abschalten, wenn alles erledigt ist. *Custodia* ist lateinisch für „Obhut“.

## Funktionen

- **Zwei Betriebsarten** – alles beim Start abarbeiten (für Backup-Server, die nur zum Sichern angehen) oder nach Zeitplan (für Server, die rund um die Uhr laufen). Danach abschalten lässt sich in beiden ein- und ausschalten.
- **Sicherungs-Aufträge** – beliebig viele, jeweils mit Quelle und Ziel (dieser Server oder ein anderer per SSH), Gelöschtes mitlöschen oder nicht, ZFS-Snapshots behalten, Ausnahmen, auf Wunsch Docker-Container währenddessen anhalten. Testlauf und „Jetzt starten“ bei jedem Auftrag.
- **Verbindungen** – andere Server (Unraid, TrueNAS, Synology, Linux, OPNsense) ohne Terminal anlegen. Custodia erzeugt einen eigenen SSH-Schlüssel und trägt ihn mit einmaliger Passworteingabe auf dem anderen Server ein (das Passwort wird nicht gespeichert). Server außer Haus: über Tailscale und dessen Adresse.
- **Selbstsicherung** – das Boot-Laufwerk (Unraid-Konfiguration, Plugins, Schlüssel, Custodia-Einstellungen) als Archiv mit Datum an beliebig viele Ziele.
- **OPNsense & AdGuard Home** – die OPNsense-Konfiguration über deren Schnittstelle, die AdGuard-Einstellungen per SSH; ein neuer Stand nur, wenn sich etwas geändert hat.
- **Scrub** – ausgewählte ZFS-Pools alle 1–12 Monate; der Server wartet damit mit dem Abschalten.
- **Wiederherstellen** – Snapshot wählen, alles oder einzelne Ordner/Dateien, an den ursprünglichen Ort oder in einen anderen Ordner, überschreiben oder nur Fehlendes ergänzen – vorher mit Testlauf.
- **Meldungen** – über das Unraid-Benachrichtigungssystem (Telegram, E-Mail, Pushover …), über einen eigenen Telegram-Bot, beides oder aus; bei Start und Ende, nur am Ende oder nur bei Fehlern.
- **Abschalten & Wecken** – wartet, bis eine einstellbare Zeit niemand Weboberfläche, SSH, Freigaben oder ein Terminal benutzt hat. Wieder einschalten per BIOS-Wecker (empfohlen), Wake-on-LAN oder Steckdose.
- **Dashboard-Kachel** – letzter Lauf auf einen Blick, „Diesmal anlassen“, „Immer anlassen“, Ruhezeit.
- **Herunterfahren-Schutz** – für Mainboards, die beim Herunterfahren einfrieren: schaltet tiefe CPU-Schlafzustände ab und weckt die Platten Controller für Controller.
- **Einstellungen exportieren/importieren** – mit oder ohne Schlüssel und Tokens.

## Installation

Unraid › Plugins › Plugin installieren, dann einfügen:

```
https://raw.githubusercontent.com/Lutor-pl/Custodia/main/custodia.plg
```

Einstellungen: Werkzeuge › Custodia. Ab Unraid 6.12.

## Aufbau des Repositorys

- `custodia.plg` – die Plugin-Datei
- `archive/` – das Paket, das das Plugin installiert
- `source/` – Quellcode (`usr/local/emhttp/plugins/custodia`)

Custodia ist ein privates Projekt und kein offizielles Produkt von Lime Technology (Unraid), OPNsense oder AdGuard.
