# Custodia

🇩🇪 [Deutsche Version](README.de.md)

An Unraid plugin that bundles everything a backup server does: folder backups with rsync (locally or over SSH) with ZFS snapshots, a backup of the server's own boot drive, OPNsense and AdGuard Home configuration backups, ZFS scrubs, notifications – and switching the server off when everything is done. *Custodia* is Latin for "safekeeping".

## Features

- **Two modes** – run everything when the server starts (for backup servers that only power on to back up), or run on a schedule (for servers that run 24/7). Shutting down afterwards can be switched on or off in both modes.
- **Backup jobs** – any number of jobs, each with source and target (this server or another one via SSH), mirroring deletions or not, ZFS snapshots to keep, exclusions, optionally stopping Docker containers during the copy. Dry run and "run now" for every job.
- **Connections** – add other servers (Unraid, TrueNAS, Synology, Linux, OPNsense) without a terminal. Custodia creates its own SSH key and can install it on the other server with a one-time password (the password is not stored). Servers outside your home: use Tailscale and enter the Tailscale address.
- **Self-backup** – the boot drive (Unraid configuration, plugins, keys, Custodia's own settings) as a dated archive to any number of targets.
- **OPNsense & AdGuard Home** – the OPNsense configuration via its API, AdGuard Home's settings via SSH; a new version is only kept when something changed.
- **Scrub** – selected ZFS pools every 1–12 months; the server waits for the scrub before shutting down.
- **Restore** – pick a snapshot, everything or single folders/files, back to the original place or into another folder, overwrite or only add missing files – with a dry run first.
- **Notifications** – via Unraid's notification system (Telegram, e-mail, Pushover …), via Custodia's own Telegram bot, both, or off; at start and end, only at the end, or only on errors.
- **Shutdown & wake-up** – waits until nobody has used the web UI, SSH, shares or a terminal for a set time. Wakes up again via BIOS alarm (recommended), Wake-on-LAN, or a smart plug.
- **Dashboard tile** – last run at a glance, "keep on this time", "always keep on", idle time.
- **Shutdown guard** – for boards that freeze when shutting down: disables deep CPU sleep states and wakes the disks one controller at a time.
- **Settings export/import** – with or without keys and tokens.

## Installation

Unraid › Plugins › Install Plugin, then paste:

```
https://raw.githubusercontent.com/Lutor-pl/Custodia/main/custodia.plg
```

Settings: Tools › Custodia. Requires Unraid 6.12 or newer.

## Repository layout

- `custodia.plg` – the plugin file
- `archive/` – the package the plugin installs
- `source/` – source code (`usr/local/emhttp/plugins/custodia`)

Custodia is a private project and not an official product of Lime Technology (Unraid), OPNsense or AdGuard.
